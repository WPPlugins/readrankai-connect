<?php
/**
 * Status events: when a post is published, scheduled, moved to the trash, deleted or edited, ReadRankAI is told at
 * the end of that request. Events wait in a small queue (the newest event per post); while any wait, one retry is
 * scheduled five minutes later (a single cron event each time, never a recurring schedule) until ReadRankAI accepts
 * them. Changes made by ReadRankAI's own signed requests are not sent back: it
 * already has their result. A health report goes once a day.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects and sends post status events.
 */
class RRAI_Connect_Events {

	const QUEUE_OPTION = 'rrai_connect_queue';
	const RETRY_HOOK   = 'rrai_connect_retry';
	const HEALTH_HOOK  = 'rrai_connect_health';
	const RETRY_DELAY  = 300;
	const MAX_QUEUE    = 500;
	const BATCH        = 50;

	/**
	 * Events added during this request.
	 *
	 * @var bool
	 */
	private static $pending = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 20 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ) );
		add_action( self::HEALTH_HOOK, array( __CLASS__, 'health' ) );
	}

	/**
	 * Schedules the daily health event, and a retry when events wait (Connect, and activation or update of a
	 * connected site).
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HEALTH_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::HEALTH_HOOK );
		}
		self::retry_later();
	}

	/**
	 * While events wait and the site is connected: one retry, five minutes from now, unless one is already scheduled.
	 * It is a single event; the retry schedules the next one only if events still wait after it.
	 */
	private static function retry_later() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( is_array( $queue ) && $queue && '' !== RRAI_Connect_Signer::get_key() && ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAY, self::RETRY_HOOK );
		}
	}

	/**
	 * Removes the scheduled events (Disconnect, deactivation, update).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::RETRY_HOOK );
		wp_clear_scheduled_hook( self::HEALTH_HOOK );
	}

	/**
	 * Whether events about this post are sent.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function watched( $post ) {
		return $post instanceof WP_Post && 'post' === $post->post_type && '' !== RRAI_Connect_Signer::get_key() && ! RRAI_Connect_Rest::in_signed_request();
	}

	/**
	 * The event fields of a post.
	 *
	 * @param WP_Post $post   Post.
	 * @param string  $event  status, edit or deleted.
	 * @param string  $status WordPress status to report.
	 * @return array
	 */
	private static function event( $post, $event, $status ) {
		return array(
			'id'           => (int) $post->ID,
			'event'        => $event,
			'status'       => $status,
			'link'         => 'publish' === $status ? (string) get_permalink( $post ) : '',
			'date_gmt'     => '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : mysql2date( 'Y-m-d\TH:i:s', $post->post_date_gmt, false ),
			'modified_gmt' => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'client_ref'   => (string) get_post_meta( $post->ID, RRAI_Connect_Rest::REF_META, true ),
			'at'           => time(),
		);
	}

	/**
	 * Adds an event to the queue; the newest event of a post replaces an older one.
	 *
	 * @param array $event Event.
	 */
	private static function queue( $event ) {
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		unset( $queue[ $event['id'] ] );
		$queue[ $event['id'] ] = $event;
		if ( count( $queue ) > self::MAX_QUEUE ) {
			$queue = array_slice( $queue, -self::MAX_QUEUE, null, true );
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		self::$pending = true;
	}

	/**
	 * Status changes: publish, future (scheduled), draft, pending, private, trash.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || in_array( $new_status, array( 'auto-draft', 'inherit', 'new' ), true ) || ! self::watched( $post ) ) {
			return;
		}
		self::queue( self::event( $post, 'status', $new_status ) );
	}

	/**
	 * Edits of a post whose status did not change (title or content).
	 *
	 * @param int     $post_id     Post id.
	 * @param WP_Post $post_after  Post after the update.
	 * @param WP_Post $post_before Post before the update.
	 */
	public static function on_updated( $post_id, $post_after, $post_before ) {
		if ( ! self::watched( $post_after ) || $post_after->post_status !== $post_before->post_status
			|| wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( $post_after->post_title === $post_before->post_title && $post_after->post_content === $post_before->post_content
			&& $post_after->post_name === $post_before->post_name ) {
			return;
		}
		self::queue( self::event( $post_after, 'edit', $post_after->post_status ) );
	}

	/**
	 * A post deleted for good.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function on_delete( $post_id, $post = null ) {
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! self::watched( $post ) ) {
			return;
		}
		self::queue( self::event( $post, 'deleted', 'deleted' ) );
	}

	/**
	 * At the end of a request that added events: send them.
	 */
	public static function flush() {
		if ( self::$pending ) {
			self::$pending = false;
			self::send_queue( 5 );
		}
	}

	/**
	 * The scheduled retry: send what is still waiting.
	 */
	public static function retry() {
		self::send_queue( 10 );
	}

	/**
	 * Sends up to BATCH waiting events; removes those ReadRankAI accepted. A retry is scheduled if any still wait.
	 *
	 * @param int $timeout Seconds to wait for ReadRankAI.
	 */
	private static function send_queue( $timeout ) {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( ! is_array( $queue ) || ! $queue || '' === RRAI_Connect_Signer::get_key() ) {
			return;
		}
		$batch  = array_slice( $queue, 0, self::BATCH, true );
		$result = RRAI_Connect_Client::send( 'events', array( 'events' => array_values( $batch ) ), $timeout );
		if ( $result['ok'] ) {
			// Events added meanwhile stay; those sent are removed unless a newer one replaced them.
			$now = get_option( self::QUEUE_OPTION, array() );
			$now = is_array( $now ) ? $now : array();
			foreach ( $batch as $id => $event ) {
				if ( isset( $now[ $id ] ) && $now[ $id ] === $event ) {
					unset( $now[ $id ] );
				}
			}
			update_option( self::QUEUE_OPTION, $now, false );
		}
		self::retry_later();
	}

	/**
	 * Once a day: versions, SEO plugin, the default author and what the ReadRankAI Agent user may do.
	 */
	public static function health() {
		if ( '' !== RRAI_Connect_Signer::get_key() ) {
			RRAI_Connect_Client::send( 'health', array( 'health' => RRAI_Connect_Client::health() ) );
		}
	}
}
