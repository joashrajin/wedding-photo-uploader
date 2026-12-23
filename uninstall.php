<?php
/**
 * Fired when the plugin is deleted from the Plugins screen.
 *
 * Removes the plugin's settings and its database table, on every site of a network.
 * Uploaded photos and videos are deliberately kept in the Media Library. Items that
 * were never approved stay private, in wp-content/uploads/wedding-photos/.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function wedding_photo_uploader_uninstall_site() {
    global $wpdb;

    delete_option('wedding_photo_uploader_version');
    delete_option('wedding_photo_uploader_settings');
    delete_transient('wedding_photo_uploader_notified');
    delete_transient('wedding_photo_uploader_upgrade_failed');
    delete_option('wedding_photo_uploader_upgrading.lock');
    delete_post_meta_by_key('_wedding_photo_uploader_unapproved');
    delete_post_meta_by_key('_wedding_photo_uploader_cleaned');
    delete_post_meta_by_key('_wedding_photo_uploader_move');

    // Names used before 1.4.0.
    delete_option('wpu_version');
    delete_option('wpu_settings');

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table on uninstall.
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wedding_photos");
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $wedding_photo_uploader_site) {
        switch_to_blog($wedding_photo_uploader_site);
        wedding_photo_uploader_uninstall_site();
        restore_current_blog();
    }
} else {
    wedding_photo_uploader_uninstall_site();
}
