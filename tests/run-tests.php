<?php
/**
 * Automated tests for lazy video markup, private preview caching, 304 revalidation,
 * and 206/416 byte-range streaming.
 *
 * Run with: php tests/run-tests.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;
$assertions = 0;

function assert_true(bool $condition, string $message): void {
    global $failures, $assertions;
    $assertions++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    } else {
        echo "PASS: {$message}\n";
    }
}

function assert_same($expected, $actual, string $message): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected !== $actual) {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
    } else {
        echo "PASS: {$message}\n";
    }
}

// ---------------------------------------------------------------------------
// 1. Markup tests (Gallery + Admin moderation table)
// ---------------------------------------------------------------------------
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}
if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1024 * 1024);
}
if (!defined('OBJECT_K')) {
    define('OBJECT_K', 'OBJECT_K');
}

function add_action($hook, $cb, $p = 10, $a = 1) {}
function add_filter($hook, $cb, $p = 10, $a = 1) {}
function remove_filter($hook, $cb, $p = 10) {}
function wp_enqueue_style($handle) {}
function wp_enqueue_script($handle) {}
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function __($s, $d = '') { return (string) $s; }
function esc_html__($s, $d = '') { return esc_html($s); }
function esc_html_e($s, $d = '') { echo esc_html($s); }
function esc_attr_e($s, $d = '') { echo esc_attr($s); }
function absint($v) { return abs((int) $v); }
function sanitize_text_field($v) { return trim((string) $v); }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
function get_option($name, $default = false) { return $name === 'date_format' ? 'Y-m-d' : $default; }
function mysql2date($fmt, $date) { return (string) $date; }
function _prime_post_caches($ids, $c1 = false, $c2 = false) {}
function wp_list_pluck($list, $field) { return array_map(static fn($i) => $i->$field, $list); }
function get_post_meta($id, $key, $single = false) { return ''; }
function get_admin_page_title() { return 'Wedding Media'; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function wp_nonce_field($a, $n) { echo '<input type="hidden" name="' . esc_attr($n) . '" value="testnonce">'; }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=testnonce'; }
function add_query_arg($args, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }
function get_block_wrapper_attributes($attrs = array()) {
    $out = array();
    foreach ($attrs as $k => $v) {
        $out[] = $k . '="' . esc_attr($v) . '"';
    }
    return implode(' ', $out);
}
function wp_get_attachment_url($id) {
    return "https://example.test/uploads/video-{$id}.mp4";
}
function wp_get_attachment_image_src($id, $size) {
    return array("https://example.test/uploads/photo-{$id}-{$size}.jpg", 300, 300);
}

require_once $root . '/includes/class-aisle-album-media.php';
require_once $root . '/includes/class-aisle-album-gallery.php';

class Test_WPDB {
    public string $prefix = 'wp_';
    public array $items = array();
    public function prepare($query, ...$args) { return $query; }
    public function get_results($query, $output = 'OBJECT') {
        if ($output === OBJECT_K) {
            return array(
                'pending'  => (object) array('status' => 'pending', 'total' => count($this->items)),
                'approved' => (object) array('status' => 'approved', 'total' => 0),
                'rejected' => (object) array('status' => 'rejected', 'total' => 0),
            );
        }
        return $this->items;
    }
}

$wpdb = new Test_WPDB();
$wpdb->items = array(
    (object) array(
        'id'            => 1,
        'image_id'      => 101,
        'uploader_name' => 'Alice',
        'filename'      => 'ceremony.jpg',
        'date_uploaded' => '2026-06-01 12:00:00',
        'file_type'     => 'photo',
    ),
    (object) array(
        'id'            => 2,
        'image_id'      => 102,
        'uploader_name' => 'Bob',
        'filename'      => 'first-dance.mp4',
        'date_uploaded' => '2026-06-01 12:05:00',
        'file_type'     => 'video',
    ),
);

// Test gallery block markup
$gallery = new Aisle_Album_Gallery();
$gallery_html = $gallery->render_block(array());

assert_true(
    strpos($gallery_html, '<video data-src="https://example.test/uploads/video-102.mp4#t=0.1" preload="none" muted playsinline tabindex="-1"></video>') !== false,
    'Gallery render_block() renders video with data-src (#t=0.1) and preload="none"'
);
assert_true(
    preg_match('/<video\b[^>]*\ssrc=/i', $gallery_html) === 0,
    'Gallery render_block() video does not emit src attribute'
);
assert_true(
    strpos($gallery_html, 'data-video-url="https://example.test/uploads/video-102.mp4"') !== false,
    'Gallery render_block() preserves data-video-url for modal playback'
);
assert_true(
    strpos($gallery_html, 'role="button" tabindex="0"') !== false,
    'Gallery render_block() preserves video container keyboard/ARIA attributes'
);

// Test moderation table markup
$admin_harness = new class {
    public function render_result_notice() {}
    public function get_media_url($item, $thumbnail = false) {
        return 'https://example.test/wp-admin/admin-ajax.php?action=aisle_album_preview&photo_id=' . $item->id . '&thumbnail=' . ($thumbnail ? 1 : 0);
    }
    public function render($file) {
        ob_start();
        include $file;
        return ob_get_clean();
    }
};
$admin_html = $admin_harness->render($root . '/includes/admin-interface.php');

assert_true(
    preg_match('/<video\s+data-src="[^"]*photo_id=2[^"]*"\s+width="100"\s+height="100"\s+preload="none"\s+controls>/i', $admin_html) === 1,
    'Moderation table renders video with data-src, preload="none", and controls'
);
assert_true(
    preg_match('/<video\b[^>]*\ssrc=/i', $admin_html) === 0,
    'Moderation table video does not emit src attribute'
);
assert_true(
    strpos($admin_html, 'loading="lazy"') !== false,
    'Moderation table keeps loading="lazy" on photo thumbnails'
);

// ---------------------------------------------------------------------------
// 2. HTTP tests for Aisle_Album_Media::send() via real PHP built-in server
// ---------------------------------------------------------------------------
$tmp_dir = sys_get_temp_dir() . '/aisle-album-test-' . getmypid();
mkdir($tmp_dir, 0777, true);
$fixture_path = $tmp_dir . '/sample.mp4';
$fixture_data = str_repeat("0123456789ABCDEF", 256); // 4096 bytes
file_put_contents($fixture_path, $fixture_data);
touch($fixture_path, 1735689600); // 2025-01-01 00:00:00 GMT

$router_path = $tmp_dir . '/router.php';
$router_code = <<<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
define('MB_IN_BYTES', 1024 * 1024);

class Aisle_Album_Form {
    const MIME_TYPES = array(
        'jpg|jpeg|jpe' => 'image/jpeg',
        'mp4|m4v'      => 'video/mp4',
    );
}

function get_attached_file($id, $unfiltered = false) {
    return $id === 42 ? getenv('TEST_FIXTURE_PATH') : '';
}
function wp_get_attachment_metadata($id, $unfiltered = false) { return array(); }
function wp_basename($path) { return basename($path); }
function wp_check_filetype($filename, $mimes = null) {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return $ext === 'mp4' ? array('ext' => 'mp4', 'type' => 'video/mp4') : array('ext' => false, 'type' => false);
}
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
function sanitize_text_field($v) { return trim((string) $v); }
function esc_html__($s, $d = '') { return (string) $s; }
function status_header($code) { http_response_code((int) $code); }
function wp_die($msg = '', $title = '', $args = array()) {
    http_response_code((int) ($args['response'] ?? 500));
    echo $msg;
    exit;
}

// Simulate admin-ajax.php setting nocache headers before the action runs.
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
header('Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private');
header('Pragma: no-cache');

// Simulate WordPress wp_magic_quotes() slashing $_SERVER.
if (isset($_SERVER['HTTP_IF_NONE_MATCH'])) {
    $_SERVER['HTTP_IF_NONE_MATCH'] = addslashes($_SERVER['HTTP_IF_NONE_MATCH']);
}

require_once getenv('TEST_MEDIA_CLASS');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 42;
Aisle_Album_Media::send($id, false);
PHP;
file_put_contents($router_path, $router_code);

$port = 18080 + (getmypid() % 1000);
$cmd = sprintf(
    'TEST_FIXTURE_PATH=%s TEST_MEDIA_CLASS=%s php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!',
    escapeshellarg($fixture_path),
    escapeshellarg($root . '/includes/class-aisle-album-media.php'),
    $port,
    escapeshellarg($router_path)
);
$pid = (int) trim((string) shell_exec($cmd));

register_shutdown_function(static function () use ($pid, $tmp_dir): void {
    if ($pid > 0) {
        exec("kill {$pid} 2>/dev/null");
    }
    @unlink($tmp_dir . '/sample.mp4');
    @unlink($tmp_dir . '/router.php');
    @rmdir($tmp_dir);
});

// Wait for PHP server to accept connections.
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($sock) {
        fclose($sock);
        $ready = true;
        break;
    }
    usleep(100000);
}
assert_true($ready, "Local PHP test server started on port {$port}");

function http_get(int $port, string $path, array $headers = array()): array {
    $header_str = '';
    foreach ($headers as $k => $v) {
        $header_str .= "{$k}: {$v}\r\n";
    }
    $ctx = stream_context_create(array(
        'http' => array(
            'method'          => 'GET',
            'header'          => $header_str,
            'ignore_errors'   => true,
            'protocol_version'=> 1.1,
        ),
    ));
    $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $raw_headers = $http_response_header ?? array();
    $status = 0;
    if (!empty($raw_headers[0]) && preg_match('/HTTP\/\S+\s+(\d+)/', $raw_headers[0], $m)) {
        $status = (int) $m[1];
    }
    $parsed = array();
    foreach (array_slice($raw_headers, 1) as $line) {
        if (strpos($line, ':') !== false) {
            list($k, $v) = explode(':', $line, 2);
            $parsed[strtolower(trim($k))] = trim($v);
        }
    }
    return array('status' => $status, 'headers' => $parsed, 'body' => $body);
}

// 2a. Full 200 OK response
$res = http_get($port, '/?id=42');
assert_same(200, $res['status'], 'GET preview returns 200 OK');
assert_same('private, max-age=3600', $res['headers']['cache-control'] ?? '', 'Preview sends Cache-Control: private, max-age=3600');
assert_true(!isset($res['headers']['pragma']), 'Preview removes Pragma header');
assert_true(!isset($res['headers']['expires']), 'Preview removes Expires header');
assert_true(strpos($res['headers']['cache-control'] ?? '', 'public') === false, 'Preview does not contain Cache-Control: public');
assert_true(strpos($res['headers']['cache-control'] ?? '', 'no-store') === false, 'Preview does not contain no-store');
assert_true(!empty($res['headers']['etag']) && preg_match('/^"[0-9a-f]+-[0-9a-f]+"$/', $res['headers']['etag']) === 1, 'Preview emits quoted ETag derived from mtime and size');
assert_same('Wed, 01 Jan 2025 00:00:00 GMT', $res['headers']['last-modified'] ?? '', 'Preview emits Last-Modified GMT date');
assert_same('bytes', $res['headers']['accept-ranges'] ?? '', 'Preview advertises Accept-Ranges: bytes');
assert_same('nosniff', $res['headers']['x-content-type-options'] ?? '', 'Preview emits X-Content-Type-Options: nosniff');
assert_same($fixture_data, $res['body'], 'Preview 200 body matches fixture bytes');

$etag = $res['headers']['etag'];

// 2b. Conditional If-None-Match (exact)
$res_304 = http_get($port, '/?id=42', array('If-None-Match' => $etag));
assert_same(304, $res_304['status'], 'Matching If-None-Match returns 304 Not Modified');
assert_same('', $res_304['body'], '304 Not Modified returns empty body');
assert_same('private, max-age=3600', $res_304['headers']['cache-control'] ?? '', '304 preserves Cache-Control: private, max-age=3600');
assert_same($etag, $res_304['headers']['etag'] ?? '', '304 preserves ETag');
assert_true(!isset($res_304['headers']['pragma']), '304 removes Pragma header');
assert_true(!isset($res_304['headers']['expires']), '304 removes Expires header');

// 2c. Conditional If-None-Match (weak ETag and comma-separated list)
$res_304_weak = http_get($port, '/?id=42', array('If-None-Match' => '"other", W/' . $etag));
assert_same(304, $res_304_weak['status'], 'Weak/list If-None-Match returns 304 Not Modified');
assert_same('', $res_304_weak['body'], 'Weak/list 304 returns empty body');

// 2d. Non-matching If-None-Match
$res_mismatch = http_get($port, '/?id=42', array('If-None-Match' => '"stale-etag"'));
assert_same(200, $res_mismatch['status'], 'Non-matching If-None-Match returns 200 OK');
assert_same($fixture_data, $res_mismatch['body'], 'Non-matching If-None-Match returns full body');

// 2e. Byte-range request (206 Partial Content)
$res_206 = http_get($port, '/?id=42', array('Range' => 'bytes=10-29'));
assert_same(206, $res_206['status'], 'Valid Range request returns 206 Partial Content');
assert_same('bytes 10-29/4096', $res_206['headers']['content-range'] ?? '', '206 emits exact Content-Range');
assert_same('20', $res_206['headers']['content-length'] ?? '', '206 emits exact Content-Length');
assert_same(substr($fixture_data, 10, 20), $res_206['body'], '206 returns requested byte slice');
assert_same('private, max-age=3600', $res_206['headers']['cache-control'] ?? '', '206 emits private Cache-Control');

// 2f. Range request with matching If-None-Match still returns 206
$res_206_inm = http_get($port, '/?id=42', array('Range' => 'bytes=0-15', 'If-None-Match' => $etag));
assert_same(206, $res_206_inm['status'], 'Range request with matching If-None-Match still returns 206 Partial Content');
assert_same(substr($fixture_data, 0, 16), $res_206_inm['body'], 'Range + If-None-Match returns requested bytes');

// 2g. Suffix range request
$res_suffix = http_get($port, '/?id=42', array('Range' => 'bytes=-16'));
assert_same(206, $res_suffix['status'], 'Suffix Range request returns 206 Partial Content');
assert_same(substr($fixture_data, -16), $res_suffix['body'], 'Suffix Range returns trailing 16 bytes');

// 2h. Out-of-bounds range request (416 Range Not Satisfiable)
$res_416 = http_get($port, '/?id=42', array('Range' => 'bytes=99999-100000'));
assert_same(416, $res_416['status'], 'Out-of-bounds Range request returns 416 Range Not Satisfiable');
assert_same('bytes */4096', $res_416['headers']['content-range'] ?? '', '416 emits Content-Range: bytes */<size>');

// 2i. Missing file returns 404
$res_404 = http_get($port, '/?id=999');
assert_same(404, $res_404['status'], 'Missing file returns 404 Not Found');

echo "\nSummary: {$assertions} assertions, {$failures} failures.\n";
exit($failures > 0 ? 1 : 0);
