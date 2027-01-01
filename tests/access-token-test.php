<?php
/**
 * Regression tests for HMAC-SHA256 access code token reuse in Aisle_Album_Form.
 *
 * Run with: php tests/access-token-test.php
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MB_IN_BYTES', 1024 * 1024);

// Minimal WordPress test stubs.
$GLOBALS['wpu_test_state'] = array(
    'blog_id'       => 1,
    'nonce_salt'    => 'test-nonce-salt-0123456789abcdef',
    'pw_checks'     => 0,
    'transients'    => array(),
    'filters'       => array(),
    'options'       => array(),
    'json_response' => null,
    'nonce_valid'   => true,
);

class WP_Error {
    private $errors = array();
    private $error_data = array();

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
        if ($code === '') {
            $all = array();
            foreach ($this->errors as $messages) {
                $all = array_merge($all, $messages);
            }
            return $all;
        }
        return $this->errors[$code] ?? array();
    }

    public function get_error_data($code = '') {
        return $this->error_data[$code] ?? null;
    }
}

class WPU_Json_Response_Sent extends Exception {}

function is_wp_error($thing) {
    return $thing instanceof WP_Error;
}

function add_action($hook, $callback, $priority = 10) {}
function register_shutdown_function_stub() {}

function apply_filters($tag, $value) {
    if (isset($GLOBALS['wpu_test_state']['filters'][$tag])) {
        return call_user_func($GLOBALS['wpu_test_state']['filters'][$tag], $value);
    }
    return $value;
}

function get_current_blog_id() {
    return (int) $GLOBALS['wpu_test_state']['blog_id'];
}

function wp_salt($scheme = 'auth') {
    return $GLOBALS['wpu_test_state']['nonce_salt'] . ':' . $scheme;
}

function wp_hash($data) {
    return hash_hmac('md5', $data, wp_salt('auth'));
}

function get_transient($key) {
    return $GLOBALS['wpu_test_state']['transients'][$key] ?? false;
}

function set_transient($key, $value, $expiration = 0) {
    $GLOBALS['wpu_test_state']['transients'][$key] = $value;
    return true;
}

function get_option($option, $default = false) {
    return $GLOBALS['wpu_test_state']['options'][$option] ?? $default;
}

function check_ajax_referer($action, $query_arg, $die = true) {
    return $GLOBALS['wpu_test_state']['nonce_valid'];
}

function wp_unslash($value) {
    return $value;
}

function sanitize_text_field($str) {
    return trim(preg_replace('/[\r\n\t]+/', ' ', (string) $str));
}

function __($text, $domain = 'default') {
    return $text;
}

function _n($single, $plural, $number, $domain = 'default') {
    return $number === 1 ? $single : $plural;
}

function wp_check_password($password, $hash) {
    $GLOBALS['wpu_test_state']['pw_checks']++;
    return password_verify($password, $hash);
}

function wp_send_json_success($data = null) {
    $GLOBALS['wpu_test_state']['json_response'] = array('success' => true, 'data' => $data);
    throw new WPU_Json_Response_Sent();
}

function wp_send_json_error($data = null) {
    $GLOBALS['wpu_test_state']['json_response'] = array('success' => false, 'data' => $data);
    throw new WPU_Json_Response_Sent();
}

require_once dirname(__DIR__) . '/includes/class-aisle-album-uploader.php';

$failures = 0;
$passes   = 0;

function assert_true($condition, string $message): void {
    global $failures, $passes;
    if ($condition) {
        $passes++;
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

function assert_same($expected, $actual, string $message): void {
    global $failures, $passes;
    if ($expected === $actual) {
        $passes++;
    } else {
        $failures++;
        fwrite(STDERR, sprintf(
            "FAIL: %s (expected %s, got %s)\n",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

$form = new Aisle_Album_Form();

$check_access_code = new ReflectionMethod($form, 'check_access_code');
$check_access_code->setAccessible(true);

$create_access_token = new ReflectionMethod($form, 'create_access_token');
$create_access_token->setAccessible(true);

$verify_access_token = new ReflectionMethod($form, 'verify_access_token');
$verify_access_token->setAccessible(true);

$verified_token_prop = new ReflectionProperty($form, 'verified_access_token');
$verified_token_prop->setAccessible(true);

$code = 'WEDDING2026';
$hash = password_hash($code, PASSWORD_BCRYPT, array('cost' => 10));
$settings = array(
    'access_code_enabled' => true,
    'access_code_hash'    => $hash,
);

// 1. First upload issues a valid token and runs wp_check_password() once.
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$verified_token_prop->setValue($form, '');
$err = $check_access_code->invoke($form, $code, $settings, '');
$issued_token = $verified_token_prop->getValue($form);
assert_same('', $err, 'First upload with valid code succeeds');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'First upload calls wp_check_password() once');
assert_true(is_string($issued_token) && $issued_token !== '', 'First upload issues a non-empty token');
assert_true($verify_access_token->invoke($form, $issued_token, $settings), 'Issued token passes verify_access_token()');

// 2. Multi-file batch reuses the token without running wp_check_password() again.
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$verified_token_prop->setValue($form, '');
$batch_token = '';
for ($i = 0; $i < 25; $i++) {
    $err = $check_access_code->invoke($form, $code, $settings, $batch_token);
    assert_same('', $err, "Batch file {$i} succeeds");
    if ($i === 0) {
        $batch_token = $verified_token_prop->getValue($form);
        assert_true($batch_token !== '', 'Batch file 0 issues token');
    }
}
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Regression: wp_check_password() must run at most once across a multi-file batch');

// 3. Expired token falls back to wp_check_password() and issues a fresh token.
$expired_ts = time() - 5;
$expired_payload = 'aisle_album_access|' . get_current_blog_id() . '|' . $expired_ts . '|' . $hash;
$expired_token = $expired_ts . '.' . hash_hmac('sha256', $expired_payload, wp_salt('nonce'));
assert_same(false, $verify_access_token->invoke($form, $expired_token, $settings), 'Expired token fails verify_access_token()');

$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$verified_token_prop->setValue($form, '');
$err = $check_access_code->invoke($form, $code, $settings, $expired_token);
$refreshed_token = $verified_token_prop->getValue($form);
assert_same('', $err, 'Expired token falls back to raw code and succeeds');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Expired token fallback calls wp_check_password() once');
assert_true($refreshed_token !== '' && $refreshed_token !== $expired_token, 'Expired token fallback issues a fresh token');
assert_true($verify_access_token->invoke($form, $refreshed_token, $settings), 'Refreshed token is valid');

// 4. Tampered and malformed tokens are rejected.
list($valid_exp, $valid_sig) = explode('.', $issued_token, 2);
$tampered_tokens = array(
    ($valid_exp + 60) . '.' . $valid_sig,                     // modified expiry
    $valid_exp . '.' . str_replace('a', 'b', $valid_sig) . '0', // modified signature
    $valid_exp . '.' . substr($valid_sig, 0, -1) . ($valid_sig[-1] === '0' ? '1' : '0'), // flipped last char
    'not-a-token',                                            // missing dot
    $valid_exp . '.',                                         // empty signature
    '.' . $valid_sig,                                         // empty expiry
    'abc.' . $valid_sig,                                      // non-numeric expiry
    $valid_exp . '.' . $valid_sig . '.extra',                 // extra dot
);
foreach ($tampered_tokens as $idx => $bad_token) {
    assert_same(false, $verify_access_token->invoke($form, $bad_token, $settings), "Tampered token #{$idx} is rejected");
}

$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$err = $check_access_code->invoke($form, 'WRONG_CODE', $settings, $tampered_tokens[0]);
assert_true($err !== '', 'Tampered token with wrong code is rejected');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Tampered token falls back to wp_check_password()');

// 5. Multisite blog isolation: token from blog 1 is invalid on blog 2.
$GLOBALS['wpu_test_state']['blog_id'] = 1;
$blog1_token = $create_access_token->invoke($form, $settings);
assert_true($verify_access_token->invoke($form, $blog1_token, $settings), 'Blog 1 token valid on blog 1');
$GLOBALS['wpu_test_state']['blog_id'] = 2;
assert_same(false, $verify_access_token->invoke($form, $blog1_token, $settings), 'Blog 1 token rejected on blog 2');
$GLOBALS['wpu_test_state']['blog_id'] = 1;

// 6. Immediate invalidation when access_code_hash changes (code rotation).
$rotated_hash = password_hash('NEWCODE2026', PASSWORD_BCRYPT, array('cost' => 10));
$rotated_settings = array(
    'access_code_enabled' => true,
    'access_code_hash'    => $rotated_hash,
);
assert_same(false, $verify_access_token->invoke($form, $issued_token, $rotated_settings), 'Old token rejected immediately after access_code_hash rotation');
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$err = $check_access_code->invoke($form, $code, $rotated_settings, $issued_token);
assert_true($err !== '', 'Old code + old token rejected after code rotation');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Code rotation triggers fallback wp_check_password()');

// 7. Immediate invalidation when access_code_enabled is turned off.
$disabled_settings = array(
    'access_code_enabled' => false,
    'access_code_hash'    => $hash,
);
assert_same(false, $verify_access_token->invoke($form, $issued_token, $disabled_settings), 'Token rejected by verify_access_token() when access_code_enabled is false');
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$verified_token_prop->setValue($form, '');
$err = $check_access_code->invoke($form, '', $disabled_settings, $issued_token);
assert_same('', $err, 'Uploads proceed when access_code_enabled is false');
assert_same(0, $GLOBALS['wpu_test_state']['pw_checks'], 'No wp_check_password() when access_code_enabled is false');
assert_same('', $verified_token_prop->getValue($form), 'No token issued when access_code_enabled is false');

// 8. aisle_album_access_token_ttl filter controls token lifetime.
$GLOBALS['wpu_test_state']['filters']['aisle_album_access_token_ttl'] = function () {
    return 0;
};
assert_same('', $create_access_token->invoke($form, $settings), 'TTL <= 0 disables token issuance');
$GLOBALS['wpu_test_state']['filters']['aisle_album_access_token_ttl'] = function () {
    return 60;
};
$short_token = $create_access_token->invoke($form, $settings);
$short_exp = (int) explode('.', $short_token, 2)[0];
assert_true($short_exp >= time() + 55 && $short_exp <= time() + 65, 'TTL filter sets expected expiry');
unset($GLOBALS['wpu_test_state']['filters']['aisle_album_access_token_ttl']);

// 9. handle_upload() response payloads: non-stop error includes access_token; stop error omits it.
$GLOBALS['wpu_test_state']['options']['aisle_album_settings'] = $settings;
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_FILES = array();

// 9a. Valid code, no files -> non-stop error ('no_files') MUST include access_token.
$_POST = array(
    Aisle_Album_Form::NONCE_FIELD => 'valid',
    Aisle_Album_Form::CODE_FIELD  => $code,
    'uploader_name'               => 'Alice',
);
$GLOBALS['wpu_test_state']['json_response'] = null;
try {
    $form->handle_upload();
} catch (WPU_Json_Response_Sent $e) {
    // Expected.
}
$resp = $GLOBALS['wpu_test_state']['json_response'];
assert_same(false, $resp['success'], 'Missing files returns JSON error');
assert_same(false, $resp['data']['stop'], 'Missing files error is non-stop');
assert_true(!empty($resp['data']['access_token']), 'Non-stop error after valid access code includes access_token');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'First handle_upload() runs wp_check_password() once');

// 9b. Second request reuses access_token from 9a without calling wp_check_password() again.
$_POST[Aisle_Album_Form::CODE_TOKEN_FIELD] = $resp['data']['access_token'];
$GLOBALS['wpu_test_state']['json_response'] = null;
try {
    $form->handle_upload();
} catch (WPU_Json_Response_Sent $e) {
    // Expected.
}
$resp2 = $GLOBALS['wpu_test_state']['json_response'];
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Second handle_upload() with valid token skips wp_check_password()');
assert_same($resp['data']['access_token'], $resp2['data']['access_token'], 'Second non-stop response preserves access_token');

// 9c. Stop error (wrong access code) omits access_token.
$_POST = array(
    Aisle_Album_Form::NONCE_FIELD => 'valid',
    Aisle_Album_Form::CODE_FIELD  => 'WRONG',
    'uploader_name'               => 'Alice',
);
$GLOBALS['wpu_test_state']['json_response'] = null;
try {
    $form->handle_upload();
} catch (WPU_Json_Response_Sent $e) {
    // Expected.
}
$resp3 = $GLOBALS['wpu_test_state']['json_response'];
assert_same(false, $resp3['success'], 'Wrong access code returns JSON error');
assert_same(true, $resp3['data']['stop'], 'Wrong access code error sets stop=true');
assert_true(!isset($resp3['data']['access_token']), 'Stop error omits access_token');

// 10. Backward compatibility: request without CODE_TOKEN_FIELD succeeds via wp_check_password().
$GLOBALS['wpu_test_state']['pw_checks'] = 0;
$err = $check_access_code->invoke($form, $code, $settings);
assert_same('', $err, 'Direct call without token argument succeeds');
assert_same(1, $GLOBALS['wpu_test_state']['pw_checks'], 'Direct call without token runs wp_check_password()');

printf("Passed: %d, Failed: %d\n", $passes, $failures);
exit($failures > 0 ? 1 : 0);
