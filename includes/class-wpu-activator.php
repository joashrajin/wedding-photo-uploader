<?php
/**
 * Fired during plugin activation
 */
class WPU_Activator {
    /**
     * Create necessary database tables and set up initial plugin options
     * Also handles version upgrades while preserving existing data
     */
    /**
     * Run on normal plugin updates (FTP, auto-update). Activation hook alone does not fire.
     */
    public static function maybe_upgrade() {
        $stored  = get_option('wpu_version');
        $ok_flag = 'wpu_schema_ok_' . WPU_VERSION;

        if (is_string($stored) && $stored === WPU_VERSION) {
            if (get_transient($ok_flag)) {
                return;
            }
            if (get_transient('wpu_upgrade_backoff')) {
                self::register_schema_failure_notice();
                return;
            }
            if (self::uploader_ip_column_usable()) {
                set_transient($ok_flag, 1, WEEK_IN_SECONDS);
                return;
            }
            self::attempt_schema_repair();
            return;
        }

        if (get_transient('wpu_upgrade_backoff')) {
            self::register_schema_failure_notice();
            return;
        }

        self::run_install_steps(false);
    }

    /**
     * @param bool $flush_rewrites Whether to flush rewrite rules (activation only).
     */
    private static function run_install_steps($flush_rewrites = false) {
        global $wpdb;

        require_once WPU_PLUGIN_DIR . 'includes/class-wpu-security.php';

        $stored_version  = get_option('wpu_version');
        $is_fresh_install = (false === $stored_version || '' === $stored_version);
        $current_version  = is_string($stored_version) && '' !== $stored_version ? $stored_version : '0';
        $needs_migrations = !$is_fresh_install && version_compare($current_version, WPU_VERSION, '<');

        $table_name = $wpdb->prefix . 'wedding_photos';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            image_id bigint(20) NOT NULL,
            uploader_name varchar(100) NOT NULL,
            uploader_ip varchar(64) DEFAULT '' NOT NULL,
            filename varchar(255) NOT NULL,
            file_type varchar(20) DEFAULT 'photo' NOT NULL,
            date_uploaded datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            status varchar(20) DEFAULT 'pending' NOT NULL,
            PRIMARY KEY  (id),
            KEY image_id (image_id),
            KEY status (status),
            KEY file_type (file_type)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        if (!self::ensure_uploader_ip_column()) {
            set_transient('wpu_upgrade_backoff', 1, 5 * MINUTE_IN_SECONDS);
            self::register_schema_failure_notice();
            return;
        }

        $existing_settings = get_option('wpu_settings');
        if (!$existing_settings) {
            $default_options = array(
                'max_file_size' => 200,
                'max_files' => 200,
                'allowed_types' => array('jpg', 'jpeg', 'png', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm'),
                'notification_email' => get_option('admin_email'),
                'upload_path' => 'wedding-photos',
                'gallery_columns' => 3,
                'gallery_gutter' => 20,
                'show_uploader_info' => true,
                'enable_video_uploads' => true,
                'video_max_size' => 500,
                'default_gallery_filter' => 'both',
                'default_gallery_sort' => 'date_desc',
            );
            add_option('wpu_settings', $default_options);
        }

        if ($needs_migrations) {
            self::handle_version_upgrade($current_version);
        }

        $upload_dir = wp_upload_dir();
        if (!empty($upload_dir['basedir'])) {
            $wpu_upload_dir = $upload_dir['basedir'] . '/wedding-photos';
            if (!file_exists($wpu_upload_dir)) {
                wp_mkdir_p($wpu_upload_dir);
            }
            WPU_Security::write_protected_htaccess($wpu_upload_dir);
            if (!file_exists($wpu_upload_dir . '/index.php')) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                file_put_contents($wpu_upload_dir . '/index.php', "<?php\n// Silence is golden.\n");
            }
        }

        if (!self::uploader_ip_column_usable()) {
            set_transient('wpu_upgrade_backoff', 1, 5 * MINUTE_IN_SECONDS);
            self::register_schema_failure_notice();
            return;
        }

        update_option('wpu_version', WPU_VERSION);
        set_transient('wpu_schema_ok_' . WPU_VERSION, 1, WEEK_IN_SECONDS);
        delete_transient('wpu_upgrade_backoff');

        if ($flush_rewrites) {
            flush_rewrite_rules();
        }
    }

