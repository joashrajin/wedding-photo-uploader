<?php
/**
 * Automated tests for Aisle_Album_Metadata streaming metadata removal.
 *
 * Run with: php tests/test-metadata.php
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}
if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1024 * 1024);
}
if (!function_exists('wp_raise_memory_limit')) {
    function wp_raise_memory_limit($context = 'image') {
        return '256M';
    }
}
if (!function_exists('wp_delete_file')) {
    function wp_delete_file($file) {
        if (file_exists($file)) {
            unlink($file);
        }
    }
}

require_once dirname(__DIR__) . '/includes/class-aisle-album-metadata.php';

$passed = 0;
$failed = 0;
$tmp_dir = sys_get_temp_dir() . '/aisle-album-meta-tests-' . getmypid();
mkdir($tmp_dir, 0777, true);

function assert_true($condition, $message) {
    global $passed, $failed;
    if ($condition) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

function assert_same($expected, $actual, $message) {
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        $exp_str = is_string($expected) && strlen($expected) > 80
            ? 'string(' . strlen($expected) . ') sha256=' . hash('sha256', $expected)
            : var_export($expected, true);
        $act_str = is_string($actual) && strlen($actual) > 80
            ? 'string(' . strlen($actual) . ') sha256=' . hash('sha256', $actual)
            : var_export($actual, true);
        fwrite(STDERR, "FAIL: {$message}\n  expected: {$exp_str}\n  actual:   {$act_str}\n");
    }
}

function make_tiff($order, $orientation, $extra = '') {
    $short = $order === 'II' ? 'v' : 'n';
    $long  = $order === 'II' ? 'V' : 'N';
    $hdr   = $order . pack($short, 42) . pack($long, 8);
    // Two IFD entries: Make (0x010F) and Orientation (0x0112)
    $ifd   = pack($short, 2)
        . pack($short, 0x010F) . pack($short, 2) . pack($long, 6) . pack($long, 38)
        . pack($short, 0x0112) . pack($short, 3) . pack($long, 1) . pack($short, $orientation) . "\x00\x00"
        . pack($long, 0)
        . "Canon\x00" . $extra;
    return $hdr . $ifd;
}

function expected_orientation_tiff($orientation) {
    return "MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01" . pack('n', $orientation) . "\0\0\0\0\0\0";
}

function png_chunk($type, $data) {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function riff_chunk($type, $data) {
    $pad = strlen($data) % 2 ? "\0" : '';
    return $type . pack('V', strlen($data)) . $data . $pad;
}

function run_fixture($name, $bytes) {
    global $tmp_dir;
    $path = $tmp_dir . '/' . $name;
    file_put_contents($path, $bytes);
    clearstatcache(true, $path);
    $inode_before = fileinode($path);
    $result       = Aisle_Album_Metadata::remove($path);
    clearstatcache(true, $path);
    $inode_after  = file_exists($path) ? fileinode($path) : null;
    $out          = file_exists($path) ? file_get_contents($path) : null;
    $temp_exists  = file_exists($path . '.tmp');
    if (file_exists($path)) {
        unlink($path);
    }
    return array(
        'result'      => $result,
        'bytes'       => $out,
        'rewritten'   => $inode_before !== $inode_after,
        'temp_exists' => $temp_exists,
    );
}

// ---------------------------------------------------------------------------
// 1. JPEG tests
// ---------------------------------------------------------------------------
$jfif  = "\xFF\xE0" . pack('n', 16) . "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
$icc   = "\xFF\xE2" . pack('n', 20) . "ICC_PROFILE\x00\x01\x01ABCD";
$adobe = "\xFF\xEE" . pack('n', 14) . "Adobe\x00\x64\x00\x00\x00\x00\x00";
$com   = "\xFF\xFE" . pack('n', 8) . 'secret';
$xmp   = "\xFF\xE1" . pack('n', 21) . 'http://ns.adobe.com';
$sos  = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";
$scan = "\x11\x22\xFF\x00\x33\xFF\xD0\x44";

// 1a. JPEG with MM EXIF orientation=6, kept segments, dropped segments, trailing data
$exif_mm   = "Exif\x00\x00" . make_tiff('MM', 6, str_repeat('G', 200));
$app1_mm   = "\xFF\xE1" . pack('n', strlen($exif_mm) + 2) . $exif_mm;
$jpeg_full = "\xFF\xD8" . $jfif . $app1_mm . $icc . $adobe . $com . $xmp . $sos . $scan . "\xFF\xD9TRAILING_VIDEO";
$exp_exif6 = "\xFF\xE1" . pack('n', strlen(expected_orientation_tiff(6)) + 8) . "Exif\x00\x00" . expected_orientation_tiff(6);
$r = run_fixture('jpeg_mm.jpg', $jpeg_full);
assert_same(true, $r['result'], 'JPEG MM returns true');
assert_same("\xFF\xD8" . $jfif . $exp_exif6 . $icc . $adobe . $sos . $scan . "\xFF\xD9", $r['bytes'], 'JPEG MM output exact');
assert_true($r['rewritten'], 'JPEG MM was rewritten');
assert_same(false, $r['temp_exists'], 'JPEG MM leaves no .tmp');

// 1b. JPEG with II EXIF orientation=3
$exif_ii = "Exif\x00\x00" . make_tiff('II', 3);
$app1_ii = "\xFF\xE1" . pack('n', strlen($exif_ii) + 2) . $exif_ii;
$exp_exif3 = "\xFF\xE1" . pack('n', strlen(expected_orientation_tiff(3)) + 8) . "Exif\x00\x00" . expected_orientation_tiff(3);
$r = run_fixture('jpeg_ii.jpg', "\xFF\xD8" . $app1_ii . $sos . $scan . "\xFF\xD9");
assert_same(true, $r['result'], 'JPEG II returns true');
assert_same("\xFF\xD8" . $exp_exif3 . $sos . $scan . "\xFF\xD9", $r['bytes'], 'JPEG II output exact');

// 1c. JPEG with EXIF orientation=1 (upright -> EXIF stripped completely)
$exif_1 = "Exif\x00\x00" . make_tiff('MM', 1);
$app1_1 = "\xFF\xE1" . pack('n', strlen($exif_1) + 2) . $exif_1;
$r = run_fixture('jpeg_orient1.jpg', "\xFF\xD8" . $app1_1 . $sos . $scan . "\xFF\xD9");
assert_same(true, $r['result'], 'JPEG orient=1 returns true');
assert_same("\xFF\xD8" . $sos . $scan . "\xFF\xD9", $r['bytes'], 'JPEG orient=1 strips EXIF');

// 1d. Already-clean JPEG skips rewrite (fast path)
$clean_jpeg = "\xFF\xD8" . $jfif . $sos . $scan . "\xFF\xD9";
$r = run_fixture('jpeg_clean.jpg', $clean_jpeg);
assert_same(true, $r['result'], 'Already-clean JPEG returns true');
assert_same($clean_jpeg, $r['bytes'], 'Already-clean JPEG bytes unchanged');
assert_same(false, $r['rewritten'], 'Already-clean JPEG skips rewriting (same inode)');

// 1e. Truncated JPEG (no EOI) must rewrite and append synthetic \xFF\xD9
$trunc_jpeg = "\xFF\xD8" . $sos . $scan;
$r = run_fixture('jpeg_trunc.jpg', $trunc_jpeg);
assert_same(true, $r['result'], 'Truncated JPEG returns true');
assert_same($trunc_jpeg . "\xFF\xD9", $r['bytes'], 'Truncated JPEG appends EOI');
assert_true($r['rewritten'], 'Truncated JPEG triggers rewrite (not fast path)');

// 1f. Truncated JPEG ending with lone 0xFF
$trunc_ff = "\xFF\xD8" . $sos . $scan . "\xFF";
$r = run_fixture('jpeg_trunc_ff.jpg', $trunc_ff);
assert_same(true, $r['result'], 'Truncated JPEG ending with 0xFF returns true');
assert_same($trunc_ff . "\xFF\xD9", $r['bytes'], 'Truncated JPEG ending with 0xFF appends EOI');

// 1g. Split 0xFF across 64 KB (65536-byte) JPEG scan chunk boundaries
$pad_65535 = str_repeat("\x55", 65535);
$boundary_cases = array(
    'ff_00'    => array($pad_65535 . "\xFF" . "\x00\xAA\xBB\xFF\xD9", "\xFF\xD8" . $sos . $pad_65535 . "\xFF\x00\xAA\xBB\xFF\xD9"),
    'ff_d0'    => array($pad_65535 . "\xFF" . "\xD0\xAA\xBB\xFF\xD9", "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xD0\xAA\xBB\xFF\xD9"),
    'ff_d7'    => array($pad_65535 . "\xFF" . "\xD7\xAA\xBB\xFF\xD9", "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xD7\xAA\xBB\xFF\xD9"),
    'ff_d9'    => array($pad_65535 . "\xFF" . "\xD9TRAILING",         "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xD9"),
    'ff_ff_d9' => array($pad_65535 . "\xFF" . "\xFF\xD9TRAILING",     "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xFF\xD9"),
    'ff_ff_00' => array($pad_65535 . "\xFF" . "\xFF\x00\xCC\xFF\xD9", "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xFF\x00\xCC\xFF\xD9"),
    'ff_ff_eof'=> array($pad_65535 . "\xFF" . "\xFF",                 "\xFF\xD8" . $sos . $pad_65535 . "\xFF\xFF\xFF\xD9"),
    'ffff_d9'  => array(str_repeat("\x55", 65534) . "\xFF\xFF" . "\xD9TRAILING", "\xFF\xD8" . $sos . str_repeat("\x55", 65534) . "\xFF\xFF\xD9"),
);
foreach ($boundary_cases as $label => $case) {
    list($entropy_and_tail, $expected) = $case;
    $r = run_fixture("jpeg_boundary_{$label}.jpg", "\xFF\xD8" . $com . $sos . $entropy_and_tail);
    assert_same(true, $r['result'], "JPEG boundary {$label} returns true");
    assert_same($expected, $r['bytes'], "JPEG boundary {$label} exact bytes");
}

// 1h. Damaged JPEG (EOI without SOS) returns null and leaves file unchanged
$bad_jpeg = "\xFF\xD8\xFF\xD9";
$r = run_fixture('jpeg_bad.jpg', $bad_jpeg);
assert_same(null, $r['result'], 'Damaged JPEG returns null');
assert_same($bad_jpeg, $r['bytes'], 'Damaged JPEG left untouched');

// ---------------------------------------------------------------------------
// 2. PNG tests
// ---------------------------------------------------------------------------
$png_sig  = "\x89PNG\r\n\x1A\n";
$ihdr     = png_chunk('IHDR', str_repeat("\x00", 13));
$idat     = png_chunk('IDAT', str_repeat('P', 100));
$iend     = png_chunk('IEND', '');
$text     = png_chunk('tEXt', "Comment\x00secret");
$exif_png = png_chunk('eXIf', make_tiff('MM', 8, 'extra'));

$r = run_fixture('png_meta.png', $png_sig . $ihdr . $text . $exif_png . $idat . $iend . 'TRAILING');
$exp_png_exif = png_chunk('eXIf', expected_orientation_tiff(8));
assert_same(true, $r['result'], 'PNG with metadata returns true');
assert_same($png_sig . $ihdr . $exp_png_exif . $idat . $iend, $r['bytes'], 'PNG strips tEXt/trailing and keeps orientation eXIf');

$clean_png = $png_sig . $ihdr . $idat . $iend;
$r = run_fixture('png_clean.png', $clean_png);
assert_same(true, $r['result'], 'Already-clean PNG returns true');
assert_same($clean_png, $r['bytes'], 'Already-clean PNG unchanged');
assert_same(false, $r['rewritten'], 'Already-clean PNG skips rewrite');

$trunc_png = $png_sig . $ihdr . $idat;
$r = run_fixture('png_trunc.png', $trunc_png);
assert_same(null, $r['result'], 'Truncated PNG returns null');
assert_same($trunc_png, $r['bytes'], 'Truncated PNG left untouched');

// ---------------------------------------------------------------------------
// 3. WebP tests
// ---------------------------------------------------------------------------
$vp8x_data = chr(0x0C) . str_repeat("\x00", 9); // XMP (0x04) + EXIF (0x08) flags set
$vp8_odd   = riff_chunk('VP8 ', '12345'); // odd length 5 + 1 pad byte
$webp_exif = riff_chunk('EXIF', "Exif\x00\x00" . make_tiff('II', 6));
$webp_xmp  = riff_chunk('XMP ', '<xmp>secret</xmp>');
$webp_body = riff_chunk('VP8X', $vp8x_data) . $vp8_odd . $webp_exif . $webp_xmp;
$webp_full = 'RIFF' . pack('V', 4 + strlen($webp_body)) . 'WEBP' . $webp_body;

$r = run_fixture('webp_meta.webp', $webp_full);
$exp_vp8x = riff_chunk('VP8X', chr(0x08) . str_repeat("\x00", 9)); // only EXIF flag remains
$exp_exif = 'EXIF' . pack('V', strlen(expected_orientation_tiff(6))) . expected_orientation_tiff(6);
$exp_body = $exp_vp8x . $vp8_odd . $exp_exif;
$exp_webp = 'RIFF' . pack('V', 4 + strlen($exp_body)) . 'WEBP' . $exp_body;
assert_same(true, $r['result'], 'WebP with metadata returns true');
assert_same($exp_webp, $r['bytes'], 'WebP output exact');

// Already-clean WebP (VP8X with no EXIF/XMP flags + odd-sized VP8 with \0 pad)
$clean_vp8x_body = riff_chunk('VP8X', str_repeat("\x00", 10)) . $vp8_odd;
$clean_webp = 'RIFF' . pack('V', 4 + strlen($clean_vp8x_body)) . 'WEBP' . $clean_vp8x_body;
$r = run_fixture('webp_clean.webp', $clean_webp);
assert_same(true, $r['result'], 'Already-clean WebP returns true');
assert_same($clean_webp, $r['bytes'], 'Already-clean WebP unchanged');
assert_same(false, $r['rewritten'], 'Already-clean WebP skips rewrite');

// ---------------------------------------------------------------------------
// 4. GIF tests
// ---------------------------------------------------------------------------
$gif_hdr   = "GIF89a\x01\x00\x01\x00\x00\x00\x00"; // no global color table
$gif_net   = "!\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
$gif_xmp   = "!\xFF\x0BXMP DataXMP\x03abc\x00";
$gif_com   = "!\xFE\x06secret\x00";
$gif_img   = ",\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x4C\x01\x00";
$gif_full  = $gif_hdr . $gif_net . $gif_xmp . $gif_com . $gif_img . ';TRAILING';

$r = run_fixture('gif_meta.gif', $gif_full);
assert_same(true, $r['result'], 'GIF with metadata returns true');
assert_same($gif_hdr . $gif_net . $gif_img . ';', $r['bytes'], 'GIF strips XMP/comment/trailing and keeps NETSCAPE2.0');

$clean_gif = $gif_hdr . $gif_net . $gif_img . ';';
$r = run_fixture('gif_clean.gif', $clean_gif);
assert_same(true, $r['result'], 'Already-clean GIF returns true');
assert_same($clean_gif, $r['bytes'], 'Already-clean GIF unchanged');
assert_same(false, $r['rewritten'], 'Already-clean GIF skips rewrite');

$trunc_gif = $gif_hdr . $gif_img;
$r = run_fixture('gif_trunc.gif', $trunc_gif);
assert_same(true, $r['result'], 'Truncated GIF returns true');
assert_same($trunc_gif . ';', $r['bytes'], 'Truncated GIF appends trailer');
assert_true($r['rewritten'], 'Truncated GIF triggers rewrite (not fast path)');

// ---------------------------------------------------------------------------
// 5. Unsupported / missing / error cases
// ---------------------------------------------------------------------------
$r = run_fixture('text.txt', 'not an image file');
assert_same(null, $r['result'], 'Unsupported file returns null');
assert_same('not an image file', $r['bytes'], 'Unsupported file untouched');

$r = run_fixture('empty.bin', '');
assert_same(null, $r['result'], 'Empty file returns null');

assert_same(false, @Aisle_Album_Metadata::remove($tmp_dir . '/does-not-exist.jpg'), 'Missing file returns false');

// File permissions are preserved across rewrite.
$perm_path = $tmp_dir . '/perms.jpg';
file_put_contents($perm_path, "\xFF\xD8" . $com . $sos . $scan . "\xFF\xD9");
chmod($perm_path, 0640);
$perm_ok = Aisle_Album_Metadata::remove($perm_path);
clearstatcache(true, $perm_path);
assert_same(true, $perm_ok, 'Permission test rewrite returns true');
assert_same(0640, fileperms($perm_path) & 0777, 'File permissions preserved after rewrite');
unlink($perm_path);

// Unwritable directory leaves original file untouched and returns false.
$ro_dir = $tmp_dir . '/readonly';
mkdir($ro_dir, 0777);
$ro_path = $ro_dir . '/photo.jpg';
$ro_orig = "\xFF\xD8" . $com . $sos . $scan . "\xFF\xD9";
file_put_contents($ro_path, $ro_orig);
chmod($ro_dir, 0555);
$ro_res = @Aisle_Album_Metadata::remove($ro_path);
chmod($ro_dir, 0777);
assert_same(false, $ro_res, 'Unwritable temp path returns false');
assert_same($ro_orig, file_get_contents($ro_path), 'Original file untouched on write failure');
assert_same(false, file_exists($ro_path . '.tmp'), 'No .tmp file left on write failure');
unlink($ro_path);
rmdir($ro_dir);

// ---------------------------------------------------------------------------
// 6. Memory regression test: 10 MB JPEG must use < 2 MB peak delta
// ---------------------------------------------------------------------------
$big_path = $tmp_dir . '/bench_10mb.jpg';
$fh = fopen($big_path, 'wb');
fwrite($fh, "\xFF\xD8");
fwrite($fh, $app1_mm);
fwrite($fh, $com);
fwrite($fh, $sos); // 10 bytes
$block = str_repeat("\x12\x34\x56\x78\xFF\x00\x9A\xBC", 8192); // 65536 bytes
for ($i = 0; $i < 160; $i++) {
    fwrite($fh, $block); // 10,485,760 bytes
}
unset($block);
fwrite($fh, "\xFF\xD9");
fclose($fh);

gc_collect_cycles();
memory_reset_peak_usage();
$mem_before = memory_get_usage();
$ok         = Aisle_Album_Metadata::remove($big_path);
$peak_delta_mb = (memory_get_peak_usage() - $mem_before) / (1024 * 1024);
$output_bytes  = file_exists($big_path) ? filesize($big_path) : 0;
unlink($big_path);

// Expected output: 2 (SOI) + 38 (orientation EXIF) + 10 (SOS) + 10485760 (entropy) + 2 (EOI) = 10485812
$expected_big_bytes = 2 + strlen($exp_exif6) + strlen($sos) + 10485760 + 2;
assert_same(true, $ok, '10 MB JPEG remove() returns true');
assert_same($expected_big_bytes, $output_bytes, '10 MB JPEG output byte count exact');
assert_true($peak_delta_mb < 2.0, sprintf('10 MB JPEG peak_delta_mb (%.2f MB) must be < 2.0 MB', $peak_delta_mb));

rmdir($tmp_dir);

echo sprintf(
    "Tests finished: %d passed, %d failed (10 MB JPEG peak_delta_mb=%.2f MB)\n",
    $passed,
    $failed,
    $peak_delta_mb
);
exit($failed > 0 ? 1 : 0);
