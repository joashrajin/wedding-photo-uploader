<?php
/**
 * Plugin Name: Wedding Photo Uploader
 * Plugin URI: https://github.com/joashrajin/wedding-photo-uploader
 * Description: A WordPress plugin that allows wedding guests to upload their photos and videos. Features include photo/video moderation, gallery display with filtering, and email notifications.
 * Version: 1.3.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Joash Rajin
 * Author URI: https://joashrajin.com
 * License: GPL-2.0+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain: wedding-photo-uploader
 * Domain Path: /languages
 *
 * This plugin allows wedding guests to upload their photos and videos, which can be moderated
 * by the admin before being displayed in a beautiful gallery. Features include:
 * - Photo and video upload with size and type restrictions
 * - Admin moderation interface for both photos and videos
 * - Gallery filtering options (photos, videos, or both)
 * - Gallery sorting options (date, name, filename)
 * - Email notification to the site admin when new media is uploaded for review
 * - Lightbox gallery display for photos
 * - Mobile-responsive design
 * - HEIF/HEIC support
 * - Real-time upload progress tracking
 */

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

// Plugin version
define('WPU_VERSION', '1.3.0');

// Plugin directory path and URL
define('WPU_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WPU_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * The code that runs during plugin activation.
 */
function activate_wedding_photo_uploader() {
    require_once WPU_PLUGIN_DIR . 'includes/class-wpu-activator.php';
    WPU_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 */
function deactivate_wedding_photo_uploader() {
    require_once WPU_PLUGIN_DIR . 'includes/class-wpu-deactivator.php';
    WPU_Deactivator::deactivate();
}

register_activation_hook(__FILE__, 'activate_wedding_photo_uploader');
register_deactivation_hook(__FILE__, 'deactivate_wedding_photo_uploader');

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-loader.php';
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-i18n.php';
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-admin.php';
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-gallery.php';
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-security.php';
require_once WPU_PLUGIN_DIR . 'includes/class-wpu-uploader.php';

/**
 * Begins execution of the plugin.
 */
function run_wedding_photo_uploader() {
    $plugin = new WPU_Loader();
    $plugin->run();
}

run_wedding_photo_uploader();

// Check requirements
require_once WPU_PLUGIN_DIR . 'includes/requirements.php';
if (!wpu_check_requirements()) {
    return;
}

// Note: this plugin intentionally does NOT override server PHP limits
// (upload_max_filesize, post_max_size, memory_limit, max_execution_time) at
// runtime. Those are environment concerns; overriding them via ini_set() is
// disallowed by the WordPress.org plugin guidelines (and two of the directives
// cannot be changed at runtime anyway). Configure them at the server/host level
// if large uploads require higher limits.

/**
 * Client IP for rate limits and quotas (REMOTE_ADDR only; filterable).
 *
 * @return string
 */
function wpu_get_client_ip() {
    if (empty($_SERVER['REMOTE_ADDR'])) {
        return '';
    }
    $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
    $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    return apply_filters('wpu_client_ip', $ip);
}

/**
 * Whether the uploader may accept more files (per IP, per name, and per request batch).
 *
 * @param string $uploader_name Guest name.
 * @param string $uploader_ip   Client IP.
 * @param int    $files_count   Files in this request.
 * @return bool
 */
function wpu_check_uploader_limit($uploader_name, $uploader_ip = '', $files_count = 1) {
    global $wpdb;
    $settings = get_option('wpu_settings', array());
    $max_files = (is_array($settings) && isset($settings['max_files']))
        ? absint($settings['max_files'])
        : 200;
    if ($max_files < 1) {
        $max_files = 200;
    }
    $files_count = max(1, absint($files_count));
    $table_name = $wpdb->prefix . 'wedding_photos';

    $name_count = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table_name WHERE uploader_name = %s",
        $uploader_name
    ));
    if (($name_count + $files_count) > $max_files) {
        return false;
    }

    if (!empty($uploader_ip)) {
        $ip_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE uploader_ip = %s",
            $uploader_ip
        ));
        $ip_cap = (int) apply_filters('wpu_max_files_per_ip', $max_files, $uploader_ip);
        if ($ip_cap > 0 && ($ip_count + $files_count) > $ip_cap) {
            return false;
        }

        $pair_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE uploader_ip = %s AND uploader_name = %s",
            $uploader_ip,
            $uploader_name
        ));
        if (($pair_count + $files_count) > $max_files) {
            return false;
        }
    }

    if (!empty($settings['global_max_uploads']) && absint($settings['global_max_uploads']) > 0) {
        $global_cap = absint($settings['global_max_uploads']);
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table_name");
        if (($total + $files_count) > $global_cap) {
            return false;
        }
    }

    return true;
}

/**
 * Verify optional event access code (stored as password hash).
 *
 * @param string $submitted Code from guest form.
 * @return bool
 */
function wpu_verify_event_access_code($submitted) {
    $settings = get_option('wpu_settings', array());
    if (empty($settings['access_code_enabled']) || empty($settings['access_code_hash'])) {
        return true;
    }
    if ('' === (string) $submitted) {
        return false;
    }
    return wp_check_password($submitted, $settings['access_code_hash']);
}

// Allow the media types this plugin supports. Merge into WordPress's existing
// allowed types rather than replacing the whole map, so the plugin does not
// silently disable other upload types (e.g. PDF) site-wide.
if (!function_exists('wpu_upload_mimes')) {
    function wpu_upload_mimes($mimes) {
        $wpu_mimes = array(
            'jpg|jpeg'     => 'image/jpeg',
            'png'          => 'image/png',
            'gif'          => 'image/gif',
            'webp'         => 'image/webp',
            'heif|heic'    => 'image/heif',
            'mp4'          => 'video/mp4',
            'mov'          => 'video/quicktime',
            'avi'          => 'video/x-msvideo',
            'mkv'          => 'video/x-matroska',
            'webm'         => 'video/webm',
        );
        return array_merge((array) $mimes, $wpu_mimes);
    }
    add_filter('upload_mimes', 'wpu_upload_mimes', 10, 1);
}