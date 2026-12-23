<?php
/**
 * REST routes for ReadRankAI under readrankai/v1. Every route needs a valid signature made with the connection key;
 * it then runs as the ReadRankAI Agent user (RRAI_Connect_Agent), never as an administrator. Each route checks the
 * capability it needs, and each action checks the user may edit the exact post, page or image it changes. The key
 * reaches posts (post type "post"), media uploads, categories, tags, authors and the title, description and focus
 * keyword fields of Rank Math and Yoast; for the weekly site check it can read published posts and pages with their
 * SEO fields, image alt texts and headings; Fix Center fixes change only the fields listed in RRAI_Connect_Fixes.
 * Since 1.4.0, /content/get returns the content of one published post or page, or of a draft ReadRankAI made, and the
 * page routes of RRAI_Connect_Pages save draft pages (see that class for what they may touch). No route returns a
 * post password, and password-protected posts are never read or changed.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The signed REST routes.
 */
class RRAI_Connect_Rest {

	const NS            = 'readrankai/v1';
	const MAX_BODY      = 12582912; // 12 MB: a featured image in base64 plus the rest.
	const MAX_IMAGE     = 8388608;  // 8 MB decoded.
	const REF_META      = '_rrai_client_ref';
	const SCHEMA_META   = '_rrai_schema';
	const BEFORE_META   = '_rrai_before';   // What /posts/update replaced (1.2.0), for /posts/rollback.
	const BEFORE_KEEP   = 5;                // Updates of one post that can still be rolled back.
	const ROLLED_META   = '_rrai_rolled';   // Snapshots already put back (a repeated rollback answers "already").
	const STATUSES      = array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' );
	const SAVE_STATUS   = array( 'publish', 'future', 'draft', 'pending' );
	const IMAGE_TYPES   = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	);
	const CONTENT_TYPES = array( 'post', 'page' );
	// The capability each route needs before it runs; each action then checks the exact object it reads or changes.
	const ROUTE_CAPS  = array(
		'/health'         => 'read',
		'/posts/list'     => 'edit_posts',
		'/posts/save'     => 'edit_posts',
		'/posts/update'   => 'edit_posts',
		'/posts/rollback' => 'edit_posts',
		'/media'          => 'upload_files',
		'/terms'          => 'edit_posts',
		'/authors'        => 'edit_posts',
		'/content/list'   => 'read',
		'/fix/apply'      => 'edit_posts',
		'/fix/rollback'   => 'edit_posts',
		'/content/get'    => 'read',
		'/styles'         => 'read',
		'/media/list'     => 'upload_files',
		'/media/page-image' => 'upload_files',
		'/pages/save'     => 'edit_pages',
		'/preview/link'   => 'edit_posts',
		'/posts/unpublish' => 'edit_posts',
		'/block/insert'   => 'edit_posts',
		'/block/remove'   => 'edit_posts',
		'/templates/list' => 'edit_pages',
		'/templates/structure' => 'edit_pages',
		'/pages/clone'   => 'edit_pages',
		'/posts/remove'  => 'edit_posts', // Then delete_post for that one item (RRAI_Connect_Owned::allow_trash).
	);
	const KSES_REASON = 'kses';
	const SEO_EXTRA   = array(
		'rankmath' => array(
			'canonical' => 'rank_math_canonical_url',
			'robots'    => 'rank_math_robots',
		),
		'yoast'    => array(
			'canonical' => '_yoast_wpseo_canonical',
			'noindex'   => '_yoast_wpseo_meta-robots-noindex',
		),
	);
	const SEO_META    = array(
		'rankmath' => array(
			'title'         => 'rank_math_title',
			'description'   => 'rank_math_description',
			'focus_keyword' => 'rank_math_focus_keyword',
		),
		'yoast'    => array(
			'title'         => '_yoast_wpseo_title',
			'description'   => '_yoast_wpseo_metadesc',
			'focus_keyword' => '_yoast_wpseo_focuskw',
		),
	);

	/**
	 * Nonce of the signed request being answered (its reply is signed with it).
	 *
	 * @var string
	 */
	private static $nonce = '';

	/**
	 * Registers the routes and the reply signing.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'sign_response' ), 999, 3 );
	}

	/**
	 * Whether a signed ReadRankAI request is being answered (status events are not sent back for its own changes).
	 *
	 * @return bool
	 */
	public static function in_signed_request() {
		return '' !== self::$nonce;
	}

	/**
	 * The nonce of the signed request being answered, or '' (the plugin's log names the request each change came from).
	 *
	 * @return string
	 */
	public static function request_nonce() {
		return self::$nonce;
	}

	/**
	 * The REST routes.
	 */
	public static function routes() {
		$routes = array(
			'/health'         => 'health',
			'/posts/list'     => 'posts_list',
			'/posts/save'     => 'posts_save',
			'/media'          => 'media',
			'/terms'          => 'terms',
			'/authors'        => 'authors',
			'/content/list'   => 'content_list',
			'/fix/apply'      => 'fix_apply',
			'/fix/rollback'   => 'fix_rollback',
			'/posts/update'   => 'posts_update',
			'/posts/rollback' => 'posts_rollback',
			// 1.4.0: pages in the site's design (RRAI_Connect_Pages).
			'/content/get'    => array( 'RRAI_Connect_Pages', 'content_get' ),
			'/styles'         => array( 'RRAI_Connect_Pages', 'styles' ),
			'/media/list'     => array( 'RRAI_Connect_Pages', 'media_list' ),
			'/media/page-image' => 'page_image',
			'/pages/save'     => array( 'RRAI_Connect_Pages', 'pages_save' ),
			'/preview/link'   => array( 'RRAI_Connect_Pages', 'preview_link' ),
			'/posts/unpublish' => array( 'RRAI_Connect_Pages', 'unpublish' ),
			'/block/insert'   => array( 'RRAI_Connect_Block', 'insert' ),
			'/block/remove'   => array( 'RRAI_Connect_Block', 'remove' ),
			'/posts/remove'  => array( 'RRAI_Connect_Owned', 'remove' ),
			'/templates/list' => array( 'RRAI_Connect_Clone', 'templates_list' ),
			'/templates/structure' => array( 'RRAI_Connect_Clone', 'templates_structure' ),
			'/pages/clone'   => array( 'RRAI_Connect_Clone', 'clone_page' ),
		);
		foreach ( $routes as $route => $method ) {
			register_rest_route(
				self::NS,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => is_array( $method ) ? $method : array( __CLASS__, $method ),
					'permission_callback' => array( __CLASS__, 'verify' ),
				)
			);
		}
	}

	/**
	 * Checks the signature, the time and the nonce, then acts as the ReadRankAI Agent user and checks the capability
	 * the route needs. The administrator who connected must still exist and be able to write posts: new posts get
	 * them as their default author.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify( $request ) {
		$key = RRAI_Connect_Signer::get_key();
		if ( '' === $key ) {
			return new WP_Error( 'rrai_not_connected', 'This site has no ReadRankAI connection key.', array( 'status' => 403 ) );
		}
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return new WP_Error( 'rrai_too_large', 'The request is too large.', array( 'status' => 413 ) );
		}
		// The signature fields: from the headers (ReadRankAI for plugins before 1.0.2), else from the envelope in the
		// body, else from the query string. Some hosts drop custom headers, so 1.0.2 and later get the envelope.
		$query = $request->get_query_params();
		$env   = RRAI_Connect_Signer::open_envelope( $body );
		if ( '' !== (string) $request->get_header( 'x_rrai_key' ) || '' !== (string) $request->get_header( 'x_rrai_signature' ) ) {
			$mode  = 'headers';
			$kid   = (string) $request->get_header( 'x_rrai_key' );
			$time  = (string) $request->get_header( 'x_rrai_time' );
			$nonce = (string) $request->get_header( 'x_rrai_nonce' );
			$sig   = (string) $request->get_header( 'x_rrai_signature' );
		} elseif ( $env ) {
			$mode  = 'envelope';
			$kid   = isset( $env['rrai']['key'] ) && is_string( $env['rrai']['key'] ) ? $env['rrai']['key'] : '';
			$time  = isset( $env['rrai']['time'] ) && is_int( $env['rrai']['time'] ) ? (string) $env['rrai']['time'] : '';
			$nonce = isset( $env['rrai']['nonce'] ) && is_string( $env['rrai']['nonce'] ) ? $env['rrai']['nonce'] : '';
			$sig   = isset( $env['rrai']['signature'] ) && is_string( $env['rrai']['signature'] ) ? $env['rrai']['signature'] : '';
			$body  = $env['payload'];
		} else {
			$mode  = 'query';
			$kid   = isset( $query['rrai_key'] ) && is_string( $query['rrai_key'] ) ? $query['rrai_key'] : '';
			$time  = isset( $query['rrai_time'] ) && is_string( $query['rrai_time'] ) ? $query['rrai_time'] : '';
			$nonce = isset( $query['rrai_nonce'] ) && is_string( $query['rrai_nonce'] ) ? $query['rrai_nonce'] : '';
			$sig   = isset( $query['rrai_signature'] ) && is_string( $query['rrai_signature'] ) ? $query['rrai_signature'] : '';
		}
		if ( ! hash_equals( RRAI_Connect_Signer::key_id( $key ), $kid ) || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return new WP_Error( 'rrai_bad_signature', 'The request is not signed with this site\'s connection key.', array( 'status' => 401 ) );
		}
		if ( ! RRAI_Connect_Signer::fresh_time( $time ) ) {
			return new WP_Error( 'rrai_clock', 'The request time is more than five minutes off.', array( 'status' => 401 ) );
		}
		$expected = RRAI_Connect_Signer::sign( $key, (int) $time, $nonce, $request->get_method(), $request->get_route(), $body );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'rrai_bad_signature', 'The request is not signed with this site\'s connection key.', array( 'status' => 401 ) );
		}
		if ( ! RRAI_Connect_Signer::use_nonce( $nonce ) ) {
			return new WP_Error( 'rrai_replay', 'This request was already used.', array( 'status' => 401 ) );
		}
		$author = self::default_author();
		$agent  = RRAI_Connect_Agent::user();
		if ( 0 === $author || ! $agent ) {
			return new WP_Error( 'rrai_user', 'The WordPress user who connected ReadRankAI, or the ReadRankAI Agent user, no longer exists or cannot write posts. Connect again in Settings, ReadRankAI Connect.', array( 'status' => 403 ) );
		}
		wp_set_current_user( $agent->ID ); // Content rights only; kses filters what it saves (no unfiltered_html).
		$route = substr( (string) $request->get_route(), strlen( '/' . self::NS ) );
		$need  = isset( self::ROUTE_CAPS[ $route ] ) ? self::ROUTE_CAPS[ $route ] : 'do_not_allow';
		if ( ! current_user_can( $need ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot do this.', array( 'status' => 403 ) );
		}
		if ( 'envelope' === $mode ) {
			$request->set_body( $body ); // The routes read the signed payload as the request's JSON.
		}
		self::$nonce = $nonce;
		return true;
	}

	/**
	 * The default author of new posts: the administrator who connected, when they still exist and can write posts.
	 *
	 * @return int User id, or 0.
	 */
	public static function default_author() {
		$id   = (int) get_option( RRAI_Connect_Signer::USER_OPTION, 0 );
		$user = $id > 0 ? get_userdata( $id ) : false;
		return ( $user && user_can( $user, 'edit_posts' ) && ! RRAI_Connect_Agent::is_agent( $user ) ) ? $id : 0;
	}

	/**
	 * Why the title, content or excerpt of an existing post cannot be saved by the agent, or '' when they can. The
	 * agent has no unfiltered_html, so WordPress runs kses on every field it saves: when the post as it is now, or the
	 * new values, hold HTML that kses would remove (an iframe, a script, a form), saving would strip it. The post is
	 * then left as it is: only its meta (SEO fields, schema, image alt text) may change.
	 *
	 * What counts is what kses would remove or change: a tag, an attribute or an attribute's value (an iframe, a
	 * script, an onclick, a javascript: link, a style rule kses drops), or an HTML comment. How the markup is written
	 * does not count: kses also rewrites the block editor's "<img .../>" as "<img ... />", quotes attributes and
	 * encodes a bare "&", and saving that loses nothing.
	 *
	 * @param WP_Post $post   Post as it is now.
	 * @param array   $fields New values: post_title, post_content, post_excerpt (any of them).
	 * @return string
	 */
	public static function kses_blocked( $post, $fields = array() ) {
		$now = array(
			'post_title'   => (string) $post->post_title,
			'post_content' => (string) $post->post_content,
			'post_excerpt' => (string) $post->post_excerpt,
		);
		foreach ( array( $now, $fields ) as $set ) {
			foreach ( $set as $field => $value ) {
				$value = (string) $value;
				if ( false === strpos( $value, '<' ) ) {
					continue; // No markup: kses can only re-encode characters.
				}
				$clean = 'post_title' === $field ? wp_kses_data( $value ) : wp_kses_post( $value );
				if ( $clean !== $value && self::html_shape( $clean ) !== self::html_shape( $value ) ) {
					return self::KSES_REASON;
				}
			}
		}
		return '';
	}

	/**
	 * The tags of some HTML in order, each with its attributes and their decoded values, and its comments: what kses
	 * keeps or removes, without how the markup is written.
	 *
	 * @param string $html HTML.
	 * @return array
	 */
	private static function html_shape( $html ) {
		$shape = array();
		if ( preg_match_all( '/<!--(.*?)-->/s', $html, $m ) ) {
			foreach ( $m[1] as $comment ) {
				$shape[] = array( '!--', trim( (string) preg_replace( '/-{2,}/', '-', html_entity_decode( $comment, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
			}
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( $tags->is_tag_closer() ) {
				$shape[] = array( '/' . $tags->get_tag() );
				continue;
			}
			$attrs = array();
			foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
				$value          = $tags->get_attribute( $name );
				$attrs[ $name ] = true === $value ? true : trim( (string) $value );
			}
			ksort( $attrs );
			$shape[] = array( $tags->get_tag(), $attrs );
		}
		return $shape;
	}

	/**
	 * The text shown for a content change kses would spoil.
	 *
	 * @return string
	 */
	public static function kses_message() {
		return 'This post contains HTML the ReadRankAI Agent cannot save; apply this change in WordPress.';
	}

	/**
	 * Whether a post has a password (its content is never read or changed).
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_protected( $post ) {
		return '' !== (string) $post->post_password;
	}

	/**
	 * Whether an attachment is an image the agent may see, so it can be set as a featured image.
	 *
	 * @param int $id Attachment id.
	 * @return bool
	 */
	private static function usable_image( $id ) {
		return 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id ) && current_user_can( 'read_post', $id );
	}

	/**
	 * Signs the reply of a signed request. What the route returned is encoded as JSON once and signed; the reply is a
	 * WP_REST_Response that carries that JSON as a string with its signature, {"rrai": {"v", "time", "signature"},
	 * "payload": "<reply JSON>"}, so the signature covers exactly the text ReadRankAI reads, also when a host drops
	 * the headers. The signature goes in the X-RRAI-Time and X-RRAI-Signature headers as well. WordPress sends the
	 * response as it sends every REST reply.
	 *
	 * @param WP_HTTP_Response $result  Result to send.
	 * @param WP_REST_Server   $server  Server.
	 * @param WP_REST_Request  $request Request.
	 * @return WP_HTTP_Response
	 */
	public static function sign_response( $result, $server, $request ) {
		if ( '' === self::$nonce || ! $result instanceof WP_HTTP_Response || 0 !== strpos( (string) $request->get_route(), '/' . self::NS . '/' ) ) {
			return $result;
		}
		$payload = (string) wp_json_encode( $server->response_to_data( $result, false ) );
		$time    = time();
		$sig     = RRAI_Connect_Signer::sign_reply( RRAI_Connect_Signer::get_key(), self::$nonce, $time, $payload );
		$signed  = new WP_REST_Response(
			array(
				'rrai'    => array(
					'v'         => 1,
					'time'      => $time,
					'signature' => $sig,
				),
				'payload' => $payload,
			),
			$result->get_status(),
			$result->get_headers()
		);
		$signed->header( 'X-RRAI-Time', (string) $time );
		$signed->header( 'X-RRAI-Signature', $sig );
		if ( $result instanceof WP_REST_Response ) {
			$signed->set_matched_route( $result->get_matched_route() );
			$signed->set_matched_handler( $result->get_matched_handler() );
		}
		return $signed;
	}

	/**
	 * The only file types /media saves, as WordPress lists them (extension => MIME type). Used for the file check
	 * and, while the image is saved, as the site's allowed upload types.
	 *
	 * @return array
	 */
	public static function image_mimes() {
		$out = array();
		foreach ( self::IMAGE_TYPES as $mime => $ext ) {
			$out[ $ext ] = $mime;
		}
		return $out;
	}

	/**
	 * The JSON body as an array.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function params( $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : array();
	}

	/**
	 * Active SEO plugins with their versions.
	 *
	 * @return array array( 'active' => rankmath|yoast|none, 'rankmath' => version or '', 'yoast' => version or '' ).
	 */
	public static function seo_plugins() {
		$rank   = defined( 'RANK_MATH_VERSION' ) ? (string) RANK_MATH_VERSION : '';
		$yoast  = defined( 'WPSEO_VERSION' ) ? (string) WPSEO_VERSION : '';
		$active = '' !== $rank ? 'rankmath' : ( '' !== $yoast ? 'yoast' : 'none' );
		return array(
			'active'   => $active,
			'rankmath' => $rank,
			'yoast'    => $yoast,
		);
	}

	/**
	 * Route /health: versions, SEO plugin, the default author and what the ReadRankAI Agent user may do.
	 *
	 * @return array
	 */
	public static function health() {
		return RRAI_Connect_Client::health();
	}

	/**
	 * One post as ReadRankAI reads it: never its content or password. A password-protected post shows no excerpt
	 * and no word count.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	private static function post_data( $post ) {
		$locked = self::is_protected( $post );
		$seo    = array();
		foreach ( self::SEO_META as $plugin => $keys ) {
			foreach ( $keys as $field => $meta ) {
				$value = get_post_meta( $post->ID, $meta, true );
				if ( is_string( $value ) && '' !== $value ) {
					$seo[ $plugin ][ $field ] = $value;
				}
			}
		}
		$thumb = (int) get_post_thumbnail_id( $post );
		$data  = array(
			'id'             => (int) $post->ID,
			'title'          => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'status'         => $post->post_status,
			'link'           => (string) get_permalink( $post ),
			'slug'           => $post->post_name,
			'date_gmt'       => '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : mysql2date( 'Y-m-d\TH:i:s', $post->post_date_gmt, false ),
			'modified_gmt'   => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'author'         => (int) $post->post_author,
			'comment_status' => $post->comment_status,
			'categories'     => array_map( 'intval', wp_get_post_categories( $post->ID ) ),
			'tags'           => wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ),
			'excerpt'        => $locked ? '' : $post->post_excerpt,
			'words'          => $locked ? 0 : str_word_count( wp_strip_all_tags( $post->post_content ) ),
			'protected'      => $locked,
			'featured_media' => $thumb,
			'featured_url'   => $thumb > 0 ? (string) wp_get_attachment_image_url( $thumb, 'full' ) : '',
			'seo'            => (object) $seo,
			'client_ref'     => (string) get_post_meta( $post->ID, self::REF_META, true ),
		);
		return $data;
	}

	/**
	 * A post the agent can see but not edit (a private post of another author): only its id and status, so a status
	 * check knows it still exists.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	private static function status_only( $post ) {
		return array(
			'id'       => (int) $post->ID,
			'status'   => $post->post_status,
			'link'     => '',
			'date_gmt' => '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : mysql2date( 'Y-m-d\TH:i:s', $post->post_date_gmt, false ),
			'limited'  => true,
		);
	}

	/**
	 * Route /posts/list: posts by ids, search or page, without their content. Body: include (up to 100 ids), search,
	 * status (list), page, per_page (1 to 100), orderby (date or modified). Drafts, scheduled, pending, private and
	 * trashed posts are listed only when the agent can edit them; published ones when it can read them. A post asked
	 * for by id that the agent can read but not edit (a private post of another author) comes back as its id and
	 * status only.
	 *
	 * Nothing the agent may not see leaks through a search or the total: a search finds a password-protected post
	 * only by its title (never by its content), private posts the agent cannot edit are left out of searches and of
	 * listed pages (so "total" counts only what can be listed), and a search is ignored when ids are given.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function posts_list( $request ) {
		$p        = self::params( $request );
		$statuses = isset( $p['status'] ) && is_array( $p['status'] ) ? array_values( array_intersect( self::STATUSES, array_map( 'strval', $p['status'] ) ) ) : array( 'publish' );
		if ( ! $statuses ) {
			$statuses = array( 'publish' );
		}
		$per_page = isset( $p['per_page'] ) ? max( 1, min( 100, absint( $p['per_page'] ) ) ) : 20;
		$args     = array(
			'post_type'              => 'post',
			'post_status'            => $statuses,
			'posts_per_page'         => $per_page,
			'paged'                  => isset( $p['page'] ) ? max( 1, absint( $p['page'] ) ) : 1,
			'orderby'                => ( isset( $p['orderby'] ) && 'modified' === $p['orderby'] ) ? 'modified' : 'date',
			'order'                  => 'DESC',
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => false,
			'update_post_term_cache' => true,
		);
		if ( isset( $p['include'] ) && is_array( $p['include'] ) ) {
			$ids = array_slice( array_values( array_filter( array_map( 'absint', $p['include'] ) ) ), 0, 100 );
			if ( ! $ids ) {
				return array(
					'posts' => array(),
					'total' => 0,
				);
			}
			$args['post__in']       = $ids;
			$args['posts_per_page'] = count( $ids );
			$args['paged']          = 1;
		}
		$search = '';
		if ( empty( $args['post__in'] ) && isset( $p['search'] ) && is_string( $p['search'] ) && '' !== trim( $p['search'] ) ) {
			$search    = substr( sanitize_text_field( $p['search'] ), 0, 100 );
			$args['s'] = $search;
		}
		$private = empty( $args['post__in'] ) && in_array( 'private', $statuses, true ) && ! current_user_can( get_post_type_object( 'post' )->cap->edit_private_posts );
		$limit   = null;
		if ( '' !== $search || $private ) {
			$args['rrai_connect_list'] = true;
			$limit                     = static function ( $where, $q ) use ( $search, $private ) {
				global $wpdb;
				if ( ! $q instanceof WP_Query || ! $q->get( 'rrai_connect_list' ) ) {
					return $where;
				}
				if ( '' !== $search ) {
					$where .= $wpdb->prepare( " AND ( {$wpdb->posts}.post_password = '' OR {$wpdb->posts}.post_title LIKE %s )", '%' . $wpdb->esc_like( $search ) . '%' );
				}
				if ( $private ) {
					$where .= $wpdb->prepare( " AND ( {$wpdb->posts}.post_status <> 'private' OR {$wpdb->posts}.post_author = %d )", get_current_user_id() );
				}
				return $where;
			};
			add_filter( 'posts_where', $limit, 10, 2 );
		}
		$query = new WP_Query( $args );
		if ( $limit ) {
			remove_filter( 'posts_where', $limit, 10 );
		}
		$out = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) || ( 'publish' === $post->post_status && current_user_can( 'read_post', $post->ID ) ) ) {
				$out[] = self::post_data( $post );
			} elseif ( ! empty( $args['post__in'] ) && current_user_can( 'read_post', $post->ID ) ) {
				$out[] = self::status_only( $post );
			}
		}
		return array(
			'posts' => $out,
			'total' => (int) $query->found_posts,
		);
	}

	/**
	 * The post this reference was saved with before (a retry after a lost reply), or null.
	 *
	 * @param string $ref       Client reference.
	 * @param string $post_type post or attachment.
	 * @return WP_Post|null
	 */
	public static function find_ref( $ref, $post_type ) {
		if ( '' === $ref ) {
			return null;
		}
		$found = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'attachment' === $post_type ? 'inherit' : array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'meta_key'       => self::REF_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per save, on the plugin's own key.
				'meta_value'     => $ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per save, on the plugin's own key.
				'posts_per_page' => 1,
			)
		);
		return $found ? $found[0] : null;
	}

	/**
	 * A client reference: up to 64 letters, digits, dashes or underscores.
	 *
	 * @param mixed $value Value sent.
	 * @return string
	 */
	public static function ref( $value ) {
		return ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ) ) ? $value : '';
	}

	/**
	 * Plain text of at most $max characters.
	 *
	 * @param mixed $value Value sent.
	 * @param int   $max   Maximum length.
	 * @return string
	 */
	public static function text( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Route /posts/save: creates a post, or updates post "id" (the version before is kept as a revision: undo_revision_id).
	 * Body: id, client_ref, title, content (HTML), excerpt, slug, status (publish, future, draft, pending),
	 * date_gmt (Y-m-d\TH:i:s, required for future), author, categories (ids), tags (names), featured_media,
	 * seo (title, description, focus_keyword), schema (article: bool, faq: list of question and answer).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function posts_save( $request ) {
		$p      = self::params( $request );
		$id     = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$ref    = self::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		$reused = false;
		if ( 0 === $id && '' !== $ref ) {
			$earlier = self::find_ref( $ref, 'post' );
			if ( $earlier ) {
				// A retry of a save whose reply was lost: answer with the post it made, change nothing.
				$data           = self::post_data( $earlier );
				$data['reused'] = true;
				return self::saved_reply( $earlier->ID, $data, null );
			}
		}
		if ( $id > 0 ) {
			$post = get_post( $id );
			if ( ! $post || 'post' !== $post->post_type ) {
				return new WP_Error( 'rrai_not_found', 'No such post.', array( 'status' => 404 ) );
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot edit this post.', array( 'status' => 403 ) );
			}
			if ( self::is_protected( $post ) ) {
				return new WP_Error( 'rrai_protected', 'The post is password protected, so ReadRankAI does not change it.', array( 'status' => 409 ) );
			}
			// An update saves the whole post again: when kses would strip HTML the post holds, nothing is changed.
			if ( '' !== self::kses_blocked( $post ) ) {
				return new WP_Error( 'rrai_kses', self::kses_message() . ' Nothing was changed.', array( 'status' => 409 ) );
			}
		} elseif ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot write posts.', array( 'status' => 403 ) );
		}

		$postarr = array( 'post_type' => 'post' );
		if ( $id > 0 ) {
			$postarr['ID'] = $id;
		}
		if ( isset( $p['title'] ) ) {
			$postarr['post_title'] = self::text( $p['title'], 300 );
		}
		if ( isset( $p['content'] ) && is_string( $p['content'] ) ) {
			$postarr['post_content'] = wp_kses_post( $p['content'] );
		}
		if ( isset( $p['excerpt'] ) && is_string( $p['excerpt'] ) ) {
			$postarr['post_excerpt'] = sanitize_textarea_field( $p['excerpt'] );
		}
		if ( isset( $p['slug'] ) && is_string( $p['slug'] ) && '' !== $p['slug'] ) {
			$postarr['post_name'] = sanitize_title( $p['slug'] );
		}
		if ( 0 === $id && empty( $postarr['post_title'] ) ) {
			return new WP_Error( 'rrai_invalid', 'A new post needs a title.', array( 'status' => 400 ) );
		}

		// Status and date.
		if ( isset( $p['status'] ) ) {
			$status = is_string( $p['status'] ) ? $p['status'] : '';
			if ( ! in_array( $status, self::SAVE_STATUS, true ) ) {
				return new WP_Error( 'rrai_invalid', 'Status must be publish, future, draft or pending.', array( 'status' => 400 ) );
			}
			$ptype = get_post_type_object( 'post' );
			if ( in_array( $status, array( 'publish', 'future' ), true ) && ! current_user_can( $ptype->cap->publish_posts ) ) {
				return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot publish posts.', array( 'status' => 403 ) );
			}
			$postarr['post_status'] = $status;
		}
		if ( isset( $p['date_gmt'] ) && '' !== $p['date_gmt'] ) {
			$date = is_string( $p['date_gmt'] ) ? $p['date_gmt'] : '';
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $date ) ) {
				return new WP_Error( 'rrai_invalid', 'date_gmt must look like 2026-11-20T09:00:00.', array( 'status' => 400 ) );
			}
			$gmt                      = str_replace( 'T', ' ', $date );
			$postarr['post_date_gmt'] = $gmt;
			$postarr['post_date']     = get_date_from_gmt( $gmt );
			$postarr['edit_date']     = true;
		}
		if ( isset( $postarr['post_status'] ) && 'future' === $postarr['post_status'] ) {
			if ( empty( $postarr['post_date_gmt'] ) || strtotime( $postarr['post_date_gmt'] . ' UTC' ) <= time() ) {
				return new WP_Error( 'rrai_invalid', 'A scheduled post needs a date_gmt in the future.', array( 'status' => 400 ) );
			}
		}

		// Author: a user who can write posts (another user than the agent needs edit_others_posts). A new post with
		// no author sent gets the administrator who connected, as before 1.3.1.
		if ( isset( $p['author'] ) && absint( $p['author'] ) > 0 ) {
			$author = absint( $p['author'] );
			if ( ! get_userdata( $author ) || ! user_can( $author, 'edit_posts' ) ) {
				return new WP_Error( 'rrai_invalid', 'That author cannot write posts on this site.', array( 'status' => 400 ) );
			}
			if ( get_current_user_id() !== $author && ! current_user_can( 'edit_others_posts' ) ) {
				return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot publish as another author.', array( 'status' => 403 ) );
			}
			$postarr['post_author'] = $author;
		} elseif ( 0 === $id ) {
			$author = self::default_author();
			if ( get_current_user_id() !== $author && ! current_user_can( 'edit_others_posts' ) ) {
				return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot publish as another author.', array( 'status' => 403 ) );
			}
			$postarr['post_author'] = $author;
		}

		// Comments on the post: open or closed.
		if ( isset( $p['comment_status'] ) ) {
			if ( ! in_array( $p['comment_status'], array( 'open', 'closed' ), true ) ) {
				return new WP_Error( 'rrai_invalid', 'comment_status must be open or closed.', array( 'status' => 400 ) );
			}
			$postarr['comment_status'] = $p['comment_status'];
		}

		// Categories: existing ones only, each one checked with assign_term as WordPress core does when a post is saved
		// (WP_REST_Posts_Controller). A category that does not exist is never created (core needs edit_terms, that is
		// manage_categories, for a new term of a hierarchical taxonomy); it is skipped and named in the reply.
		$skipped = array(
			'categories' => array(),
			'tags'       => array(),
		);
		if ( isset( $p['categories'] ) && is_array( $p['categories'] ) ) {
			$cats = array();
			foreach ( array_slice( $p['categories'], 0, 10 ) as $cat ) {
				$cat = absint( $cat );
				if ( $cat > 0 && term_exists( $cat, 'category' ) && current_user_can( 'assign_term', $cat ) ) {
					$cats[] = $cat;
				} elseif ( $cat > 0 ) {
					$skipped['categories'][] = $cat;
				}
			}
			if ( $cats ) {
				$postarr['post_category'] = $cats;
			}
		}

		// Tags: names. An existing tag needs assign_term on that tag; a new one needs assign_terms, as in WordPress core
		// (WP_REST_Terms_Controller: a new term of a non-hierarchical taxonomy needs assign_terms). A tag the user may
		// not set or create is skipped and named.
		$tags = null;
		if ( isset( $p['tags'] ) && is_array( $p['tags'] ) ) {
			$tags   = array();
			$create = current_user_can( get_taxonomy( 'post_tag' )->cap->assign_terms );
			foreach ( array_slice( $p['tags'], 0, 10 ) as $tag ) {
				$tag = self::text( $tag, 60 );
				if ( '' === $tag ) {
					continue;
				}
				$term = term_exists( $tag, 'post_tag' );
				$tid  = is_array( $term ) ? (int) $term['term_id'] : (int) $term;
				if ( $tid > 0 ? current_user_can( 'assign_term', $tid ) : $create ) {
					$tags[] = $tag;
				} else {
					$skipped['tags'][] = $tag;
				}
			}
		}

		// SEO fields go in with the post (meta_input), so the SEO plugin's own save hooks already see them.
		$seo_sent = array();
		$seo      = isset( $p['seo'] ) && is_array( $p['seo'] ) ? $p['seo'] : array();
		$active   = self::seo_plugins();
		$meta     = array();
		foreach ( array( 'rankmath', 'yoast' ) as $plugin ) {
			if ( '' === $active[ $plugin ] || ! $seo ) {
				continue;
			}
			foreach ( self::SEO_META[ $plugin ] as $field => $meta_key ) {
				if ( isset( $seo[ $field ] ) ) {
					$value               = self::text( $seo[ $field ], 'description' === $field ? 400 : 200 );
					$meta[ $meta_key ]   = $value;
					$seo_sent[ $plugin ] = true;
				}
			}
		}

		// Article and FAQ schema, printed in the page head by RRAI_Connect_Schema.
		if ( isset( $p['schema'] ) && is_array( $p['schema'] ) ) {
			$faq = array();
			if ( isset( $p['schema']['faq'] ) && is_array( $p['schema']['faq'] ) ) {
				foreach ( array_slice( $p['schema']['faq'], 0, 20 ) as $item ) {
					$q = is_array( $item ) && isset( $item['question'] ) ? self::text( $item['question'], 300 ) : '';
					$a = is_array( $item ) && isset( $item['answer'] ) && is_string( $item['answer'] ) ? sanitize_textarea_field( $item['answer'] ) : '';
					if ( '' !== $q && '' !== $a ) {
						$faq[] = array(
							'question' => $q,
							'answer'   => function_exists( 'mb_substr' ) ? mb_substr( $a, 0, 2000 ) : substr( $a, 0, 2000 ),
						);
					}
				}
			}
			$meta[ self::SCHEMA_META ] = wp_json_encode(
				array(
					'article' => ! empty( $p['schema']['article'] ),
					'faq'     => $faq,
				)
			);
		}
		if ( '' !== $ref && 0 === $id ) {
			$meta[ self::REF_META ] = $ref;
		}
		if ( $meta ) {
			$postarr['meta_input'] = $meta;
		}

		// Before an update, the current version is kept as a revision (WordPress makes none for a post created by
		// code until its first edit), so the change can be undone from the post editor.
		$undo = null;
		if ( $id > 0 && wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $id );
			$latest = wp_get_post_revisions(
				$id,
				array(
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			$undo   = $latest ? (int) reset( $latest ) : null;
		}

		$saved = $id > 0 ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'rrai_save_failed', $saved->get_error_message(), array( 'status' => 422 ) );
		}
		$post_id = (int) $saved;
		if ( '' !== $ref && 0 === $id ) {
			RRAI_Connect_Owned::add( $post_id, $ref ); // The plugin's own record of what ReadRankAI made.
		}

		if ( null !== $tags && ( $tags || ! $skipped['tags'] ) ) { // Only skipped tags: the post keeps the tags it has.
			wp_set_post_tags( $post_id, $tags, false );
		}
		if ( isset( $p['featured_media'] ) ) {
			$media = absint( $p['featured_media'] );
			if ( $media > 0 && self::usable_image( $media ) ) {
				set_post_thumbnail( $post_id, $media );
			} elseif ( 0 === $media ) {
				delete_post_thumbnail( $post_id );
			}
		}

		$post = get_post( $post_id );
		$data = self::post_data( $post );
		// What WordPress kept: read back from the post itself.
		$data['seo_saved'] = array();
		foreach ( $seo_sent as $plugin => $unused ) {
			$key                          = self::SEO_META[ $plugin ]['description'];
			$data['seo_saved'][ $plugin ] = isset( $meta[ $key ] ) && get_post_meta( $post_id, $key, true ) === $meta[ $key ];
		}
		$data['seo_saved'] = (object) $data['seo_saved'];
		$data['reused']    = false;
		$data['skipped']   = $skipped;
		$revision          = null;
		if ( $id > 0 ) {
			$revisions = wp_get_post_revisions(
				$post_id,
				array(
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			$revision  = $revisions ? (int) reset( $revisions ) : null;
		}
		$data['undo_revision_id'] = $undo;
		return self::saved_reply( $post_id, $data, $revision );
	}

	/**
	 * What an update replaces, kept for /posts/rollback: the title, content, excerpt, featured image, every SEO field of
	 * Rank Math and Yoast and the schema this plugin stores (each with whether it existed), and the revision WordPress
	 * keeps of the post before the change.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $ref  The update's client_ref (a retry of the same update changes nothing).
	 * @return array
	 */
	private static function snapshot( $post, $ref ) {
		$meta = array();
		$keys = array( self::SCHEMA_META );
		foreach ( self::SEO_META as $fields ) {
			foreach ( $fields as $key ) {
				$keys[] = $key;
			}
		}
		foreach ( $keys as $key ) {
			$meta[ $key ] = array(
				'exists' => metadata_exists( 'post', $post->ID, $key ),
				'value'  => (string) get_post_meta( $post->ID, $key, true ),
			);
		}
		return array(
			'id'             => wp_generate_uuid4(),
			'at'             => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'ref'            => $ref,
			'title'          => $post->post_title,
			'content'        => $post->post_content,
			'excerpt'        => $post->post_excerpt,
			'featured_media' => (int) get_post_thumbnail_id( $post ),
			'meta'           => $meta,
		);
	}

	/**
	 * The post for /posts/update and /posts/rollback: an existing post the agent can edit, without a password.
	 *
	 * @param array $p      Body.
	 * @param int   $locked HTTP status for a password-protected post (ReadRankAI reads 409 from /posts/update as
	 *                      an Elementor post, so that route answers 422).
	 * @return WP_Post|WP_Error
	 */
	private static function editable_post( $p, $locked = 409 ) {
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'post' !== $post->post_type || 'trash' === $post->post_status ) {
			return new WP_Error( 'rrai_not_found', 'No such post.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot edit this post.', array( 'status' => 403 ) );
		}
		if ( self::is_protected( $post ) ) {
			return new WP_Error( 'rrai_protected', 'The post is password protected, so ReadRankAI does not change it.', array( 'status' => $locked ) );
		}
		return $post;
	}

	/**
	 * Writes meta values one by one (when the post itself must not be saved again).
	 *
	 * @param int   $id   Post id.
	 * @param array $meta Meta key => value.
	 */
	private static function write_meta( $id, $meta ) {
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * Route /posts/update (1.2.0): a new version of an existing post. Body: id, client_ref, title, content (HTML),
	 * excerpt, featured_media, seo (title, description, focus_keyword), schema. The slug, status, date, author,
	 * categories and tags stay as they are. First the post as it is now is kept: a WordPress revision, plus what a
	 * revision does not keep (excerpt, featured image, SEO fields, schema) in the post's _rrai_before list, so
	 * /posts/rollback puts all of it back. A post built with Elementor is refused: its page is Elementor's data, not
	 * the post content, so an update would not change what visitors see.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function posts_update( $request ) {
		$p    = self::params( $request );
		$post = self::editable_post( $p, 422 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id = (int) $post->ID;
		if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			return new WP_Error( 'rrai_elementor', 'This post is built with Elementor, so updating it here would not change what visitors see. Nothing was changed.', array( 'status' => 409 ) );
		}
		$ref  = self::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		$list = get_post_meta( $id, self::BEFORE_META, true );
		$list = is_array( $list ) ? array_values( $list ) : array();
		if ( '' !== $ref ) {
			foreach ( $list as $item ) {
				if ( is_array( $item ) && isset( $item['ref'] ) && $item['ref'] === $ref ) {
					// A retry of an update whose reply was lost: answer with the post, change nothing.
					$data              = self::post_data( $post );
					$data['before_id'] = (string) $item['id'];
					$data['reused']    = true;
					return self::saved_reply( $id, $data, null );
				}
			}
		}

		$before   = self::snapshot( $post, $ref );
		$revision = null;
		if ( wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $id );
			$latest   = wp_get_post_revisions(
				$id,
				array(
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			$revision = $latest ? (int) reset( $latest ) : null;
		}
		$before['revision_id'] = $revision;
		$list[]                = $before;
		update_post_meta( $id, self::BEFORE_META, wp_slash( array_slice( $list, -self::BEFORE_KEEP ) ) );

		$postarr = array( 'ID' => $id );
		if ( isset( $p['title'] ) && '' !== self::text( $p['title'], 300 ) ) {
			$postarr['post_title'] = self::text( $p['title'], 300 );
		}
		if ( isset( $p['content'] ) && is_string( $p['content'] ) && '' !== trim( $p['content'] ) ) {
			$postarr['post_content'] = wp_kses_post( $p['content'] );
		}
		if ( isset( $p['excerpt'] ) && is_string( $p['excerpt'] ) ) {
			$postarr['post_excerpt'] = sanitize_textarea_field( $p['excerpt'] );
		}
		$meta   = array();
		$seo    = isset( $p['seo'] ) && is_array( $p['seo'] ) ? $p['seo'] : array();
		$active = self::seo_plugins();
		foreach ( array( 'rankmath', 'yoast' ) as $plugin ) {
			if ( '' === $active[ $plugin ] || ! $seo ) {
				continue;
			}
			foreach ( self::SEO_META[ $plugin ] as $field => $meta_key ) {
				if ( isset( $seo[ $field ] ) ) {
					$meta[ $meta_key ] = self::text( $seo[ $field ], 'description' === $field ? 400 : 200 );
				}
			}
		}
		if ( isset( $p['schema'] ) && is_array( $p['schema'] ) ) {
			$faq = array();
			if ( isset( $p['schema']['faq'] ) && is_array( $p['schema']['faq'] ) ) {
				foreach ( array_slice( $p['schema']['faq'], 0, 20 ) as $item ) {
					$q = is_array( $item ) && isset( $item['question'] ) ? self::text( $item['question'], 300 ) : '';
					$a = is_array( $item ) && isset( $item['answer'] ) && is_string( $item['answer'] ) ? sanitize_textarea_field( $item['answer'] ) : '';
					if ( '' !== $q && '' !== $a ) {
						$faq[] = array(
							'question' => $q,
							'answer'   => function_exists( 'mb_substr' ) ? mb_substr( $a, 0, 2000 ) : substr( $a, 0, 2000 ),
						);
					}
				}
			}
			$meta[ self::SCHEMA_META ] = wp_json_encode(
				array(
					'article' => ! empty( $p['schema']['article'] ),
					'faq'     => $faq,
				)
			);
		}
		// The agent has no unfiltered_html: when kses would strip HTML from the post as it is (or from the new values),
		// the title, content and excerpt stay as they are and only the meta changes. The post is never saved then,
		// because saving it would run kses on all of its fields.
		$fields  = array_intersect_key( $postarr, array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) );
		$blocked = self::kses_blocked( $post, $fields );
		if ( '' !== $blocked ) {
			self::write_meta( $id, $meta );
		} else {
			if ( $meta ) {
				$postarr['meta_input'] = $meta;
			}
			$saved = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $saved ) ) {
				array_pop( $list );   // Nothing changed: no snapshot of it.
				update_post_meta( $id, self::BEFORE_META, wp_slash( array_slice( $list, -self::BEFORE_KEEP ) ) );
				return new WP_Error( 'rrai_save_failed', $saved->get_error_message(), array( 'status' => 422 ) );
			}
		}
		if ( isset( $p['featured_media'] ) ) {
			$media = absint( $p['featured_media'] );
			if ( $media > 0 && self::usable_image( $media ) ) {
				set_post_thumbnail( $id, $media );
			}
		}
		$data                     = self::post_data( get_post( $id ) );
		$data['before_id']        = $before['id'];
		$data['undo_revision_id'] = $revision;
		$data['reused']           = false;
		if ( '' !== $blocked && $fields ) {
			$data['skipped'] = array(
				'content' => array(
					'reason'  => $blocked,
					'message' => self::kses_message(),
				),
			);
		}
		return self::saved_reply( $id, $data, $revision );
	}

	/**
	 * Route /posts/rollback (1.2.0): puts back what one /posts/update replaced. Body: id, before_id. The post as it is
	 * now is kept as a revision first. A rollback already done answers with "already" and changes nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function posts_rollback( $request ) {
		$p    = self::params( $request );
		$post = self::editable_post( $p );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id     = (int) $post->ID;
		$bid    = isset( $p['before_id'] ) && is_string( $p['before_id'] ) ? $p['before_id'] : '';
		$list   = get_post_meta( $id, self::BEFORE_META, true );
		$list   = is_array( $list ) ? array_values( $list ) : array();
		$rolled = get_post_meta( $id, self::ROLLED_META, true );
		$rolled = is_array( $rolled ) ? $rolled : array();
		$at     = null;
		foreach ( $list as $i => $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && '' !== $bid && $item['id'] === $bid ) {
				$at = $i;
			}
		}
		if ( null === $at ) {
			if ( '' !== $bid && in_array( $bid, $rolled, true ) ) {
				$data            = self::post_data( $post );
				$data['already'] = true;
				return self::saved_reply( $id, $data, null );
			}
			return new WP_Error( 'rrai_not_found', 'There is no saved version of this post to go back to.', array( 'status' => 404 ) );
		}
		$b = $list[ $at ];
		if ( wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $id );
		}
		$fields  = array(
			'post_title'   => (string) $b['title'],
			'post_content' => (string) $b['content'],
			'post_excerpt' => (string) $b['excerpt'],
		);
		$blocked = self::kses_blocked( $post, $fields );
		if ( '' === $blocked ) {
			$saved = wp_update_post( wp_slash( array( 'ID' => $id ) + $fields ), true );
			if ( is_wp_error( $saved ) ) {
				return new WP_Error( 'rrai_save_failed', $saved->get_error_message(), array( 'status' => 422 ) );
			}
		}
		foreach ( (array) $b['meta'] as $key => $m ) {
			if ( ! empty( $m['exists'] ) ) {
				update_post_meta( $id, $key, wp_slash( (string) $m['value'] ) );
			} else {
				delete_post_meta( $id, $key );
			}
		}
		$thumb = (int) $b['featured_media'];
		if ( $thumb > 0 && self::usable_image( $thumb ) ) {
			set_post_thumbnail( $id, $thumb );
		} elseif ( 0 === $thumb || 'attachment' !== get_post_type( $thumb ) ) {
			delete_post_thumbnail( $id );
		}
		array_splice( $list, $at, 1 );
		update_post_meta( $id, self::BEFORE_META, wp_slash( $list ) );
		$rolled[] = $bid;
		update_post_meta( $id, self::ROLLED_META, array_slice( $rolled, -20 ) );
		$data                = self::post_data( get_post( $id ) );
		$data['rolled_back'] = true;
		if ( '' !== $blocked ) {
			// The meta is back; the title, content and excerpt are in the WordPress revision kept before the update.
			$data['skipped'] = array(
				'content' => array(
					'reason'      => $blocked,
					'message'     => self::kses_message(),
					'revision_id' => isset( $b['revision_id'] ) ? (int) $b['revision_id'] : null,
				),
			);
		}
		return self::saved_reply( $id, $data, null );
	}

	/**
	 * The reply of /posts/save.
	 *
	 * @param int      $post_id  Post id.
	 * @param array    $data     post_data() fields.
	 * @param int|null $revision Newest revision id (updates).
	 * @return array
	 */
	private static function saved_reply( $post_id, $data, $revision ) {
		$data['edit_link']   = admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' );
		$data['revision_id'] = $revision;
		return array( 'post' => $data );
	}

	/**
	 * Route /media: uploads an image to the media library. Body: data (base64), mime, filename, alt, caption,
	 * client_ref (a retry returns the image uploaded before).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function media( $request ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot upload files.', array( 'status' => 403 ) );
		}
		$p   = self::params( $request );
		$ref = self::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		$old = self::find_ref( $ref, 'attachment' );
		if ( $old ) {
			return self::media_reply( $old->ID, true );
		}
		$id = self::upload_image( $p, 'featured-image' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( '' !== $ref ) {
			update_post_meta( $id, self::REF_META, $ref );
		}
		return self::media_reply( $id, false );
	}

	/**
	 * Route /media/page-image (1.4.0, agreed with ReadRankAI's Citation Engine): an image made by AI for a page, after
	 * the site owner approved it in ReadRankAI. The same rules as /media (a real JPEG, PNG, WebP or GIF of the type sent,
	 * at most 8 MB, saved to the media library), plus: alt text, client_ref and approved_by are required. approved_by
	 * can only be account_owner: the image records the role and the date, never a name or an email, because image
	 * details on a WordPress site can be public. The image is marked as made by AI (_rrai_ai_image), approved by the
	 * account owner (_rrai_approved_by) on a date in UTC (_rrai_approved_gmt, YYYY-MM-DD). A retry with the same
	 * client_ref answers the image saved before.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function page_image( $request ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot upload files.', array( 'status' => 403 ) );
		}
		$p   = self::params( $request );
		$ref = self::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		if ( '' === $ref ) {
			return new WP_Error( 'rrai_invalid', 'A page image needs a client_ref.', array( 'status' => 400 ) );
		}
		// Checked before anything else, a retry included, so a name or an email never reaches the site's data.
		if ( ! isset( $p['approved_by'] ) || 'account_owner' !== $p['approved_by'] ) {
			return new WP_Error( 'rrai_invalid', 'approved_by must be account_owner: the image records only that the account owner approved it, and the date (never a name or an email).', array( 'status' => 400 ) );
		}
		$old = self::find_ref( $ref, 'attachment' );
		if ( $old ) {
			return self::page_image_reply( $old->ID, true );
		}
		$alt = isset( $p['alt'] ) ? self::text( $p['alt'], 250 ) : '';
		if ( '' === trim( $alt ) ) {
			return new WP_Error( 'rrai_invalid', 'A page image needs alt text.', array( 'status' => 400 ) );
		}
		$id = self::upload_image( $p, 'page-image' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::REF_META, $ref );
		update_post_meta( $id, '_rrai_ai_image', '1' );
		update_post_meta( $id, '_rrai_approved_by', 'account_owner' );
		update_post_meta( $id, '_rrai_approved_gmt', gmdate( 'Y-m-d' ) ); // The date only, in UTC.
		return self::page_image_reply( $id, false );
	}

	/**
	 * The reply of /media/page-image: /media's, plus ai and approved_by.
	 *
	 * @param int  $id     Attachment id.
	 * @param bool $reused Saved by an earlier request with the same client_ref.
	 * @return array
	 */
	private static function page_image_reply( $id, $reused ) {
		$out                         = self::media_reply( $id, $reused );
		$out['media']['ai']          = '1' === get_post_meta( $id, '_rrai_ai_image', true );
		$out['media']['approved_by'] = (string) get_post_meta( $id, '_rrai_approved_by', true );
		return $out;
	}

	/**
	 * Saves an image sent as base64 (mime, data, filename, alt, caption) to the media library, for /media and
	 * /media/page-image: only JPEG, PNG, WebP and GIF, at most 8 MB, and the bytes must be a whole image of the type sent.
	 *
	 * @param array  $p       Body.
	 * @param string $default File name when none is sent.
	 * @return int|WP_Error Attachment id.
	 */
	private static function upload_image( $p, $default ) {
		// Only four image types. The extension comes from this list, never from the request.
		$mime = isset( $p['mime'] ) && is_string( $p['mime'] ) ? $p['mime'] : '';
		if ( ! isset( self::IMAGE_TYPES[ $mime ] ) ) {
			return new WP_Error( 'rrai_invalid', 'Only JPEG, PNG, WebP and GIF images can be uploaded.', array( 'status' => 400 ) );
		}
		$ext  = self::IMAGE_TYPES[ $mime ];
		$raw  = isset( $p['data'] ) && is_string( $p['data'] ) ? $p['data'] : '';
		$data = '' !== $raw && strlen( $raw ) <= 4 * (int) ceil( self::MAX_IMAGE / 3 ) ? base64_decode( $raw, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- image bytes only: the result is written to a temporary file and saved only if WordPress reads it as a JPEG, PNG, WebP or GIF image (checks below).
		if ( false === $data || '' === $data || strlen( $data ) > self::MAX_IMAGE ) {
			return new WP_Error( 'rrai_invalid', 'The image is missing or larger than 8 MB.', array( 'status' => 400 ) );
		}
		$name = sanitize_file_name( isset( $p['filename'] ) && is_string( $p['filename'] ) ? $p['filename'] : '' );
		$name = preg_replace( '/\.[A-Za-z0-9]+$/', '', $name );
		$name = preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $name );
		$name = ( '' !== trim( $name, '-' ) ? substr( trim( $name, '-' ), 0, 80 ) : $default ) . '.' . $ext;

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( $name );
		if ( ! $tmp ) {
			return new WP_Error( 'rrai_upload_failed', 'Could not write a temporary file.', array( 'status' => 500 ) );
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}
		$written = $wp_filesystem ? $wp_filesystem->put_contents( $tmp, $data ) : false;
		// The bytes must be a real image of the type sent: its size read by getimagesize, its type read from the file
		// itself, and the name and content agreeing for WordPress (only the four types allowed).
		$info  = $written ? wp_getimagesize( $tmp ) : false;
		$real  = $written ? wp_get_image_mime( $tmp ) : false;
		$check = $written ? wp_check_filetype_and_ext( $tmp, $name, self::image_mimes() ) : array();
		$valid = is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) && isset( $info['mime'] ) && $info['mime'] === $mime
			&& $real === $mime && isset( $check['type'], $check['ext'] ) && $check['type'] === $mime && $check['ext'] === $ext
			&& empty( $check['proper_filename'] );
		// Where the site's image editor reads this type, the whole image must also decode (a file with only an image
		// header in front fails here).
		if ( $valid && wp_image_editor_supports( array( 'mime_type' => $mime ) ) ) {
			$valid = ! is_wp_error( wp_get_image_editor( $tmp, array( 'mime_type' => $mime ) ) );
		}
		if ( ! $valid ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'rrai_invalid', 'The file is not a valid image of the type sent.', array( 'status' => 400 ) );
		}
		$file = array(
			'name'     => $name,
			'tmp_name' => $tmp,
		);
		// WordPress saves it to the media library and checks the type again; while it does, only the four image types
		// are allowed uploads.
		add_filter( 'upload_mimes', array( __CLASS__, 'image_mimes' ), 999 );
		$id = media_handle_sideload( $file, 0 );
		remove_filter( 'upload_mimes', array( __CLASS__, 'image_mimes' ), 999 );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'rrai_upload_failed', $id->get_error_message(), array( 'status' => 422 ) );
		}
		$alt = isset( $p['alt'] ) ? self::text( $p['alt'], 250 ) : '';
		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		$caption = isset( $p['caption'] ) ? self::text( $p['caption'], 300 ) : '';
		if ( '' !== $caption ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_excerpt' => $caption,
				)
			);
		}
		return $id;
	}

	/**
	 * The reply of /media.
	 *
	 * @param int  $id     Attachment id.
	 * @param bool $reused Uploaded by an earlier request with the same client_ref.
	 * @return array
	 */
	private static function media_reply( $id, $reused ) {
		return array(
			'media' => array(
				'id'     => (int) $id,
				'url'    => (string) wp_get_attachment_url( $id ),
				'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'reused' => $reused,
			),
		);
	}

	/**
	 * Route /terms: categories (up to 200) and the 100 most used tags.
	 *
	 * @return array|WP_Error
	 */
	public static function terms() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot write posts.', array( 'status' => 403 ) );
		}
		$out  = array(
			'categories' => array(),
			'tags'       => array(),
		);
		$cats = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		foreach ( is_array( $cats ) ? $cats : array() as $t ) {
			$out['categories'][] = array(
				'id'     => (int) $t->term_id,
				'name'   => wp_specialchars_decode( $t->name, ENT_QUOTES ),
				'parent' => (int) $t->parent,
				'count'  => (int) $t->count,
			);
		}
		$tags = get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => false,
				'number'     => 100,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		foreach ( is_array( $tags ) ? $tags : array() as $t ) {
			$out['tags'][] = array(
				'id'    => (int) $t->term_id,
				'name'  => wp_specialchars_decode( $t->name, ENT_QUOTES ),
				'count' => (int) $t->count,
			);
		}
		return $out;
	}

	/**
	 * Route /authors: users who can publish posts (id and display name only), without the ReadRankAI Agent user.
	 * "current" is the default author (the administrator who connected). Only the default author when the agent cannot
	 * publish as others.
	 *
	 * @return array|WP_Error
	 */
	public static function authors() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot write posts.', array( 'status' => 403 ) );
		}
		$default = self::default_author();
		$users   = current_user_can( 'edit_others_posts' )
			? get_users(
				array(
					'capability' => array( 'publish_posts' ),
					'exclude'    => array( RRAI_Connect_Agent::id() ),
					'number'     => 100,
					'orderby'    => 'display_name',
					'fields'     => array( 'ID', 'display_name' ),
				)
			)
			: array_filter( array( get_userdata( $default ) ) );
		$out     = array();
		foreach ( $users as $u ) {
			$out[] = array(
				'id'   => (int) $u->ID,
				'name' => $u->display_name,
			);
		}
		return array(
			'authors' => $out,
			'current' => $default,
		);
	}

	/**
	 * Route /fix/apply: one Fix Center change (RRAI_Connect_Fixes), answered with what it replaced.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function fix_apply( $request ) {
		return RRAI_Connect_Fixes::apply( self::params( $request ) );
	}

	/**
	 * Route /fix/rollback: puts back what /fix/apply replaced.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function fix_rollback( $request ) {
		return RRAI_Connect_Fixes::rollback( self::params( $request ) );
	}

	/**
	 * Route /content/list: published posts and pages as the weekly site check reads them (read only). Body: page,
	 * per_page (1 to 100), types (post, page). Per item: id, type, link, title, dates, words, the SEO title,
	 * description, canonical and robots of Rank Math or Yoast, the featured image with its alt text, every image in
	 * the content with its alt text, the headings (level and text) and the schema types this plugin stores.
	 * Password-protected items are listed without content details. Meta keywords are not read.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function content_list( $request ) {
		$p     = self::params( $request );
		$types = isset( $p['types'] ) && is_array( $p['types'] ) ? array_values( array_intersect( self::CONTENT_TYPES, array_map( 'strval', $p['types'] ) ) ) : self::CONTENT_TYPES;
		if ( ! $types ) {
			$types = self::CONTENT_TYPES;
		}
		$query = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => isset( $p['per_page'] ) ? max( 1, min( 100, absint( $p['per_page'] ) ) ) : 50,
				'paged'                  => isset( $p['page'] ) ? max( 1, absint( $p['page'] ) ) : 1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => false,
				'update_post_term_cache' => false,
			)
		);
		$out   = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'read_post', $post->ID ) ) {
				$out[] = self::content_item( $post );
			}
		}
		$static = 'page' === get_option( 'show_on_front' );
		return array(
			'items'      => $out,
			'total'      => (int) $query->found_posts,
			'pages'      => (int) $query->max_num_pages,
			'seo'        => self::seo_plugins(),
			'home'       => home_url( '/' ),
			'front_page' => $static ? (int) get_option( 'page_on_front' ) : 0,
			'posts_page' => $static ? (int) get_option( 'page_for_posts' ) : 0,
		);
	}

	/**
	 * One published post or page for content/list.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	private static function content_item( $post ) {
		$seo = array();
		foreach ( array( self::SEO_META, self::SEO_EXTRA ) as $group ) {
			foreach ( $group as $plugin => $keys ) {
				foreach ( $keys as $field => $meta ) {
					if ( 'focus_keyword' === $field ) {
						continue;
					}
					$value = get_post_meta( $post->ID, $meta, true );
					if ( is_array( $value ) ) {
						$value = implode( ',', array_map( 'strval', $value ) );
					}
					if ( is_string( $value ) && '' !== $value ) {
						$seo[ $plugin ][ $field ] = $value;
					}
				}
			}
		}
		$thumb  = (int) get_post_thumbnail_id( $post );
		$locked = self::is_protected( $post );
		$item   = array(
			'id'           => (int) $post->ID,
			'type'         => $post->post_type,
			'link'         => (string) get_permalink( $post ),
			'title'        => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'date_gmt'     => '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : mysql2date( 'Y-m-d\TH:i:s', $post->post_date_gmt, false ),
			'modified_gmt' => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'protected'    => $locked,
			'author_name'  => (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
			'words'        => $locked ? 0 : str_word_count( wp_strip_all_tags( $post->post_content ) ),
			'excerpt'      => $locked ? '' : $post->post_excerpt,
			'seo'          => (object) $seo,
			'featured'     => $thumb > 0 ? array(
				'id'  => $thumb,
				'url' => (string) wp_get_attachment_image_url( $thumb, 'full' ),
				'alt' => (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ),
			) : null,
			'images'       => array(),
			'headings'     => array(),
			'schema'       => array(),
		);
		if ( $locked ) {
			return $item;
		}
		// Elementor pages show their page data, not the post content: images and headings come from there.
		if ( RRAI_Connect_Elementor::is_builder( $post->ID ) ) {
			$el = RRAI_Connect_Elementor::read( $post->ID );
			if ( $el ) {
				$item['builder']  = 'elementor';
				$item['images']   = array_slice( $el['images'], 0, 200 );
				$item['headings'] = array_slice( $el['headings'], 0, 200 );
				return self::content_schema( $post, $item );
			}
		}
		$html = (string) $post->post_content;
		$tags = new WP_HTML_Tag_Processor( $html );
		$n    = 0;
		while ( $n < 200 && $tags->next_tag( 'img' ) ) {
			$src              = $tags->get_attribute( 'src' );
			$alt              = $tags->get_attribute( 'alt' );
			$cls              = (string) $tags->get_attribute( 'class' );
			$aid              = preg_match( '/\bwp-image-(\d+)\b/', $cls, $m ) ? (int) $m[1] : 0;
			$item['images'][] = array(
				'src'           => is_string( $src ) ? $src : '',
				'alt'           => is_string( $alt ) ? $alt : '',
				'attachment_id' => $aid,
				'caption'       => $aid > 0 ? (string) wp_get_attachment_caption( $aid ) : '',
				'media_title'   => $aid > 0 ? (string) get_the_title( $aid ) : '',
			);
			++$n;
		}
		if ( preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $hm, PREG_SET_ORDER ) ) {
			foreach ( array_slice( $hm, 0, 200 ) as $h ) {
				$item['headings'][] = array(
					'level' => (int) $h[1],
					'text'  => trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $h[2] ) ) ),
				);
			}
		}
		return self::content_schema( $post, $item );
	}

	/**
	 * Adds the schema the plugin stored for a post to its content/list item.
	 *
	 * @param WP_Post $post Post.
	 * @param array   $item Item.
	 * @return array
	 */
	private static function content_schema( $post, $item ) {
		$stored = RRAI_Connect_Schema::stored( $post->ID );
		if ( is_array( $stored ) ) {
			if ( ! empty( $stored['faq'] ) ) {
				$item['schema'][] = 'FAQPage';
			}
			if ( ! empty( $stored['article'] ) ) {
				$item['schema'][] = 'Article';
			}
		}
		return $item;
	}
}
