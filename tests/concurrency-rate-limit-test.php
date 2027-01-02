<?php
/**
 * Multi-process concurrency and edge-case verification for Aisle Album's
 * atomic rate-limit storage.
 *
 * Run with: php tests/concurrency-rate-limit-test.php
 *
 * @package Aisle_Album
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("This test script must be run from the command line.\n");
}

// ---------------------------------------------------------------------------
// Minimal WordPress test harness backed by a shared SQLite database (WAL)
// so parallel PHP processes contend on the exact same storage.
// ---------------------------------------------------------------------------

if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/aisle_album_wp_stub/');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
}

// Ensure stub wp-admin/includes/upgrade.php exists for dbDelta().
$upgrade_stub_dir  = ABSPATH . 'wp-admin/includes';
$upgrade_stub_file = $upgrade_stub_dir . '/upgrade.php';
if (!is_dir($upgrade_stub_dir)) {
    mkdir($upgrade_stub_dir, 0777, true);
}
if (!file_exists($upgrade_stub_file)) {
    file_put_contents($upgrade_stub_file, "<?php\n// Stub upgrade.php for CLI tests.\n");
}

class Aisle_Album_Test_Json_Response extends RuntimeException {
    public bool $success;
    public $data;

    public function __construct(bool $success, $data) {
        parent::__construct('wp_send_json');
        $this->success = $success;
        $this->data    = $data;
    }
}

class WP_Error {
    private array $errors = array();
    private array $error_data = array();

    public function __construct($code = '', $message = '', $data = '') {
        if ($code !== '') {
            $this->add($code, $message, $data);
        }
    }

    public function add($code, $message, $data = '') {
        $this->errors[$code][] = $message;
        if ($data !== '') {
            $this->error_data[$code] = $data;
        }
    }

    public function get_error_codes() {
        return array_keys($this->errors);
    }

    public function get_error_messages($code = '') {
        if ($code !== '') {
            return $this->errors[$code] ?? array();
        }
        $all = array();
        foreach ($this->errors as $messages) {
            foreach ($messages as $m) {
                $all[] = $m;
            }
        }
        return $all;
    }

    public function get_error_data($code = '') {
        return $this->error_data[$code] ?? null;
    }
}

class Aisle_Album_Test_WPDB {
    public string $prefix = 'wp_';
    private PDO $pdo;
    private bool $suppress_errors = false;

    public function __construct(string $db_path) {
        $this->pdo = new PDO('sqlite:' . $db_path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->pdo->exec('PRAGMA busy_timeout = 10000;');
        $this->pdo->exec('PRAGMA synchronous = NORMAL;');
    }

    public function get_charset_collate(): string {
        return '';
    }

    public function suppress_errors($suppress = true): bool {
        $prev                  = $this->suppress_errors;
        $this->suppress_errors = (bool) $suppress;
        return $prev;
    }

    public function prepare($query, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return (string) preg_replace_callback('/%[dsf]/', function ($match) use ($args, &$i) {
            $val = $args[$i++] ?? '';
            if ($match[0] === '%d') {
                return (string) (int) $val;
            }
            if ($match[0] === '%f') {
                return (string) (float) $val;
            }
            return $this->pdo->quote((string) $val);
        }, $query);
    }

    public function query($sql) {
        // Translate MySQL's INSERT IGNORE INTO to SQLite's INSERT OR IGNORE INTO.
        $sqlite_sql = preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', trim($sql));
        try {
            $stmt = $this->pdo->prepare($sqlite_sql);
            $stmt->execute();
            return $stmt->rowCount();
        } catch (Throwable $e) {
            return false;
        }
    }

    public function get_var($sql) {
        try {
            $stmt = $this->pdo->query($sql);
            $val  = $stmt ? $stmt->fetchColumn() : false;
            return $val === false ? null : (string) $val;
        } catch (Throwable $e) {
            return null;
        }
    }
}

// Global state used by WP function stubs.
$GLOBALS['aisle_album_test_filters']       = array();
$GLOBALS['aisle_album_test_options']       = array();
$GLOBALS['aisle_album_test_ext_cache']     = false;
$GLOBALS['aisle_album_test_cache_store']   = array();
$GLOBALS['aisle_album_test_cache_fail']    = false;

function add_action($hook, $callback, $priority = 10) {}
function add_filter($hook, $callback, $priority = 10) {
    $GLOBALS['aisle_album_test_filters'][$hook][] = $callback;
}
function apply_filters($hook, $value, ...$args) {
    foreach ($GLOBALS['aisle_album_test_filters'][$hook] ?? array() as $cb) {
        $value = $cb($value, ...$args);
    }
    return $value;
}
function __($text, $domain = 'default') {
    return $text;
}
function _n($single, $plural, $number, $domain = 'default') {
    return $number === 1 ? $single : $plural;
}
function is_wp_error($thing) {
    return $thing instanceof WP_Error;
}
function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}
function sanitize_text_field($str) {
    return trim(strip_tags((string) $str));
}
function wp_hash($data) {
    return hash_hmac('md5', (string) $data, 'aisle-album-test-salt');
}
function wp_rand($min = 0, $max = 0) {
    return random_int((int) $min, (int) $max);
}
function check_ajax_referer($action, $query_arg = false, $die = true) {
    return true;
}
function get_option($name, $default = false) {
    return $GLOBALS['aisle_album_test_options'][$name] ?? $default;
}
function delete_option($name) {
    unset($GLOBALS['aisle_album_test_options'][$name]);
}
function delete_transient($name) {}
function delete_post_meta_by_key($key) {}
function is_multisite() {
    return false;
}
function wp_check_password($password, $hash) {
    return password_verify($password, $hash);
}
function wp_send_json_error($data = null) {
    throw new Aisle_Album_Test_Json_Response(false, $data);
}
function wp_send_json_success($data = null) {
    throw new Aisle_Album_Test_Json_Response(true, $data);
}
function wp_using_ext_object_cache() {
    return (bool) $GLOBALS['aisle_album_test_ext_cache'];
}
function wp_cache_add($key, $data, $group = '', $expire = 0) {
    $k = $group . ':' . $key;
    if (array_key_exists($k, $GLOBALS['aisle_album_test_cache_store'])) {
        return false;
    }
    $GLOBALS['aisle_album_test_cache_store'][$k] = $data;
    return true;
}
function wp_cache_incr($key, $offset = 1, $group = '') {
    if (!empty($GLOBALS['aisle_album_test_cache_fail'])) {
        return false;
    }
    $k = $group . ':' . $key;
    if (!array_key_exists($k, $GLOBALS['aisle_album_test_cache_store'])) {
        return false;
    }
    $GLOBALS['aisle_album_test_cache_store'][$k] = (int) $GLOBALS['aisle_album_test_cache_store'][$k] + (int) $offset;
    return $GLOBALS['aisle_album_test_cache_store'][$k];
}
function wp_cache_decr($key, $offset = 1, $group = '') {
    $k = $group . ':' . $key;
    if (!array_key_exists($k, $GLOBALS['aisle_album_test_cache_store'])) {
        return false;
    }
    $GLOBALS['aisle_album_test_cache_store'][$k] = max(0, (int) $GLOBALS['aisle_album_test_cache_store'][$k] - (int) $offset);
    return $GLOBALS['aisle_album_test_cache_store'][$k];
}
function dbDelta($sql) {
    global $wpdb;
    // Convert MySQL CREATE TABLE syntax from dbDelta to SQLite.
    if (preg_match('/CREATE TABLE\s+(\S+)/i', $sql, $m)) {
        $table = $m[1];
        if (strpos($table, 'aisle_album_rate_limits') !== false) {
            $wpdb->query("CREATE TABLE IF NOT EXISTS {$table} (
                bucket_key TEXT NOT NULL PRIMARY KEY,
                hits INTEGER NOT NULL DEFAULT 0,
                expires_at INTEGER NOT NULL
            )");
            $wpdb->query("CREATE INDEX IF NOT EXISTS idx_{$table}_expires_at ON {$table} (expires_at)");
        }
    }
    return array();
}

require_once dirname(__DIR__) . '/includes/class-aisle-album-activator.php';
require_once dirname(__DIR__) . '/includes/class-aisle-album-uploader.php';

/**
 * Invoke Aisle_Album_Form::handle_upload() and capture its JSON response.
 */
