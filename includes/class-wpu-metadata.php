<?php
/**
 * Removes camera data, such as the place a photo was taken, from image files.
 *
 * Works on the file's structure instead of saving the picture again, so quality,
 * colour profiles and animation are untouched, and it needs no image library.
 * Only the parts needed to display the picture are kept, plus its orientation.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

class Wedding_Photo_Uploader_Metadata {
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
     * Remove the metadata from a JPEG, PNG, WebP or GIF file.
     *
     * @param string $path Absolute path of the file, which is rewritten.
     * @return bool|null True if the file is now free of metadata, false if it could
     *                   not be read or written, null if it is damaged or in another
     *                   format. Unless true, it is left as it was.
     */
    public static function remove($path) {
        wp_raise_memory_limit('image');

        // phpcs:disable WordPress.WP.AlternativeFunctions -- A local file, written piece by piece because photos can be large.
        $data = file_get_contents($path);
        if (!is_string($data)) {
            return false;
        }

        $pieces = self::get_pieces($data);
        if (!$pieces) {
            return null;
        }

        $temp   = $path . '.tmp';
        $handle = fopen($temp, 'wb');
        if (!$handle) {
            return false;
        }

        $ok = true;
        foreach ($pieces as $piece) {
            // A piece is new text, or the start and length of a part to copy.
            if (is_string($piece)) {
                $ok = $ok && fwrite($handle, $piece) === strlen($piece);
                continue;
            }
            list($start, $length) = $piece;
            for ($end = $start + $length; $ok && $start < $end; $start += MB_IN_BYTES) {
                $size = min(MB_IN_BYTES, $end - $start);
                $ok   = fwrite($handle, substr($data, $start, $size)) === $size;
            }
        }
        $ok = fclose($handle) && $ok;

        if ($ok) {
            $permissions = fileperms($path);
            $ok = rename($temp, $path);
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
     * List the parts of the file to keep.
     *
     * @return array|null Null if the file cannot be read.
     */
    private static function get_pieces($data) {
        if (strncmp($data, "\xFF\xD8\xFF", 3) === 0) {
            return self::get_jpeg_pieces($data);
        }
        if (strncmp($data, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return self::get_png_pieces($data);
        }
        if (strncmp($data, 'RIFF', 4) === 0 && substr($data, 8, 4) === 'WEBP') {
            return self::get_webp_pieces($data);
        }
        if (strncmp($data, 'GIF87a', 6) === 0 || strncmp($data, 'GIF89a', 6) === 0) {
            return self::get_gif_pieces($data);
        }
        return null;
    }

    private static function get_jpeg_pieces($data) {
        $length  = strlen($data);
        $pieces  = array(array(0, 2));
        $pos     = 2;
        $scanned = false;

        while ($pos + 1 < $length) {
            if ($data[$pos] !== "\xFF") {
                return null;
            }
            $marker = ord($data[$pos + 1]);
            if ($marker === 0xFF) { // Padding.
                $pos++;
                continue;
            }
            if ($marker === 0xD9) { // End of the picture. Phones add videos and more photos after it.
                $pieces[] = "\xFF\xD9";
                return $scanned ? $pieces : null;
            }
            if ($marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD8) || ($marker > 0xEF && $marker !== 0xFE) || $pos + 4 > $length) {
                return null;
            }

            $size = 2 + self::read_int($data, $pos + 2, 'n');
            if ($size < 4 || $pos + $size > $length) {
                return null;
            }

            $content = substr($data, $pos + 4, min($size - 4, 12));
            if ($marker < 0xE0
                || ($marker === 0xE0 && strncmp($content, "JFIF\0", 5) === 0)
                || ($marker === 0xE2 && $content === "ICC_PROFILE\0")
                || ($marker === 0xEE && strncmp($content, 'Adobe', 5) === 0)
            ) {
                $pieces[] = array($pos, $size);
            } elseif ($marker === 0xE1 && strncmp($content, "Exif\0\0", 6) === 0) {
                $exif = self::get_orientation_exif(substr($data, $pos + 10, $size - 10));
                if ($exif) {
                    $pieces[] = "\xFF\xE1" . pack('n', strlen($exif) + 8) . "Exif\0\0" . $exif;
                }
            }
            $pos += $size;

            if ($marker === 0xDA) { // The picture itself follows, up to the next real marker.
                $scanned = true;
                $start   = $pos;
                while (true) {
                    $pos = $pos < $length ? strpos($data, "\xFF", $pos) : false;
                    if ($pos === false || $pos + 1 >= $length) { // Cut off early, but still a picture.
                        $pieces[] = array($start, $length - $start);
                        $pieces[] = "\xFF\xD9";
                        return $pieces;
                    }
                    $next = ord($data[$pos + 1]);
                    if ($next === 0xFF) {
                        $pos++;
                    } elseif ($next === 0 || ($next >= 0xD0 && $next <= 0xD7)) {
                        $pos += 2;
                    } else {
                        break;
                    }
                }
                $pieces[] = array($start, $pos - $start);
            }
        }
        return null;
    }

    private static function get_png_pieces($data) {
        $length = strlen($data);
        $pieces = array(array(0, 8));
        $pos    = 8;

        while ($pos + 12 <= $length) {
            $size = self::read_int($data, $pos, 'N');
            $type = substr($data, $pos + 4, 4);
            if ($size > $length - $pos - 12) {
                return null;
            }

            if (in_array($type, self::PNG_CHUNKS, true)) {
                $pieces[] = array($pos, $size + 12);
            } elseif ($type === 'eXIf') {
                $exif = self::get_orientation_exif(substr($data, $pos + 8, $size));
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

    private static function get_webp_pieces($data) {
        $length = min(strlen($data), 8 + self::read_int($data, 4, 'V'));
        $chunks = array();
        $header = null;
        $flags  = 0;
        $total  = 4;
        $exif   = '';
        $pos    = 12;

        while ($pos + 8 <= $length) {
            $type   = substr($data, $pos, 4);
            $size   = self::read_int($data, $pos + 4, 'V');
            $padded = $size + ($size % 2);
            if ($size > $length - $pos - 8) {
                return null;
            }

            if ($type === 'VP8X' && $size >= 10) {
                $header = count($chunks);
                $flags  = ord($data[$pos + 8]);
                $chunks[] = 'VP8X' . substr($data, $pos + 4, 4);
                $chunks[] = substr($data, $pos + 9, $padded - 1);
                $total += 8 + $padded;
            } elseif (in_array($type, self::WEBP_CHUNKS, true)) {
                $chunks[] = array($pos, 8 + $size);
                if ($size % 2) {
                    $chunks[] = "\0";
                }
                $total += 8 + $padded;
            } elseif ($type === 'EXIF' && $exif === '') {
                $content = substr($data, $pos + 8, $size);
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
            $flags = ($flags & ~0x0C) | ($exif ? 0x08 : 0);
            $chunks[$header] .= chr($flags);
            if ($exif) {
                $chunks[] = 'EXIF' . pack('V', strlen($exif)) . $exif;
                $total += 8 + strlen($exif);
            }
        }
        array_unshift($chunks, 'RIFF' . pack('V', $total) . 'WEBP');
        return $chunks;
    }

    private static function get_gif_pieces($data) {
        $length = strlen($data);
        if ($length < 13) {
            return null;
        }
        $colors = ord($data[10]);
        $pos    = 13 + ($colors & 0x80 ? 3 * (2 << ($colors & 7)) : 0);
        $pieces = array(array(0, $pos));
        $images = 0;

        while ($pos < $length) {
            $start = $pos;
            $keep  = true;

            if ($data[$pos] === ';') {
                break;
            }
            if ($data[$pos] === '!' && $pos + 2 < $length) {
                $label = ord($data[$pos + 1]);
                $keep  = $label === 0xF9 || $label === 0x01
                    || ($label === 0xFF && in_array(substr($data, $pos + 3, 11), array('NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'), true));
                $pos += 2;
            } elseif ($data[$pos] === ',' && $pos + 10 < $length) {
                $colors = ord($data[$pos + 9]);
                $pos += 11 + ($colors & 0x80 ? 3 * (2 << ($colors & 7)) : 0);
            } else {
                break;
            }

            // Both kinds of block end with a list of parts, closed by an empty one.
            do {
                if ($pos >= $length) {
                    break 2;
                }
                $size = ord($data[$pos]);
                $pos += $size + 1;
            } while ($size);

            if ($keep) {
                $pieces[] = array($start, $pos - $start);
            }
            $images += $data[$start] === ',' ? 1 : 0;
        }

        // Browsers show an animation up to where the file is cut off, so keep that much.
        $pieces[] = ';';
        return $images ? $pieces : null;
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
