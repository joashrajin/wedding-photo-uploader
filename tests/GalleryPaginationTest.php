<?php
/**
 * Unit and regression tests for SQL gallery filtering, sorting, pagination,
 * composite indexes, and AJAX page responses.
 *
 * Run with: php tests/GalleryPaginationTest.php
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/fixtures/');
}
if (!defined('AISLE_ALBUM_VERSION')) {
    define('AISLE_ALBUM_VERSION', '1.5.0');
}
if (!defined('AISLE_ALBUM_DIR')) {
    define('AISLE_ALBUM_DIR', dirname(__DIR__) . '/');
}
if (!defined('AISLE_ALBUM_URL')) {
    define('AISLE_ALBUM_URL', 'https://example.test/wp-content/plugins/aisle-album/');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}

// Create minimal fixture files required by Aisle_Album_Activator::install() / create_table().
$fixture_wp_admin = ABSPATH . 'wp-admin/includes';
if (!is_dir($fixture_wp_admin)) {
    mkdir($fixture_wp_admin, 0777, true);
}
if (!file_exists($fixture_wp_admin . '/upgrade.php')) {
    file_put_contents($fixture_wp_admin . '/upgrade.php', "<?php\n");
}
if (!file_exists($fixture_wp_admin . '/class-wp-upgrader.php')) {
    file_put_contents(
        $fixture_wp_admin . '/class-wp-upgrader.php',
        "<?php\nif (!class_exists('WP_Upgrader')) {\n    class WP_Upgrader {\n        public static function create_lock(\$name, \$release = 3600) { return true; }\n        public static function release_lock(\$name) { return true; }\n    }\n}\n"
    );
}

// Test spies & state.
$wpu_test_actions      = array();
$wpu_test_localized    = array();
$wpu_test_primed_ids   = array();
$wpu_test_post_meta    = array();
$wpu_test_deleted_ids  = array();
$wpu_test_options      = array('date_format' => 'Y-m-d', 'admin_email' => 'admin@example.test');
$wpu_test_transients   = array();
$wpu_test_dbdelta_sql  = array();
$wpu_test_json_payload = null;

function add_action($hook, $callback, $priority = 10, $args = 1) {
    global $wpu_test_actions;
    $wpu_test_actions[$hook][] = $callback;
}
function add_filter($hook, $callback, $priority = 10, $args = 1) {}
function remove_filter($hook, $callback, $priority = 10) {}
function wp_register_style($handle, $src = '', $deps = array(), $ver = false) {}
function wp_register_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false) {}
function register_block_type($dir, $args = array()) {}
function wp_enqueue_style($handle) {}
function wp_enqueue_script($handle) {}
function wp_localize_script($handle, $object_name, $l10n) {
    global $wpu_test_localized;
    $wpu_test_localized[$object_name] = $l10n;
}
function admin_url($path = '') {
    return 'https://example.test/wp-admin/' . ltrim($path, '/');
}
function get_intermediate_image_sizes() {
    return array('thumbnail', 'medium', 'large');
}
function get_block_wrapper_attributes($extra = array()) {
    $parts = array();
    foreach ($extra as $key => $value) {
        $parts[] = sprintf('%s="%s"', $key, esc_attr((string) $value));
    }
    return implode(' ', $parts);
}
function add_query_arg($key, $value, $url = 'https://example.test/gallery/') {
    $sep = strpos($url, '?') === false ? '?' : '&';
    return $url . $sep . rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
}
function wp_list_pluck($list, $field) {
    $out = array();
    foreach ($list as $item) {
        $out[] = is_object($item) ? $item->$field : $item[$field];
    }
    return $out;
}
function _prime_post_caches($ids, $update_term_cache = true, $update_meta_cache = true) {
    global $wpu_test_primed_ids;
    $wpu_test_primed_ids[] = $ids;
}
function get_post($post_id = null) {
    global $wpu_test_deleted_ids;
    if (in_array((int) $post_id, $wpu_test_deleted_ids, true)) {
        return null;
    }
    return (object) array('ID' => (int) $post_id);
}
function get_post_meta($post_id, $key = '', $single = false) {
    global $wpu_test_post_meta;
    return $wpu_test_post_meta[$post_id][$key] ?? ($single ? '' : array());
}
function wp_get_attachment_image_src($attachment_id, $size = 'thumbnail') {
    return array("https://example.test/uploads/img-{$attachment_id}-{$size}.jpg", 800, 600);
}
function wp_get_attachment_url($attachment_id) {
    return "https://example.test/uploads/vid-{$attachment_id}.mp4";
}
function esc_html($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function esc_html__($text, $domain = 'default') {
    return esc_html($text);
}
function esc_html_e($text, $domain = 'default') {
    echo esc_html($text);
}
function esc_attr($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function esc_url($url) {
    return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8');
}
function __($text, $domain = 'default') {
    return (string) $text;
}
function absint($maybeint) {
    return abs((int) $maybeint);
}
function sanitize_key($key) {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}
function sanitize_text_field($str) {
    return trim(strip_tags((string) $str));
}
function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}
function mysql2date($format, $date) {
    return substr((string) $date, 0, 10);
}
function get_option($option, $default = false) {
    global $wpu_test_options;
    return array_key_exists($option, $wpu_test_options) ? $wpu_test_options[$option] : $default;
}
function update_option($option, $value) {
    global $wpu_test_options;
    $wpu_test_options[$option] = $value;
    return true;
}
function add_option($option, $value) {
    global $wpu_test_options;
    if (!array_key_exists($option, $wpu_test_options)) {
        $wpu_test_options[$option] = $value;
    }
    return true;
}
function delete_option($option) {
    global $wpu_test_options;
    unset($wpu_test_options[$option]);
    return true;
}
function get_transient($transient) {
    global $wpu_test_transients;
    return $wpu_test_transients[$transient] ?? false;
}
function set_transient($transient, $value, $expiration = 0) {
    global $wpu_test_transients;
    $wpu_test_transients[$transient] = $value;
    return true;
}
function delete_transient($transient) {
    global $wpu_test_transients;
    unset($wpu_test_transients[$transient]);
    return true;
}
function is_multisite() {
    return false;
}
function dbDelta($queries) {
    global $wpu_test_dbdelta_sql;
    $wpu_test_dbdelta_sql[] = (string) $queries;
    return array();
}
function wp_send_json_success($data = null) {
    global $wpu_test_json_payload;
    $wpu_test_json_payload = array('success' => true, 'data' => $data);
}

class Aisle_Album_Media {
    const UNAPPROVED = '_aisle_album_unapproved';
    public static function protect_private_dir() {}
}

/**
 * Minimal $wpdb test double backed by in-memory SQLite.
 */
