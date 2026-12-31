<?php
/**
 * Removes everything the plugin stored.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fpw_tokens" ); // phpcs:ignore WordPress.DB

foreach ( array( 'fpw_settings', 'fpw_service_account', 'fpw_last_result', 'fpw_db_version', 'fpw_queue.lock' ) as $fpw_option ) {
	delete_option( $fpw_option );
}

$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'fpw_job_' ) . '%' ) );

delete_post_meta_by_key( '_fpw_sent' );
wp_clear_scheduled_hook( 'fpw_process_queue' );
