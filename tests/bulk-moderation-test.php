<?php
/**
 * Automated regression tests for chunked AJAX bulk moderation and batched DB writes.
 *
 * Run with: php tests/bulk-moderation-test.php
 *
 * @package Aisle_Album
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('ABSPATH', __DIR__ . '/../');
define('AISLE_ALBUM_VERSION', '1.5.0');
define('AISLE_ALBUM_DIR', dirname(__DIR__) . '/');
define('AISLE_ALBUM_URL', 'http://example.test/wp-content/plugins/aisle-album/');
define('DB_NAME', 'aisle_album_test');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('MB_IN_BYTES', 1048576);

/**
 * Minimal WordPress-faithful test harness with query logging, post/meta caching,
 * cache invalidation on writes, hook dispatch, and real filesystem operations.
 */
final class WPU_Test_Harness {
    public static string $basedir = '';
    public static string $baseurl = 'http://example.test/wp-content/uploads';
    public static array $posts = array();
    public static array $postmeta = array();
    public static array $post_cache = array();
    public static array $meta_cache = array();
    public static array $options = array();
    public static array $transients = array();
    public static array $actions = array();
    public static array $filters = array();
    public static array $prime_calls = array();
    public static int $upload_dir_calls = 0;
    public static bool $can_manage = true;
    public static bool $valid_nonce = true;
    public static bool $is_upgrading = false;
    public static bool $simulate_lock_fail = false;
    public static bool $simulate_update_fail = false;
    public static ?array $last_json = null;
    public static ?string $last_redirect = null;
    public static array $move_meta_at_first_rename = array();
    public static bool $cleaned_called_for = false;

    public static function reset(string $basedir): void {
        self::$basedir = $basedir;
        self::$posts = array();
        self::$postmeta = array();
        self::$post_cache = array();
        self::$meta_cache = array();
        self::$options = array('aisle_album_version' => AISLE_ALBUM_VERSION);
        self::$transients = array();
        self::$actions = array();
        self::$filters = array();
        self::$prime_calls = array();
        self::$upload_dir_calls = 0;
        self::$can_manage = true;
        self::$valid_nonce = true;
        self::$is_upgrading = false;
        self::$simulate_lock_fail = false;
        self::$simulate_update_fail = false;
        self::$last_json = null;
        self::$last_redirect = null;
        self::$move_meta_at_first_rename = array();
        self::$cleaned_called_for = false;

        global $wpdb;
        $wpdb->reset();
    }

    public static function clear_caches(): void {
        self::$post_cache = array();
        self::$meta_cache = array();
    }
}

final class WPU_Json_Exit extends RuntimeException {}
final class WPU_Redirect_Exit extends RuntimeException {}

final class WPU_Fake_WPDB {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $options = 'wp_options';
    public string $sitemeta = 'wp_sitemeta';

    /** @var array<int, array<string, mixed>> */
    public array $uploads = array();

    /** @var array<int, array{sql: string, kind: string, affected: int}> */
    public array $queries = array();

    public function reset(): void {
        $this->uploads = array();
        $this->queries = array();
    }

    public function suppress_errors($suppress = null): bool {
        return false;
    }

    public function prepare(string $query, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return (string) preg_replace_callback('/%[ds]/', function (array $m) use ($args, &$i): string {
            $val = $args[$i++] ?? '';
            if ($m[0] === '%d') {
                return (string) (int) $val;
            }
            return "'" . addslashes((string) $val) . "'";
        }, $query);
    }

    public function record(string $sql, string $kind, int $affected = 0): void {
        $this->queries[] = array('sql' => $sql, 'kind' => $kind, 'affected' => $affected);
    }

    public function get_var(string $sql) {
        if (stripos($sql, 'SELECT GET_LOCK') === 0) {
            $this->record($sql, 'lock');
            return WPU_Test_Harness::$simulate_lock_fail ? '0' : '1';
        }
        if (stripos($sql, 'SELECT RELEASE_LOCK') === 0) {
            $this->record($sql, 'unlock');
            return '1';
        }
        if (preg_match('/SELECT image_id FROM wp_aisle_album_uploads WHERE id = (\d+)/i', $sql, $m)) {
            $this->record($sql, 'select_upload_single');
            $id = (int) $m[1];
            return $this->uploads[$id]['image_id'] ?? null;
        }
        if (stripos($sql, 'SELECT COUNT(*)') === 0) {
            $this->record($sql, 'select_count');
            return '0';
        }
        $this->record($sql, 'get_var');
        return null;
    }

    public function get_results(string $sql, $output = OBJECT): array {
        if (preg_match('/SELECT id, image_id FROM wp_aisle_album_uploads WHERE id IN \(([^)]+)\)/i', $sql, $m)) {
            $ids = array_map('intval', explode(',', $m[1]));
            $rows = array();
            foreach ($ids as $id) {
                if (isset($this->uploads[$id])) {
                    $rows[] = (object) array(
                        'id'       => $id,
                        'image_id' => $this->uploads[$id]['image_id'],
                    );
                }
            }
            $this->record($sql, 'select_uploads_batch', count($rows));
            return $rows;
        }
        $this->record($sql, 'get_results');
        return array();
    }

