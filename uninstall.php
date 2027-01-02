<?php
/**
 * Fired when the plugin is deleted from the Plugins screen.
 *
 * Removes the plugin's settings and its database table, on every site of a network.
 * Uploaded photos and videos are deliberately kept in the Media Library. Items that
 * were never approved stay private, in wp-content/uploads/aisle-album/private/.
 *
 * @package Aisle_Album
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function aisle_album_uninstall_site() {
    global $wpdb;

    delete_option('aisle_album_version');
    delete_option('aisle_album_settings');
    delete_option('aisle_album_taken_over');
    delete_option('aisle_album_upgrading.lock');
    delete_transient('aisle_album_notified');
    delete_transient('aisle_album_upgrade_failed');
    delete_post_meta_by_key('_aisle_album_unapproved');
    delete_post_meta_by_key('_aisle_album_cleaned');
    delete_post_meta_by_key('_aisle_album_move');
    delete_post_meta_by_key('_aisle_album_captions_vtt');
    delete_post_meta_by_key('_aisle_album_captions_lang');
    delete_post_meta_by_key('_aisle_album_captions_transcript');

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables on uninstall.
    // The old plugin's list is only here if taking it over was cut short. Keep it if that was
    // before its uploads were copied, because there is no other copy.
    $show = $wpdb->suppress_errors(true);
    $left = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aisle_album_old
        WHERE image_id NOT IN (SELECT image_id FROM {$wpdb->prefix}aisle_album_uploads)");
    if ($left === '0') {
        $wpdb->query("DROP TABLE {$wpdb->prefix}aisle_album_old");
    }
    $wpdb->suppress_errors($show);
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}aisle_album_uploads");
    // phpcs:enable
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $aisle_album_site) {
        switch_to_blog($aisle_album_site);
        aisle_album_uninstall_site();
        restore_current_blog();
    }
} else {
    aisle_album_uninstall_site();
}