    /**
     * True when uploader_ip can be queried (works across MySQL and SQLite drivers).
     */
    private static function uploader_ip_column_usable() {
        global $wpdb;
        $table = $wpdb->prefix . 'wedding_photos';
        $prev_show = $wpdb->show_errors;
        $wpdb->hide_errors();
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("SELECT uploader_ip FROM `$table` LIMIT 0");
        $ok = '' === $wpdb->last_error;
        $wpdb->show_errors = $prev_show;
        return $ok;
    }

    /**
     * Add uploader_ip when missing; prefer verification query over SHOW COLUMNS.
     *
     * @return bool
     */
    private static function ensure_uploader_ip_column() {
        if (self::uploader_ip_column_usable()) {
            return true;
        }

        global $wpdb;
        $table     = $wpdb->prefix . 'wedding_photos';
        $prev_show = $wpdb->show_errors;
        $wpdb->hide_errors();
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE $table ADD COLUMN uploader_ip varchar(64) DEFAULT '' NOT NULL");

        if ('' !== $wpdb->last_error && !self::is_duplicate_column_error($wpdb->last_error)) {
            $wpdb->show_errors = $prev_show;
            return false;
        }
        $wpdb->last_error = '';

        if (!self::uploader_ip_column_usable()) {
            $wpdb->show_errors = $prev_show;
            return false;
        }

        // Best-effort widen legacy varchar(45); ignore failures (e.g. SQLite).
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("ALTER TABLE $table MODIFY uploader_ip varchar(64) DEFAULT '' NOT NULL");
        $wpdb->show_errors = $prev_show;

        return self::uploader_ip_column_usable();
    }

    /**
     * @param string $error Database error message.
     */
    private static function is_duplicate_column_error($error) {
        $error = strtolower($error);
        return (false !== strpos($error, 'duplicate column'))
            || (false !== strpos($error, 'duplicate column name'))
            || (false !== strpos($error, 'already exists'));
    }

    /**
     * Repair path when wpu_version was saved but schema is incomplete (one attempt per request).
     */
    private static function attempt_schema_repair() {
        if (self::ensure_uploader_ip_column()) {
            self::rehash_raw_uploader_ips();
            set_transient('wpu_schema_ok_' . WPU_VERSION, 1, WEEK_IN_SECONDS);
            delete_transient('wpu_upgrade_backoff');
            return;
        }
        set_transient('wpu_upgrade_backoff', 1, 5 * MINUTE_IN_SECONDS);
        self::register_schema_failure_notice();
    }

    /**
     * Replace plaintext IPs stored before 1.3.0 hashing.
     */
    private static function rehash_raw_uploader_ips() {
        if (!self::uploader_ip_column_usable()) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wedding_photos';
        $rows  = $wpdb->get_results(
            "SELECT id, uploader_ip FROM $table WHERE uploader_ip != ''",
            ARRAY_A
        );
        if (!$rows) {
            return;
        }
        foreach ($rows as $row) {
            $stored = $row['uploader_ip'];
            if (filter_var($stored, FILTER_VALIDATE_IP)) {
                $wpdb->update(
                    $table,
                    array('uploader_ip' => wp_hash($stored)),
                    array('id' => (int) $row['id']),
                    array('%s'),
                    array('%d')
                );
            }
        }
    }

    /**
     * Admin notice when automatic schema upgrade could not complete.
     */
    private static function register_schema_failure_notice() {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        add_action('admin_notices', function () {
            if (!current_user_can('manage_options')) {
                return;
            }
            echo '<div class="notice notice-error"><p>';
            esc_html_e(
                'Wedding Photo Uploader could not update its database schema (uploader_ip column). Guest uploads are disabled until this is resolved. The plugin will retry automatically in a few minutes.',
                'wedding-photo-uploader'
            );
            echo '</p></div>';
        });
    }

    public static function activate() {
        self::run_install_steps(true);
    }
    
    /**
     * Handle version-specific upgrades
     */
    private static function handle_version_upgrade($from_version) {
        // Upgrade from 1.0.0 to 1.0.1
        if (version_compare($from_version, '1.0.1', '<')) {
            // No database schema changes needed for 1.0.1
            // Data preservation is handled by removing deletion from deactivator
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION);
        }
        