class Test_WPDB {
    public $prefix = 'wp_';
    public $queries = array();
    private $pdo;

    public function __construct() {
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
            CREATE INDEX status_type_date_id ON wp_aisle_album_uploads (status, file_type, date_uploaded, id);
        ");
    }

    public function get_charset_collate() {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    public function esc_like($text) {
        return $text;
    }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback('/%(s|d)/', function ($matches) use ($args, &$index) {
            $value = $args[$index++];
            if ($matches[1] === 'd') {
                return (string) (int) $value;
            }
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }

    public function get_results($sql) {
        $this->queries[] = $sql;
        $stmt = $this->pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function get_var($sql) {
        $this->queries[] = $sql;
        if (stripos($sql, 'SHOW TABLES LIKE') === 0) {
            return null;
        }
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function seed(array $rows) {
        $stmt = $this->pdo->prepare("
            INSERT INTO wp_aisle_album_uploads (id, image_id, uploader_name, filename, file_type, date_uploaded, status)
            VALUES (:id, :image_id, :uploader_name, :filename, :file_type, :date_uploaded, :status)
        ");
        foreach ($rows as $row) {
            $stmt->execute($row);
        }
    }
}

require_once dirname(__DIR__) . '/includes/class-aisle-album-gallery.php';
require_once dirname(__DIR__) . '/includes/class-aisle-album-activator.php';

function assert_true($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function assert_same($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
}

// Seed 60 rows: 35 approved photos, 15 approved videos, 10 pending photos.
$wpdb = new Test_WPDB();
$rows = array();
for ($i = 1; $i <= 60; $i++) {
    $is_pending = $i > 50;
    $is_video   = !$is_pending && ($i > 35);
    $rows[] = array(
        ':id'            => $i,
        ':image_id'      => 1000 + $i,
        ':uploader_name' => sprintf('Guest %02d', 61 - $i),
        ':filename'      => sprintf('media_%03d.%s', $i, $is_video ? 'mp4' : 'jpg'),
        ':file_type'     => $is_video ? 'video' : 'photo',
        ':date_uploaded' => sprintf('2026-06-%02d 12:%02d:00', 1 + (int) (($i - 1) / 2), ($i * 7) % 60),
        ':status'        => $is_pending ? 'pending' : 'approved',
    );
}
$wpdb->seed($rows);

$gallery = new Aisle_Album_Gallery();

// 1. Regression test: get_items('photo', 'date_desc', 24, 0) executes prepared SQL with file_type, ORDER BY, LIMIT 25 OFFSET 0.
$wpdb->queries       = array();
$wpu_test_primed_ids = array();
$res                 = $gallery->get_items('photo', 'date_desc', 24, 0);
$sql                 = preg_replace('/\s+/', ' ', trim($wpdb->queries[0] ?? ''));

assert_true(strpos($sql, "WHERE status = 'approved' AND file_type = 'photo'") !== false, "Expected SQL file_type filter, got: {$sql}");
assert_true(strpos($sql, 'ORDER BY date_uploaded DESC, id DESC') !== false, "Expected SQL ORDER BY date_uploaded DESC, id DESC, got: {$sql}");
assert_true(strpos($sql, 'LIMIT 25 OFFSET 0') !== false, "Expected SQL LIMIT 25 OFFSET 0, got: {$sql}");
assert_same(24, count($res['items']), 'Expected 24 bounded items on page 1');
assert_same(true, $res['has_more'], 'Expected has_more=true when 35 approved photos exist');
assert_same(24, count($wpu_test_primed_ids[0] ?? array()), 'Expected _prime_post_caches() to be bounded to 24 image IDs');
foreach ($res['items'] as $item) {
    assert_same('photo', $item->file_type, 'Every returned item must be a photo');
}

// 2. Second page of photos (11 remaining) should have has_more = false.
$wpdb->queries = array();
$res_p2        = $gallery->get_items('photo', 'date_desc', 24, 24);
$sql_p2        = preg_replace('/\s+/', ' ', trim($wpdb->queries[0] ?? ''));
assert_true(strpos($sql_p2, 'LIMIT 25 OFFSET 24') !== false, "Expected LIMIT 25 OFFSET 24, got: {$sql_p2}");
assert_same(11, count($res_p2['items']), 'Expected 11 remaining photos on page 2');
assert_same(false, $res_p2['has_more'], 'Expected has_more=false on final page');

// 3. 'both' omits file_type filter; all 6 allowlisted sort options work; invalid inputs fall back safely.
$sort_expectations = array(
    'date_desc'     => 'ORDER BY date_uploaded DESC, id DESC',
    'date_asc'      => 'ORDER BY date_uploaded ASC, id ASC',
    'name_asc'      => 'ORDER BY uploader_name ASC, id ASC',
    'name_desc'     => 'ORDER BY uploader_name DESC, id DESC',
    'filename_asc'  => 'ORDER BY filename ASC, id ASC',
    'filename_desc' => 'ORDER BY filename DESC, id DESC',
);
foreach ($sort_expectations as $sort_key => $expected_clause) {
    $wpdb->queries = array();
    $gallery->get_items('both', $sort_key, 10, 0);
    $q = preg_replace('/\s+/', ' ', trim($wpdb->queries[0] ?? ''));
    assert_true(strpos($q, "WHERE status = 'approved'") !== false, "Missing status filter for {$sort_key}");
    assert_true(strpos($q, 'file_type =') === false, "Unexpected file_type filter for both/{$sort_key}");
    assert_true(strpos($q, $expected_clause) !== false, "Expected {$expected_clause}, got: {$q}");
}

$wpdb->queries = array();
$gallery->get_items("photo' OR '1'='1", 'date_uploaded DESC; DROP TABLE wp_aisle_album_uploads;--', 10, -5);
$injected_q = preg_replace('/\s+/', ' ', trim($wpdb->queries[0] ?? ''));
assert_true(strpos($injected_q, 'file_type =') === false, 'Invalid file_type must fall back to both');
assert_true(strpos($injected_q, 'ORDER BY date_uploaded DESC, id DESC') !== false, 'Invalid sort_by must fall back to date_desc');
assert_true(strpos($injected_q, 'LIMIT 11 OFFSET 0') !== false, 'Negative offset must clamp to 0');

// 4. In-flight unapproved post meta and deleted attachments are still filtered out.
$first_image_id = (int) $res['items'][0]->image_id;
$wpu_test_post_meta[$first_image_id][Aisle_Album_Media::UNAPPROVED] = 1;
$res_filtered = $gallery->get_items('photo', 'date_desc', 24, 0);
assert_same(23, count($res_filtered['items']), 'In-flight unapproved item should be excluded');
unset($wpu_test_post_meta[$first_image_id]);

$wpu_test_deleted_ids = array($first_image_id);
$res_deleted = $gallery->get_items('photo', 'date_desc', 24, 0);
assert_same(23, count($res_deleted['items']), 'Deleted attachment should be excluded');
$wpu_test_deleted_ids = array();

// 5. Activator::maybe_upgrade() adds composite indexes via dbDelta().
$wpu_test_options['aisle_album_version'] = '1.4.0';
$wpu_test_dbdelta_sql                    = array();
Aisle_Album_Activator::maybe_upgrade();
$ddl = $wpu_test_dbdelta_sql[0] ?? '';
assert_true(strpos($ddl, 'CREATE TABLE wp_aisle_album_uploads') !== false, 'dbDelta must target wp_aisle_album_uploads');
assert_true(strpos($ddl, 'KEY status_date_id (status, date_uploaded, id)') !== false, 'dbDelta must define status_date_id composite index');
assert_true(strpos($ddl, 'KEY status_type_date_id (status, file_type, date_uploaded, id)') !== false, 'dbDelta must define status_type_date_id composite index');

// 6. AJAX hooks registered & get_page_response() returns escaped HTML and has_more.
assert_true(!empty($wpu_test_actions['wp_ajax_aisle_album_gallery_page']), 'Logged-in AJAX action must be registered');
assert_true(!empty($wpu_test_actions['wp_ajax_nopriv_aisle_album_gallery_page']), 'Public nopriv AJAX action must be registered');

$wpdb->seed(array(array(
    ':id'            => 99,
    ':image_id'      => 1099,
    ':uploader_name' => '<script>alert("xss")</script>',
    ':filename'      => 'xss.jpg',
    ':file_type'     => 'photo',
    ':date_uploaded' => '2026-12-31 23:59:59',
    ':status'        => 'approved',
)));
$ajax_res = $gallery->get_page_response(array(
    'page'               => 1,
    'per_page'           => 5,
    'filter_type'        => 'photo',
    'sort_by'            => 'date_desc',
    'image_size'         => 'medium',
    'show_uploader_info' => '1',
));
assert_same(true, $ajax_res['has_more'], 'AJAX page 1 should report has_more=true');
assert_same(5, $ajax_res['count'], 'AJAX page 1 should return 5 items');
assert_true(strpos($ajax_res['html'], '<script>') === false, 'Uploader name must be escaped in AJAX HTML');
assert_true(strpos($ajax_res['html'], '&lt;script&gt;') !== false, 'Escaped uploader name should appear in AJAX HTML');

// 7. render_block() outputs no-JS fallback link and respects aisle_page query param.
$_GET = array();
$html_p1 = $gallery->render_block(array('perPage' => 10, 'filterType' => 'both', 'sortBy' => 'date_desc'));
assert_true(strpos($html_p1, 'aisle_page=2') !== false, 'Page 1 must render aisle_page=2 no-JS fallback link');
assert_true(strpos($html_p1, 'data-per-page="10"') !== false, 'Container must expose data-per-page');
assert_true(strpos($html_p1, 'data-has-more="1"') !== false, 'Container must expose data-has-more="1"');
assert_true(strpos($html_p1, 'class="gallery-filters"') !== false, 'Filter buttons must render when both media types exist across pages');
assert_same(10, substr_count($html_p1, 'class="gallery-item '), 'Page 1 must render exactly 10 gallery items');

$_GET = array('aisle_page' => '2');
$wpdb->queries = array();
$html_p2 = $gallery->render_block(array('perPage' => 10, 'filterType' => 'both', 'sortBy' => 'date_desc'));
$sql_block_p2 = preg_replace('/\s+/', ' ', trim($wpdb->queries[0] ?? ''));
assert_true(strpos($sql_block_p2, 'LIMIT 11 OFFSET 10') !== false, "Page 2 render_block must query LIMIT 11 OFFSET 10, got: {$sql_block_p2}");
assert_true(strpos($html_p2, 'aisle_page=3') !== false, 'Page 2 must render aisle_page=3 no-JS fallback link');

// Clean up temporary fixture directory.
@unlink($fixture_wp_admin . '/upgrade.php');
@unlink($fixture_wp_admin . '/class-wp-upgrader.php');
@rmdir($fixture_wp_admin);
@rmdir(ABSPATH . 'wp-admin');
@rmdir(ABSPATH);

echo "ALL GALLERY PAGINATION TESTS PASSED!\n";
