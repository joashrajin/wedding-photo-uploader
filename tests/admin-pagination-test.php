<?php
/**
 * Regression tests for admin moderation pagination, composite index, batch cache priming,
 * single-pass URL resolution, and redirect paged preservation.
 *
 * Run with: php tests/admin-pagination-test.php
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/aisle-album-test-wp/');
}
if (!defined('AISLE_ALBUM_DIR')) {
    define('AISLE_ALBUM_DIR', dirname(__DIR__) . '/');
}
if (!defined('AISLE_ALBUM_URL')) {
    define('AISLE_ALBUM_URL', 'https://example.com/wp-content/plugins/aisle-album/');
}
if (!defined('AISLE_ALBUM_VERSION')) {
    define('AISLE_ALBUM_VERSION', '1.5.0');
}
if (!defined('OBJECT_K')) {
    define('OBJECT_K', 'OBJECT_K');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'aisle_album_test');
}

// Create fake wp-admin/includes/upgrade.php so Aisle_Album_Activator::create_table() can require it.
if (!is_dir(ABSPATH . 'wp-admin/includes')) {
    mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
}
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\n");

class Test_Redirect_Exception extends RuntimeException {
    public $location;
    public function __construct($location) {
        parent::__construct('Redirect to: ' . $location);
        $this->location = $location;
    }
}

class Test_WPDB {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $options = 'wp_options';
    public $sitemeta = 'wp_sitemeta';
    public $pdo;
    public $queries = array();
    public $query_counts = array(
        'custom_table' => 0,
        'wp_posts'     => 0,
        'wp_postmeta'  => 0,
        'other'        => 0,
    );
    public $total_queries = 0;
    public $primed_batches = 0;
    public $post_cache = array();
    public $meta_cache = array();

    public function __construct() {
        $this->reset_db();
    }

    public function reset_db() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec("
            CREATE TABLE wp_aisle_album_uploads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                image_id INTEGER NOT NULL,
                uploader_name TEXT NOT NULL,
                filename TEXT NOT NULL,
                file_type TEXT NOT NULL DEFAULT 'photo',
                date_uploaded TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending'
            );
            CREATE INDEX status_date_id ON wp_aisle_album_uploads (status, date_uploaded, id);
            CREATE TABLE wp_posts (
                ID INTEGER PRIMARY KEY,
                post_type TEXT NOT NULL,
                post_status TEXT NOT NULL,
                guid TEXT NOT NULL
            );
            CREATE TABLE wp_postmeta (
                meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                meta_key TEXT NOT NULL,
                meta_value TEXT NOT NULL
            );
            CREATE INDEX post_id_idx ON wp_postmeta (post_id);
        ");
        $this->reset_stats();
    }

    public function reset_stats() {
        $this->queries = array();
        $this->query_counts = array(
            'custom_table' => 0,
            'wp_posts'     => 0,
            'wp_postmeta'  => 0,
            'other'        => 0,
        );
        $this->total_queries = 0;
        $this->primed_batches = 0;
        $this->post_cache = array();
        $this->meta_cache = array();
    }

    public function get_charset_collate() {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    public function seed_items($count, $status = 'approved', $file_type = 'photo', $private = false, $start_id = 1000) {
        $this->pdo->beginTransaction();
        $ins_upload = $this->pdo->prepare("INSERT INTO wp_aisle_album_uploads (image_id, uploader_name, filename, file_type, date_uploaded, status) VALUES (?, ?, ?, ?, ?, ?)");
        $ins_post   = $this->pdo->prepare("INSERT INTO wp_posts (ID, post_type, post_status, guid) VALUES (?, 'attachment', ?, ?)");
        $ins_meta   = $this->pdo->prepare("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)");

        for ($i = 1; $i <= $count; $i++) {
            $img_id = $start_id + $i;
            $ext    = $file_type === 'video' ? 'mp4' : 'jpg';
            $rel    = $private ? "aisle-album/private/item-$img_id.$ext" : "2026/06/item-$img_id.$ext";
            $date   = sprintf('2026-06-%02d %02d:%02d:%02d', (($i - 1) % 28) + 1, ($i % 24), ($i % 60), ($i % 60));
            $ins_upload->execute(array($img_id, "Guest $i", "item-$img_id.$ext", $file_type, $date, $status));
            $ins_post->execute(array($img_id, $private ? 'private' : 'inherit', "https://example.com/wp-content/uploads/$rel"));
            $ins_meta->execute(array($img_id, '_wp_attached_file', $rel));
            if ($file_type === 'photo') {
                $ins_meta->execute(array($img_id, '_wp_attachment_metadata', serialize(array(
                    'file'  => $rel,
                    'sizes' => array('thumbnail' => array('file' => "item-$img_id-150x150.jpg")),
                ))));
            }
        }
        $this->pdo->commit();
    }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use ($args, &$i) {
            $val = $args[$i++];
            return $m[0] === '%d' ? (string) intval($val) : $this->pdo->quote((string) $val);
        }, $query);
    }

    public function get_results($query, $output = 'OBJECT') {
        $this->record_query($query);
        $rows = $this->pdo->query($query)->fetchAll(PDO::FETCH_OBJ);
        if ($output === 'OBJECT_K') {
            $keyed = array();
            foreach ($rows as $row) {
                $vars  = get_object_vars($row);
                $first = reset($vars);
                $keyed[$first] = $row;
            }
            return $keyed;
        }
        return $rows;
    }

    public function suppress_errors($suppress = true) {
        return false;
    }

    public function get_var($query) {
        if (strpos($query, 'GET_LOCK') !== false || strpos($query, 'RELEASE_LOCK') !== false) {
            return '1';
        }
        $this->record_query($query);
        $val = $this->pdo->query($query)->fetchColumn();
        return $val === false ? null : $val;
    }

    public function update($table, $data, $where) {
        $sets = array();
        foreach ($data as $k => $v) {
            $sets[] = "$k = " . $this->pdo->quote((string) $v);
        }
        $conds = array();
        foreach ($where as $k => $v) {
            $conds[] = "$k = " . (is_int($v) ? $v : $this->pdo->quote((string) $v));
        }
        $sql = "UPDATE $table SET " . implode(', ', $sets) . " WHERE " . implode(' AND ', $conds);
        $this->record_query($sql);
        return $this->pdo->exec($sql);
    }

    public function delete($table, $where) {
        $conds = array();
        foreach ($where as $k => $v) {
            $conds[] = "$k = " . (is_int($v) ? $v : $this->pdo->quote((string) $v));
        }
        $sql = "DELETE FROM $table WHERE " . implode(' AND ', $conds);
        $this->record_query($sql);
        return $this->pdo->exec($sql);
    }

    public function record_query($query) {
        $this->queries[] = $query;
        $this->total_queries++;
        if (strpos($query, 'aisle_album_uploads') !== false) {
            $this->query_counts['custom_table']++;
        } elseif (strpos($query, 'wp_postmeta') !== false) {
            $this->query_counts['wp_postmeta']++;
        } elseif (strpos($query, 'wp_posts') !== false) {
            $this->query_counts['wp_posts']++;
        } else {
            $this->query_counts['other']++;
        }
    }

    public function prime_post_caches($ids, $update_term_cache = false, $update_meta_cache = true) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return;
        }
        $this->primed_batches++;
        $in = implode(',', $ids);
        $sql_posts = "SELECT * FROM wp_posts WHERE ID IN ($in)";
        $this->record_query($sql_posts);
        foreach ($this->pdo->query($sql_posts)->fetchAll(PDO::FETCH_OBJ) as $post) {
            $this->post_cache[(int) $post->ID] = $post;
        }
        if ($update_meta_cache) {
            $sql_meta = "SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE post_id IN ($in)";
            $this->record_query($sql_meta);
            foreach ($ids as $id) {
                $this->meta_cache[$id] = array();
            }
            foreach ($this->pdo->query($sql_meta)->fetchAll(PDO::FETCH_OBJ) as $m) {
                $this->meta_cache[(int) $m->post_id][$m->meta_key] = $m->meta_value;
            }
        }
    }

    public function get_post($id) {
        $id = (int) $id;
        if (!isset($this->post_cache[$id])) {
            $sql = "SELECT * FROM wp_posts WHERE ID = $id LIMIT 1";
            $this->record_query($sql);
            $this->post_cache[$id] = $this->pdo->query($sql)->fetch(PDO::FETCH_OBJ) ?: null;
        }
        return $this->post_cache[$id];
    }

    public function get_post_meta($id, $key) {
        $id = (int) $id;
        if (!isset($this->meta_cache[$id])) {
            $sql = "SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE post_id = $id";
            $this->record_query($sql);
            $this->meta_cache[$id] = array();
            foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_OBJ) as $m) {
                $this->meta_cache[$id][$m->meta_key] = $m->meta_value;
            }
        }
        return $this->meta_cache[$id][$key] ?? '';
    }
}

$wpdb = new Test_WPDB();
$test_counters = array(
    'wp_create_nonce'   => array(),
    'get_attached_file' => 0,
    'dbDelta_sql'       => '',
);
$test_uploads_dir = sys_get_temp_dir() . '/aisle-album-test-uploads';
if (!is_dir($test_uploads_dir)) {
    mkdir($test_uploads_dir, 0777, true);
}

// WordPress runtime stubs.
function add_action() {}
function add_filter() {}
function __($text) { return $text; }
function _n($s, $p, $n) { return $n === 1 ? $s : $p; }
function esc_html($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }
function esc_attr($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }
function esc_url($u) { return htmlspecialchars((string) $u, ENT_QUOTES, 'UTF-8'); }
function esc_html_e($t) { echo esc_html($t); }
function esc_attr_e($t) { echo esc_attr($t); }
function esc_html__($t) { return esc_html($t); }
function wp_kses_post($t) { return $t; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function absint($v) { return abs(intval($v)); }
function number_format_i18n($n) { return number_format($n); }
function get_admin_page_title() { return 'Wedding Media'; }
function admin_url($p = '') { return 'https://example.com/wp-admin/' . ltrim($p, '/'); }
function wp_nonce_field($a, $n) { echo '<input type="hidden" name="' . esc_attr($n) . '" value="nonce">'; }
function wp_create_nonce($action) {
    global $test_counters;
    $test_counters['wp_create_nonce'][$action] = ($test_counters['wp_create_nonce'][$action] ?? 0) + 1;
    return 'nonce_' . $action . '_' . $test_counters['wp_create_nonce'][$action];
}
function wp_nonce_url($u, $a) { return $u . '&_wpnonce=nonce_' . $a; }
function check_admin_referer() { return true; }
function current_user_can() { return true; }
function wp_die($msg) { throw new RuntimeException('wp_die: ' . $msg); }
function wp_safe_redirect($location) { throw new Test_Redirect_Exception($location); }
function get_option($k, $d = '') {
    if ($k === 'date_format') {
        return 'Y-m-d';
    }
    if ($k === 'aisle_album_version') {
        return AISLE_ALBUM_VERSION;
    }
    return $d;
}
function get_transient() { return false; }
function add_option() { return true; }
function delete_option() { return true; }
function is_multisite() { return false; }
function mysql2date($f, $d) { return date($f, strtotime($d)); }
function wp_list_pluck($list, $field) {
    $out = array();
    foreach ($list as $item) {
        $out[] = is_object($item) ? $item->$field : $item[$field];
    }
    return $out;
}
function add_query_arg($args, $url) {
    $sep = strpos($url, '?') === false ? '?' : '&';
    return $url . $sep . http_build_query($args);
}
function paginate_links($args = array()) {
    $total = (int) ($args['total'] ?? 1);
    $cur   = (int) ($args['current'] ?? 1);
    $base  = $args['base'] ?? '';
    $fmt   = $args['format'] ?? '';
    if ($total < 2) {
        return '';
    }
    $out = array();
    if ($cur > 1) {
        $href  = str_replace('%#%', (string) ($cur - 1), str_replace('%_%', ($cur - 1) === 1 ? '' : $fmt, $base));
        $out[] = '<a class="prev page-numbers" href="' . $href . '">' . ($args['prev_text'] ?? '&laquo;') . '</a>';
    }
    for ($i = 1; $i <= $total; $i++) {
        if ($i === $cur) {
            $out[] = '<span aria-current="page" class="page-numbers current">' . $i . '</span>';
        } else {
            $href  = str_replace('%#%', (string) $i, str_replace('%_%', $i === 1 ? '' : $fmt, $base));
            $out[] = '<a class="page-numbers" href="' . $href . '">' . $i . '</a>';
        }
    }
    if ($cur < $total) {
        $href  = str_replace('%#%', (string) ($cur + 1), str_replace('%_%', $fmt, $base));
        $out[] = '<a class="next page-numbers" href="' . $href . '">' . ($args['next_text'] ?? '&raquo;') . '</a>';
    }
    return implode("\n", $out);
}
function _prime_post_caches($ids, $t = false, $m = true) {
    global $wpdb;
    $wpdb->prime_post_caches($ids, $t, $m);
}
function get_post($id) {
    global $wpdb;
    return $wpdb->get_post($id);
}
function get_post_meta($id, $key, $single = false) {
    global $wpdb;
    $val = $wpdb->get_post_meta($id, $key);
    $unserialized = @unserialize($val);
    if ($unserialized !== false || $val === 'b:0;') {
        $val = $unserialized;
    }
    return $single ? $val : array($val);
}
function update_post_meta($id, $key, $val) {
    global $wpdb;
    $wpdb->meta_cache[(int) $id][$key] = is_scalar($val) ? (string) $val : serialize($val);
    return true;
}
function delete_post_meta($id, $key) {
    global $wpdb;
    unset($wpdb->meta_cache[(int) $id][$key]);
    return true;
}
function get_post_field($field, $id) {
    $post = get_post($id);
    return $post ? ($post->$field ?? '') : '';
}
function get_attached_file($id, $unfiltered = false) {
    global $wpdb, $test_counters, $test_uploads_dir;
    $test_counters['get_attached_file']++;
    $file = $wpdb->get_post_meta($id, '_wp_attached_file');
    return $file ? $test_uploads_dir . '/' . $file : false;
}
function wp_get_attachment_url($id) {
    global $wpdb;
    $post = $wpdb->get_post($id);
    return $post ? $post->guid : false;
}
function wp_get_attachment_image_url($id, $size = 'thumbnail') {
    global $wpdb;
    $post = $wpdb->get_post($id);
    $meta = @unserialize($wpdb->get_post_meta($id, '_wp_attachment_metadata'));
    if (!$post || empty($meta['sizes'][$size]['file'])) {
        return false;
    }
    return dirname($post->guid) . '/' . $meta['sizes'][$size]['file'];
}
function wp_get_attachment_metadata($id, $unfiltered = false) {
    $val = get_post_meta($id, '_wp_attachment_metadata', true);
    return is_array($val) ? $val : array();
}
function wp_attachment_is_image() { return false; }
function wp_delete_attachment() { return true; }
function wp_update_post($args) { return $args['ID'] ?? 0; }
function wp_delete_file($file) { if (file_exists($file)) { @unlink($file); } }
function clean_post_cache() {}
function update_attached_file($id, $file) { return update_post_meta($id, '_wp_attached_file', $file); }
function wp_update_attachment_metadata($id, $meta) { return update_post_meta($id, '_wp_attachment_metadata', $meta); }
function wp_generate_password($len = 12) { return substr(md5(uniqid('', true)), 0, $len); }
function wp_upload_dir() {
    global $test_uploads_dir;
    return array('basedir' => $test_uploads_dir, 'baseurl' => 'https://example.com/wp-content/uploads');
}
function wp_mkdir_p($dir) { return is_dir($dir) || @mkdir($dir, 0777, true); }
function wp_is_writable($path) { return is_writable($path); }
function wp_normalize_path($p) { return str_replace('\\', '/', $p); }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function untrailingslashit($s) { return rtrim($s, '/'); }
function wp_basename($p) { return basename($p); }
function dbDelta($sql) {
    global $test_counters;
    $test_counters['dbDelta_sql'] = $sql;
    return array();
}

require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-media.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-activator.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-admin.php';

$passed = 0;
$failed = 0;

function assert_true($cond, $label) {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] $label\n";
    } else {
        $failed++;
        echo "  [FAIL] $label\n";
    }
}

function assert_same($expected, $actual, $label) {
    assert_true($expected === $actual, $label . " (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")");
}

function render_page($get_params) {
    global $wpdb, $test_counters;
    $wpdb->reset_stats();
    $test_counters['wp_create_nonce'] = array();
    $test_counters['get_attached_file'] = 0;
    $_GET = array_merge(array('page' => 'aisle-album'), $get_params);
    $admin = new Aisle_Album_Admin();
    ob_start();
    $admin->render_admin_page();
    return ob_get_clean();
}

echo "1. Static regression guards\n";
$template_src = file_get_contents(AISLE_ALBUM_DIR . 'includes/admin-interface.php');
assert_true(strpos($template_src, '_prime_post_caches(') !== false, 'admin-interface.php calls _prime_post_caches()');
assert_true(strpos($template_src, 'LIMIT %d OFFSET %d') !== false, 'admin-interface.php uses LIMIT %d OFFSET %d');

echo "2. Query count benchmark (100 rows and 1,000 rows)\n";
foreach (array(100, 1000) as $count) {
    $wpdb->reset_db();
    $wpdb->seed_items($count, 'approved', 'photo', false);
    $html = render_page(array('tab' => 'approved'));
    $rows = substr_count($html, 'name="photo_ids[]"');
    assert_same(50, $rows, "renders 50 rows on page 1 for $count rows");
    assert_true($wpdb->total_queries <= 4, "total queries <= 4 for $count rows (got {$wpdb->total_queries})");
    assert_same(1, $wpdb->primed_batches, "1 primed batch for $count rows");
    assert_same(50, $test_counters['get_attached_file'], "single-pass get_attached_file() called once per row for $count rows");
}

echo "3. Pagination clamping, empty state, and top/bottom controls\n";
$wpdb->reset_db();
$wpdb->seed_items(100, 'approved', 'photo', false);
$html_p5 = render_page(array('tab' => 'approved', 'paged' => '5'));
assert_same(50, substr_count($html_p5, 'name="photo_ids[]"'), 'out-of-range paged=5 clamps to page 2 and renders 50 rows');
assert_true(strpos($html_p5, 'No approved media.') === false, 'out-of-range paged=5 does not show empty state');
assert_true(strpos($html_p5, '<input type="hidden" name="paged" value="2">') !== false, 'bulk form hidden paged input reflects clamped page 2');
assert_same(2, substr_count($html_p5, 'class="tablenav-pages"'), 'renders pagination controls in both .tablenav.top and .tablenav.bottom');
assert_true(strpos($html_p5, 'page=aisle-album&amp;tab=approved') !== false, 'pagination links preserve page and tab');
assert_true(strpos($html_p5, '&amp;paged=2') !== false, 'single-action links on page 2 include paged=2');

$html_p0 = render_page(array('tab' => 'approved', 'paged' => '0'));
assert_same(50, substr_count($html_p0, 'name="photo_ids[]"'), 'paged=0 clamps to page 1');
assert_true(strpos($html_p0, '<input type="hidden" name="paged" value="1">') !== false, 'paged=0 clamps hidden paged to 1');

$html_empty = render_page(array('tab' => 'pending', 'paged' => '3'));
assert_true(strpos($html_empty, 'Nothing is waiting for review.') !== false, 'empty tab with paged=3 shows empty state');
assert_same(1, $wpdb->total_queries, 'empty tab skips paginated item query (1 query total)');

$wpdb->reset_db();
$wpdb->seed_items(10, 'approved', 'photo', false);
$html_single = render_page(array('tab' => 'approved'));
assert_same(0, substr_count($html_single, 'class="tablenav-pages"'), 'single-page tab omits pagination controls');

echo "4. Markup parity, single shared preview nonce, video, missing file, and exposed rejected items\n";
$wpdb->reset_db();
$wpdb->seed_items(3, 'pending', 'photo', true, 2000);
$wpdb->seed_items(1, 'pending', 'video', true, 2100);
// Seed a row with missing attachment file.
$wpdb->pdo->exec("INSERT INTO wp_aisle_album_uploads (image_id, uploader_name, filename, file_type, date_uploaded, status) VALUES (2200, 'Missing', 'gone.jpg', 'photo', '2026-06-01 00:00:00', 'pending')");
$html_pending = render_page(array('tab' => 'pending'));
assert_same(1, $test_counters['wp_create_nonce']['aisle_album_preview'] ?? 0, 'preview nonce created once before loop for all private rows');
assert_true(strpos($html_pending, 'action=aisle_album_preview') !== false && strpos($html_pending, 'thumbnail=0') !== false && strpos($html_pending, 'thumbnail=1') !== false, 'private photo renders both full and thumbnail preview URLs');
assert_true(strpos($html_pending, 'class="wpu-video-preview"') !== false && strpos($html_pending, '<video src=') !== false, 'video renders video preview markup');
assert_true(strpos($html_pending, 'File missing') !== false, 'missing file renders fallback text');

// Rejected tab with an exposed file on disk.
$wpdb->reset_db();
$wpdb->seed_items(5, 'rejected', 'photo', true, 3000);
$wpdb->seed_items(1, 'rejected', 'photo', false, 3100); // Public path -> exposed if file exists on disk.
if (!is_dir($test_uploads_dir . '/2026/06')) {
    mkdir($test_uploads_dir . '/2026/06', 0777, true);
}
file_put_contents($test_uploads_dir . '/2026/06/item-3101.jpg', 'fake');
$html_rejected = render_page(array('tab' => 'rejected'));
assert_true($wpdb->total_queries <= 4, "rejected tab with exposed item uses <= 4 queries (got {$wpdb->total_queries})");
assert_true(strpos($html_rejected, 'action=reject') !== false, 'exposed rejected item renders Reject retry button');
unlink($test_uploads_dir . '/2026/06/item-3101.jpg');

echo "5. Single and bulk action redirects preserve paged\n";
function capture_redirect($fn) {
    try {
        $fn();
    } catch (Test_Redirect_Exception $e) {
        return $e->location;
    }
    return null;
}

$wpdb->reset_db();
$wpdb->seed_items(3, 'approved', 'photo', false, 4000);
$wpdb->seed_items(3, 'pending', 'photo', true, 4100);
$admin = new Aisle_Album_Admin();

// Single reject on Approved tab page 3 -> stays on approved&paged=3.
$_GET = array('page' => 'aisle-album', 'tab' => 'approved', 'action' => 'reject', 'photo_id' => '1', 'paged' => '3');
$loc = capture_redirect(array($admin, 'handle_single_action'));
assert_true(strpos($loc, 'tab=approved') !== false && strpos($loc, 'paged=3') !== false, "single reject on approved page 3 preserves tab and paged=3 ($loc)");

// Single approve on Pending tab page 3 -> moves to approved on page 1 (no paged).
$_GET = array('page' => 'aisle-album', 'tab' => 'pending', 'action' => 'approve', 'photo_id' => '4', 'paged' => '3');
$loc = capture_redirect(array($admin, 'handle_single_action'));
assert_true(strpos($loc, 'tab=approved') !== false && strpos($loc, 'paged=') === false, "single approve from pending page 3 redirects to approved page 1 ($loc)");

// Single reject on Pending tab page 3 -> moves to rejected on page 1 (no paged).
$_GET = array('page' => 'aisle-album', 'tab' => 'pending', 'action' => 'reject', 'photo_id' => '5', 'paged' => '3');
$loc = capture_redirect(array($admin, 'handle_single_action'));
assert_true(strpos($loc, 'tab=rejected') !== false && strpos($loc, 'paged=') === false, "single reject from pending page 3 redirects to rejected page 1 ($loc)");

// Failed single approve on Pending tab page 3 (missing photo_id) -> stays on pending&paged=3.
$_GET = array('page' => 'aisle-album', 'tab' => 'pending', 'action' => 'approve', 'photo_id' => '99999', 'paged' => '3');
$loc = capture_redirect(array($admin, 'handle_single_action'));
assert_true(strpos($loc, 'tab=pending') !== false && strpos($loc, 'paged=3') !== false, "failed single action on pending page 3 stays on pending&paged=3 ($loc)");

// Bulk action on page 3 -> preserves tab and paged=3.
$_GET  = array('page' => 'aisle-album');
$_POST = array('bulk_action' => 'delete', 'current_tab' => 'approved', 'paged' => '3', 'photo_ids' => array('2'));
$loc = capture_redirect(array($admin, 'handle_bulk_action'));
assert_true(strpos($loc, 'tab=approved') !== false && strpos($loc, 'paged=3') !== false, "bulk delete on approved page 3 preserves tab and paged=3 ($loc)");

// Bulk no_action and no_items preserve paged=3.
$_POST = array('bulk_action' => '-1', 'current_tab' => 'approved', 'paged' => '3', 'photo_ids' => array('2'));
$loc = capture_redirect(array($admin, 'handle_bulk_action'));
assert_true(strpos($loc, 'result=no_action') !== false && strpos($loc, 'paged=3') !== false, "bulk no_action preserves paged=3 ($loc)");

$_POST = array('bulk_action' => 'delete', 'current_tab' => 'approved', 'paged' => '3', 'photo_ids' => array());
$loc = capture_redirect(array($admin, 'handle_bulk_action'));
assert_true(strpos($loc, 'result=no_items') !== false && strpos($loc, 'paged=3') !== false, "bulk no_items preserves paged=3 ($loc)");

echo "6. Composite index in activator DDL and query plan\n";
$ref = new ReflectionMethod('Aisle_Album_Activator', 'create_table');
$ref->setAccessible(true);
$ref->invoke(null, 'aisle_album_uploads');
assert_true(strpos($test_counters['dbDelta_sql'], 'KEY status_date_id (status, date_uploaded, id)') !== false, 'create_table() defines KEY status_date_id (status, date_uploaded, id)');

$plan = $wpdb->pdo->query("EXPLAIN QUERY PLAN SELECT * FROM wp_aisle_album_uploads WHERE status = 'approved' ORDER BY date_uploaded DESC, id DESC LIMIT 50 OFFSET 0")->fetchAll(PDO::FETCH_ASSOC);
$plan_text = json_encode($plan);
assert_true(stripos($plan_text, 'status_date_id') !== false, "EXPLAIN QUERY PLAN uses status_date_id ($plan_text)");
assert_true(stripos($plan_text, 'TEMP B-TREE') === false, "EXPLAIN QUERY PLAN avoids temp B-tree sort ($plan_text)");

echo "\nResults: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
