<?php
/**
 * Minimal WordPress stub harness to render Aisle_Album_Form::render_block()
 * directly in automated Playwright tests without a full WordPress install.
 */

define('ABSPATH', __DIR__ . '/../../');
define('AISLE_ALBUM_URL', 'http://localhost/');
define('AISLE_ALBUM_DIR', __DIR__ . '/../../');
define('AISLE_ALBUM_VERSION', '1.5.0');
define('MB_IN_BYTES', 1024 * 1024);

function add_action($hook, $cb, $priority = 10) {}
function wp_register_style($handle, $src, $deps = array(), $ver = false) {}
function wp_register_script($handle, $src, $deps = array(), $ver = false, $in_footer = false) {}
function register_block_type($dir, $args = array()) {}
function wp_enqueue_style($handle) {}
function wp_enqueue_script($handle) {}
function wp_localize_script($handle, $name, $data) {}
function admin_url($path = '') { return '/wp-admin/' . ltrim($path, '/'); }
function get_option($name, $default = false) { return $default; }
function absint($value) { return abs((int) $value); }
function wp_max_upload_size() { return 50 * MB_IN_BYTES; }
function __($text, $domain = 'default') { return $text; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_html_e($text, $domain = 'default') { echo esc_html($text); }
function wp_kses_post($text) { return (string) $text; }
function safecss_filter_attr($css) { return (string) $css; }
function size_format($bytes) {
	if ($bytes >= MB_IN_BYTES) {
		return round($bytes / MB_IN_BYTES) . ' MB';
	}
	return $bytes . ' B';
}
function wp_nonce_field($action, $name, $referer = true, $echo = true) {
	$html = '<input type="hidden" name="' . esc_attr($name) . '" value="test-nonce">';
	if ($echo) {
		echo $html;
	}
	return $html;
}

class Aisle_Album_Media {
	public static function can_convert_heic() { return false; }
}

class Aisle_Album_Gallery {
	public static function sanitize_color($color) { return ''; }
	public static function get_wrapper_attributes($attrs) {
		$out = array();
		foreach ($attrs as $key => $val) {
			$out[] = esc_attr($key) . '="' . esc_attr($val) . '"';
		}
		return implode(' ', $out);
	}
}

require_once __DIR__ . '/../../includes/class-aisle-album-uploader.php';

$form = new Aisle_Album_Form();
echo $form->render_block(array());
