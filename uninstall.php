<?php
/**
 * Runs when the plugin is deleted from Plugins → Installed Plugins.
 * Removes the plugin's own tables (proposals, saved chats), options and saved steps. SEO titles/descriptions that you
 * approved are kept (they are your content; SEO plugins keep theirs in post meta).
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

function brightfix_uninstall_site() {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}brightfix_proposals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}brightfix_threads" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}brightfix_suggestions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_clear_scheduled_hook( 'brightfix_daily' );
	foreach ( array( 'brightfix_settings', 'brightfix_usage', 'brightfix_db_version', 'brightfix_proposals', 'brightfix_models_last', 'brightfix_models_last_gemini', 'brightfix_gemini_unavailable', 'brightfix_busy_models', 'brightfix_last_audit', 'brightfix_audit_sent', 'brightfix_audit_seen', 'brightfix_consent', 'brightfix_legacy_imported', 'brightfix_legacy_from', 'brightfix_installed' ) as $opt ) {
		delete_option( $opt );
	}
	// Cached model lists (transients brightfix_models_<hash>).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_brightfix_models_' ) . '%', $wpdb->esc_like( '_transient_timeout_brightfix_models_' ) . '%' ) ); // phpcs:ignore
	delete_option( 'brightfix_comment_rules' );
	foreach ( array( '_brightfix_cleanup', '_brightfix_cleanup_prev', '_brightfix_rule', '_brightfix_rule_prev' ) as $brightfix_meta ) {
		delete_metadata( 'comment', 0, $brightfix_meta, '', true ); // Bookkeeping on comments; the comments themselves stay.
	}
	delete_transient( 'brightfix_audit_all' );
	delete_transient( 'brightfix_db_stats' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $brightfix_blog_id ) {
		switch_to_blog( (int) $brightfix_blog_id );
		brightfix_uninstall_site();
		restore_current_blog();
	}
} else {
	brightfix_uninstall_site();
}
delete_metadata( 'user', 0, 'brightfix_later', '', true ); // "Saved for later" steps (user meta is network-wide).
delete_metadata( 'user', 0, 'brightfix_donate', '', true ); // Donation prompt choice per admin.