    public function update(string $table, array $data, array $where, $format = null, $where_format = null) {
        if ($table === 'wp_aisle_album_uploads' && isset($where['id'])) {
            $id = (int) $where['id'];
            $affected = 0;
            if (isset($this->uploads[$id])) {
                foreach ($data as $k => $v) {
                    $this->uploads[$id][$k] = $v;
                }
                $affected = 1;
            }
            $this->record("UPDATE {$table} SET status = '{$data['status']}' WHERE id = {$id}", 'update_upload_single', $affected);
            return $affected;
        }
        $this->record("UPDATE {$table}", 'update_other');
        return 1;
    }

    public function delete(string $table, array $where, $where_format = null) {
        if ($table === 'wp_aisle_album_uploads') {
            $affected = 0;
            if (isset($where['id'])) {
                $id = (int) $where['id'];
                if (isset($this->uploads[$id])) {
                    unset($this->uploads[$id]);
                    $affected = 1;
                }
                $this->record("DELETE FROM {$table} WHERE id = {$id}", 'delete_upload_by_id', $affected);
                return $affected;
            }
            if (isset($where['image_id'])) {
                $image_id = (int) $where['image_id'];
                foreach ($this->uploads as $id => $row) {
                    if ((int) $row['image_id'] === $image_id) {
                        unset($this->uploads[$id]);
                        $affected++;
                    }
                }
                $this->record("DELETE FROM {$table} WHERE image_id = {$image_id}", 'delete_upload_by_image_id', $affected);
                return $affected;
            }
        }
        $this->record("DELETE FROM {$table}", 'delete_other');
        return 0;
    }

    public function query(string $sql) {
        if (preg_match("/UPDATE wp_aisle_album_uploads SET status = '([^']+)' WHERE id IN \(([^)]+)\)/i", $sql, $m)) {
            if (WPU_Test_Harness::$simulate_update_fail) {
                $this->record($sql, 'update_uploads_batch', 0);
                return false;
            }
            $status = $m[1];
            $ids = array_map('intval', explode(',', $m[2]));
            $affected = 0;
            foreach ($ids as $id) {
                if (isset($this->uploads[$id])) {
                    $this->uploads[$id]['status'] = $status;
                    $affected++;
                }
            }
            $this->record($sql, 'update_uploads_batch', $affected);
            return $affected;
        }
        $this->record($sql, 'query');
        return 0;
    }
}

define('OBJECT', 'OBJECT');
$wpdb = new WPU_Fake_WPDB();