        // Upgrade from 1.0.1 to 1.0.2
        if (version_compare($from_version, '1.0.2', '<')) {
            // No database schema changes needed for 1.0.2
            // Added upload progress tracking feature
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION);
        }
        
        // Upgrade from 1.0.2 to 1.0.3
        if (version_compare($from_version, '1.0.3', '<')) {
            // No database schema changes needed for 1.0.3
            // Fixed admin page conflicts by adding proper script/style restrictions
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION);
        }
        
        // Upgrade from 1.0.3 to 1.0.4
        if (version_compare($from_version, '1.0.4', '<')) {
            // No database schema changes needed for 1.0.4
            // Improved upload progress tracking with individual file uploads
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION);
        }
        
        // Upgrade from 1.0.4 to 1.0.5
        if (version_compare($from_version, '1.0.5', '<')) {
            // No database schema changes needed for 1.0.5
            // Fixed JSON parse errors and improved error handling
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION);
        }
        
        // Upgrade from 1.0.5 to 1.0.6
        if (version_compare($from_version, '1.0.6', '<')) {
            // Add file_type column to existing tables
            global $wpdb;
            $table_name = $wpdb->prefix . 'wedding_photos';
            
            // Check if column already exists
            // Note: Table names cannot be parameterized in prepared statements
            $column_exists = $wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM `$table_name` LIKE %s", 'file_type'));
            
            if (empty($column_exists)) {
                // Add file_type column
                $wpdb->query("ALTER TABLE $table_name ADD COLUMN file_type varchar(20) DEFAULT 'photo' NOT NULL AFTER filename");
                
                // Add index for file_type
                $wpdb->query("ALTER TABLE $table_name ADD INDEX file_type (file_type)");
                
                // Update existing records to have 'photo' as file_type (since they're all photos)
                $wpdb->query("UPDATE $table_name SET file_type = 'photo' WHERE file_type = 'photo'");
                
                // Log the upgrade
                error_log('Wedding Photo Uploader: Added file_type column during upgrade to ' . WPU_VERSION);
            }
            
            // Update settings to include video support
            $current_settings = get_option('wpu_settings', array());
            $new_settings = array_merge($current_settings, array(
                'allowed_types' => array('jpg', 'jpeg', 'png', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm'),
                'enable_video_uploads' => true,
                'video_max_size' => 500,
                'default_gallery_filter' => 'both',
                'default_gallery_sort' => 'date_desc'
            ));
            update_option('wpu_settings', $new_settings);
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION . ' with video support');
        }
        
        // Upgrade from 1.0.6 to 1.0.7
        if (version_compare($from_version, '1.0.7', '<')) {
            // Version 1.0.7 includes:
            // - Security enhancements (path traversal protection, improved database queries)
            // - UI text updates (photos -> media terminology)
            // - Enhanced file path validation
            // - WordPress.org security compliance improvements
            
            // No database schema changes needed for 1.0.7
            // All improvements are code-level security and UX enhancements
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION . ' with security enhancements');
        }
        
        if (version_compare($from_version, '1.3.0', '<')) {
            self::rehash_raw_uploader_ips();
            $upload_dir = wp_upload_dir();
            if (!empty($upload_dir['basedir'])) {
                $wpu_upload_dir = $upload_dir['basedir'] . '/wedding-photos';
                if (file_exists($wpu_upload_dir)) {
                    WPU_Security::write_protected_htaccess($wpu_upload_dir);
                }
            }
        }

        // Upgrade from 1.0.7 to 1.0.8
        if (version_compare($from_version, '1.0.8', '<')) {
            // Version 1.0.8 includes:
            // - Complete terminology update from "photos" to "media" throughout the plugin
            // - Fixed admin interface redirect issues (approve/reject buttons)
            // - Enhanced upload success messages with proper file/media terminology
            // - Improved admin navigation and tab handling
            
            // No database schema changes needed for 1.0.8
            // All improvements are UI/UX enhancements and bug fixes
            
            // Log the upgrade for debugging
            error_log('Wedding Photo Uploader: Upgraded from ' . $from_version . ' to ' . WPU_VERSION . ' with UI improvements and bug fixes');
        }
    }
} 