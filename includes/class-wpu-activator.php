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
     * Runs on activation.
     */
    public static function activate() {
        self::install();
    }

    /**
     * Runs the installer when the stored version is behind the code.
     */
    public static function maybe_upgrade() {
        if (get_option('wedding_photo_uploader_version') !== WEDDING_PHOTO_UPLOADER_VERSION) {
            self::install();
        }
    }

    /**
     * Create or update the table, settings and upload directory. Safe to repeat.
     */
    private static function install() {
        global $wpdb;

        // Releases before 1.3.0 stored their options under a shorter prefix.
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

        $defaults = array(
            'max_file_size'      => 200, // MB
            'video_max_size'     => 500, // MB
            'max_files'          => 200,
            'allowed_types'      => array('jpg', 'jpeg', 'png', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm'),
            'notification_email' => get_option('admin_email'),
        );
        if (get_option('wedding_photo_uploader_settings') === false) {
            $settings = is_array($legacy_settings) ? array_merge($defaults, $legacy_settings) : $defaults;
            add_option('wedding_photo_uploader_settings', $settings);
        }
        delete_option('wpu_settings');
        delete_option('wpu_version');

        // Before 1.3.0 unapproved uploads were stored as public attachments.
        if ($previous && version_compare($previous, '1.3.0', '<')) {
            self::hide_unapproved_attachments();
        }

        self::protect_upload_dir();
        update_option('wedding_photo_uploader_version', WEDDING_PHOTO_UPLOADER_VERSION);
    }

    /**
     * Make the attachments of all pending and rejected uploads private.
     */
    private static function hide_unapproved_attachments() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off upgrade query on the plugin's own table.
        $ids = $wpdb->get_col("SELECT image_id FROM {$wpdb->prefix}wedding_photos WHERE status <> 'approved'");
        foreach ($ids as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_update_post() per item is too slow for a large backlog; the cache is cleaned below.
            $wpdb->update($wpdb->posts, array('post_status' => 'private'), array('ID' => $id, 'post_type' => 'attachment'));
            clean_post_cache((int) $id);
        }
    }

    /**
     * Create the upload directory, turn off directory listing and block scripts.
     *
     * The .htaccess file only works on Apache. The upload handler does not rely on
     * it: it only stores files whose extension and content are allowed media types.
     */
    public static function protect_upload_dir() {
        $uploads = wp_upload_dir(null, false);
        $dir = $uploads['basedir'] . '/wedding-photos';

        if (!wp_mkdir_p($dir)) {
            return;
        }

        $htaccess = "Options -Indexes\n"
            . "<FilesMatch \"\\.(?i:php|php3|php4|php5|php7|php8|phtml|pht|phar|cgi|pl|asp|aspx|sh)$\">\n"
            . "    <IfModule mod_authz_core.c>\n"
            . "        Require all denied\n"
            . "    </IfModule>\n"
            . "    <IfModule !mod_authz_core.c>\n"
            . "        Order allow,deny\n"
            . "        Deny from all\n"
            . "    </IfModule>\n"
            . "</FilesMatch>\n";
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static file in the uploads directory.
        file_put_contents($dir . '/.htaccess', $htaccess);

        if (!file_exists($dir . '/index.php')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static file in the uploads directory.
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }
}