function run_handle_upload(): array {
    $form = new Aisle_Album_Form();
    try {
        $form->handle_upload();
    } catch (Aisle_Album_Test_Json_Response $resp) {
        return array('success' => $resp->success, 'data' => $resp->data);
    }
    throw new RuntimeException('handle_upload() did not emit a JSON response.');
}

// ---------------------------------------------------------------------------
// Worker mode: invoked by parent process via proc_open for true concurrency.
// ---------------------------------------------------------------------------
if (($argv[1] ?? '') === '--worker') {
    $payload = json_decode((string) ($argv[2] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    $GLOBALS['wpdb'] = new Aisle_Album_Test_WPDB($payload['db']);

    $_SERVER['REMOTE_ADDR'] = $payload['ip'];
    $_POST                  = $payload['post'];
    $_FILES                 = array();

    $GLOBALS['aisle_album_test_options']['aisle_album_settings'] = $payload['settings'];
    if (isset($payload['upload_limit'])) {
        $limit = (int) $payload['upload_limit'];
        add_filter('aisle_album_upload_rate_limit', static function () use ($limit) {
            return $limit;
        });
    }

    // Spin briefly until the shared start timestamp so all workers hit handle_upload() together.
    if (!empty($payload['start_at'])) {
        while (microtime(true) < (float) $payload['start_at']) {
            usleep(500);
        }
    }

    $result = run_handle_upload();
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Orchestrator mode: run all tests and assert results.
// ---------------------------------------------------------------------------

function assert_true(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

function launch_parallel_workers(array $payloads): array {
    $start_at = microtime(true) + 0.15;
    $procs    = array();
    $pipes    = array();

    foreach ($payloads as $i => $payload) {
        $payload['start_at'] = $start_at;
        $cmd = array(PHP_BINARY, __FILE__, '--worker', json_encode($payload, JSON_THROW_ON_ERROR));
        $desc = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $proc = proc_open($cmd, $desc, $p);
        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to spawn worker {$i}");
        }
        fclose($p[0]);
        $procs[$i] = $proc;
        $pipes[$i] = $p;
    }

    $results = array();
    foreach ($procs as $i => $proc) {
        $stdout = stream_get_contents($pipes[$i][1]);
        $stderr = stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException("Worker {$i} exited with {$code}: {$stderr} {$stdout}");
        }
        $results[$i] = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
    }
    return $results;
}

$db_path = tempnam(sys_get_temp_dir(), 'aisle_album_rl_') . '.sqlite';
$GLOBALS['wpdb'] = new Aisle_Album_Test_WPDB($db_path);
Aisle_Album_Activator::create_rate_limits_table();

$valid_code = 'WEDDING-2027';
$code_hash  = password_hash($valid_code, PASSWORD_BCRYPT, array('cost' => 10));

$settings_with_code = array(
    'access_code_enabled' => true,
    'access_code_hash'    => $code_hash,
);
$settings_no_code = array(
    'access_code_enabled' => false,
);

// ---------------------------------------------------------------------------
// Test 1: Access-code concurrency race (49 sequential wrong codes + 10 parallel)
// ---------------------------------------------------------------------------
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
$GLOBALS['aisle_album_test_options']['aisle_album_settings'] = $settings_with_code;
for ($i = 1; $i <= 49; $i++) {
    $_POST = array(Aisle_Album_Form::CODE_FIELD => 'wrong-seq-' . $i);
    $res   = run_handle_upload();
    if (($res['data']['message'] ?? '') !== 'That event access code is not correct.') {
        throw new RuntimeException("Sequential wrong attempt {$i} returned unexpected message: " . json_encode($res));
    }
}

$payloads = array();
for ($i = 0; $i < 10; $i++) {
    $payloads[] = array(
        'db'       => $db_path,
        'ip'       => '198.51.100.10',
        'post'     => array(Aisle_Album_Form::CODE_FIELD => 'test-wrong-code-' . $i),
        'settings' => $settings_with_code,
    );
}
$results = launch_parallel_workers($payloads);
$wrong_code_count = 0;
$locked_out_count = 0;
foreach ($results as $r) {
    $msg = $r['data']['message'] ?? '';
    if (strpos($msg, 'That event access code is not correct.') !== false) {
        $wrong_code_count++;
    } elseif (strpos($msg, 'Too many wrong access codes were entered.') !== false) {
        $locked_out_count++;
    }
}
assert_true(
    $wrong_code_count === 1 && $locked_out_count === 9,
    "Test 1 (Access-code race): {$wrong_code_count} reached wp_check_password (expected 1), {$locked_out_count} locked out (expected 9)"
);

// ---------------------------------------------------------------------------
// Test 2: Upload rate-limit concurrency race (limit=3, 10 parallel workers)
// ---------------------------------------------------------------------------
$payloads = array();
for ($i = 0; $i < 10; $i++) {
    $payloads[] = array(
        'db'           => $db_path,
        'ip'           => '198.51.100.20',
        'post'         => array(),
        'settings'     => $settings_no_code,
        'upload_limit' => 3,
    );
}
$results = launch_parallel_workers($payloads);
$passed_rate_limit = 0;
$blocked_rate_limit = 0;
foreach ($results as $r) {
    $msg = $r['data']['message'] ?? '';
    if (strpos($msg, 'Please provide your name.') !== false) {
        $passed_rate_limit++;
    } elseif (strpos($msg, 'Too many uploads from your connection.') !== false) {
        $blocked_rate_limit++;
    }
}
assert_true(
    $passed_rate_limit === 3 && $blocked_rate_limit === 7,
    "Test 2 (Upload rate-limit race): {$passed_rate_limit} passed check_rate_limit (expected 3), {$blocked_rate_limit} blocked (expected 7)"
);

// ---------------------------------------------------------------------------
// Test 3: Valid access code releases its reserved slot (does not penalize guests)
// ---------------------------------------------------------------------------
$_SERVER['REMOTE_ADDR'] = '198.51.100.30';
$GLOBALS['aisle_album_test_options']['aisle_album_settings'] = $settings_with_code;
for ($i = 1; $i <= 49; $i++) {
    $_POST = array(Aisle_Album_Form::CODE_FIELD => 'wrong-' . $i);
    run_handle_upload();
}
$valid_passes = 0;
for ($i = 1; $i <= 5; $i++) {
    $_POST = array(Aisle_Album_Form::CODE_FIELD => $valid_code);
    $res   = run_handle_upload();
    if (($res['data']['message'] ?? '') === 'Please provide your name.') {
        $valid_passes++;
    }
}
assert_true($valid_passes === 5, "Test 3a (Valid code does not consume attempt slot): {$valid_passes}/5 valid attempts passed");

$_POST = array(Aisle_Album_Form::CODE_FIELD => 'wrong-50');
$res50 = run_handle_upload();
$_POST = array(Aisle_Album_Form::CODE_FIELD => 'wrong-51');
$res51 = run_handle_upload();
assert_true(
    ($res50['data']['message'] ?? '') === 'That event access code is not correct.'
    && strpos($res51['data']['message'] ?? '', 'Too many wrong access codes were entered.') !== false,
    'Test 3b (50th wrong attempt checked, 51st locked out after valid attempts)'
);

// ---------------------------------------------------------------------------
// Test 4: Expired row rollover resets to 1; missing/invalid REMOTE_ADDR allowed
// ---------------------------------------------------------------------------
$ip_rollover = '198.51.100.40';
$period      = 10 * MINUTE_IN_SECONDS;
$window      = (int) floor(time() / $period);
$bucket_key  = hash('sha256', 'code|' . $period . '|' . wp_hash($ip_rollover . '|' . $window));
$GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare(
    "INSERT OR REPLACE INTO {$GLOBALS['wpdb']->prefix}aisle_album_rate_limits (bucket_key, hits, expires_at) VALUES (%s, %d, %d)",
    $bucket_key,
    50,
    time() - 5
));
$_SERVER['REMOTE_ADDR'] = $ip_rollover;
$_POST                  = array(Aisle_Album_Form::CODE_FIELD => 'wrong-after-expiry');
$res_exp                = run_handle_upload();
$hits_after             = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
    "SELECT hits FROM {$GLOBALS['wpdb']->prefix}aisle_album_rate_limits WHERE bucket_key = %s",
    $bucket_key
));
assert_true(
    ($res_exp['data']['message'] ?? '') === 'That event access code is not correct.' && $hits_after === 1,
    "Test 4a (Expired row rollover resets hits to 1): hits={$hits_after}"
);

