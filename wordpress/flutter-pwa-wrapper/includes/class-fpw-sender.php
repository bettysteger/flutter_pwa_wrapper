<?php
/**
 * Queues push notifications and sends them in batches with WP-Cron.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FPW_Sender {

	const QUEUE_OPTION  = 'fpw_queue';
	const RESULT_OPTION = 'fpw_last_result';
	const CRON_HOOK     = 'fpw_process_queue';
	const LOCK          = 'fpw_queue_lock';
	const BATCH         = 50;
	const MAX_RETRIES   = 5;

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
			'retries' => 0,
			'error'   => '',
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

		update_post_meta( $post->ID, '_fpw_sent', time() );
		self::enqueue( self::new_job( $push['title'], isset( $push['body'] ) ? $push['body'] : '', isset( $push['url'] ) ? $push['url'] : '' ) );
	}

	private static function read_queue() {
		// Another request may have changed the queue since this one last read it.
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$queue = get_option( self::QUEUE_OPTION, array() );
		return is_array( $queue ) ? array_values( $queue ) : array();
	}

	private static function write_queue( array $queue ) {
		if ( false === get_option( self::QUEUE_OPTION ) ) {
			add_option( self::QUEUE_OPTION, $queue, '', 'no' );
		} else {
			update_option( self::QUEUE_OPTION, $queue );
		}
	}

	public static function enqueue( array $job ) {
		$queue   = self::read_queue();
		$queue[] = $job;
		self::write_queue( $queue );
		self::schedule( 0 );
	}

	private static function schedule( $delay ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
		}
	}

	/**
	 * Sends for about 20 seconds, then hands the rest to the next cron run.
	 */
	public static function process_queue() {
		if ( get_transient( self::LOCK ) ) {
			self::schedule( MINUTE_IN_SECONDS );
			return;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		$queue = self::read_queue();
		$delay = 0;
		if ( $queue ) {
			$job      = $queue[0];
			$finished = self::run( $job, microtime( true ) + 20 );
			$delay    = $job['retries'] > 0 ? MINUTE_IN_SECONDS : 0;

			// Write back only this job: others may have been queued in the meantime.
			$queue = self::read_queue();
			foreach ( $queue as $index => $queued ) {
				if ( $queued['id'] === $job['id'] ) {
					if ( $finished ) {
						unset( $queue[ $index ] );
					} else {
						$queue[ $index ] = $job;
					}
				}
			}
			$queue = array_values( $queue );
			self::write_queue( $queue );
		}

		delete_transient( self::LOCK );
		if ( $queue ) {
			self::schedule( $delay );
		}
	}

	/**
	 * Works on a job until it is done or the deadline has passed.
	 *
	 * @param array $job      Job from new_job(), updated in place.
	 * @param float $deadline Timestamp from microtime( true ).
	 * @return bool True when the job is finished.
	 */
	public static function run( array &$job, $deadline ) {
		do {
			$rows = FPW_Tokens::get_batch( $job['last_id'], self::BATCH, $job['user_id'] );

			foreach ( $rows as $row ) {
				$result = FPW_FCM::send( $row->token, $job );

				if ( 'fatal' === $result['status'] ) {
					return self::finish( $job, $result['error'] );
				}
				if ( 'retry' === $result['status'] ) {
					$job['error'] = $result['error'];
					$job['retries']++;
					return $job['retries'] > self::MAX_RETRIES ? self::finish( $job, $result['error'] ) : false;
				}

				if ( 'ok' === $result['status'] ) {
					$job['sent']++;
				} elseif ( 'unregistered' === $result['status'] ) {
					FPW_Tokens::delete( $row->id );
					$job['removed']++;
				} else {
					$job['failed']++;
					$job['error'] = $result['error'];
				}

				$job['last_id'] = (int) $row->id;
				$job['retries'] = 0;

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

	public static function pending_jobs() {
		return count( self::read_queue() );
	}
}
