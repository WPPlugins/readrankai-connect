<?php
/**
 * What ReadRankAI made on this site, and the one way it may trash it.
 *
 * Posts and pages ReadRankAI makes keep the site owner as author. The agent role has no delete right of any kind;
 * /posts/remove trashes through a per-item permission instead (allow_trash): WordPress's delete_post is allowed for
 * one item only while all of these hold: the user is the ReadRankAI Agent, a signed ReadRankAI request is being
 * answered, that request is /posts/remove for this item, the item is a post or page carrying ReadRankAI's client
 * reference, and the item is in this plugin's own record of what it made with that same reference. Trash only, never
 * a permanent delete. Every unpublish and trash is written to the plugin's own log.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The record of made items, the log and /posts/remove.
 */
class RRAI_Connect_Owned {

	const RECORD_OPTION  = 'rrai_connect_made';          // Post id => the client reference it was made with.
	const RECORD_VERSION = '1';
	const RECORD_VER_OPT = 'rrai_connect_made_version';  // Set once the record holds what earlier versions made.
	const LOG_OPTION     = 'rrai_connect_log';           // Unpublish and trash, newest last.
	const LOG_KEEP       = 500;

	/**
	 * The post /posts/remove is trashing right now (0 otherwise).
	 *
	 * @var int
	 */
	private static $trashing = 0;

