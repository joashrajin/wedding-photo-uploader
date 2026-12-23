<?php
/**
 * Installs and upgrades the plugin's data.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

class Wedding_Photo_Uploader_Activator {
    /**
     * Held while an upgrade runs, so that other requests do not start it too.
     */
    const LOCK = 'wedding_photo_uploader_upgrading';

    /**
     * Set for an hour when files could not be moved. The upgrade then runs again.
     */
    const FAILED = 'wedding_photo_uploader_upgrade_failed';

    /**
     * Runs on activation.
     */
    public static function activate() {
        self::install();
    }

    /**
     * Runs the installer when the stored version is behind the code.
     */
    public static function maybe_upgrade() {
        if (self::is_outdated() && !get_transient(self::FAILED)) {
            self::install();
        }
    }

    private static function is_outdated() {
        return get_option('wedding_photo_uploader_version') !== WEDDING_PHOTO_UPLOADER_VERSION;
    }

    /**
     * Whether another request is upgrading the plugin's data right now.
     */
    public static function is_upgrading() {
        return self::is_outdated() && !get_transient(self::FAILED);
    }

    /**
     * Whether the upgrade could not move all unapproved files out of public reach.
     */
    public static function has_failed() {
        return self::is_outdated() && get_transient(self::FAILED);
    }

    /**
     * Create or update the table, settings and files. Safe to repeat: the version is
     * stored last, so an upgrade that was cut short carries on a few minutes later.
     */
    private static function install() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        if (!WP_Upgrader::create_lock(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return;
        }

        // Releases before 1.4.0 stored their options under a shorter prefix.
        $previous = get_option('wedding_photo_uploader_version', get_option('wpu_version', ''));
        $legacy_settings = get_option('wpu_settings');

        // dbDelta creates the table, or adds any columns and keys it is missing.
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}wedding_photos (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            image_id bigint(20) NOT NULL,
            uploader_name varchar(100) NOT NULL,
            filename varchar(255) NOT NULL,
            file_type varchar(20) DEFAULT 'photo' NOT NULL,
            date_uploaded datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            status varchar(20) DEFAULT 'pending' NOT NULL,
            PRIMARY KEY  (id),
            KEY image_id (image_id),
            KEY status (status),
            KEY file_type (file_type)
        ) $charset_collate;");

        $complete = true;
        $defaults = array(
            'max_file_size'       => 200, // MB
            'video_max_size'      => 500, // MB
            'max_files'           => 200, // Per uploader name.
            'global_max_uploads'  => 0,   // No limit.
            'access_code_enabled' => false,
            'allowed_types'       => array('jpg', 'jpeg', 'png', 'gif', 'webp', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm'),
            'notification_email'  => get_option('admin_email'),
        );
        if (get_option('wedding_photo_uploader_settings') === false) {
            $settings = is_array($legacy_settings) ? array_merge($defaults, $legacy_settings) : $defaults;
            add_option('wedding_photo_uploader_settings', $settings);
        }

        if (!$previous || version_compare($previous, '1.4.0', '<')) {
            $complete = self::upgrade_to_1_4_0($defaults);
        }

        Wedding_Photo_Uploader_Media::protect_private_dir();

        if ($complete) {
            update_option('wedding_photo_uploader_version', WEDDING_PHOTO_UPLOADER_VERSION);
            delete_option('wpu_settings');
            delete_option('wpu_version');
            delete_transient(self::FAILED);
        } else {
            set_transient(self::FAILED, 1, HOUR_IN_SECONDS);
        }
        WP_Upgrader::release_lock(self::LOCK);
    }

    /**
     * Bring uploads from earlier versions in line: unapproved ones private and in the
     * protected directory, approved ones outside it.
     *
     * @return bool Whether all files are where they belong.
     */
    private static function upgrade_to_1_4_0($defaults) {
        global $wpdb;

        $settings = get_option('wedding_photo_uploader_settings');
        if (is_array($settings)) {
            // There has never been a setting for these; GIF and WebP are new.
            $settings['allowed_types'] = $defaults['allowed_types'];
            update_option('wedding_photo_uploader_settings', $settings);
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-off upgrade of the plugin's own data.
        $items    = $wpdb->get_results("SELECT id, image_id, status FROM {$wpdb->prefix}wedding_photos");
        $complete = true;

        // Close all public listings first, which is quick, in case moving files is cut short.
        foreach ($items as $item) {
            if ($item->status !== 'approved') {
                $wpdb->update($wpdb->posts, array('post_status' => 'private'), array('ID' => $item->image_id, 'post_type' => 'attachment'));
                clean_post_cache((int) $item->image_id);
            }
        }
        foreach ($items as $item) {
            if (get_post_type($item->image_id) !== 'attachment') {
                continue;
            }
            update_option(self::LOCK . '.lock', time(), false); // Still at work.

            // An action that began before the upgrade may have changed the status since.
            $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wedding_photos WHERE id = %d", $item->id));
            if (!$status) {
                continue; // Deleted meanwhile.
            }
            $moved = $status === 'approved'
                ? Wedding_Photo_Uploader_Media::make_public($item->image_id)
                : Wedding_Photo_Uploader_Media::hide($item->image_id);
            $complete = $complete && $moved;
        }

        // An early 1.3.0 stored a hash of each guest's IP address, which nothing uses now.
        if ($wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}wedding_photos LIKE 'uploader_ip'")) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}wedding_photos DROP COLUMN uploader_ip");
        }
        // phpcs:enable
        delete_post_meta_by_key('_wpu_guest_upload');
        return $complete;
    }
}
