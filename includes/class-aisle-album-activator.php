<?php
/**
 * Installs and upgrades the plugin's data.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Activator {
    /**
     * Held while an upgrade runs, so that other requests do not start it too.
     */
    const LOCK = 'aisle_album_upgrading';

    /**
     * Set for an hour when files could not be moved. The upgrade then runs again.
     */
    const FAILED = 'aisle_album_upgrade_failed';

    /**
     * Set when the data of Wedding Photo Uploader was taken over, until the owner
     * dismisses the notice about it.
     */
    const TAKEN_OVER = 'aisle_album_taken_over';

    /**
     * Set when existing uploads have been backfilled with the persistent media meta key.
     */
    const MEDIA_META_BACKFILLED = 'aisle_album_media_meta_backfilled';

    /**
     * The old plugin's main file, in the plugins directory.
     */
    const OLD_PLUGIN = 'wedding-photo-uploader/wedding-photo-uploader.php';

    /**
     * Runs on activation.
     */
    public static function activate() {
        // Back from the old plugin. See pause(), which does not run if both are swapped in
        // one request.
        if (self::has_old_data()) {
            delete_option('aisle_album_version');
        }
        if (!self::is_old_plugin_active()) {
            self::install();
        }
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
        // On a network, neither activate() nor pause() may have run for this site since the
        // old plugin was last used on it.
        return get_option('aisle_album_version') !== AISLE_ALBUM_VERSION
            || !get_option(self::MEDIA_META_BACKFILLED)
            || (is_multisite() && self::has_old_data());
    }

    /**
     * Whether Wedding Photo Uploader has data on this site that was not taken over yet.
     * Versions before 1.3.0 stored their options under a shorter prefix.
     */
    private static function has_old_data() {
        return (bool) get_option('wedding_photo_uploader_version', get_option('wpu_version'));
    }

    /**
     * Sites of the network where the data of Wedding Photo Uploader was not taken over yet.
     *
     * @return int[]
     */
    public static function get_waiting_sites() {
        global $wpdb;

        $waiting = array();
        foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $site) {
            // Switching to each site would load all its options, too much for a large network.
            $table = $wpdb->get_blog_prefix($site) . 'options';
            // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from WordPress.
            if ($wpdb->get_var("SELECT option_id FROM $table WHERE option_name IN ('wedding_photo_uploader_version', 'wpu_version') LIMIT 1")) {
                $waiting[] = $site;
            }
        }
        return $waiting;
    }

    /**
     * Whether Wedding Photo Uploader is installed, in whatever folder.
     */
    public static function is_old_plugin_installed() {
        return (bool) glob(WP_PLUGIN_DIR . '/*/' . basename(self::OLD_PLUGIN));
    }

    /**
     * Whether another request is upgrading the plugin's data right now.
     */
    public static function is_upgrading() {
        return self::is_outdated() && !get_transient(self::FAILED);
    }

    /**
     * Whether the upgrade could not move all files to where they belong.
     */
    public static function has_failed() {
        return self::is_outdated() && get_transient(self::FAILED);
    }

    /**
     * Whether Wedding Photo Uploader is active. Its last versions define the constant,
     * all others the function.
     */
    public static function is_old_plugin_active() {
        global $wpdb;

        if (defined('WEDDING_PHOTO_UPLOADER_VERSION') || function_exists('run_wedding_photo_uploader')) {
            return true;
        }
        if (!file_exists(WP_PLUGIN_DIR . '/' . self::OLD_PLUGIN)) {
            return false;
        }

        // Recovery mode and some tools leave a plugin out of one request, while visitors
        // still get it. They may also filter the option, so read it from the database.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $active = maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'"));
        if (in_array(self::OLD_PLUGIN, (array) $active, true)) {
            return true;
        }
        if (!is_multisite()) {
            return false;
        }
        $active = maybe_unserialize($wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = 'active_sitewide_plugins'",
            get_current_network_id()
        )));
        // phpcs:enable
        return array_key_exists(self::OLD_PLUGIN, (array) $active);
    }

    /**
     * Do nothing but tell the owner why, while the old plugin is active.
     */
    public static function pause() {
        // Run the installer again afterwards, to take over what the old plugin collects now.
        // Until then, nothing may say that this is done.
        foreach (array('aisle_album_version', self::TAKEN_OVER, self::MEDIA_META_BACKFILLED) as $option) {
            if (get_option($option)) {
                delete_option($option);
            }
        }
        if (get_transient(self::FAILED)) {
            delete_transient(self::FAILED);
        }
        add_action('admin_notices', array(__CLASS__, 'render_paused_notice'));
        add_action('network_admin_notices', array(__CLASS__, 'render_paused_notice'));
    }

    public static function render_paused_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <p><?php esc_html_e('Aisle Album is paused, because its earlier version, Wedding Photo Uploader, is still active. Deactivate Wedding Photo Uploader, and Aisle Album takes over its uploads, and its settings unless Aisle Album has its own already. Please do not delete Wedding Photo Uploader before that.', 'aisle-album'); ?></p>
            <?php if (is_multisite()): ?>
                <p><?php esc_html_e('Each site of your network takes over its own uploads. Before you delete Wedding Photo Uploader, open the dashboard of every site that used it, make sure that Aisle Album is active there and Wedding Photo Uploader is not, and check that the uploads are listed under Wedding Media. The Nginx rule below is for this site only: every other site has its own, shown on its own Plugins screen.', 'aisle-album'); ?></p>
            <?php endif; ?>
            <p><?php esc_html_e('Does your site run on Nginx? Uploads that are not approved then move to a new folder. To keep it blocked from the web, first add this rule to your server configuration, or ask your host to:', 'aisle-album'); ?></p>
            <p><code><?php echo esc_html(Aisle_Album_Media::get_nginx_rule()); ?></code></p>
        </div>
        <?php
    }

    /**
     * Create or update the table, settings and files. Safe to repeat: the version is
     * stored last, so an upgrade that was cut short carries on a few minutes later.
     */
    private static function install() {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        if (!WP_Upgrader::create_lock(self::LOCK, 5 * MINUTE_IN_SECONDS)) {
            return;
        }

        $defaults = array(
            'max_file_size'       => 200, // MB
            'video_max_size'      => 500, // MB
            'max_files'           => 200, // Per uploader name.
            'global_max_uploads'  => 0,   // No limit.
            'access_code_enabled' => false,
            'allowed_types'       => array('jpg', 'jpeg', 'png', 'gif', 'webp', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm'),
            'notification_email'  => get_option('admin_email'),
        );

        self::create_table('aisle_album_uploads');
        Aisle_Album_Media::protect_private_dir();
        $complete = self::take_over($defaults);
        if ($complete) {
            add_option('aisle_album_settings', $defaults); // Does nothing if they exist.
        }

        if ($complete && !get_option('aisle_album_version')) {
            $complete = self::sort_files();
        }

        if ($complete && !get_option(self::MEDIA_META_BACKFILLED)) {
            self::backfill_media_meta();
            update_option(self::MEDIA_META_BACKFILLED, 1);
        }

        if ($complete) {
            update_option('aisle_album_version', AISLE_ALBUM_VERSION);
            delete_transient(self::FAILED);
        } else {
            set_transient(self::FAILED, 1, HOUR_IN_SECONDS);
        }
        WP_Upgrader::release_lock(self::LOCK);
    }

    /**
     * Create the table of uploads, or add any columns and keys it is missing.
     */
    private static function create_table($name) {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}{$name} (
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
    }

    /**
     * Take over the list of uploads and the settings of Wedding Photo Uploader. They get
     * names of their own, because the old plugin deletes its data when it is deleted.
     *
     * @return bool Whether nothing is left to take over.
     */
    private static function take_over($defaults) {
        global $wpdb;

        $has_old_data = self::has_old_data();
        if (!$has_old_data && !self::has_table('aisle_album_old')) {
            return true; // The old plugin was never here, or this is done.
        }

        // The settings first: without them, the upload form would not ask for the access code.
        $settings = get_option('wedding_photo_uploader_settings', get_option('wpu_settings'));
        if (is_array($settings)) {
            // There has never been a setting for the types; GIF and WebP came later.
            add_option('aisle_album_settings', array_merge($defaults, $settings, array('allowed_types' => $defaults['allowed_types'])));
            if (!is_array(get_option('aisle_album_settings'))) {
                return false;
            }
        }

        delete_option(self::TAKEN_OVER); // Left from an earlier time, if any.
        delete_option('aisle_album_version'); // So that the files are sorted, too.
        delete_option(self::MEDIA_META_BACKFILLED); // So migrated uploads get the media marker.
        if (!self::has_table('aisle_album_uploads')) {
            return false;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off move of the plugin's own data.
        $tables = array('aisle_album_old');
        if ($has_old_data) {
            if (!self::has_table('aisle_album_old')) {
                // An upload that the old plugin is still saving now fails, and the guest is
                // told. Otherwise, it could be added to the table just before that is dropped.
                self::rename_table('wedding_photos', 'aisle_album_old');
            }
            $tables[] = 'wedding_photos'; // Still there if the database refused to rename it.
        }
        foreach ($tables as $table) {
            if (self::has_table($table) && !self::take_over_table($table)) {
                if ($has_old_data && !self::has_table('wedding_photos')) {
                    // Put it back, in case the owner returns to the old plugin.
                    self::rename_table('aisle_album_old', 'wedding_photos');
                }
                return false;
            }
        }

        foreach (array('unapproved', 'cleaned', 'move', 'media') as $key) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", '_wedding_photo_uploader_' . $key));
            if ($ids) {
                $wpdb->update($wpdb->postmeta, array('meta_key' => '_aisle_album_' . $key), array('meta_key' => '_wedding_photo_uploader_' . $key));
                foreach ($ids as $id) {
                    wp_cache_delete($id, 'post_meta');
                }
            }
        }
        // phpcs:enable

        update_option(self::TAKEN_OVER, 1, false);
        delete_transient('wedding_photo_uploader_notified');
        delete_transient('wedding_photo_uploader_upgrade_failed');
        delete_post_meta_by_key('_wpu_guest_upload');
        // The versions last, because this function starts by looking for them.
        foreach (array('wedding_photo_uploader_upgrading.lock', 'wedding_photo_uploader_settings', 'wpu_settings', 'wedding_photo_uploader_version', 'wpu_version') as $option) {
            delete_option($option);
        }
        // An outdated cache would bring them back, and this would run on every request.
        wp_cache_delete('alloptions', 'options');
        return true;
    }

    private static function rename_table($from, $to) {
        global $wpdb;
        $show = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table names are fixed strings.
        $wpdb->query("RENAME TABLE {$wpdb->prefix}{$from} TO {$wpdb->prefix}{$to}");
        $wpdb->suppress_errors($show);
    }

    private static function has_table($name) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be up to date.
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . $name)));
    }

    /**
     * Copy the old plugin's list of uploads to this plugin's table, and drop it.
     *
     * @param string $name 'wedding_photos', or 'aisle_album_old' once it was renamed.
     * @return bool Whether all uploads are in this plugin's table now.
     */
    private static function take_over_table($name) {
        global $wpdb;

        self::create_table($name); // The first versions had fewer columns.

        // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-off move of the plugin's own data. The table names are fixed strings.
        $new = $wpdb->prefix . 'aisle_album_uploads';
        $old = $wpdb->prefix . $name;
        // If a backup was restored, rows from an earlier takeover may still be here. An upload
        // that is not approved in the old list must not become public because of them.
        $wpdb->query("DELETE FROM $new WHERE image_id IN (SELECT image_id FROM $old WHERE status <> 'approved')");
        $wpdb->query("INSERT INTO $new (image_id, uploader_name, filename, file_type, date_uploaded, status)
            SELECT image_id, uploader_name, filename, file_type, date_uploaded, status FROM $old
            WHERE image_id NOT IN (SELECT image_id FROM $new) ORDER BY id");
        if ($wpdb->get_var("SELECT COUNT(*) FROM $old WHERE image_id NOT IN (SELECT image_id FROM $new)") !== '0') {
            return false;
        }

        $show = $wpdb->suppress_errors(true);
        if ($wpdb->query("DROP TABLE $old") === false) {
            // Not allowed to. Empty it, so that the old plugin cannot show an outdated list.
            $wpdb->query("DELETE FROM $old WHERE image_id IN (SELECT image_id FROM $new)");
        }
        $wpdb->suppress_errors($show);
        // phpcs:enable
        return true;
    }

    /**
     * Bring uploads taken over from the old plugin in line: unapproved ones private and in
     * the protected directory. Files that were approved already stay where they are, so
     * that their addresses keep working.
     *
     * @return bool Whether all files are where they belong.
     */
    private static function sort_files() {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off upgrade of the plugin's own data.
        $items    = $wpdb->get_results("SELECT id, image_id, status FROM {$wpdb->prefix}aisle_album_uploads");
        $complete = true;

        // Close all public listings first, which is quick, in case moving files is cut short.
        foreach ($items as $item) {
            if ($item->status !== 'approved') {
                $wpdb->update($wpdb->posts, array('post_status' => 'private'), array('ID' => $item->image_id, 'post_type' => 'attachment'));
                clean_post_cache((int) $item->image_id);
            }
        }
        foreach ($items as $item) {
            update_option(self::LOCK . '.lock', time(), false); // Still at work.
            if (!Aisle_Album_Media::lock($item->id)) {
                $complete = false;
                continue;
            }

            // An action that began before the upgrade may have changed the status since.
            $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d", $item->id));
            if ($status && get_post_type($item->image_id) === 'attachment') {
                $sorted = $status === 'approved'
                    ? Aisle_Album_Media::make_public($item->image_id)
                    : Aisle_Album_Media::hide($item->image_id);
                $complete = $complete && $sorted;
            }
            Aisle_Album_Media::unlock($item->id);
        }
        // phpcs:enable
        return $complete;
    }

    /**
     * Backfill the persistent wedding media meta key for existing guest uploads so they
     * appear under the Media Library's Wedding Media filter.
     */
    private static function backfill_media_meta() {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off upgrade of the plugin's own data.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT u.image_id
            FROM {$wpdb->prefix}aisle_album_uploads u
            INNER JOIN {$wpdb->posts} p ON p.ID = u.image_id AND p.post_type = 'attachment'
            LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = u.image_id AND pm.meta_key = %s
            WHERE pm.meta_id IS NULL",
            Aisle_Album_Media::MEDIA
        ));
        // phpcs:enable

        foreach ($ids as $image_id) {
            update_post_meta((int) $image_id, Aisle_Album_Media::MEDIA, 1);
        }
    }
}
