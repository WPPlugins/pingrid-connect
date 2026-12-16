<?php
/**
 * Uninstall Pingrid Connect.
 *
 * Runs only when the plugin is DELETED, never on deactivation.
 *
 * The default is deliberately conservative: the plugin's own bookkeeping goes,
 * and everything a member made - pins (which are ordinary posts), boards,
 * saves, follows, comments - stays. Deleting a community because somebody
 * removed a plugin is not a decision this file gets to make.
 *
 * Wiping the custom tables as well is opt-in, through the
 * "remove_data_on_uninstall" setting.
 *
 * @package Pingrid_Connect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/* ------------------------------------------------------------------ options */

$pinpress_settings = get_option( 'pinpress_settings' );
$pinpress_wipe_all = is_array( $pinpress_settings ) && ! empty( $pinpress_settings['remove_data_on_uninstall'] );

$pinpress_options = array(
	'pinpress_settings',
	'pinpress_settings_version',
	'pinpress_db_version',
	'pinpress_pages_version',
	'pinpress_taxonomy_version',
	'pinpress_rewrites_flushed',
	'pinpress_namespace_migrated',
	'pinpress_install_id',
	'pinpress_wizard_completed',
	'pinpress_wizard_notice_dismissed',
	'pinpress_curated_demo_imported',
	'pinpress_dummy_data_batch_id',
	'pinpress_ai_spend',
	'pinpress_cloud_spam_queue',
	'pinpress_licence_state',
);

foreach ( $pinpress_options as $pinpress_option ) {
	delete_option( $pinpress_option );
}

/* ------------------------------------------------------------- transients */

// Prefixed transients only; nothing else in the options table is touched.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall runs once and has no cache to prime.
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_pinpress\_%'
	    OR option_name LIKE '\_transient\_timeout\_pinpress\_%'"
);

/* ----------------------------------------------------------- capabilities */

$pinpress_caps = array(
	'pinpress_create_pin',
	'pinpress_edit_own_pin',
	'pinpress_delete_own_pin',
	'pinpress_create_board',
	'pinpress_moderate_pins',
);

foreach ( array_keys( wp_roles()->roles ) as $pinpress_role_name ) {
	$pinpress_role = get_role( $pinpress_role_name );

	if ( ! $pinpress_role ) {
		continue;
	}

	foreach ( $pinpress_caps as $pinpress_cap ) {
		$pinpress_role->remove_cap( $pinpress_cap );
	}
}

/* ------------------------------------------------ opt-in: the custom tables */

if ( ! $pinpress_wipe_all ) {
	return;
}

$pinpress_tables = array(
	'pinpress_interactions',
	'pinpress_relationships',
	'pinpress_notifications',
	'pinpress_messages',
	'pinpress_conversations',
	'pinpress_reports',
	'pinpress_collaborators',
	'pinpress_stats',
	'pinpress_clicks',
	'pinpress_search_index',
	'pinpress_ai_jobs',
	'pinpress_push_subscriptions',
	'pinpress_user_blocks',
	'pinpress_board_sections',
);

foreach ( $pinpress_tables as $pinpress_table ) {
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $pinpress_table )
	);
}
