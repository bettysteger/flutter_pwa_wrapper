<?php
/**
 * Plugin Name:       Flutter PWA Wrapper – App Push
 * Plugin URI:        https://github.com/bettysteger/flutter_pwa_wrapper
 * Description:       Connects your WordPress site to the Flutter PWA Wrapper app: stores the app's push tokens and sends push notifications through Firebase Cloud Messaging.
 * Version:           0.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Betty Steger
 * Text Domain:       flutter-pwa-wrapper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FPW_VERSION', '0.1.0' );
define( 'FPW_FILE', __FILE__ );
define( 'FPW_DIR', plugin_dir_path( __FILE__ ) );

require_once FPW_DIR . 'includes/class-fpw-tokens.php';
require_once FPW_DIR . 'includes/class-fpw-fcm.php';
require_once FPW_DIR . 'includes/class-fpw-sender.php';
require_once FPW_DIR . 'includes/class-fpw-frontend.php';
require_once FPW_DIR . 'includes/class-fpw-admin.php';

/**
 * Plugin settings merged with their defaults.
 *
 * @return array{auto_ask:bool,notify_on_publish:bool,post_types:string[]}
 */
function fpw_get_settings() {
	$settings = get_option( 'fpw_settings', array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}
	return wp_parse_args(
		$settings,
		array(
			'auto_ask'          => true,
			'notify_on_publish' => false,
			'post_types'        => array( 'post' ),
		)
	);
}

/**
 * Queues a push notification. It is sent in the background by WP-Cron.
 *
 * @param string   $title   Notification title.
 * @param string   $body    Notification text.
 * @param string   $url     URL the app opens when the notification is tapped.
 * @param int|null $user_id Only send to the devices of this user. Null sends to every device.
 * @return bool False when the notification could not be queued.
 */
function fpw_send_push( $title, $body = '', $url = '', $user_id = null ) {
	return FPW_Sender::enqueue( FPW_Sender::new_job( $title, $body, $url, $user_id ) );
}

register_activation_hook( __FILE__, array( 'FPW_Tokens', 'install' ) );
register_activation_hook( __FILE__, array( 'FPW_Sender', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FPW_Sender', 'deactivate' ) );

FPW_Tokens::init();
FPW_Sender::init();
FPW_Frontend::init();
if ( is_admin() ) {
	FPW_Admin::init();
}
