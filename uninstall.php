<?php
/**
 * Fired when the plugin is deleted from the Plugins screen.
 *
 * Removes the plugin's settings and its database table. Uploaded photos and
 * videos are deliberately kept: they stay in the Media Library and in
 * wp-content/uploads/wedding-photos/. Items that were never approved stay private.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

delete_option('wedding_photo_uploader_version');
delete_option('wedding_photo_uploader_settings');
delete_transient('wedding_photo_uploader_notified');

// Names used before 1.3.0.
delete_option('wpu_version');
delete_option('wpu_settings');

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table on uninstall.
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wedding_photos");
