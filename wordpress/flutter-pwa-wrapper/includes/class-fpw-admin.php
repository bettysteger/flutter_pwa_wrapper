<?php
/**
 * Settings page: setup guide, Firebase key, options and a test push.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_Admin {

	const PAGE = 'flutter-pwa-wrapper';
	const REPO = 'https://github.com/bettysteger/flutter_pwa_wrapper';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_fpw_save_key', array( __CLASS__, 'handle_save_key' ) );
		add_action( 'admin_post_fpw_remove_key', array( __CLASS__, 'handle_remove_key' ) );
		add_action( 'admin_post_fpw_test_push', array( __CLASS__, 'handle_test_push' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FPW_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_options_page(
			__( 'App Push', 'flutter-pwa-wrapper' ),
			__( 'App Push', 'flutter-pwa-wrapper' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'flutter-pwa-wrapper' ) . '</a>' );
		return $links;
	}

	private static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	public static function register_settings() {
		register_setting(
			'fpw_settings',
			'fpw_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);
	}

	public static function sanitize_settings( $input ) {
		$input      = is_array( $input ) ? $input : array();
		$post_types = isset( $input['post_types'] ) && is_array( $input['post_types'] ) ? array_map( 'sanitize_key', $input['post_types'] ) : array();

		return array(
			'auto_ask'          => ! empty( $input['auto_ask'] ),
			'notify_on_publish' => ! empty( $input['notify_on_publish'] ),
			'post_types'        => array_values( array_intersect( $post_types, array_keys( self::public_post_types() ) ) ),
		);
	}

	private static function public_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return $types;
	}

	/* ---------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------- */

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'flutter-pwa-wrapper' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function redirect( $type, $message ) {
		set_transient(
			'fpw_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_save_key() {
		self::guard( 'fpw_save_key' );

		// The key is JSON: slashes and line breaks in it must stay as they are.
		$json   = isset( $_POST['fpw_key'] ) ? wp_unslash( $_POST['fpw_key'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result = FPW_FCM::save_credentials_json( $json );

		if ( is_wp_error( $result ) ) {
			self::redirect( 'error', $result->get_error_message() );
		}
		self::redirect( 'success', __( 'Firebase key saved.', 'flutter-pwa-wrapper' ) );
	}

	public static function handle_remove_key() {
		self::guard( 'fpw_remove_key' );
		FPW_FCM::delete_credentials();
		self::redirect( 'success', __( 'Firebase key removed.', 'flutter-pwa-wrapper' ) );
	}

	public static function handle_test_push() {
		self::guard( 'fpw_test_push' );

		$title  = isset( $_POST['fpw_title'] ) ? sanitize_text_field( wp_unslash( $_POST['fpw_title'] ) ) : '';
		$body   = isset( $_POST['fpw_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['fpw_body'] ) ) : '';
		$url    = isset( $_POST['fpw_url'] ) ? esc_url_raw( wp_unslash( $_POST['fpw_url'] ) ) : '';
		$to_all = isset( $_POST['fpw_target'] ) && 'all' === $_POST['fpw_target'];

		if ( '' === $title ) {
			self::redirect( 'error', __( 'Enter a title for the notification.', 'flutter-pwa-wrapper' ) );
		}
		if ( ! FPW_FCM::get_credentials() ) {
			self::redirect( 'error', __( 'Save a Firebase key first.', 'flutter-pwa-wrapper' ) );
		}

		$user_id = $to_all ? null : get_current_user_id();
		if ( 0 === FPW_Tokens::count( $user_id ) ) {
			self::redirect(
				'error',
				$to_all
					? __( 'No device is registered yet. Open the site in the app first.', 'flutter-pwa-wrapper' )
					: __( 'None of your devices is registered yet. Open the site in the app, log in there and allow notifications.', 'flutter-pwa-wrapper' )
			);
		}

		// Send right away so that errors show up here; a long list continues in the background.
		// The job is stored first and its position after every device: if this request is cut off,
		// no device is skipped, and at most the one being sent to gets the notification again.
		$job = FPW_Sender::send_now( FPW_Sender::new_job( $title, $body, $url, $user_id ), 10 );
		if ( null === $job ) {
			self::redirect( 'error', __( 'The notification could not be saved to the database.', 'flutter-pwa-wrapper' ) );
		}
		$finished = $job['finished'];

		$summary = self::summary( $job );
		if ( ! $finished ) {
			$summary .= ' ' . __( 'The remaining devices follow in the background.', 'flutter-pwa-wrapper' );
		}
		self::redirect( $job['aborted'] || ( 0 === $job['sent'] && $finished ) ? 'error' : 'success', $summary );
	}

	private static function summary( array $result ) {
		$text = sprintf(
			/* translators: 1: sent, 2: failed, 3: removed */
			__( 'Sent to %1$d device(s), %2$d failed, %3$d dead token(s) removed.', 'flutter-pwa-wrapper' ),
			$result['sent'],
			$result['failed'],
			$result['removed']
		);
		if ( ! empty( $result['error'] ) ) {
			/* translators: %s: error message */
			$text .= ' ' . sprintf( __( 'Last error: %s', 'flutter-pwa-wrapper' ), $result['error'] );
		}
		return $text;
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------- */

	private static function dart_string( $value ) {
		return "'" . str_replace( array( '\\', "'", '$' ), array( '\\\\', "\\'", '\\$' ), $value ) . "'";
	}

	private static function settings_snippet() {
		$title = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		return "class SETTINGS {\n"
			. '  static const title = ' . self::dart_string( $title ) . ";\n"
			. '  static const url = ' . self::dart_string( home_url( '/' ) ) . ";\n"
			. "  static const cookieDomain = null;\n"
			. "\n"
			. "  static const shouldAskForPushPermission = true;\n"
			. "  // keep the userAgent line from the template\n"
			. '}';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings    = fpw_get_settings();
		$credentials = FPW_FCM::get_credentials();
		$notice      = get_transient( 'fpw_notice_' . get_current_user_id() );
		$last        = get_option( FPW_Sender::RESULT_OPTION );
		$post_action = admin_url( 'admin-post.php' );

		if ( $notice ) {
			delete_transient( 'fpw_notice_' . get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'App Push', 'flutter-pwa-wrapper' ); ?></h1>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: 1: all devices, 2: devices of the current user */
					esc_html__( 'Registered devices: %1$d (yours: %2$d).', 'flutter-pwa-wrapper' ),
					(int) FPW_Tokens::count(),
					(int) FPW_Tokens::count( get_current_user_id() )
				);
				if ( FPW_Sender::pending_jobs() ) {
					echo ' ' . esc_html__( 'A notification is being sent in the background.', 'flutter-pwa-wrapper' );
				}
				?>
			</p>
			<?php if ( is_array( $last ) ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: notification title, 2: time ago */
						esc_html__( 'Last notification "%1$s" (%2$s ago):', 'flutter-pwa-wrapper' ),
						esc_html( $last['title'] ),
						esc_html( human_time_diff( (int) $last['time'] ) )
					);
					echo ' ' . esc_html( self::summary( $last ) );
					?>
				</p>
			<?php endif; ?>

			<h2><?php esc_html_e( '1. Build your app', 'flutter-pwa-wrapper' ); ?></h2>
			<p><?php esc_html_e( 'This plugin is the website half. The app is built on your computer from the Flutter PWA Wrapper template:', 'flutter-pwa-wrapper' ); ?></p>
			<ol>
				<li>
					<?php
					printf(
						/* translators: 1: link to Flutter, 2: link to the template */
						esc_html__( 'Install %1$s and download the %2$s.', 'flutter-pwa-wrapper' ),
						'<a href="https://docs.flutter.dev/get-started/install" target="_blank" rel="noopener">Flutter</a>',
						'<a href="' . esc_url( self::REPO ) . '" target="_blank" rel="noopener">' . esc_html__( 'template', 'flutter-pwa-wrapper' ) . '</a>'
					);
					?>
				</li>
				<li>
					<?php
					/* translators: %s: file name */
					printf( esc_html__( 'Open %s and replace the SETTINGS class with the one for this site:', 'flutter-pwa-wrapper' ), '<code>lib/main.dart</code>' );
					?>
					<pre style="background:#fff;border:1px solid #c3c4c7;padding:12px;overflow:auto;max-width:720px;"><code><?php echo esc_html( self::settings_snippet() ); ?></code></pre>
				</li>
				<li>
					<?php
					printf(
						/* translators: 1: link to the Firebase console, 2: link to the Firebase CLI */
						esc_html__( 'Create a project in the %1$s and install the %2$s. Then run these commands in the template folder. The last one replaces the template\'s Firebase files with yours.', 'flutter-pwa-wrapper' ),
						'<a href="https://console.firebase.google.com/" target="_blank" rel="noopener">Firebase console</a>',
						'<a href="https://firebase.google.com/docs/cli" target="_blank" rel="noopener">Firebase CLI</a>'
					);
					?>
					<pre style="background:#fff;border:1px solid #c3c4c7;padding:12px;overflow:auto;max-width:720px;"><code>firebase login
dart pub global activate flutterfire_cli
flutterfire configure</code></pre>
				</li>
				<li>
					<?php
					printf(
						/* translators: %s: link to instructions */
						esc_html__( 'For iPhones, upload an Apple push key to Firebase and enable push notifications in Xcode: %s.', 'flutter-pwa-wrapper' ),
						'<a href="https://firebase.flutter.dev/docs/messaging/apple-integration" target="_blank" rel="noopener">' . esc_html__( 'instructions', 'flutter-pwa-wrapper' ) . '</a>'
					);
					?>
				</li>
				<li>
					<?php
					/* translators: %s: command */
					printf( esc_html__( 'Start the app on a real phone with %s. Notifications are not reliable in simulators.', 'flutter-pwa-wrapper' ), '<code>flutter run</code>' );
					?>
				</li>
			</ol>
			<p class="description"><?php esc_html_e( 'Apple can reject apps that only show a website. Notifications help, but plan for a review round.', 'flutter-pwa-wrapper' ); ?></p>

			<h2><?php esc_html_e( '2. Connect Firebase', 'flutter-pwa-wrapper' ); ?></h2>
			<?php if ( FPW_FCM::uses_key_file() ) : ?>
				<p>
					<?php
					if ( $credentials ) {
						/* translators: %s: Firebase project id */
						printf( esc_html__( 'The key is read from the file named by FPW_SERVICE_ACCOUNT_FILE in wp-config.php (project %s).', 'flutter-pwa-wrapper' ), '<code>' . esc_html( $credentials['project_id'] ) . '</code>' );
					} else {
						esc_html_e( 'FPW_SERVICE_ACCOUNT_FILE is set in wp-config.php, but that file cannot be read or is not a service account key.', 'flutter-pwa-wrapper' );
					}
					?>
				</p>
			<?php elseif ( $credentials ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: Firebase project id, 2: service account email */
						esc_html__( 'A key is saved for project %1$s (%2$s). It is not shown again.', 'flutter-pwa-wrapper' ),
						'<code>' . esc_html( $credentials['project_id'] ) . '</code>',
						esc_html( $credentials['client_email'] )
					);
					?>
				</p>
				<form method="post" action="<?php echo esc_url( $post_action ); ?>">
					<input type="hidden" name="action" value="fpw_remove_key">
					<?php wp_nonce_field( 'fpw_remove_key' ); ?>
					<?php submit_button( __( 'Remove key', 'flutter-pwa-wrapper' ), 'delete', 'fpw_remove_key_button', false ); ?>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'In the Firebase console open Project settings → Service accounts, click "Generate new private key" and paste the content of the downloaded file here.', 'flutter-pwa-wrapper' ); ?></p>
				<form method="post" action="<?php echo esc_url( $post_action ); ?>">
					<input type="hidden" name="action" value="fpw_save_key">
					<?php wp_nonce_field( 'fpw_save_key' ); ?>
					<textarea name="fpw_key" rows="6" class="large-text code" spellcheck="false" autocomplete="off" required placeholder='{ "type": "service_account", ... }'></textarea>
					<p class="description">
						<?php
						printf(
							/* translators: %s: line for wp-config.php */
							esc_html__( 'The key lets its holder send notifications to your app and is stored in the WordPress database. To keep it in a file outside the web folder instead, add %s to wp-config.php.', 'flutter-pwa-wrapper' ),
							"<code>define( 'FPW_SERVICE_ACCOUNT_FILE', '/path/to/key.json' );</code>"
						);
						?>
					</p>
					<?php submit_button( __( 'Save key', 'flutter-pwa-wrapper' ), 'primary', 'fpw_save_key_button' ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( '3. Settings', 'flutter-pwa-wrapper' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'fpw_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Permission', 'flutter-pwa-wrapper' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="fpw_settings[auto_ask]" value="1" <?php checked( $settings['auto_ask'] ); ?>>
								<?php esc_html_e( 'Ask for notification permission as soon as the app opens the site', 'flutter-pwa-wrapper' ); ?>
							</label>
							<p class="description">
								<?php
								/* translators: %s: shortcode */
								printf( esc_html__( 'Turn this off to ask with a button instead: %s', 'flutter-pwa-wrapper' ), '<code>[fpw_enable_push label="Enable notifications"]</code>' );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'New content', 'flutter-pwa-wrapper' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="fpw_settings[notify_on_publish]" value="1" <?php checked( $settings['notify_on_publish'] ); ?>>
								<?php esc_html_e( 'Send a notification to all devices when one of these is published:', 'flutter-pwa-wrapper' ); ?>
							</label>
							<fieldset style="margin-top:8px;">
								<?php foreach ( self::public_post_types() as $type ) : ?>
									<label style="margin-right:16px;">
										<input type="checkbox" name="fpw_settings[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, (array) $settings['post_types'], true ) ); ?>>
										<?php echo esc_html( $type->labels->singular_name ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( '4. Send a test notification', 'flutter-pwa-wrapper' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_action ); ?>">
				<input type="hidden" name="action" value="fpw_test_push">
				<?php wp_nonce_field( 'fpw_test_push' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fpw_title"><?php esc_html_e( 'Title', 'flutter-pwa-wrapper' ); ?></label></th>
						<td><input type="text" id="fpw_title" name="fpw_title" class="regular-text" required value="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="fpw_body"><?php esc_html_e( 'Text', 'flutter-pwa-wrapper' ); ?></label></th>
						<td><textarea id="fpw_body" name="fpw_body" rows="2" class="large-text"><?php esc_html_e( 'This is a test notification.', 'flutter-pwa-wrapper' ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="fpw_url"><?php esc_html_e( 'Opens', 'flutter-pwa-wrapper' ); ?></label></th>
						<td><input type="url" id="fpw_url" name="fpw_url" class="regular-text" value="<?php echo esc_attr( home_url( '/' ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="fpw_target"><?php esc_html_e( 'Send to', 'flutter-pwa-wrapper' ); ?></label></th>
						<td>
							<select id="fpw_target" name="fpw_target">
								<option value="me"><?php esc_html_e( 'My devices', 'flutter-pwa-wrapper' ); ?></option>
								<option value="all"><?php esc_html_e( 'All devices', 'flutter-pwa-wrapper' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( '"My devices" are the ones where you are logged in to this site inside the app.', 'flutter-pwa-wrapper' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Send notification', 'flutter-pwa-wrapper' ), 'secondary', 'fpw_test_push_button' ); ?>
			</form>
		</div>
		<?php
	}
}
