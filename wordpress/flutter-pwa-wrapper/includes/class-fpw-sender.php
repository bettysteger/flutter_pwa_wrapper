<?php
/**
 * Queues push notifications and sends them in batches with WP-Cron.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_Sender {

	const JOB_PREFIX    = 'fpw_job_';
	const RESULT_OPTION = 'fpw_last_result';
	const CRON_HOOK     = 'fpw_process_queue';
	const LOCK          = 'fpw_queue';
	const BATCH         = 50;
	const MAX_RETRIES   = 5;
	const MAX_GIVEN_UP  = 3;

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'process_queue' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public static function new_job( $title, $body = '', $url = '', $user_id = null ) {
		return array(
			'id'      => wp_generate_uuid4(),
			'title'   => self::shorten( $title, 120 ),
			'body'    => self::shorten( $body, 240 ),
			'url'     => esc_url_raw( (string) $url ),
			'user_id' => null === $user_id ? null : (int) $user_id,
			'last_id' => 0,
			'sent'    => 0,
			'failed'  => 0,
			'removed' => 0,
			'retries'    => 0,
			'given_up'   => 0,
			'not_before' => 0,
			'error'      => '',
			'aborted' => false,
		);
	}

	private static function shorten( $text, $length ) {
		$text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $length ) {
			$text = rtrim( mb_substr( $text, 0, $length - 1 ) ) . '…';
		}
		return $text;
	}

	/**
	 * Sends a push notification when a post is published for the first time.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		$settings = fpw_get_settings();
		if ( ! $settings['notify_on_publish'] || ! in_array( $post->post_type, (array) $settings['post_types'], true ) ) {
			return;
		}
		if ( '' !== $post->post_password || get_post_meta( $post->ID, '_fpw_sent', true ) ) {
			return;
		}

		$text = '' !== $post->post_excerpt ? $post->post_excerpt : wp_trim_words( strip_shortcodes( $post->post_content ), 30, '…' );
		$push = array(
			'title' => get_the_title( $post ),
			'body'  => $text,
			'url'   => get_permalink( $post ),
		);

		/**
		 * Change the push notification of a published post, or return false to send none.
		 *
		 * @param array|false $push Title, body and url.
		 * @param WP_Post     $post The published post.
		 */
		$push = apply_filters( 'fpw_post_push', $push, $post );
		if ( ! is_array( $push ) || empty( $push['title'] ) ) {
			return;
		}

		// Mark the post only once the job is stored, so a failed write is tried again.
		if ( self::enqueue( self::new_job( $push['title'], isset( $push['body'] ) ? $push['body'] : '', isset( $push['url'] ) ? $push['url'] : '' ) ) ) {
			update_post_meta( $post->ID, '_fpw_sent', time() );
		}
	}

	/* -----------------------------------------------------------------
	 * Queue: one option per job, so that requests which add jobs and the
	 * cron run which works on them never overwrite each other.
	 * --------------------------------------------------------------- */

	/**
	 * @return array<string,array> Queued jobs by option name, oldest first.
	 */
	private static function jobs() {
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC",
				$wpdb->esc_like( self::JOB_PREFIX ) . '%'
			)
		);

		$jobs = array();
		foreach ( $names as $name ) {
			$job = get_option( $name );
			if ( is_array( $job ) && isset( $job['id'] ) ) {
				$jobs[ $name ] = $job;
			}
		}
		return $jobs;
	}

	/**
	 * @return bool False when the job could not be stored.
	 */
	private static function save_job( array $job ) {
		$name = self::JOB_PREFIX . $job['id'];
		if ( false === get_option( $name ) ) {
			return add_option( $name, $job, '', 'no' );
		}
		update_option( $name, $job, false );
		return get_option( $name ) === $job;
	}

	/**
	 * @return bool False when the job could not be stored.
	 */
	public static function enqueue( array $job ) {
		if ( ! self::save_job( $job ) ) {
			return false;
		}
		self::schedule( max( 0, (int) $job['not_before'] - time() ) );
		return true;
	}

	/**
	 * Stores a job and starts sending it in this request.
	 *
	 * @param array $job     Job from new_job().
	 * @param int   $seconds How long to send before the rest is left to WP-Cron.
	 * @return array|null The job as far as it got, with `finished` set. Null when it could not be stored.
	 */
	public static function send_now( array $job, $seconds ) {
		if ( ! self::enqueue( $job ) ) {
			return null;
		}
		$processed = self::process_queue( $job['id'], $seconds );

		// Not started, because another request is sending: it stays queued as it is.
		if ( null === $processed ) {
			$job['finished'] = false;
			return $job;
		}
		return $processed;
	}

	public static function pending_jobs() {
		return count( self::jobs() );
	}

	public static function activate() {
		// Jobs that were waiting when the plugin was deactivated.
		self::schedule_next();
	}

	private static function schedule( $delay ) {
		$when = time() + $delay;
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		wp_schedule_single_event( $when, self::CRON_HOOK );
	}

	/**
	 * Sets the one cron event to the moment the next job may run.
	 */
	private static function schedule_next() {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		$jobs = self::jobs();
		if ( $jobs ) {
			$earliest = min( wp_list_pluck( $jobs, 'not_before' ) );
			wp_schedule_single_event( max( time(), (int) $earliest ), self::CRON_HOOK );
		}
	}

	/**
	 * Only one request may send at a time, or devices would get notifications twice.
	 */
	private static function lock() {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		return WP_Upgrader::create_lock( self::LOCK, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Sends for about 20 seconds, then hands the rest to the next cron run.
	 *
	 * @param string|null $only_id Work on this job only.
	 * @param int         $seconds How long to send.
	 * @return array|null The job that was worked on, with `finished` set. Null when none was.
	 */
	public static function process_queue( $only_id = null, $seconds = 20 ) {
		// WP-Cron has already removed the event that started this run. Book the next
		// one now, so the queue is picked up again if this request dies while sending.
		self::schedule( MINUTE_IN_SECONDS );

		if ( ! self::lock() ) {
			return null;
		}

		$processed = null;
		foreach ( self::jobs() as $name => $job ) {
			// A job that was told to wait must not hold up the ones behind it.
			if ( (int) $job['not_before'] > time() || ( $only_id && $only_id !== $job['id'] ) ) {
				continue;
			}
			$finished = self::run( $job, microtime( true ) + $seconds );
			if ( $finished ) {
				delete_option( $name );
			} else {
				self::save_job( $job );
			}
			$processed             = $job;
			$processed['finished'] = $finished;
			break;
		}

		WP_Upgrader::release_lock( self::LOCK );
		self::schedule_next();
		return $processed;
	}

	/**
	 * Works on a job until it is done or the deadline has passed.
	 *
	 * @param array $job      Job from new_job(), updated in place.
	 * @param float $deadline Timestamp from microtime( true ).
	 * @return bool True when the job is finished. When it is not, `not_before`
	 *              says when to continue.
	 */
	public static function run( array &$job, $deadline ) {

		do {
			$rows = FPW_Tokens::get_batch( $job['last_id'], self::BATCH, $job['user_id'] );

			if ( null === $rows ) {
				// The device list could not be read: stay at this position and try again later.
				$job['error'] = __( 'The device list could not be read from the database.', 'flutter-pwa-wrapper' );
				$job['retries']++;
				if ( $job['retries'] > self::MAX_RETRIES ) {
					return self::finish( $job, $job['error'] );
				}
				$job['not_before'] = time() + MINUTE_IN_SECONDS * pow( 2, $job['retries'] - 1 );
				return false;
			}

			foreach ( $rows as $row ) {
				$result = FPW_FCM::send( $row->token, $job );

				if ( 'fatal' === $result['status'] ) {
					return self::finish( $job, $result['error'] );
				}
				if ( 'retry' === $result['status'] ) {
					$job['error'] = $result['error'];
					$job['retries']++;

					// Wait 1, 2, 4, 8, 16 minutes, or as long as the server asks. If it asks for more
					// than a day, the notification would be stale by then: give up without retrying early.
					if ( $job['retries'] <= self::MAX_RETRIES && $result['retry_after'] <= DAY_IN_SECONDS ) {
						$backoff           = MINUTE_IN_SECONDS * pow( 2, $job['retries'] - 1 );
						$job['not_before'] = time() + max( $backoff, $result['retry_after'] );
						return false;
					}

					// Give up on this device. If the devices before it gave up too,
					// the problem is not the device, so stop.
					$job['given_up']++;
					if ( $job['given_up'] >= self::MAX_GIVEN_UP ) {
						return self::finish( $job, $result['error'] );
					}
					$job['failed']++;
				} else {
					$job['given_up'] = 0;
				}

				if ( 'retry' === $result['status'] ) {
					// Counted as failed above.
				} elseif ( 'ok' === $result['status'] ) {
					$job['sent']++;
				} elseif ( 'unregistered' === $result['status'] ) {
					FPW_Tokens::delete( $row->id );
					$job['removed']++;
				} else {
					$job['failed']++;
					$job['error'] = $result['error'];
				}

				$job['last_id']    = (int) $row->id;
				$job['retries']    = 0;
				$job['not_before'] = 0;

				// Store the position after every device, so that an interrupted request
				// can repeat at most the one device it was sending to. If it cannot be
				// stored, stop here rather than send on from a position that is not saved.
				if ( ! self::save_job( $job ) ) {
					$job['error']      = __( 'The progress could not be saved to the database.', 'flutter-pwa-wrapper' );
					$job['not_before'] = time() + MINUTE_IN_SECONDS;
					return false;
				}

				if ( microtime( true ) >= $deadline ) {
					return false;
				}
			}
		} while ( count( $rows ) === self::BATCH );

		return self::finish( $job );
	}

	private static function finish( array &$job, $fatal_error = null ) {
		if ( null !== $fatal_error ) {
			$job['error']   = $fatal_error;
			$job['aborted'] = true;
		}
		update_option(
			self::RESULT_OPTION,
			array(
				'time'    => time(),
				'title'   => $job['title'],
				'sent'    => $job['sent'],
				'failed'  => $job['failed'],
				'removed' => $job['removed'],
				'error'   => $job['error'],
				'aborted' => $job['aborted'],
			),
			false
		);
		return true;
	}
}
