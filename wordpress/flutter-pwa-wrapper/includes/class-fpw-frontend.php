<?php
/**
 * Adds the script that receives the push token from the app.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_Frontend {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_shortcode( 'fpw_enable_push', array( __CLASS__, 'shortcode' ) );
	}

	public static function enqueue() {
		$settings = fpw_get_settings();

		wp_enqueue_script( 'fpw', plugins_url( 'assets/fpw.js', FPW_FILE ), array(), FPW_VERSION, true );
		wp_localize_script(
			'fpw',
			'fpwSettings',
			array(
				'endpoint' => esc_url_raw( rest_url( 'fpw/v1/token' ) ),
				// Without a nonce the request counts as anonymous, which is right for
				// logged-out visitors and keeps working on cached pages.
				'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'userId'   => get_current_user_id(),
				'autoAsk'  => (bool) $settings['auto_ask'],
			)
		);
	}

	/**
	 * [fpw_enable_push label="Enable notifications"]
	 * The button stays hidden outside the app.
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Enable notifications', 'flutter-pwa-wrapper' ),
				'class' => '',
			),
			$atts,
			'fpw_enable_push'
		);

		return sprintf(
			'<button type="button" class="fpw-enable-push %s" data-fpw-enable-push hidden>%s</button>',
			esc_attr( $atts['class'] ),
			esc_html( $atts['label'] )
		);
	}
}
