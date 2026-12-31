<?php
/**
 * Stores the push tokens that the app hands to the page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_Tokens {

	const DB_VERSION = '1';

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'deleted_user', array( __CLASS__, 'forget_user' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fpw_tokens';
	}

	public static function maybe_install() {
		if ( get_option( 'fpw_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL,
			token text NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY user_id (user_id)
			) $charset;"
		);

		update_option( 'fpw_db_version', self::DB_VERSION );
	}

	public static function register_routes() {
		register_rest_route(
			'fpw/v1',
			'/token',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_register' ),
				// Devices of visitors who are not logged in register too.
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	public static function is_valid_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9_\-:.]{32,4096}$/', $token );
	}

	public static function handle_register( WP_REST_Request $request ) {
		$token = $request->get_param( 'token' );

		if ( ! self::is_valid_token( $token ) ) {
			return new WP_Error( 'fpw_invalid_token', __( 'Invalid push token.', 'flutter-pwa-wrapper' ), array( 'status' => 400 ) );
		}
		// Only new devices count towards the limit: a known device must always be
		// able to change its user, for example to drop it after a logout.
		if ( ! self::exists( $token ) && ! self::within_rate_limit() ) {
			return new WP_Error( 'fpw_rate_limited', __( 'Too many requests.', 'flutter-pwa-wrapper' ), array( 'status' => 429 ) );
		}

		// The device belongs to whoever used it last: 0 when nobody is logged in.
		if ( ! self::upsert( $token, get_current_user_id() ) ) {
			// The page script only remembers successful registrations, so it tries again.
			return new WP_Error( 'fpw_not_saved', __( 'The push token could not be saved.', 'flutter-pwa-wrapper' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'registered' => true ) );
	}

	/**
	 * The endpoint is public, so cap how many new devices one address can register.
	 * The count is not locked: requests at the same moment can exceed it slightly.
	 */
	private static function within_rate_limit() {
		$limit = (int) apply_filters( 'fpw_token_rate_limit', 30 );
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( $limit <= 0 || '' === $ip ) {
			return true;
		}

		$key    = 'fpw_rl_' . md5( $ip );
		$now    = time();
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $window['start'] + HOUR_IN_SECONDS <= $now ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( $window['count'] >= $limit ) {
			return false;
		}
		$window['count']++;
		// The window ends one hour after its first request, however many follow.
		set_transient( $key, $window, $window['start'] + HOUR_IN_SECONDS - $now );
		return true;
	}

	public static function exists( $token ) {
		global $wpdb;
		$table = self::table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token_hash = %s", hash( 'sha256', $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return bool False when the token could not be stored.
	 */
	public static function upsert( $token, $user_id ) {
		global $wpdb;

		$table = self::table();
		$hash  = hash( 'sha256', $token );
		$now   = current_time( 'mysql', true );
		$id    = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $id ) {
			$inserted = $wpdb->insert(
				$table,
				array(
					'token_hash' => $hash,
					'token'      => $token,
					'user_id'    => (int) $user_id,
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s', '%s', '%d', '%s', '%s' )
			);
			if ( false !== $inserted ) {
				return true;
			}
			// Another request may have stored the same token in the meantime.
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $id ) {
				return false;
			}
		}

		// update() returns 0 when nothing changed, which is fine.
		return false !== $wpdb->update(
			$table,
			array(
				'user_id'    => (int) $user_id,
				'updated_at' => $now,
			),
			array( 'id' => (int) $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
	}

	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Keeps the devices of a deleted user as anonymous devices.
	 */
	public static function forget_user( $user_id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'user_id' => 0 ), array( 'user_id' => (int) $user_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * @param int|null $user_id Count the devices of one user, or all devices when null.
	 */
	public static function count( $user_id = null ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $user_id ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE user_id = %d", $user_id ) );
		// phpcs:enable
	}

	/**
	 * Next tokens after the given row id, in id order.
	 *
	 * @param int      $after_id Last row id that was already handled.
	 * @param int      $limit    Number of rows.
	 * @param int|null $user_id  Only the devices of this user, or all devices when null.
	 * @return object[]|null Rows with `id` and `token`. Null when the query failed.
	 */
	public static function get_batch( $after_id, $limit, $user_id = null ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $user_id ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, token FROM $table WHERE id > %d ORDER BY id ASC LIMIT %d", $after_id, $limit ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, token FROM $table WHERE id > %d AND user_id = %d ORDER BY id ASC LIMIT %d", $after_id, $user_id, $limit ) );
		}
		// phpcs:enable

		// A failed query also gives an empty list, which must not read as "no more devices".
		return '' === $wpdb->last_error && is_array( $rows ) ? $rows : null;
	}
}
