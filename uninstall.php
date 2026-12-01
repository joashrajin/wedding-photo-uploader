<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * Removes plugin options, transients, and the custom table on every site.
 * Uploaded media files and Media Library attachments are left in place.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's options, transients, and database table for the current site.
 */
function wpu_uninstall_site_data() {
	global $wpdb;

	delete_option( 'wpu_version' );
	delete_option( 'wpu_settings' );
	delete_transient( 'wpu_upgrade_backoff' );

	// Rate-limit, schema, and notification transients (dynamic suffixes).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_wpu_u_rl_%' OR option_name LIKE '_transient_timeout_wpu_u_rl_%'"
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_wpu_schema_ok_%' OR option_name LIKE '_transient_timeout_wpu_schema_ok_%'"
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name = '_transient_wpu_upload_notified' OR option_name = '_transient_timeout_wpu_upload_notified'"
	);

	$table_name = $wpdb->prefix . 'wedding_photos';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name is the trusted prefix plus a fixed suffix.
	$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
}

if ( is_multisite() ) {
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		wpu_uninstall_site_data();
		restore_current_blog();
	}
} else {
	wpu_uninstall_site_data();
}
