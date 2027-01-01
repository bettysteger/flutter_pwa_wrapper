<?php
/**
 * Removes everything the plugin stored.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fpw_tokens" ); // phpcs:ignore WordPress.DB

// The cached Google access token, for the key saved in the settings and for a key file named in wp-config.php.
$fpw_accounts = array( get_option( 'fpw_service_account' ) );
if ( defined( 'FPW_SERVICE_ACCOUNT_FILE' ) && FPW_SERVICE_ACCOUNT_FILE && is_readable( FPW_SERVICE_ACCOUNT_FILE ) ) {
	$fpw_accounts[] = json_decode( (string) file_get_contents( FPW_SERVICE_ACCOUNT_FILE ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
}
foreach ( $fpw_accounts as $fpw_account ) {
	if ( is_array( $fpw_account ) && ! empty( $fpw_account['client_email'] ) && is_string( $fpw_account['client_email'] ) ) {
		delete_transient( 'fpw_at_' . md5( $fpw_account['client_email'] ) );
	}
}

foreach ( array( 'fpw_settings', 'fpw_service_account', 'fpw_last_result', 'fpw_db_version', 'fpw_queue.lock' ) as $fpw_option ) {
	delete_option( $fpw_option );
}

// Queued jobs, and the short-lived transients (rate limit, notices) that are kept in the database.
foreach ( array( 'fpw_job_', '_transient_fpw_', '_transient_timeout_fpw_' ) as $fpw_prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $fpw_prefix ) . '%' ) );
}

delete_post_meta_by_key( '_fpw_sent' );
wp_clear_scheduled_hook( 'fpw_process_queue' );
