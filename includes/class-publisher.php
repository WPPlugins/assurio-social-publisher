<?php
/**
 * Queue and publishing logic.
 *
 * Flow:
 * 1. The editor ticks destinations in the metabox and picks a moment: "when published",
 *    "at a set time" or "share now" (button, only for published posts).
 * 2. On publication (or at the set time) a dispatch job runs a few seconds later. The delay
 *    matters in the block editor: it saves metaboxes in a second request right after publishing.
 * 3. Dispatch queues one job per destination; each job talks to the network and stores the outcome
 *    per destination in post meta. Temporary errors are retried (5 min, 15 min, 1 hour).
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Publisher.
 */
final class Publisher {

	const RETRY_DELAYS   = array( 300, 900, 3600 );
	const DISPATCH_DELAY = 20;

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( Plugin::CRON_DISPATCH, array( __CLASS__, 'dispatch' ), 10, 2 );
		add_action( Plugin::CRON_JOB, array( __CLASS__, 'run_job' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'unschedule_all' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'unschedule_all' ) );
	}

	/**
	 * A supported post became public: dispatch shortly.
	 *
	 * @param string  $new_status New.
	 * @param string  $old_status Old.
	 * @param WP_Post $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, Plugin::post_types(), true ) ) {
			return;
		}
		self::schedule_dispatch( $post->ID, 'publish', time() + self::DISPATCH_DELAY );
	}

	/**
	 * Schedule a dispatch (deduplicated by WordPress for identical args within 10 minutes).
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  publish|schedule.
	 * @param int    $when    Timestamp.
	 */
	public static function schedule_dispatch( $post_id, $reason, $when ) {
		$args = array( (int) $post_id, $reason );
		$next = wp_next_scheduled( Plugin::CRON_DISPATCH, $args );
		if ( $next ) {
			if ( 'schedule' !== $reason || abs( $next - $when ) < 5 ) {
				return;
			}
			wp_unschedule_event( $next, Plugin::CRON_DISPATCH, $args );
		}
		wp_schedule_single_event( (int) $when, Plugin::CRON_DISPATCH, $args );
	}

	/**
	 * Remove every pending job of a post.
	 *
	 * @param int $post_id Post id.
	 */
	public static function unschedule_all( $post_id ) {
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			return;
		}
		foreach ( $crons as $timestamp => $hooks ) {
			foreach ( array( Plugin::CRON_JOB, Plugin::CRON_DISPATCH ) as $hook ) {
				if ( empty( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( $hooks[ $hook ] as $event ) {
					if ( isset( $event['args'][0] ) && (int) $event['args'][0] === (int) $post_id ) {
						wp_unschedule_event( $timestamp, $hook, $event['args'] );
					}
				}
			}
		}
	}

	/**
	 * Decide what to share for a post and queue the jobs.
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  publish|schedule.
	 */
	public static function dispatch( $post_id, $reason = 'publish' ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, Plugin::post_types(), true ) ) {
			return;
		}

		$when = (string) get_post_meta( $post_id, Metabox::META_WHEN, true );
		if ( 'publish' === $reason && 'publish' !== $when ) {
			return;
		}
		if ( 'schedule' === $reason && 'schedule' !== $when ) {
			return;
		}

		if ( 'publish' !== $post->post_status ) {
			if ( 'schedule' === $reason ) {
				// Time reached but the post is not public (yet): try again later, give up after a day.
				$at = (int) get_post_meta( $post_id, Metabox::META_AT, true );
				if ( $at && time() - $at < DAY_IN_SECONDS ) {
					wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, Plugin::CRON_DISPATCH, array( (int) $post_id, 'schedule' ) );
				}
			}
			return;
		}

		$offset = 0;
		foreach ( Metabox::targets( $post_id ) as $dest ) {
			$state = self::state( $post_id, $dest );
			if ( in_array( $state, array( 'done', 'test' ), true ) ) {
				continue;
			}
			if ( in_array( $state, array( 'queued', 'running' ), true ) ) {
				// Skip unless the job got stuck (PHP timeout, cron lost): then queue it again.
				$status = self::status( $post_id, $dest );
				$since  = isset( $status['time'] ) ? (int) $status['time'] : 0;
				if ( $since && time() - $since < HOUR_IN_SECONDS ) {
					continue;
				}
			}
			self::queue( $post_id, $dest, $offset, $reason );
			$offset += 5;
		}
	}

	/**
	 * Queue one destination.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination key.
	 * @param int    $delay   Seconds.
	 * @param string $reason  publish|schedule|manual. Checked again when the job runs.
	 */
	public static function queue( $post_id, $dest, $delay = 0, $reason = 'publish' ) {
		self::set_status(
			$post_id,
			$dest,
			array(
				'state'    => 'queued',
				'attempts' => 0,
				'error'    => '',
				'time'     => time(),
				'reason'   => (string) $reason,
			)
		);
		wp_schedule_single_event( time() + max( 0, (int) $delay ), Plugin::CRON_JOB, array( (int) $post_id, (string) $dest ) );
	}

	/**
	 * Cron job for one destination.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination key.
	 */
	public static function run_job( $post_id, $dest ) {
		$lock = 'assurio_sp_lock_' . md5( $post_id . '|' . $dest );
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, 3 * MINUTE_IN_SECONDS );

		// Already shared in the meantime (for example with "Share now"): never post twice.
		if ( in_array( self::state( $post_id, $dest ), array( 'done', 'test' ), true ) ) {
			delete_transient( $lock );
			return;
		}

		// The editor may have changed their mind after the job was queued: check again.
		if ( ! self::still_wanted( $post_id, $dest ) ) {
			self::cancel( $post_id, $dest );
			delete_transient( $lock );
			return;
		}

		$result = self::publish_now( $post_id, $dest );

		if ( is_wp_error( $result ) && Meta_Client::is_transient( $result ) ) {
			$status   = self::status( $post_id, $dest );
			$attempts = isset( $status['attempts'] ) ? (int) $status['attempts'] : 1;
			if ( $attempts <= count( self::RETRY_DELAYS ) ) {
				$delay = self::RETRY_DELAYS[ $attempts - 1 ];
				self::set_status(
					$post_id,
					$dest,
					array(
						'state' => 'queued',
						'time'  => time(),
					)
				);
				wp_schedule_single_event( time() + $delay, Plugin::CRON_JOB, array( (int) $post_id, (string) $dest ) );
				Logger::add(
					'info',
					/* translators: %d: minutes */
					sprintf( __( 'Temporary problem, new attempt in %d minutes.', 'assurio-social-publisher' ), (int) round( $delay / 60 ) ),
					$post_id,
					$dest
				);
			}
		}

		delete_transient( $lock );
	}

	/**
	 * Does the editor still want this queued job? The destination must still be ticked, and an
	 * automatic job must still match the chosen moment ("Do not share" cancels everything automatic).
	 * A "Share now" retry only needs the destination to be ticked: the editor pressed the button.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination key.
	 * @return bool
	 */
	public static function still_wanted( $post_id, $dest ) {
		if ( ! in_array( $dest, Metabox::targets( $post_id ), true ) ) {
			return false;
		}
		$status = self::status( $post_id, $dest );
		$reason = isset( $status['reason'] ) ? (string) $status['reason'] : '';
		if ( 'manual' === $reason ) {
			return true;
		}
		$when = (string) get_post_meta( $post_id, Metabox::META_WHEN, true );
		if ( 'none' === $when ) {
			return false;
		}
		// Jobs queued before the reason was stored only get the checks above.
		if ( '' === $reason ) {
			return true;
		}
		if ( $reason !== $when ) {
			return false;
		}
		if ( 'schedule' === $reason ) {
			// Postponed after queueing (for example during a retry): the new dispatch queues it again.
			$at = (int) get_post_meta( $post_id, Metabox::META_AT, true );
			return $at && $at <= time() + MINUTE_IN_SECONDS;
		}
		return true;
	}

	/**
	 * Cancel a queued destination: remove its pending job and mark it cancelled.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination key.
	 */
	public static function cancel( $post_id, $dest ) {
		$args = array( (int) $post_id, (string) $dest );
		$next = wp_next_scheduled( Plugin::CRON_JOB, $args );
		while ( $next ) {
			wp_unschedule_event( $next, Plugin::CRON_JOB, $args );
			$next = wp_next_scheduled( Plugin::CRON_JOB, $args );
		}
		self::set_status(
			$post_id,
			$dest,
			array(
				'state' => 'cancelled',
				'time'  => time(),
				'error' => '',
			)
		);
		/* translators: %s: destination */
		Logger::add( 'info', sprintf( __( 'Not shared on %s: the editor removed it or chose not to share.', 'assurio-social-publisher' ), Connections::label( $dest ) ), $post_id, $dest );
	}

	/**
	 * Cancel every queued job of a post that the editor no longer wants.
	 *
	 * @param int $post_id Post id.
	 */
	public static function cancel_unwanted( $post_id ) {
		foreach ( self::statuses( $post_id ) as $dest => $status ) {
			$state = isset( $status['state'] ) ? (string) $status['state'] : '';
			if ( 'queued' === $state && ! self::still_wanted( $post_id, (string) $dest ) ) {
				self::cancel( $post_id, (string) $dest );
			}
		}
	}

	/**
	 * Publish a post to one destination right now.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination key.
	 * @return array|WP_Error Status array on success.
	 */
	public static function publish_now( $post_id, $dest ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'assurio_sp_no_post', __( 'Post not found.', 'assurio-social-publisher' ) );
		}

		$prev     = self::status( $post_id, $dest );
		$attempts = ( isset( $prev['attempts'] ) ? (int) $prev['attempts'] : 0 ) + 1;
		self::set_status(
			$post_id,
			$dest,
			array(
				'state'    => 'running',
				'attempts' => $attempts,
				'time'     => time(),
			)
		);

		if ( 'publish' !== $post->post_status ) {
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_not_public', __( 'The post is not published, so it was not shared.', 'assurio-social-publisher' ) ), 'cancelled' );
		}

		$destination = Connections::destination( $dest );
		if ( ! $destination ) {
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_unknown_dest', __( 'This account is no longer connected.', 'assurio-social-publisher' ) ) );
		}

		$network = $destination['network'];
		$handler = Networks::get( $network );
		if ( ! Networks::is_core( $network ) && ( ! $handler || ! is_callable( $handler['publish'] ) ) ) {
			/* translators: %s: network name */
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_no_network', sprintf( __( '%s is not available. Is the add-on still active?', 'assurio-social-publisher' ), Networks::label( $network ) ) ) );
		}
		$text = Template::render( $post, $network, Metabox::custom_text( $post_id, $network ), $dest );
		$link = Template::url( $post, $network );

		if ( Plugin::is_test_mode() ) {
			$detail = 'instagram' === $network ? self::test_image_note( $post_id ) : $link;
			$status = array(
				'state'     => 'test',
				'time'      => time(),
				'remote_id' => '',
				'url'       => '',
				'error'     => '',
				'text'      => $text,
			);
			self::set_status( $post_id, $dest, $status );
			Logger::add(
				'test',
				/* translators: 1: destination, 2: text, 3: link or image info */
				sprintf( __( 'TEST MODE, nothing sent to %1$s. Text: "%2$s" | %3$s', 'assurio-social-publisher' ), Connections::label( $dest ), $text, $detail ),
				$post_id,
				$dest
			);
			return $status;
		}

		$token = Connections::token_for( $dest );
		if ( '' === $token ) {
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_no_token', __( 'No valid access token. Reconnect the account in the settings.', 'assurio-social-publisher' ) ) );
		}

		if ( 'facebook' === $network ) {
			$client = new Meta_Client();
			if ( Plugin::setting( 'refresh_og', 1 ) ) {
				// Scrape the exact link that is posted (with UTM tags): Facebook caches per URL.
				$client->scrape( $link );
			}
			$res = $client->facebook_link_post( $destination['id'], $token, $text, $link );
			if ( is_wp_error( $res ) ) {
				return self::fail( $post_id, $dest, $res );
			}
			$remote = isset( $res['id'] ) ? (string) $res['id'] : '';
			return self::succeed( $post_id, $dest, $remote, $remote ? 'https://www.facebook.com/' . $remote : '', $text );
		}

		if ( ! Networks::is_core( $network ) ) {
			$res = call_user_func(
				$handler['publish'],
				array(
					'post'        => $post,
					'destination' => $destination,
					'token'       => $token,
					'text'        => $text,
					'link'        => $link,
					'status'      => $prev,
				)
			);
			if ( is_wp_error( $res ) ) {
				return self::fail( $post_id, $dest, $res );
			}
			return self::succeed( $post_id, $dest, isset( $res['id'] ) ? (string) $res['id'] : '', isset( $res['url'] ) ? (string) $res['url'] : '', $text );
		}

		// Instagram.
		$client = new Meta_Client();
		if ( ! Plugin::site_is_public() ) {
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_not_public_site', __( 'Instagram has to download the image from this site, but the site is not publicly reachable (local or test address).', 'assurio-social-publisher' ) ) );
		}

		$container = isset( $prev['container'] ) ? (string) $prev['container'] : '';
		if ( '' === $container ) {
			$attachment = Image::attachment_for( $post_id );
			if ( ! $attachment ) {
				return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_no_image', __( 'Instagram needs an image. Set a featured image or choose an image in the box.', 'assurio-social-publisher' ) ) );
			}
			$image_url = Image::instagram_url( $attachment );
			if ( is_wp_error( $image_url ) ) {
				return self::fail( $post_id, $dest, $image_url );
			}
			$res = $client->instagram_create_container( $destination['id'], $token, $image_url, $text );
			if ( is_wp_error( $res ) ) {
				return self::fail( $post_id, $dest, $res );
			}
			$container = isset( $res['id'] ) ? (string) $res['id'] : '';
			self::set_status( $post_id, $dest, array( 'container' => $container ) );
		}

		$ready = false;
		for ( $i = 0; $i < 6; $i++ ) {
			$check = $client->instagram_container_status( $container, $token );
			if ( is_wp_error( $check ) ) {
				return self::fail( $post_id, $dest, $check );
			}
			$code = isset( $check['status_code'] ) ? (string) $check['status_code'] : '';
			if ( 'FINISHED' === $code ) {
				$ready = true;
				break;
			}
			if ( in_array( $code, array( 'ERROR', 'EXPIRED' ), true ) ) {
				self::set_status( $post_id, $dest, array( 'container' => '' ) );
				$msg = isset( $check['status'] ) ? (string) $check['status'] : $code;
				/* translators: %s: status text from Instagram */
				return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_ig_container', sprintf( __( 'Instagram could not process the image: %s', 'assurio-social-publisher' ), $msg ) ) );
			}
			if ( 'PUBLISHED' === $code ) {
				$ready = true;
				break;
			}
			sleep( 3 );
		}

		if ( ! $ready ) {
			return self::fail( $post_id, $dest, new WP_Error( 'assurio_sp_ig_pending', __( 'Instagram is still processing the image.', 'assurio-social-publisher' ), array( 'transient' => true ) ) );
		}

		$res = $client->instagram_publish( $destination['id'], $token, $container );
		if ( is_wp_error( $res ) ) {
			return self::fail( $post_id, $dest, $res );
		}
		$media_id = isset( $res['id'] ) ? (string) $res['id'] : '';
		$url      = $media_id ? $client->instagram_permalink( $media_id, $token ) : '';
		return self::succeed( $post_id, $dest, $media_id, $url, $text );
	}

	/**
	 * Note for test mode about the Instagram image.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function test_image_note( $post_id ) {
		$attachment = Image::attachment_for( $post_id );
		if ( ! $attachment ) {
			return __( 'no image (Instagram would refuse this)', 'assurio-social-publisher' );
		}
		$url = Image::instagram_url( $attachment );
		return is_wp_error( $url ) ? $url->get_error_message() : $url;
	}

	/**
	 * Store success.
	 *
	 * @param int    $post_id   Post id.
	 * @param string $dest      Destination.
	 * @param string $remote_id Remote id.
	 * @param string $url       Remote url.
	 * @param string $text      Text sent.
	 * @return array
	 */
	private static function succeed( $post_id, $dest, $remote_id, $url, $text ) {
		$status = array(
			'state'     => 'done',
			'time'      => time(),
			'remote_id' => $remote_id,
			'url'       => $url,
			'error'     => '',
			'container' => '',
			'text'      => $text,
		);
		self::set_status( $post_id, $dest, $status );
		/* translators: %s: destination */
		Logger::add( 'success', sprintf( __( 'Shared on %s.', 'assurio-social-publisher' ), Connections::label( $dest ) ), $post_id, $dest, $url );

		/**
		 * Fires after a successful share.
		 *
		 * @param int    $post_id Post id.
		 * @param string $dest    Destination key.
		 * @param array  $status  Status.
		 */
		do_action( 'assurio_sp_shared', $post_id, $dest, $status );
		return self::status( $post_id, $dest );
	}

	/**
	 * Store failure.
	 *
	 * @param int      $post_id Post id.
	 * @param string   $dest    Destination.
	 * @param WP_Error $error   Error.
	 * @param string   $state   error|cancelled.
	 * @return WP_Error
	 */
	private static function fail( $post_id, $dest, WP_Error $error, $state = 'error' ) {
		self::set_status(
			$post_id,
			$dest,
			array(
				'state' => $state,
				'time'  => time(),
				'error' => $error->get_error_message(),
			)
		);
		/* translators: 1: destination, 2: error */
		Logger::add( 'error', sprintf( __( 'Not shared on %1$s: %2$s', 'assurio-social-publisher' ), Connections::label( $dest ), $error->get_error_message() ), $post_id, $dest );

		/**
		 * Fires after a failed share attempt.
		 *
		 * @param int      $post_id Post id.
		 * @param string   $dest    Destination key.
		 * @param WP_Error $error   Error.
		 */
		do_action( 'assurio_sp_share_failed', $post_id, $dest, $error );
		return $error;
	}

	/* ------------------------------------------------------------------ Status helpers */

	/**
	 * All statuses of a post.
	 *
	 * @param int $post_id Post id.
	 * @return array dest => status.
	 */
	public static function statuses( $post_id ) {
		$all = get_post_meta( $post_id, Metabox::META_STATUS, true );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Status of one destination.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination.
	 * @return array
	 */
	public static function status( $post_id, $dest ) {
		$all = self::statuses( $post_id );
		return isset( $all[ $dest ] ) && is_array( $all[ $dest ] ) ? $all[ $dest ] : array();
	}

	/**
	 * State string ('' = never).
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination.
	 * @return string
	 */
	public static function state( $post_id, $dest ) {
		$status = self::status( $post_id, $dest );
		return isset( $status['state'] ) ? (string) $status['state'] : '';
	}

	/**
	 * Merge into the status of a destination.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination.
	 * @param array  $data    Data.
	 */
	public static function set_status( $post_id, $dest, array $data ) {
		$all          = self::statuses( $post_id );
		$current      = isset( $all[ $dest ] ) && is_array( $all[ $dest ] ) ? $all[ $dest ] : array();
		$all[ $dest ] = array_merge( $current, $data );
		update_post_meta( $post_id, Metabox::META_STATUS, $all );
	}

	/**
	 * Forget the status of a destination so it can be shared again.
	 *
	 * @param int    $post_id Post id.
	 * @param string $dest    Destination.
	 */
	public static function reset( $post_id, $dest ) {
		$all = self::statuses( $post_id );
		unset( $all[ $dest ] );
		update_post_meta( $post_id, Metabox::META_STATUS, $all );
	}
}
