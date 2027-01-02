<?php
/**
 * Uninstall leaves qtranslate_* options, post content, term translations,
 * SEO translations and qTrad settings in place. Those belong to the site:
 * qTranslate and qTranslate-X still know how to read the shared data, and
 * reinstalling qTrad picks up where it left off.
 *
 * Only data qTrad derives or caches for itself is removed.
 * The table qtrad_originals stays too: it may hold the only copy of translations
 * that were taken out of the posts to make them readable without qTrad.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_metadata( 'user', 0, 'qtrad_edit_language', '', true );
delete_metadata( 'user', 0, 'qtrad_language', '', true );

$qtrad_sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
foreach ( $qtrad_sites as $qtrad_site ) {
	if ( is_multisite() ) {
		switch_to_blog( $qtrad_site );
	}
	delete_metadata( 'post', 0, '_qtrad_available_languages', '', true );
	delete_transient( 'qtrad_conflict_scan' );
	delete_option( 'qtrad_migration_report' );
	delete_option( 'qtrad_slugs_present' );
	delete_option( 'qtrad_marked_options' );
	delete_option( 'qtrad_language_index' );
	wp_clear_scheduled_hook( 'qtrad_build_language_index' );
	delete_option( 'qtrad_slug_index' );
	wp_clear_scheduled_hook( 'qtrad_build_slug_index' );
	// Only the state of a run. Activation finds again what is to be brought back.
	delete_option( 'qtrad_readable_run' );
	delete_option( 'qtrad_readable_report' );
	delete_option( 'qtrad_readable_slow' );
	delete_option( 'qtrad_readable_lock' );
	wp_clear_scheduled_hook( 'qtrad_readable_restore_cron' );
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS {$GLOBALS['wpdb']->prefix}qtrad_missing_translations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS {$GLOBALS['wpdb']->prefix}qtrad_slugs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