unset($_SERVER['REMOTE_ADDR']);
$_POST   = array(Aisle_Album_Form::CODE_FIELD => $valid_code);
$res_no_ip = run_handle_upload();
$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
$res_bad_ip = run_handle_upload();
assert_true(
    ($res_no_ip['data']['message'] ?? '') === 'Please provide your name.'
    && ($res_bad_ip['data']['message'] ?? '') === 'Please provide your name.',
    'Test 4b (Missing or invalid REMOTE_ADDR handled consistently)'
);

// ---------------------------------------------------------------------------
// Test 5: External object cache path and DB fallback
// ---------------------------------------------------------------------------
$GLOBALS['aisle_album_test_ext_cache']   = true;
$GLOBALS['aisle_album_test_cache_store'] = array();
$GLOBALS['aisle_album_test_cache_fail']  = false;
$GLOBALS['aisle_album_test_filters']     = array();
add_filter('aisle_album_upload_rate_limit', static function () {
    return 2;
});
$GLOBALS['aisle_album_test_options']['aisle_album_settings'] = $settings_no_code;
$_SERVER['REMOTE_ADDR'] = '198.51.100.50';
$_POST                  = array();

$c1 = run_handle_upload();
$c2 = run_handle_upload();
$c3 = run_handle_upload();
assert_true(
    ($c1['data']['message'] ?? '') === 'Please provide your name.'
    && ($c2['data']['message'] ?? '') === 'Please provide your name.'
    && strpos($c3['data']['message'] ?? '', 'Too many uploads from your connection.') !== false,
    'Test 5a (External object cache enforces limit atomically)'
);