// --- WordPress function stubs ---
function add_action($hook, $cb, $priority = 10, $args = 1) {
    WPU_Test_Harness::$actions[$hook][] = $cb;
}
function add_filter($hook, $cb, $priority = 10, $args = 1) {
    WPU_Test_Harness::$filters[$hook][] = $cb;
}
function do_action($hook, ...$args) {
    foreach (WPU_Test_Harness::$actions[$hook] ?? array() as $cb) {
        $cb(...$args);
    }
}
function apply_filters($hook, $value, ...$args) {
    foreach (WPU_Test_Harness::$filters[$hook] ?? array() as $cb) {
        $value = $cb($value, ...$args);
    }
    return $value;
}
function __($text, $domain = 'default') { return $text; }
function esc_html__($text, $domain = 'default') { return $text; }
function esc_html($text) { return $text; }
function absint($val) { return abs((int) $val); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function wp_unslash($value) { return $value; }
function wp_slash($value) { return $value; }
function wp_basename($path, $suffix = '') { return basename((string) $path, $suffix); }
function wp_normalize_path($path) { return str_replace('\\', '/', (string) $path); }
function wp_generate_password($length = 12, $special = true) {
    return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
}
function admin_url($path = '') { return 'http://example.test/wp-admin/' . ltrim((string) $path, '/'); }
function add_query_arg($args, $url = '') {
    $sep = strpos($url, '?') === false ? '?' : '&';
    return $url . $sep . http_build_query($args);
}
function get_current_blog_id() { return 1; }
function is_multisite() { return false; }
function get_option($name, $default = false) { return WPU_Test_Harness::$options[$name] ?? $default; }
function get_transient($name) { return WPU_Test_Harness::$transients[$name] ?? false; }
function current_user_can($cap) { return WPU_Test_Harness::$can_manage; }
function check_admin_referer($action = -1, $query_arg = '_wpnonce') { return true; }
function check_ajax_referer($action = -1, $query_arg = false, $die = true) {
    if (!WPU_Test_Harness::$valid_nonce) {
        if ($die) {
            throw new WPU_Json_Exit('bad_nonce');
        }
        return false;
    }
    return 1;
}
function wp_send_json_success($data = null, $status_code = 200) {
    WPU_Test_Harness::$last_json = array('success' => true, 'data' => $data, 'status' => $status_code);
    throw new WPU_Json_Exit('json_success');
}
function wp_send_json_error($data = null, $status_code = 400) {
    WPU_Test_Harness::$last_json = array('success' => false, 'data' => $data, 'status' => $status_code);
    throw new WPU_Json_Exit('json_error');
}
function wp_safe_redirect($location) {
    WPU_Test_Harness::$last_redirect = $location;
    throw new WPU_Redirect_Exit('redirect');
}
function wp_die($message = '', $title = '', $args = array()) {
    throw new RuntimeException('wp_die: ' . $message);
}
function wp_upload_dir($time = null, $create_dir = true, $refresh_cache = false) {
    WPU_Test_Harness::$upload_dir_calls++;
    return array(
        'basedir' => WPU_Test_Harness::$basedir,
        'baseurl' => WPU_Test_Harness::$baseurl,
        'path'    => WPU_Test_Harness::$basedir,
        'url'     => WPU_Test_Harness::$baseurl,
        'subdir'  => '',
        'error'   => false,
    );
}
function wp_mkdir_p($target) {
    if (is_dir($target)) {
        return true;
    }
    return @mkdir($target, 0777, true);
}
function wp_is_writable($path) { return is_writable($path); }
function wp_delete_file($file) { if (file_exists($file)) { @unlink($file); } }
function _wp_relative_upload_path($path) {
    $prefix = WPU_Test_Harness::$basedir . '/';
    if (strpos($path, $prefix) === 0) {
        return substr($path, strlen($prefix));
    }
    return $path;
}
function _prime_post_caches($ids, $update_term_cache = true, $update_meta_cache = true) {
    global $wpdb;
    $ids = array_values(array_unique(array_map('intval', $ids)));
    WPU_Test_Harness::$prime_calls[] = array(
        'ids'  => $ids,
        'term' => (bool) $update_term_cache,
        'meta' => (bool) $update_meta_cache,
    );
    if (!$ids) {
        return;
    }
    $list = implode(',', $ids);
    $wpdb->record("SELECT * FROM wp_posts WHERE ID IN ({$list})", 'prime_posts', count($ids));
    foreach ($ids as $id) {
        if (isset(WPU_Test_Harness::$posts[$id])) {
            WPU_Test_Harness::$post_cache[$id] = WPU_Test_Harness::$posts[$id];
        }
    }
    if ($update_meta_cache) {
        $wpdb->record("SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE post_id IN ({$list})", 'prime_postmeta', count($ids));
        foreach ($ids as $id) {
            WPU_Test_Harness::$meta_cache[$id] = WPU_Test_Harness::$postmeta[$id] ?? array();
        }
    }
}
function get_post($post_id) {
    global $wpdb;
    $id = (int) $post_id;
    if (array_key_exists($id, WPU_Test_Harness::$post_cache)) {
        return WPU_Test_Harness::$post_cache[$id];
    }
    $wpdb->record("SELECT * FROM wp_posts WHERE ID = {$id} LIMIT 1", 'select_post_single');
    $post = WPU_Test_Harness::$posts[$id] ?? null;
    if ($post !== null) {
        WPU_Test_Harness::$post_cache[$id] = $post;
    }
    return $post;
}
function get_post_field($field, $post_id) {
    $post = get_post($post_id);
    return $post ? ($post->$field ?? '') : '';
}
function get_post_mime_type($post_id) {
    return get_post_field('post_mime_type', $post_id);
}
function wp_attachment_is_image($post_id) {
    return strpos((string) get_post_mime_type($post_id), 'image/') === 0;
}
function ensure_meta_cache_loaded(int $post_id): void {
    global $wpdb;
    if (!array_key_exists($post_id, WPU_Test_Harness::$meta_cache)) {
        $wpdb->record("SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE post_id IN ({$post_id})", 'select_postmeta_miss');
        WPU_Test_Harness::$meta_cache[$post_id] = WPU_Test_Harness::$postmeta[$post_id] ?? array();
    }
}
function get_post_meta($post_id, $key = '', $single = false) {
    $id = (int) $post_id;
    ensure_meta_cache_loaded($id);
    $meta = WPU_Test_Harness::$meta_cache[$id];
    if ($key === '') {
        return $meta;
    }
    if (!array_key_exists($key, $meta)) {
        return $single ? '' : array();
    }
    return $single ? $meta[$key] : array($meta[$key]);
}
function add_post_meta($post_id, $meta_key, $meta_value, $unique = false) {
    global $wpdb;
    $id = (int) $post_id;
    if ($unique && array_key_exists($meta_key, WPU_Test_Harness::$postmeta[$id] ?? array())) {
        return false;
    }
    WPU_Test_Harness::$postmeta[$id][$meta_key] = $meta_value;
    $wpdb->record("INSERT wp_postmeta post_id={$id} key={$meta_key}", 'write_postmeta', 1);
    unset(WPU_Test_Harness::$meta_cache[$id]);
    return 1;
}
function update_post_meta($post_id, $meta_key, $meta_value, $prev_value = '') {
    global $wpdb;
    $id = (int) $post_id;
    // WordPress update_metadata() only calls get_metadata_raw() when $prev_value is empty.
    if ($prev_value === '' || $prev_value === null) {
        ensure_meta_cache_loaded($id);
    } else {
        if (!array_key_exists($meta_key, WPU_Test_Harness::$postmeta[$id] ?? array())
            || WPU_Test_Harness::$postmeta[$id][$meta_key] !== $prev_value) {
            return false;
        }
    }
    $existed = array_key_exists($meta_key, WPU_Test_Harness::$postmeta[$id] ?? array());
    WPU_Test_Harness::$postmeta[$id][$meta_key] = $meta_value;
    $wpdb->record(($existed ? 'UPDATE' : 'INSERT') . " wp_postmeta post_id={$id} key={$meta_key}", 'write_postmeta', 1);
    // WordPress invalidates post_meta cache on every meta write.
    unset(WPU_Test_Harness::$meta_cache[$id]);
    return true;
}
function delete_post_meta($post_id, $meta_key) {
    global $wpdb;
    $id = (int) $post_id;
    $existed = array_key_exists($meta_key, WPU_Test_Harness::$postmeta[$id] ?? array());
    unset(WPU_Test_Harness::$postmeta[$id][$meta_key]);
    $wpdb->record("DELETE FROM wp_postmeta WHERE post_id = {$id} AND meta_key = '{$meta_key}'", 'delete_postmeta', $existed ? 1 : 0);
    unset(WPU_Test_Harness::$meta_cache[$id]);
    return $existed;
}
function get_attached_file($attachment_id, $unfiltered = false) {
    $file = get_post_meta($attachment_id, '_wp_attached_file', true);
    if (!$file) {
        return false;
    }
    if (strpos($file, '/') !== 0) {
        return WPU_Test_Harness::$basedir . '/' . $file;
    }
    return $file;
}
function update_attached_file($attachment_id, $file) {
    return update_post_meta($attachment_id, '_wp_attached_file', _wp_relative_upload_path($file));
}
function wp_get_attachment_metadata($attachment_id, $unfiltered = false) {
    return get_post_meta($attachment_id, '_wp_attachment_metadata', true);
}
function wp_update_attachment_metadata($attachment_id, $data) {
    return update_post_meta($attachment_id, '_wp_attachment_metadata', $data);
}
function wp_update_post($postarr) {
    global $wpdb;
    $id = (int) ($postarr['ID'] ?? 0);
    if (!isset(WPU_Test_Harness::$posts[$id])) {
        return 0;
    }
    foreach ($postarr as $k => $v) {
        if ($k !== 'ID') {
            WPU_Test_Harness::$posts[$id]->$k = $v;
        }
    }
    $wpdb->record("UPDATE wp_posts SET ... WHERE ID = {$id}", 'update_post', 1);
    unset(WPU_Test_Harness::$post_cache[$id]);
    return $id;
}
function wp_delete_attachment($post_id, $force_delete = false) {
    global $wpdb;
    $id = (int) $post_id;
    if (!isset(WPU_Test_Harness::$posts[$id])) {
        return false;
    }
    do_action('delete_attachment', $id);
    // Delete files like WordPress does.
    $file = get_attached_file($id, true);
    if ($file && file_exists($file)) {
        @unlink($file);
    }
    $meta = wp_get_attachment_metadata($id, true);
    if (is_array($meta) && !empty($meta['sizes']) && $file) {
        foreach ($meta['sizes'] as $size) {
            if (!empty($size['file'])) {
                @unlink(dirname($file) . '/' . $size['file']);
            }
        }
    }
    unset(WPU_Test_Harness::$postmeta[$id], WPU_Test_Harness::$meta_cache[$id]);
    $wpdb->record("DELETE FROM wp_postmeta WHERE post_id = {$id}", 'delete_postmeta_all', 1);
    unset(WPU_Test_Harness::$posts[$id], WPU_Test_Harness::$post_cache[$id]);
    $wpdb->record("DELETE FROM wp_posts WHERE ID = {$id}", 'delete_post', 1);
    return true;
}
function wp_check_filetype($filename, $mimes = null) {
    $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
    $map = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png');
    return array('ext' => $ext, 'type' => $map[$ext] ?? false);
}
function wp_raise_memory_limit($context = 'admin') {
    return '256M';
}

// Load plugin classes.
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-metadata.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-media.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-activator.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-admin.php';

// --- Test helper functions ---
function assert_true(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}
function assert_eq($expected, $actual, string $msg): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
}
function rrmdir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0777);
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            rrmdir($path);
        } else {
            @chmod($path, 0666);
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Seed a photo item (1 main JPEG + 5 thumbnails) in private or approved folder.
 */
function seed_photo(int $row_id, int $image_id, string $status = 'pending', bool $cleaned = true, bool $create_files = true): void {
    global $wpdb;
    $is_approved = ($status === 'approved');
    $subdir = $is_approved ? 'aisle-album/approved' : 'aisle-album/private';
    $dir = WPU_Test_Harness::$basedir . '/' . $subdir;
    wp_mkdir_p($dir);
    if (!$is_approved && !file_exists($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }

    $stem = 'photo-' . $row_id;
    $main = $stem . '.jpg';
    $sizes = array();
    $thumb_names = array('thumbnail', 'medium', 'medium_large', 'large', '1536x1536');
    foreach ($thumb_names as $idx => $size_name) {
        $fname = "{$stem}-{$size_name}.jpg";
        $sizes[$size_name] = array('file' => $fname, 'width' => 150 * ($idx + 1), 'height' => 150 * ($idx + 1));
    }

    if ($create_files) {
        // Minimal valid JPEG with JFIF + SOS markers so Aisle_Album_Metadata::remove() succeeds.
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xDA\x00\x08\x01\x01\x00\x00?\x00\xD2\xCF\x20\xFF\xD9";
        file_put_contents($dir . '/' . $main, $jpeg);
        foreach ($sizes as $size) {
            file_put_contents($dir . '/' . $size['file'], $jpeg);
        }
    }

    $wpdb->uploads[$row_id] = array(
        'id'            => $row_id,
        'image_id'      => $image_id,
        'uploader_name' => 'Guest',
        'filename'      => $main,
        'file_type'     => 'photo',
        'status'        => $status,
    );

    WPU_Test_Harness::$posts[$image_id] = (object) array(
        'ID'             => $image_id,
        'post_type'      => 'attachment',
        'post_status'    => $is_approved ? 'inherit' : 'private',
        'post_mime_type' => 'image/jpeg',
    );

    $meta = array(
        '_wp_attached_file'       => $subdir . '/' . $main,
        '_wp_attachment_metadata' => array(
            'file'  => $subdir . '/' . $main,
            'sizes' => $sizes,
        ),
    );
    if (!$is_approved) {
        $meta[Aisle_Album_Media::UNAPPROVED] = 1;
    }
    if ($cleaned) {
        $meta[Aisle_Album_Media::CLEANED] = 1;
    }
    WPU_Test_Harness::$postmeta[$image_id] = $meta;
}

function invoke_ajax(Aisle_Album_Admin $admin, array $post): array {
    $_POST = $post;
    WPU_Test_Harness::$last_json = null;
    try {
        $admin->handle_bulk_action_ajax();
    } catch (WPU_Json_Exit $e) {
        return WPU_Test_Harness::$last_json;
    }
    throw new RuntimeException('Expected wp_send_json_* to terminate AJAX handler');
}

function count_queries_by_kind(string $kind): int {
    global $wpdb;
    $n = 0;
    foreach ($wpdb->queries as $q) {
        if ($q['kind'] === $kind) {
            $n++;
        }
    }
    return $n;
}

$tmp_root = sys_get_temp_dir() . '/aisle-album-test-' . getmypid();
rrmdir($tmp_root);
mkdir($tmp_root, 0777, true);

try {
    // ------------------------------------------------------------------
    // Test 1: Batched SELECT/UPDATE, _prime_post_caches(), and wp_upload_dir() reuse on Approve (25 items)
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t1');
    $admin = new Aisle_Album_Admin();
    $ids = range(1, 25);
    foreach ($ids as $i) {
        seed_photo($i, 1000 + $i, 'pending', true, true);
    }
    WPU_Test_Harness::clear_caches();
    $wpdb->queries = array();
    WPU_Test_Harness::$upload_dir_calls = 0;

    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => $ids));
    assert_true($res['success'], 'T1: approve chunk succeeded');
    assert_eq(array('count' => 25, 'failed' => 0, 'exposed' => 0), $res['data'], 'T1: exact approve outcome counts');
    assert_eq(1, count_queries_by_kind('select_uploads_batch'), 'T1: exactly 1 batched SELECT on aisle_album_uploads');
    assert_eq(0, count_queries_by_kind('select_upload_single'), 'T1: 0 per-item SELECT on aisle_album_uploads');
    assert_eq(1, count_queries_by_kind('update_uploads_batch'), 'T1: exactly 1 batched UPDATE on aisle_album_uploads');
    assert_eq(0, count_queries_by_kind('update_upload_single'), 'T1: 0 per-item UPDATE on aisle_album_uploads');
    assert_eq(1, count(WPU_Test_Harness::$prime_calls), 'T1: _prime_post_caches() called once per chunk');
    assert_eq(25, count(WPU_Test_Harness::$prime_calls[0]['ids']), 'T1: _prime_post_caches() primed all 25 attachment IDs');
    assert_eq(false, WPU_Test_Harness::$prime_calls[0]['term'], 'T1: term cache skipped');
    assert_eq(true, WPU_Test_Harness::$prime_calls[0]['meta'], 'T1: meta cache primed');
    assert_eq(1, WPU_Test_Harness::$upload_dir_calls, 'T1: wp_upload_dir() reused across all 25 items in chunk');
    assert_true(count($wpdb->queries) / 25 <= 7.0, 'T1: approve DB queries/item <= 7.0 (actual: ' . (count($wpdb->queries) / 25) . ')');

    foreach ($ids as $i) {
        assert_eq('approved', $wpdb->uploads[$i]['status'], "T1: row {$i} approved in DB");
        assert_eq('inherit', WPU_Test_Harness::$posts[1000 + $i]->post_status, "T1: post {$i} is inherit");
        assert_true(!isset(WPU_Test_Harness::$postmeta[1000 + $i][Aisle_Album_Media::UNAPPROVED]), "T1: UNAPPROVED meta removed for {$i}");
        assert_true(!isset(WPU_Test_Harness::$postmeta[1000 + $i][Aisle_Album_Media::MOVE]), "T1: MOVE meta cleaned up for {$i}");
        $moved_file = WPU_Test_Harness::$basedir . '/' . WPU_Test_Harness::$postmeta[1000 + $i]['_wp_attached_file'];
        assert_true(file_exists($moved_file), "T1: approved main file exists for {$i}");
        assert_true(strpos($moved_file, '/aisle-album/approved/') !== false, "T1: file moved to approved dir for {$i}");
    }
    echo "PASS: Test 1 (Batched approve, _prime_post_caches, wp_upload_dir reuse)\n";

    // ------------------------------------------------------------------
    // Test 2: Batched Reject (25 items) + verify files moved back to private & hidden
    // ------------------------------------------------------------------
    WPU_Test_Harness::clear_caches();
    $wpdb->queries = array();
    WPU_Test_Harness::$prime_calls = array();
    WPU_Test_Harness::$upload_dir_calls = 0;

    $res = invoke_ajax($admin, array('bulk_action' => 'reject', 'photo_ids' => $ids));
    assert_true($res['success'], 'T2: reject chunk succeeded');
    assert_eq(array('count' => 25, 'failed' => 0, 'exposed' => 0), $res['data'], 'T2: exact reject outcome counts');
    assert_eq(1, count_queries_by_kind('select_uploads_batch'), 'T2: 1 batched SELECT');
    assert_eq(1, count_queries_by_kind('update_uploads_batch'), 'T2: 1 batched UPDATE');
    assert_eq(1, count(WPU_Test_Harness::$prime_calls), 'T2: _prime_post_caches() called once');
    assert_eq(1, WPU_Test_Harness::$upload_dir_calls, 'T2: wp_upload_dir() reused across all 25 items');
    assert_true(count($wpdb->queries) / 25 <= 7.0, 'T2: reject DB queries/item <= 7.0 (actual: ' . (count($wpdb->queries) / 25) . ')');

    foreach ($ids as $i) {
        assert_eq('rejected', $wpdb->uploads[$i]['status'], "T2: row {$i} rejected in DB");
        assert_eq('private', WPU_Test_Harness::$posts[1000 + $i]->post_status, "T2: post {$i} is private");
        assert_eq(1, WPU_Test_Harness::$postmeta[1000 + $i][Aisle_Album_Media::UNAPPROVED], "T2: UNAPPROVED meta set for {$i}");
        $moved_file = WPU_Test_Harness::$basedir . '/' . WPU_Test_Harness::$postmeta[1000 + $i]['_wp_attached_file'];
        assert_true(file_exists($moved_file), "T2: private main file exists for {$i}");
        assert_true(strpos($moved_file, '/aisle-album/private/') !== false, "T2: file moved to private dir for {$i}");
    }
    echo "PASS: Test 2 (Batched reject & private file move)\n";

    // ------------------------------------------------------------------
    // Test 3: Bulk Delete - zero redundant deletes for existing attachments + orphan row fallback
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t3');
    $admin = new Aisle_Album_Admin();
    for ($i = 1; $i <= 10; $i++) {
        seed_photo($i, 2000 + $i, 'pending', true, true);
    }
    // Add 2 orphan rows whose attachment post does not exist in wp_posts.
    $wpdb->uploads[11] = array('id' => 11, 'image_id' => 9991, 'uploader_name' => 'Orphan1', 'filename' => 'o1.jpg', 'file_type' => 'photo', 'status' => 'pending');
    $wpdb->uploads[12] = array('id' => 12, 'image_id' => 9992, 'uploader_name' => 'Orphan2', 'filename' => 'o2.jpg', 'file_type' => 'photo', 'status' => 'pending');

    WPU_Test_Harness::clear_caches();
    $wpdb->queries = array();

    $res = invoke_ajax($admin, array('bulk_action' => 'delete', 'photo_ids' => range(1, 12)));
    assert_true($res['success'], 'T3: delete chunk succeeded');
    assert_eq(array('count' => 12, 'failed' => 0, 'exposed' => 0), $res['data'], 'T3: all 12 items (10 normal + 2 orphans) deleted');
    assert_eq(0, count($wpdb->uploads), 'T3: all upload rows removed from DB');
    assert_eq(10, count_queries_by_kind('delete_upload_by_image_id'), 'T3: 10 deletes via forget_attachment()');
    assert_eq(2, count_queries_by_kind('delete_upload_by_id'), 'T3: exactly 2 fallback deletes for the 2 orphan rows, 0 redundant deletes for existing attachments');
    // Verify zero 0-affected-row deletes on wp_aisle_album_uploads.
    $redundant = 0;
    foreach ($wpdb->queries as $q) {
        if (($q['kind'] === 'delete_upload_by_id' || $q['kind'] === 'delete_upload_by_image_id') && $q['affected'] === 0) {
            $redundant++;
        }
    }
    assert_eq(0, $redundant, 'T3: 0 redundant wp_aisle_album_uploads deletes');
    assert_true(count($wpdb->queries) / 12 <= 4.0, 'T3: delete DB queries/item <= 4.0 (actual: ' . (count($wpdb->queries) / 12) . ')');
    echo "PASS: Test 3 (Zero redundant deletes + orphan row fallback)\n";

    // ------------------------------------------------------------------
    // Test 4: Crash-recovery _aisle_album_move written before rename & pre-1.4.0 clean_attachment()
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t4');
    $admin = new Aisle_Album_Admin();
    seed_photo(1, 3001, 'pending', false, true); // Uncleaned pre-1.4.0 photo!
    WPU_Test_Harness::clear_caches();
    $wpdb->queries = array();

    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array(1)));
    assert_true($res['success'], 'T4: pre-1.4.0 approve succeeded');
    assert_eq(array('count' => 1, 'failed' => 0, 'exposed' => 0), $res['data'], 'T4: pre-1.4.0 outcome count');
    assert_eq(1, WPU_Test_Harness::$postmeta[3001][Aisle_Album_Media::CLEANED] ?? 0, 'T4: clean_attachment() marked photo as CLEANED');
    // Verify MOVE meta was written before being deleted.
    $wrote_move = false;
    $deleted_move = false;
    foreach ($wpdb->queries as $q) {
        if ($q['kind'] === 'write_postmeta' && strpos($q['sql'], Aisle_Album_Media::MOVE) !== false) {
            $wrote_move = true;
        }
        if ($q['kind'] === 'delete_postmeta' && strpos($q['sql'], Aisle_Album_Media::MOVE) !== false) {
            $deleted_move = true;
        }
    }
    assert_true($wrote_move && $deleted_move, 'T4: crash-recovery _aisle_album_move written and cleaned up');
    echo "PASS: Test 4 (Pre-1.4.0 clean_attachment & crash-recovery MOVE meta)\n";

    // ------------------------------------------------------------------
    // Test 5: Edge outcomes - missing files, unwritable dir (exposed on reject, failed on approve), nonexistent row
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t5');
    $admin = new Aisle_Album_Admin();
    seed_photo(1, 4001, 'pending', true, false); // Missing files on disk (remote media) -> succeeds
    seed_photo(2, 4002, 'approved', true, true); // Will make approved dir read-only to test exposed on reject

    // Approve row 1 (missing files) + row 999 (nonexistent).
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array(1, 999)));
    assert_eq(array('count' => 1, 'failed' => 1, 'exposed' => 0), $res['data'], 'T5a: missing-file succeeds, nonexistent row fails');

    // Make approved dir unwritable so reject cannot move file out of approved dir -> exposed!
    $approved_dir = WPU_Test_Harness::$basedir . '/aisle-album/approved';
    chmod($approved_dir, 0555);
    $res = invoke_ajax($admin, array('bulk_action' => 'reject', 'photo_ids' => array(2)));
    chmod($approved_dir, 0777);
    // Note: if running as root chmod 0555 might still allow rename; check accordingly.
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        assert_eq(array('count' => 0, 'failed' => 0, 'exposed' => 1), $res['data'], 'T5b: unwritable dir on reject reports exposed=1');
        assert_eq('rejected', $wpdb->uploads[2]['status'], 'T5b: DB status still updated to rejected when exposed');
    }
    echo "PASS: Test 5 (Outcome accounting for missing files, nonexistent rows, unwritable dirs)\n";

    // ------------------------------------------------------------------
    // Test 6: Stopping after chunk 1 leaves chunk 1 persisted and remaining items untouched
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t6');
    $admin = new Aisle_Album_Admin();
    for ($i = 1; $i <= 50; $i++) {
        seed_photo($i, 5000 + $i, 'pending', true, true);
    }
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => range(1, 25)));
    assert_eq(array('count' => 25, 'failed' => 0, 'exposed' => 0), $res['data'], 'T6: chunk 1 approved');
    for ($i = 1; $i <= 25; $i++) {
        assert_eq('approved', $wpdb->uploads[$i]['status'], "T6: chunk 1 item {$i} persisted as approved");
    }
    for ($i = 26; $i <= 50; $i++) {
        assert_eq('pending', $wpdb->uploads[$i]['status'], "T6: chunk 2 item {$i} untouched as pending");
        $priv = WPU_Test_Harness::$basedir . '/' . WPU_Test_Harness::$postmeta[5000 + $i]['_wp_attached_file'];
        assert_true(file_exists($priv), "T6: chunk 2 item {$i} file untouched");
    }
    echo "PASS: Test 6 (Stopping after chunk 1 preserves chunk 1 and leaves remaining untouched)\n";

    // ------------------------------------------------------------------
    // Test 7: AJAX endpoint security guards & hard server-side chunk cap (>50)
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t7');
    $admin = new Aisle_Album_Admin();

    // Missing capability
    WPU_Test_Harness::$can_manage = false;
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array(1)));
    assert_eq(false, $res['success'], 'T7a: rejects without manage_options');
    assert_eq(403, $res['status'], 'T7a: returns 403');
    WPU_Test_Harness::$can_manage = true;

    // Invalid nonce
    WPU_Test_Harness::$valid_nonce = false;
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array(1)));
    assert_eq(false, $res['success'], 'T7b: rejects invalid nonce');
    assert_eq(403, $res['status'], 'T7b: returns 403');
    WPU_Test_Harness::$valid_nonce = true;

    // Upgrading (busy)
    WPU_Test_Harness::$options['aisle_album_version'] = '1.4.0';
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array(1)));
    assert_eq(false, $res['success'], 'T7c: rejects while upgrading');
    assert_eq(409, $res['status'], 'T7c: returns 409');
    assert_eq('busy', $res['data']['code'] ?? '', 'T7c: returns busy code');
    WPU_Test_Harness::$options['aisle_album_version'] = AISLE_ALBUM_VERSION;

    // Invalid action
    $res = invoke_ajax($admin, array('bulk_action' => 'invalid', 'photo_ids' => array(1)));
    assert_eq(false, $res['success'], 'T7d: rejects invalid action');
    assert_eq(400, $res['status'], 'T7d: returns 400');

    // Empty photo_ids
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => array()));
    assert_eq(false, $res['success'], 'T7e: rejects empty photo_ids');
    assert_eq(400, $res['status'], 'T7e: returns 400');

    // Exceeds MAX_BULK_CHUNK_SIZE (50)
    $res = invoke_ajax($admin, array('bulk_action' => 'approve', 'photo_ids' => range(1, 51)));
    assert_eq(false, $res['success'], 'T7f: rejects >50 IDs in one AJAX request');
    assert_eq(400, $res['status'], 'T7f: returns 400');
    echo "PASS: Test 7 (AJAX capability, nonce, upgrading, action, empty IDs, and 50-item cap)\n";

    // ------------------------------------------------------------------
    // Test 8: Synchronous JS-disabled fallback (handle_bulk_action) uses batched helper
    // ------------------------------------------------------------------
    WPU_Test_Harness::reset($tmp_root . '/t8');
    $admin = new Aisle_Album_Admin();
    for ($i = 1; $i <= 30; $i++) {
        seed_photo($i, 8000 + $i, 'pending', true, true);
    }
    WPU_Test_Harness::clear_caches();
    $wpdb->queries = array();

    $_GET = array('page' => Aisle_Album_Admin::PAGE);
    $_POST = array('bulk_action' => 'approve', 'current_tab' => 'pending', 'photo_ids' => range(1, 30));
    try {
        $admin->handle_bulk_action();
    } catch (WPU_Redirect_Exit $e) {
        // Expected.
    }
    assert_true(WPU_Test_Harness::$last_redirect !== null, 'T8: synchronous fallback redirected');
    assert_true(strpos(WPU_Test_Harness::$last_redirect, 'result=approve') !== false, 'T8: redirect has result=approve');
    assert_true(strpos(WPU_Test_Harness::$last_redirect, 'count=30') !== false, 'T8: redirect has count=30');
    assert_eq(1, count_queries_by_kind('select_uploads_batch'), 'T8: sync fallback used batched SELECT');
    assert_eq(1, count_queries_by_kind('update_uploads_batch'), 'T8: sync fallback used batched UPDATE');
    echo "PASS: Test 8 (Synchronous JS-disabled fallback uses batched DB helper)\n";

    echo "\nALL 8 REGRESSION TESTS PASSED!\n";
} finally {
    rrmdir($tmp_root);
}