	/**
	 * Hooks: the per-item trash permission (after the agent's capability ceiling, which runs at 999) and the record of
	 * what earlier versions made.
	 */
	public static function init() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'allow_trash' ), 1000, 4 );
		add_filter( 'pre_delete_post', array( __CLASS__, 'no_delete' ), 999, 2 );
		add_action( 'init', array( __CLASS__, 'fill_record' ), 12 );
	}

	/**
	 * The record: post id => client reference.
	 *
	 * @return array
	 */
	private static function record() {
		$r = get_option( self::RECORD_OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Adds a post or page ReadRankAI made to the record.
	 *
	 * @param int    $id  Post id.
	 * @param string $ref Its client reference.
	 */
	public static function add( $id, $ref ) {
		$id  = (int) $id;
		$ref = (string) $ref;
		if ( $id <= 0 || '' === $ref || ! in_array( get_post_type( $id ), RRAI_Connect_Rest::CONTENT_TYPES, true ) ) {
			return;
		}
		$r = self::record();
		if ( isset( $r[ $id ] ) && $r[ $id ] === $ref ) {
			return;
		}
		$r[ $id ] = $ref;
		update_option( self::RECORD_OPTION, $r, false );
	}

	/**
	 * Versions before 1.4.0 kept no record apart from the client reference on each post. Once, the posts and pages
	 * that carry one are written into the record with it (media items never: they are not removed).
	 *
	 * 1.3.x gave each post it made its own reference (a retry with the same reference returned the post made before),
	 * so a reference found on two or more items means a copy (a duplicate-post plugin or an import copies the meta):
	 * none of them is taken in, since which one ReadRankAI made cannot be told. Neither is an item Yoast Duplicate Post
	 * marks as a copy. Those items can still be trashed by the site's own users, never by the agent.
	 */
	public static function fill_record() {
		if ( get_option( self::RECORD_VER_OPT ) === self::RECORD_VERSION ) {
			return;
		}
		$ids  = get_posts(
			array(
				'post_type'        => RRAI_Connect_Rest::CONTENT_TYPES,
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'meta_key'         => RRAI_Connect_Rest::REF_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, on update.
				'fields'           => 'ids',
				'posts_per_page'   => -1,
				'no_found_rows'    => true,
			)
		);
		$refs = array();
		foreach ( $ids as $id ) {
			$refs[ (int) $id ] = (string) get_post_meta( $id, RRAI_Connect_Rest::REF_META, true );
		}
		$count = array_count_values( array_filter( $refs, 'strlen' ) );
		$r     = self::record();
		foreach ( $refs as $id => $ref ) {
			if ( '' !== $ref && 1 === $count[ $ref ] && ! metadata_exists( 'post', $id, '_dp_original' ) && ! isset( $r[ $id ] ) ) {
				$r[ $id ] = $ref;
			}
		}
		update_option( self::RECORD_OPTION, $r, false );
		update_option( self::RECORD_VER_OPT, self::RECORD_VERSION, false );
	}

	/**
	 * Whether ReadRankAI made this post or page: it carries a client reference, and the record holds it with the same
	 * reference.
	 *
	 * @param WP_Post|null $post Post.
	 * @return bool
	 */
	public static function made( $post ) {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) ) {
			return false;
		}
		$ref = (string) get_post_meta( $post->ID, RRAI_Connect_Rest::REF_META, true );
		$r   = self::record();
		return '' !== $ref && isset( $r[ $post->ID ] ) && hash_equals( (string) $r[ $post->ID ], $ref );
	}

	/**
	 * The per-item trash permission. Changes nothing unless every condition holds; then delete_post for that one item
	 * needs only "read". No other capability, user, item or route is touched.
	 *
	 * @param array  $caps    Primitive capabilities the check needs.
	 * @param string $cap     Capability checked.
	 * @param int    $user_id User id.
	 * @param array  $args    Arguments (the post).
	 * @return array
	 */
	public static function allow_trash( $caps, $cap, $user_id, $args ) {
		if ( 'delete_post' !== $cap || 0 === self::$trashing || ! RRAI_Connect_Rest::in_signed_request() ) {
			return $caps;
		}
		if ( ! RRAI_Connect_Agent::user() || ! RRAI_Connect_Agent::is_agent( $user_id ) || (int) get_current_user_id() !== (int) $user_id ) {
			return $caps;
		}
		$id = isset( $args[0] ) ? ( $args[0] instanceof WP_Post ? (int) $args[0]->ID : (int) $args[0] ) : 0;
		if ( $id !== self::$trashing || ! self::made( get_post( $id ) ) ) {
			return $caps;
		}
		return array( 'read' );
	}

	/**
	 * Trash only: while /posts/remove trashes an item, nothing (another plugin's hook either) can delete that item for
	 * good.
	 *
	 * @param mixed   $check Null to go on.
	 * @param WP_Post $post  Post to delete.
	 * @return mixed
	 */
	public static function no_delete( $check, $post ) {
		if ( 0 !== self::$trashing && $post instanceof WP_Post && (int) $post->ID === self::$trashing ) {
			return false;
		}
		return $check;
	}

	/**
	 * Writes one entry to the plugin's log.
	 *
	 * @param string  $action unpublish or trash.
	 * @param WP_Post $post   Item, as it was before.
	 * @param string  $after  Its status after.
	 * @param string  $route  The route the request came through.
	 * @param string  $note   Why, when it is not plain.
	 */
	public static function log( $action, $post, $after, $route, $note = '' ) {
		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'at'         => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'action'     => $action,
			'id'         => (int) $post->ID,
			'type'       => $post->post_type,
			'title'      => $post->post_title,
			'client_ref' => (string) get_post_meta( $post->ID, RRAI_Connect_Rest::REF_META, true ),
			'before'     => $post->post_status,
			'after'      => $after,
			'route'      => $route,
			'request'    => RRAI_Connect_Rest::request_nonce(),
			'note'       => $note,
		);
		if ( count( $log ) > self::LOG_KEEP ) {
			$log = array_slice( $log, -self::LOG_KEEP );
		}
		update_option( self::LOG_OPTION, $log, false );
	}

	/**
	 * Route /posts/remove: a post or page ReadRankAI made goes to the WordPress Trash, where the site owner can restore
	 * it. Body: id, client_ref (the item's own). When the site empties the Trash at once (EMPTY_TRASH_DAYS 0), WordPress
	 * would delete for good: then nothing is trashed, and a published item goes back to draft instead.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function remove( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$ref  = RRAI_Connect_Rest::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) ) {
			return new WP_Error( 'rrai_not_found', 'No such post or page.', array( 'status' => 404 ) );
		}
		$mine = (string) get_post_meta( $id, RRAI_Connect_Rest::REF_META, true );
		if ( ! self::made( $post ) || '' === $ref || ! hash_equals( $mine, $ref ) ) {
			return new WP_Error( 'rrai_forbidden', 'ReadRankAI removes only the posts and pages it made.', array( 'status' => 403 ) );
		}
		if ( 'trash' === $post->post_status ) {
			return array(
				'id'      => $id,
				'status'  => 'trash',
				'already' => true,
			);
		}
		$url    = (string) get_permalink( $post );
		$before = $post->post_status;
		if ( ! EMPTY_TRASH_DAYS ) {
			$public = in_array( $before, array( 'publish', 'future', 'private' ), true );
			if ( $public ) {
				RRAI_Connect_Pages::set_status( $id, 'draft' );
				self::log( 'unpublish', $post, (string) get_post_status( $id ), '/posts/remove', 'This site empties the Trash at once (EMPTY_TRASH_DAYS is 0), so it was not trashed.' );
			}
			return array(
				'id'        => $id,
				'status'    => (string) get_post_status( $id ),
				'before'    => $before,
				'trashed'   => false,
				'no_trash'  => true,
				'message'   => 'This site empties the Trash at once (EMPTY_TRASH_DAYS is 0), so WordPress would delete it for good. It was not trashed' . ( $public ? '; it is a draft now.' : '.' ),
				'purged'    => $public ? RRAI_Connect_Cache::purge( $id, $url ) : array(),
			);
		}
		self::$trashing = $id;
		try {
			if ( ! current_user_can( 'delete_post', $id ) ) {
				return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot remove this.', array( 'status' => 403 ) );
			}
			$done = wp_trash_post( $id );
		} finally {
			self::$trashing = 0;
		}
		if ( ! $done || 'trash' !== get_post_status( $id ) ) {
			return new WP_Error( 'rrai_trash_failed', 'WordPress did not move it to the Trash.', array( 'status' => 500 ) );
		}
		self::log( 'trash', $post, 'trash', '/posts/remove' );
		return array(
			'id'         => $id,
			'status'     => 'trash',
			'before'     => $before,
			'trashed'    => true,
			'restorable' => true,
			'purged'     => in_array( $before, array( 'publish', 'future', 'private' ), true ) ? RRAI_Connect_Cache::purge( $id, $url ) : array(),
		);
	}
}
