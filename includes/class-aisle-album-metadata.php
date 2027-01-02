<?php
/**
 * Removes camera data, such as the place a photo was taken, from image files.
 *
 * Works on the file's structure instead of saving the picture again, so quality,
 * colour profiles and animation are untouched, and it needs no image library.
 * Only the parts needed to display the picture are kept, plus its orientation.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Metadata {
    /**
     * PNG chunks that affect how the picture looks. All others are dropped.
     */
    const PNG_CHUNKS = array(
        'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP',
        'mDCV', 'cLLI', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT',
    );

    /**
     * WebP chunks that affect how the picture looks. All others are dropped.
     */
    const WEBP_CHUNKS = array('VP8 ', 'VP8L', 'ALPH', 'ANIM', 'ANMF', 'ICCP');

    /**
     * Chunk size for scanning JPEG entropy-coded data.
     */
    const JPEG_SCAN_CHUNK = 65536;

    /**
     * Remove the metadata from a JPEG, PNG, WebP or GIF file.
     *
     * @param string $path Absolute path of the file, which is rewritten.
     * @return bool|null True if the file is now free of metadata, false if it could
     *                   not be read or written, null if it is damaged or in another
     *                   format. Unless true, it is left as it was.
     */
    public static function remove($path) {
        wp_raise_memory_limit('image');

        // phpcs:disable WordPress.WP.AlternativeFunctions -- A local file, streamed piece by piece because photos can be large.
        $source = fopen($path, 'rb');
        if (!$source) {
            return false;
        }

        $stat = fstat($source);
        if (!is_array($stat) || !isset($stat['size'])) {
            fclose($source);
            return false;
        }
        $length = (int) $stat['size'];

        $pieces = self::get_pieces($source, $length);
        if ($pieces === false) {
            fclose($source);
            return false;
        }
        if (!$pieces) {
            fclose($source);
            return null;
        }

        if (self::is_unchanged($pieces, $length)) {
            fclose($source);
            return true;
        }

        $temp   = $path . '.tmp';
        $handle = fopen($temp, 'wb');
        if (!$handle) {
            fclose($source);
            return false;
        }

        $ok = true;
        foreach ($pieces as $piece) {
            if (!$ok) {
                break;
            }
            // A piece is new text, or the start and length of a part to copy.
            if (is_string($piece)) {
                $ok = fwrite($handle, $piece) === strlen($piece);
                continue;
            }
            list($start, $size) = $piece;
            if ($size === 0) {
                continue;
            }
            $ok = fseek($source, $start, SEEK_SET) === 0
                && stream_copy_to_stream($source, $handle, $size) === $size;
        }
        $closed_source = fclose($source);
        $closed_temp   = fclose($handle);
        $ok            = $ok && $closed_source && $closed_temp;

        if ($ok) {
            $permissions = fileperms($path);
            $ok          = rename($temp, $path);
            if ($ok && $permissions) {
                chmod($path, $permissions & 0777);
            }
        }
        // phpcs:enable
        if (!$ok) {
            wp_delete_file($temp);
        }
        return $ok;
    }

    /**
     * Whether the kept pieces cover the entire original file unchanged.
     *
     * @param array $pieces List of kept byte ranges or synthetic strings.
     * @param int   $length Original file size in bytes.
     * @return bool
     */
    private static function is_unchanged($pieces, $length) {
        $pos = 0;
        foreach ($pieces as $piece) {
            if (!is_array($piece)) {
                return false;
            }
            list($start, $size) = $piece;
            if ($start !== $pos || $size < 0) {
                return false;
            }
            $pos += $size;
        }
        return $pos === $length;
    }

    /**
     * List the parts of the file to keep.
     *
     * @param resource $handle Open read handle for the image file.
     * @param int      $length File size in bytes.
     * @return array|false|null Null if the format is unsupported or damaged, false on I/O failure.
     */
    private static function get_pieces($handle, $length) {
        if ($length < 3) {
            return null;
        }
        $header = self::read_bytes($handle, 0, min(12, $length));
        if ($header === false) {
            return false;
        }
        if (strncmp($header, "\xFF\xD8\xFF", 3) === 0) {
            return self::get_jpeg_pieces($handle, $length);
        }
        if ($length >= 8 && strncmp($header, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return self::get_png_pieces($handle, $length);
        }
        if ($length >= 12 && strncmp($header, 'RIFF', 4) === 0 && substr($header, 8, 4) === 'WEBP') {
            return self::get_webp_pieces($handle, $length, $header);
        }
        if ($length >= 6 && (strncmp($header, 'GIF87a', 6) === 0 || strncmp($header, 'GIF89a', 6) === 0)) {
            return self::get_gif_pieces($handle, $length);
        }
        return null;
    }

    private static function get_jpeg_pieces($handle, $length) {
        $pieces  = array(array(0, 2));
        $pos     = 2;
        $scanned = false;

        while ($pos + 1 < $length) {
            $head_len = min(4, $length - $pos);
            $head     = self::read_bytes($handle, $pos, $head_len);
            if ($head === false || strlen($head) < 2) {
                return false;
            }
            if ($head[0] !== "\xFF") {
                return null;
            }
            $marker = ord($head[1]);
            if ($marker === 0xFF) { // Padding.
                $pos++;
                continue;
            }
            if ($marker === 0xD9) { // End of the picture. Phones add videos and more photos after it.
                $pieces[] = array($pos, 2);
                return $scanned ? $pieces : null;
            }
            if ($marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD8) || ($marker > 0xEF && $marker !== 0xFE) || $pos + 4 > $length) {
                return null;
            }
            if (strlen($head) < 4) {
                return false;
            }

            $size = 2 + self::read_int($head, 2, 'n');
            if ($size < 4 || $pos + $size > $length) {
                return null;
            }

            if ($marker < 0xE0) {
                $pieces[] = array($pos, $size);
            } else {
                $content_len = min($size - 4, 12);
                $content     = self::read_bytes($handle, $pos + 4, $content_len);
                if ($content === false || strlen($content) < $content_len) {
                    return false;
                }
                if (($marker === 0xE0 && strncmp($content, "JFIF\0", 5) === 0)
                    || ($marker === 0xE2 && $content === "ICC_PROFILE\0")
                    || ($marker === 0xEE && strncmp($content, 'Adobe', 5) === 0)
                ) {
                    $pieces[] = array($pos, $size);
                } elseif ($marker === 0xE1 && strncmp($content, "Exif\0\0", 6) === 0) {
                    $exif_len = $size - 10;
                    $tiff     = self::read_bytes($handle, $pos + 10, $exif_len);
                    if ($tiff === false || strlen($tiff) < $exif_len) {
                        return false;
                    }
                    $exif = self::get_orientation_exif($tiff);
                    if ($exif) {
                        $pieces[] = "\xFF\xE1" . pack('n', strlen($exif) + 8) . "Exif\0\0" . $exif;
                    }
                }
            }
            $pos += $size;

            if ($marker === 0xDA) { // The picture itself follows, up to the next real marker.
                $scanned = true;
                $start   = $pos;
                $pos     = self::find_jpeg_marker($handle, $pos, $length);
                if ($pos === false) {
                    return false;
                }
                if ($pos === null) { // Cut off early, but still a picture.
                    $pieces[] = array($start, $length - $start);
                    $pieces[] = "\xFF\xD9";
                    return $pieces;
                }
                $pieces[] = array($start, $pos - $start);
            }
        }
        return null;
    }

    /**
     * Scan JPEG entropy-coded data in fixed chunks to locate the next non-stuffed marker.
     *
     * @param resource $handle Open read handle for the JPEG file.
     * @param int      $start  Byte offset immediately after the SOS header.
     * @param int      $length Total file size in bytes.
     * @return int|false|null Byte offset of the marker's 0xFF byte, null if truncated, false on I/O failure.
     */
    private static function find_jpeg_marker($handle, $start, $length) {
        if ($start >= $length) {
            return null;
        }
        if (fseek($handle, $start, SEEK_SET) !== 0) {
            return false;
        }

        $chunk_offset = $start;
        $carry_ff     = false;

        while ($chunk_offset < $length) {
            $to_read = min(self::JPEG_SCAN_CHUNK, $length - $chunk_offset);
            $buf     = self::read_bytes($handle, null, $to_read);
            if ($buf === false || $buf === '') {
                return false;
            }
            $buf_len = strlen($buf);
            $i       = 0;

            if ($carry_ff) {
                $carry_ff = false;
                $next     = ord($buf[0]);
                if ($next === 0xFF) {
                    $i = 0;
                } elseif ($next === 0 || ($next >= 0xD0 && $next <= 0xD7)) {
                    $i = 1;
                } else {
                    return $chunk_offset - 1;
                }
            }

            while ($i < $buf_len) {
                $found = strpos($buf, "\xFF", $i);
                if ($found === false) {
                    break;
                }
                if ($found + 1 >= $buf_len) {
                    $carry_ff = true;
                    break;
                }
                $next = ord($buf[$found + 1]);
                if ($next === 0xFF) {
                    $i = $found + 1;
                } elseif ($next === 0 || ($next >= 0xD0 && $next <= 0xD7)) {
                    $i = $found + 2;
                } else {
                    return $chunk_offset + $found;
                }
            }

            $chunk_offset += $buf_len;
        }
        return null;
    }

    private static function get_png_pieces($handle, $length) {
        $pieces = array(array(0, 8));
        $pos    = 8;

        while ($pos + 12 <= $length) {
            $head = self::read_bytes($handle, $pos, 8);
            if ($head === false || strlen($head) < 8) {
                return false;
            }
            $size = self::read_int($head, 0, 'N');
            $type = substr($head, 4, 4);
            if ($size > $length - $pos - 12) {
                return null;
            }

            if (in_array($type, self::PNG_CHUNKS, true)) {
                $pieces[] = array($pos, $size + 12);
            } elseif ($type === 'eXIf') {
                $tiff = self::read_bytes($handle, $pos + 8, $size);
                if ($tiff === false || strlen($tiff) < $size) {
                    return false;
                }
                $exif = self::get_orientation_exif($tiff);
                if ($exif) {
                    $pieces[] = pack('N', strlen($exif)) . 'eXIf' . $exif . pack('N', crc32('eXIf' . $exif));
                }
            }

            if ($type === 'IEND') {
                return $pieces;
            }
            $pos += $size + 12;
        }
        return null;
    }

    private static function get_webp_pieces($handle, $file_length, $file_header) {
        $riff_size = self::read_int($file_header, 4, 'V');
        $length    = min($file_length, 8 + $riff_size);
        $chunks    = array();
        $header    = null;
        $flags     = 0;
        $vp8x_pos  = 0;
        $vp8x_len  = 0;
        $vp8x_full = false;
        $total     = 4;
        $exif      = '';
        $pos       = 12;

        while ($pos + 8 <= $length) {
            $head = self::read_bytes($handle, $pos, 8);
            if ($head === false || strlen($head) < 8) {
                return false;
            }
            $type   = substr($head, 0, 4);
            $size   = self::read_int($head, 4, 'V');
            $padded = $size + ($size % 2);
            if ($size > $length - $pos - 8) {
                return null;
            }

            if ($type === 'VP8X' && $size >= 10) {
                $read_len = min($padded, $file_length - $pos - 8);
                $payload  = self::read_bytes($handle, $pos + 8, $read_len);
                if ($payload === false || strlen($payload) < $size) {
                    return false;
                }
                $header    = count($chunks);
                $flags     = ord($payload[0]);
                $vp8x_pos  = $pos;
                $vp8x_len  = 8 + $padded;
                $vp8x_full = $pos + 8 + $padded <= $file_length;
                $chunks[]  = 'VP8X' . substr($head, 4, 4);
                $chunks[]  = substr($payload, 1);
                $total    += 8 + $padded;
            } elseif (in_array($type, self::WEBP_CHUNKS, true)) {
                if ($size % 2) {
                    $pad = $pos + 8 + $size < $file_length
                        ? self::read_bytes($handle, $pos + 8 + $size, 1)
                        : '';
                    if ($pad === false) {
                        return false;
                    }
                    if ($pad === "\0") {
                        $chunks[] = array($pos, 8 + $padded);
                    } else {
                        $chunks[] = array($pos, 8 + $size);
                        $chunks[] = "\0";
                    }
                } else {
                    $chunks[] = array($pos, 8 + $size);
                }
                $total += 8 + $padded;
            } elseif ($type === 'EXIF' && $exif === '') {
                $content = self::read_bytes($handle, $pos + 8, $size);
                if ($content === false || strlen($content) < $size) {
                    return false;
                }
                if (strncmp($content, "Exif\0\0", 6) === 0) {
                    $content = substr($content, 6);
                }
                $exif = self::get_orientation_exif($content);
            }
            $pos += 8 + $padded;
        }

        if (!$chunks) {
            return null;
        }
        if ($header !== null) {
            // These two bits say whether the file has XMP and EXIF chunks.
            $new_flags = ($flags & ~0x0C) | ($exif ? 0x08 : 0);
            if ($new_flags === $flags && !$exif && $vp8x_full) {
                array_splice($chunks, $header, 2, array(array($vp8x_pos, $vp8x_len)));
            } else {
                $chunks[$header] .= chr($new_flags);
                if ($exif) {
                    $chunks[] = 'EXIF' . pack('V', strlen($exif)) . $exif;
                    $total   += 8 + strlen($exif);
                }
            }
        }
        if ($total === $riff_size) {
            array_unshift($chunks, array(0, 12));
        } else {
            array_unshift($chunks, 'RIFF' . pack('V', $total) . 'WEBP');
        }
        return $chunks;
    }

    private static function get_gif_pieces($handle, $length) {
        if ($length < 13) {
            return null;
        }
        $packed = self::read_bytes($handle, 10, 1);
        if ($packed === false || $packed === '') {
            return false;
        }
        $colors      = ord($packed[0]);
        $pos         = 13 + ($colors & 0x80 ? 3 * (2 << ($colors & 7)) : 0);
        $pieces      = array(array(0, $pos));
        $images      = 0;
        $trailer_pos = null;

        while ($pos < $length) {
            $start = $pos;
            $keep  = true;

            $intro = self::read_bytes($handle, $pos, 1);
            if ($intro === false || $intro === '') {
                return false;
            }
            $tag = $intro[0];

            if ($tag === ';') {
                $trailer_pos = $pos;
                break;
            }
            if ($tag === '!' && $pos + 2 < $length) {
                $ext_len = min(13, $length - ($pos + 1));
                $ext     = self::read_bytes($handle, null, $ext_len);
                if ($ext === false || $ext === '') {
                    return false;
                }
                $label  = ord($ext[0]);
                $app_id = strlen($ext) >= 2 ? substr($ext, 2, 11) : '';
                $keep   = $label === 0xF9 || $label === 0x01
                    || ($label === 0xFF && in_array($app_id, array('NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'), true));
                $pos += 2;
            } elseif ($tag === ',' && $pos + 10 < $length) {
                $packed = self::read_bytes($handle, $pos + 9, 1);
                if ($packed === false || $packed === '') {
                    return false;
                }
                $colors = ord($packed[0]);
                $pos   += 11 + ($colors & 0x80 ? 3 * (2 << ($colors & 7)) : 0);
            } else {
                break;
            }

            // Both kinds of block end with a list of parts, closed by an empty one.
            do {
                if ($pos >= $length) {
                    break 2;
                }
                $size_byte = self::read_bytes($handle, $pos, 1);
                if ($size_byte === false || $size_byte === '') {
                    return false;
                }
                $size = ord($size_byte[0]);
                $pos += $size + 1;
            } while ($size);

            if ($keep) {
                $pieces[] = array($start, $pos - $start);
            }
            $images += $tag === ',' ? 1 : 0;
        }

        // Browsers show an animation up to where the file is cut off, so keep that much.
        $pieces[] = $trailer_pos !== null ? array($trailer_pos, 1) : ';';
        return $images ? $pieces : null;
    }

    /**
     * Read up to $length bytes from a file handle, optionally seeking first.
     *
     * @param resource $handle Open file handle.
     * @param int|null $offset Byte offset to seek to, or null to read from current position.
     * @param int      $length Number of bytes to read.
     * @return string|false Bytes read, or false on seek/read failure.
     */
    private static function read_bytes($handle, $offset, $length) {
        if ($offset !== null && fseek($handle, $offset, SEEK_SET) !== 0) {
            return false;
        }
        if ($length <= 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streams small slices from a local image file.
            $chunk = fread($handle, $length - strlen($data));
            if ($chunk === false) {
                return false;
            }
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /**
     * Read the orientation from EXIF data, and return new EXIF data that holds
     * nothing else, so that the photo does not end up on its side.
     *
     * @return string Empty if the photo is already upright.
     */
    private static function get_orientation_exif($tiff) {
        $order = substr($tiff, 0, 2);
        if (strlen($tiff) < 14 || ($order !== 'II' && $order !== 'MM')) {
            return '';
        }
        $short = $order === 'II' ? 'v' : 'n';
        $start = self::read_int($tiff, 4, $order === 'II' ? 'V' : 'N');
        if ($start > strlen($tiff) - 2) {
            return '';
        }

        $count = self::read_int($tiff, $start, $short);
        for ($i = 0; $i < $count; $i++) {
            $entry = $start + 2 + 12 * $i;
            if ($entry + 12 > strlen($tiff)) {
                break;
            }
            if (self::read_int($tiff, $entry, $short) === 0x0112) {
                $orientation = self::read_int($tiff, $entry + 8, $short);
                return $orientation >= 2 && $orientation <= 8
                    ? "MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01" . pack('n', $orientation) . "\0\0\0\0\0\0"
                    : '';
            }
        }
        return '';
    }

    private static function read_int($data, $offset, $format) {
        $value = unpack($format, $data, $offset);
        return $value[1];
    }
}
