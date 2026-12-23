<?php
/**
 * Plugin Name: Wedding Photo Uploader
 * Plugin URI: https://github.com/joashrajin/wedding-photo-uploader
 * Description: A WordPress plugin that allows wedding guests to upload their photos and videos. Features include photo/video moderation, gallery display with filtering, and email notifications.
 * Version: 1.4.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Joash Rajin
 * Author URI: https://joash.blog
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wedding-photo-uploader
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

define('WEDDING_PHOTO_UPLOADER_VERSION', '1.4.0');
define('WEDDING_PHOTO_UPLOADER_DIR', plugin_dir_path(__FILE__));
define('WEDDING_PHOTO_UPLOADER_URL', plugin_dir_url(__FILE__));

require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-metadata.php';
require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-media.php';
require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-activator.php';
require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-admin.php';
require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-gallery.php';
require_once WEDDING_PHOTO_UPLOADER_DIR . 'includes/class-wpu-uploader.php';

register_activation_hook(__FILE__, array('Wedding_Photo_Uploader_Activator', 'activate'));

/**
 * Tell admins when the server cannot create the thumbnails the gallery needs.
 * (WordPress itself enforces the minimum WordPress and PHP versions above.)
 */
function wedding_photo_uploader_requirements_notice() {
    if (extension_loaded('gd') || extension_loaded('imagick') || !current_user_can('manage_options')) {
        return;
    }
    printf(
        '<div class="notice notice-error"><p>%s</p></div>',
        esc_html__('Wedding Photo Uploader needs the PHP GD or Imagick extension to process photos. Please ask your host to enable one of them.', 'wedding-photo-uploader')
    );
}
add_action('admin_notices', 'wedding_photo_uploader_requirements_notice');

// Plugin updates do not fire the activation hook, so check for upgrades on load.
add_action('init', array('Wedding_Photo_Uploader_Activator', 'maybe_upgrade'), 5);

new Wedding_Photo_Uploader_Admin();
new Wedding_Photo_Uploader_Form();
new Wedding_Photo_Uploader_Gallery();

// Note: this plugin intentionally does NOT override server PHP limits
// (upload_max_filesize, post_max_size, memory_limit, max_execution_time).
// Configure them at the server/host level if large uploads need higher limits.
