<?php
/**
 * Sends messages through the Firebase Cloud Messaging HTTP v1 API.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_FCM {

	const OPTION    = 'fpw_service_account';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const SCOPE     = 'https://www.googleapis.com/auth/firebase.messaging';

	/**
	 * True when the key comes from a file named in wp-config.php:
	 * define( 'FPW_SERVICE_ACCOUNT_FILE', '/path/outside/webroot/service-account.json' );
	 */
	public static function uses_key_file() {
		return defined( 'FPW_SERVICE_ACCOUNT_FILE' ) && FPW_SERVICE_ACCOUNT_FILE;
	}

	/**
	 * @return array{project_id:string,client_email:string,private_key:string}|null
	 */
	public static function get_credentials() {
		if ( self::uses_key_file() ) {
			$json = is_readable( FPW_SERVICE_ACCOUNT_FILE ) ? file_get_contents( FPW_SERVICE_ACCOUNT_FILE ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = false === $json ? null : self::parse_credentials( $json );
			return is_array( $data ) ? $data : null;
		}

		$data = get_option( self::OPTION );
		return self::has_all_fields( $data ) ? $data : null;
	}

	private static function has_all_fields( $data ) {
		if ( ! is_array( $data ) ) {
			return false;
		}
		foreach ( array( 'project_id', 'client_email', 'private_key' ) as $field ) {
			if ( empty( $data[ $field ] ) || ! is_string( $data[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reads a Firebase service account JSON file and keeps only the fields that are needed.
	 *
	 * @return array|WP_Error
	 */
	public static function parse_credentials( $json ) {
		$data = json_decode( trim( (string) $json ), true );

		if ( ! self::has_all_fields( $data ) ) {
			return new WP_Error( 'fpw_bad_key', __( 'This is not a Firebase service account key: project_id, client_email or private_key is missing.', 'flutter-pwa-wrapper' ) );
		}
		if ( ! preg_match( '/^[a-z0-9\-]+$/', $data['project_id'] ) ) {
			return new WP_Error( 'fpw_bad_key', __( 'The project_id in this key is not valid.', 'flutter-pwa-wrapper' ) );
		}
		if ( false === openssl_pkey_get_private( $data['private_key'] ) ) {
			return new WP_Error( 'fpw_bad_key', __( 'The private_key in this key cannot be read.', 'flutter-pwa-wrapper' ) );
		}

		return array(
			'project_id'   => $data['project_id'],
			'client_email' => $data['client_email'],
			'private_key'  => $data['private_key'],
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public static function save_credentials_json( $json ) {
		$data = self::parse_credentials( $json );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$old = get_option( self::OPTION );
		if ( false === $old ) {
			add_option( self::OPTION, $data, '', 'no' );
		} else {
			update_option( self::OPTION, $data, false );
		}

		// The old key stays in place when the new one could not be written.
		if ( get_option( self::OPTION ) !== $data ) {
			return new WP_Error( 'fpw_not_saved', __( 'The key could not be saved to the database.', 'flutter-pwa-wrapper' ) );
		}
		if ( is_array( $old ) && ! empty( $old['client_email'] ) ) {
			delete_transient( self::token_cache_key( $old['client_email'] ) );
		}
		return true;
	}

	public static function delete_credentials() {
		$old = get_option( self::OPTION );
		if ( is_array( $old ) && ! empty( $old['client_email'] ) ) {
			delete_transient( self::token_cache_key( $old['client_email'] ) );
		}
		delete_option( self::OPTION );
	}

	private static function token_cache_key( $client_email ) {
		return 'fpw_at_' . md5( $client_email );
	}

	private static function base64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Signed request for an access token, as Google's OAuth server expects it.
	 *
	 * @return string|WP_Error
	 */
	public static function build_assertion( array $credentials, $now ) {
		$header = self::base64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::base64url(
			wp_json_encode(
				array(
					'iss'   => $credentials['client_email'],
					'scope' => self::SCOPE,
					'aud'   => self::TOKEN_URL,
					'iat'   => $now,
					'exp'   => $now + HOUR_IN_SECONDS,
				)
			)
		);

		$signature = '';
		if ( ! openssl_sign( $header . '.' . $claims, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'fpw_sign_failed', __( 'The service account key could not sign the request.', 'flutter-pwa-wrapper' ) );
		}

		return $header . '.' . $claims . '.' . self::base64url( $signature );
	}

	/**
	 * @return string|WP_Error
	 */
	public static function get_access_token( array $credentials ) {
		$cache_key = self::token_cache_key( $credentials['client_email'] );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$assertion = self::build_assertion( $credentials, time() );
		if ( is_wp_error( $assertion ) ) {
			return $assertion;
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$has_token = is_array( $body ) && ! empty( $body['access_token'] ) && is_string( $body['access_token'] );
		if ( 408 === $code || 429 === $code || $code >= 500 || ( 200 === $code && ! $has_token ) ) {
			// Google is busy, down or gave an unusable answer: the key itself may be fine.
			return new WP_Error( 'fpw_auth_unavailable', 200 === $code ? 'HTTP 200 without an access token' : 'HTTP ' . $code, array( 'retry_after' => self::retry_after( $response ) ) );
		}
		if ( 200 !== $code ) {
			$reason = is_array( $body ) && ! empty( $body['error_description'] ) ? $body['error_description'] : 'HTTP ' . $code;
			/* translators: %s: reason given by Google */
			return new WP_Error( 'fpw_auth_failed', sprintf( __( 'Google did not accept the service account key: %s', 'flutter-pwa-wrapper' ), $reason ) );
		}

		$lifetime = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : HOUR_IN_SECONDS;
		set_transient( $cache_key, $body['access_token'], max( 60, $lifetime - 5 * MINUTE_IN_SECONDS ) );

		return $body['access_token'];
	}

	/**
	 * The message body for one device.
	 */
	public static function build_message( $device_token, array $push ) {
		$message = array(
			'token'        => $device_token,
			'notification' => array(
				'title' => (string) $push['title'],
				'body'  => (string) $push['body'],
			),
			'apns'         => array(
				'payload' => array(
					'aps' => array( 'sound' => 'default' ),
				),
			),
		);

		// The app opens `data.url` in its webview when the notification is tapped.
		if ( ! empty( $push['url'] ) ) {
			$message['data'] = array( 'url' => (string) $push['url'] );
		}

		return array( 'message' => apply_filters( 'fpw_fcm_message', $message, $push ) );
	}

	/**
	 * Sends one push notification to one device.
	 *
	 * @return array{status:string,error:string,retry_after:int} Status is one of:
	 *         ok, unregistered (the token is dead), failed (this device only),
	 *         retry (try again later, not before retry_after seconds if that is set),
	 *         fatal (nothing can be sent until the setup is fixed).
	 */
	public static function send( $device_token, array $push ) {
		$credentials = self::get_credentials();
		if ( ! $credentials ) {
			return self::result( 'fatal', __( 'No Firebase service account key is saved.', 'flutter-pwa-wrapper' ) );
		}

		$access_token = self::get_access_token( $credentials );
		if ( is_wp_error( $access_token ) ) {
			$status = 'fpw_auth_failed' === $access_token->get_error_code() || 'fpw_sign_failed' === $access_token->get_error_code() ? 'fatal' : 'retry';
			$data   = $access_token->get_error_data();
			return self::result( $status, $access_token->get_error_message(), is_array( $data ) && isset( $data['retry_after'] ) ? $data['retry_after'] : 0 );
		}

		$response = wp_remote_post(
			'https://fcm.googleapis.com/v1/projects/' . rawurlencode( $credentials['project_id'] ) . '/messages:send',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'    => wp_json_encode( self::build_message( $device_token, $push ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::result( 'retry', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return self::result( 'ok' );
		}

		$body       = json_decode( wp_remote_retrieve_body( $response ), true );
		$error      = is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
		$error_code = '';
		if ( isset( $error['details'] ) && is_array( $error['details'] ) ) {
			foreach ( $error['details'] as $detail ) {
				if ( is_array( $detail ) && ! empty( $detail['errorCode'] ) ) {
					$error_code = (string) $detail['errorCode'];
				}
			}
		}
		$text = trim( 'HTTP ' . $code . ' ' . $error_code . ' ' . ( isset( $error['message'] ) ? $error['message'] : '' ) );

		if ( 404 === $code || 'UNREGISTERED' === $error_code ) {
			return self::result( 'unregistered', $text );
		}
		if ( 429 === $code || $code >= 500 ) {
			return self::result( 'retry', $text, self::retry_after( $response ) );
		}
		// Apple or web push credentials are wrong in Firebase: other platforms still work.
		if ( 'THIRD_PARTY_AUTH_ERROR' === $error_code ) {
			return self::result( 'failed', $text );
		}
		if ( 401 === $code ) {
			// The access token was rejected: the next attempt fetches a new one.
			delete_transient( self::token_cache_key( $credentials['client_email'] ) );
			return self::result( 'retry', $text );
		}
		// A token of another Firebase project fails with 403 too, but only for that device.
		if ( 403 === $code && 'SENDER_ID_MISMATCH' !== $error_code ) {
			return self::result( 'fatal', $text );
		}
		return self::result( 'failed', $text );
	}

	/**
	 * Seconds the server asked to wait, from its Retry-After header (seconds or a date).
	 */
	private static function retry_after( $response ) {
		$value = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$time = strtotime( $value );
		return false === $time ? 0 : max( 0, $time - time() );
	}

	private static function result( $status, $error = '', $retry_after = 0 ) {
		return array(
			'status'      => $status,
			'error'       => $error,
			'retry_after' => (int) $retry_after,
		);
	}
}
