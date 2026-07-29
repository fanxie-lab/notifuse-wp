<?php
/**
 * Removes every trace of the plugin on deletion.
 *
 * The signups table holds personal data (email addresses and names) and the
 * connections option holds a workspace-scoped API key, so an operator who
 * deletes this plugin must genuinely be rid of both.
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'notifuse_signups' );

delete_option( 'notifuse_connections' );
delete_option( 'notifuse_schema_version' );

foreach ( wp_roles()->role_objects as $notifuse_role ) {
	if ( $notifuse_role->has_cap( 'notifuse_view_signups' ) ) {
		$notifuse_role->remove_cap( 'notifuse_view_signups' );
	}
}

// Rate-limit buckets are transients, so they are rows in the options table on
// a site with no persistent object cache. delete_transient() cannot enumerate
// them by prefix, hence the direct sweep.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_notifuse_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_notifuse_rl_' ) . '%'
	)
);
