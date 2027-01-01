<?php
/**
 * Plugin Name: Aisle Album – Wedding Guest Photo Uploads
 * Plugin URI: https://github.com/joashrajin/wedding-photo-uploader
 * Description: Lets wedding guests upload their photos and videos. Features include photo/video moderation, gallery display with filtering, and email notifications.
 * Version: 1.5.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Joash Rajin
 * Author URI: https://joash.blog
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: aisle-album
 *
 * This plugin allows wedding guests to upload their photos and videos, which can be moderated
 * by the admin before being displayed in a beautiful gallery. Features include:
 * - Photo and video upload with size and type restrictions
 * - Admin moderation interface for both photos and videos
 * - Gallery filtering options (photos, videos, or both)
 * - Gallery sorting options (date, name, filename)
 * - Email notification to the site admin when new media is uploaded for review
 * - Removal of location and other camera data from photos
 * - Optional event access code
 * - Lightbox gallery display for photos
 * - Mobile-responsive design
 * - HEIF/HEIC support
 * - Real-time upload progress tracking
 */

// If this file is called directly, abort.
if (!defined('ABSPATH')) {
    exit;
}

define('AISLE_ALBUM_VERSION', '1.5.0');
define('AISLE_ALBUM_DIR', plugin_dir_path(__FILE__));
define('AISLE_ALBUM_URL', plugin_dir_url(__FILE__));

require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-metadata.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-media.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-activator.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-admin.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-gallery.php';
require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-uploader.php';

register_activation_hook(__FILE__, array('Aisle_Album_Activator', 'activate'));

/**
 * Tell admins when the server cannot create the thumbnails the gallery needs.
 * (WordPress itself enforces the minimum WordPress and PHP versions above.)
 */
function aisle_album_requirements_notice() {
    if (extension_loaded('gd') || extension_loaded('imagick') || !current_user_can('manage_options')) {
        return;
    }
    printf(
        '<div class="notice notice-error"><p>%s</p></div>',
        esc_html__('Aisle Album needs the PHP GD or Imagick extension to process photos. Please ask your host to enable one of them.', 'aisle-album')
    );
}
add_action('admin_notices', 'aisle_album_requirements_notice');

/**
 * Prepend quick links to Wedding Media and Settings on the Plugins screen.
 *
 * @param array $links Existing plugin action links.
 * @return array
 */
function aisle_album_action_links($links) {
    if (!current_user_can('manage_options')) {
        return $links;
    }

    $action_links = array(
        'moderation' => sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::PAGE)),
            esc_html__('Wedding Media', 'aisle-album')
        ),
        'settings' => sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::SETTINGS_PAGE)),
            esc_html__('Settings', 'aisle-album')
        ),
    );

    return array_merge($action_links, $links);
}

/**
 * Start once all plugins are loaded, so that an active copy of Wedding Photo Uploader,
 * this plugin's former name, can be seen. Both provide the same blocks, so only one may run.
 */
function aisle_album_start() {
    if (Aisle_Album_Activator::is_old_plugin_active()) {
        Aisle_Album_Activator::pause();
        return;
    }

    // Plugin updates do not fire the activation hook, so check for upgrades on load.
    add_action('init', array('Aisle_Album_Activator', 'maybe_upgrade'), 5);
    add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'aisle_album_action_links');

    new Aisle_Album_Admin();
    new Aisle_Album_Form();
    new Aisle_Album_Gallery();
}
add_action('plugins_loaded', 'aisle_album_start');

// Note: this plugin intentionally does NOT override server PHP limits
// (upload_max_filesize, post_max_size, memory_limit, max_execution_time).
// Configure them at the server/host level if large uploads need higher limits.