// Fallback to DB when wp_cache_incr returns false.
$GLOBALS['aisle_album_test_cache_fail'] = true;
$_SERVER['REMOTE_ADDR'] = '198.51.100.51';
$f1 = run_handle_upload();
$f2 = run_handle_upload();
$f3 = run_handle_upload();
assert_true(
    ($f1['data']['message'] ?? '') === 'Please provide your name.'
    && ($f2['data']['message'] ?? '') === 'Please provide your name.'
    && strpos($f3['data']['message'] ?? '', 'Too many uploads from your connection.') !== false,
    'Test 5b (Falls back to DB-atomic counter when wp_cache_incr fails)'
);
$GLOBALS['aisle_album_test_ext_cache']  = false;
$GLOBALS['aisle_album_test_cache_fail'] = false;

// ---------------------------------------------------------------------------
// Test 6: Lazy table creation & uninstall.php drops rate-limits table
// ---------------------------------------------------------------------------
$GLOBALS['wpdb']->query("DROP TABLE IF EXISTS {$GLOBALS['wpdb']->prefix}aisle_album_rate_limits");
// Reset the static check flag via Reflection to simulate a fresh PHP request.
$ref = new ReflectionProperty('Aisle_Album_Form', 'rate_limits_table_checked');
$ref->setAccessible(true);
$ref->setValue(null, false);

$_SERVER['REMOTE_ADDR'] = '198.51.100.60';
$l1 = run_handle_upload();
$l2 = run_handle_upload();
$l3 = run_handle_upload();
assert_true(
    ($l1['data']['message'] ?? '') === 'Please provide your name.'
    && ($l2['data']['message'] ?? '') === 'Please provide your name.'
    && strpos($l3['data']['message'] ?? '', 'Too many uploads from your connection.') !== false,
    'Test 6a (Lazy table creation recovers cleanly if table is missing)'
);

define('WP_UNINSTALL_PLUGIN', true);
require dirname(__DIR__) . '/uninstall.php';
$exists = $GLOBALS['wpdb']->get_var("SELECT name FROM sqlite_master WHERE type='table' AND name='{$GLOBALS['wpdb']->prefix}aisle_album_rate_limits'");
assert_true($exists === null, 'Test 6b (uninstall.php drops aisle_album_rate_limits table)');

@unlink($db_path);
@unlink($db_path . '-wal');
@unlink($db_path . '-shm');
echo "ALL TESTS PASSED!\n";
