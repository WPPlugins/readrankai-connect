<?php
/**
 * Pages in the site's own design (1.4.0): the signed routes that read one post or page, the site's global styles and
 * the media library, save draft pages in core blocks, give a signed preview link for ReadRankAI's drafts, and
 * unpublish ReadRankAI's own posts and pages. They run as the ReadRankAI Agent user, like every signed route
 * (RRAI_Connect_Rest::verify).
 *
 * What these routes may touch:
 * - Reading content: published posts and pages, and the drafts ReadRankAI made. Never someone else's draft, a pending,
 *   scheduled, private, trashed or password-protected post: those answer "not available", without title or content.
 * - Saving pages: always drafts (the site owner publishes them in WordPress), in core blocks only, through kses like
 *   everything the agent saves. A page ReadRankAI did not make is never changed here.
 * - Unpublishing: only posts and pages ReadRankAI made. Every published change purges the page caches.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages, styles, media list, preview and unpublish.
 */
class RRAI_Connect_Pages {

	const MAX_DATA     = 2097152; // 2 MB of Elementor page data, as RRAI_Connect_Elementor.
	const PREVIEW_TTL  = 1800;    // The preview link works 30 minutes.
	const PREVIEW_ARGS = array( 'rrai_preview', 'rrai_exp', 'rrai_sig' );
	// The blocks a new page may hold: core blocks that every theme styles. No HTML, shortcode, embed or third-party block.
	const PAGE_BLOCKS = array(
		'core/heading',
		'core/paragraph',
		'core/list',
		'core/list-item',
		'core/image',
		'core/buttons',
		'core/button',
		'core/table',
		'core/details',
		'core/group',
		'core/columns',
		'core/column',
		'core/separator',
		'core/spacer',
		'core/quote',
	);

	/**
	 * The signed preview: the request filter, the headers and the admin bar.
	 */
	public static function init() {
		add_filter( 'request', array( __CLASS__, 'preview_request' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'preview_template' ), 0 );
	}

	/**
	 * The answer for anything ReadRankAI may not read: the same for all of them, without title or content.
	 *
	 * @return WP_Error
	 */
	private static function unavailable() {
		return new WP_Error( 'rrai_unavailable', 'This post or page is not available to ReadRankAI.', array( 'status' => 404 ) );
	}

	/**
	 * Whether ReadRankAI made this post or page: it carries ReadRankAI's client reference and is in the plugin's own
	 * record with it (RRAI_Connect_Owned).
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_ours( $post ) {
		return RRAI_Connect_Owned::made( $post );
	}

	/**
	 * Which editor built a post: elementor, gutenberg (it has blocks) or classic.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function builder( $post ) {
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return 'elementor';
		}
		return has_blocks( $post->post_content ) ? 'gutenberg' : 'classic';
	}

	/**
	 * Route /content/get: one post or page with its block markup and, when Elementor built it, its Elementor data.
	 * Body: id. Only published posts and pages the agent can read, and drafts ReadRankAI made.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function content_get( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) || RRAI_Connect_Rest::is_protected( $post ) ) {
			return self::unavailable();
		}
		if ( 'publish' === $post->post_status ) {
			if ( ! current_user_can( 'read_post', $post->ID ) ) {
				return self::unavailable();
			}
		} elseif ( 'draft' !== $post->post_status || ! self::is_ours( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::unavailable();
		}
		$builder = self::builder( $post );
		$out     = array(
			'id'             => (int) $post->ID,
			'type'           => $post->post_type,
			'status'         => $post->post_status,
			'title'          => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'link'           => (string) get_permalink( $post ),
			'modified_gmt'   => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'builder'        => $builder,
			'template'       => (string) get_page_template_slug( $post ),
			'content'        => (string) $post->post_content,
			'content_sha256' => hash( 'sha256', (string) $post->post_content ),
			'client_ref'     => (string) get_post_meta( $post->ID, RRAI_Connect_Rest::REF_META, true ),
		);
		if ( 'elementor' === $builder ) {
			$raw = (string) get_post_meta( $post->ID, '_elementor_data', true );
			if ( strlen( $raw ) > self::MAX_DATA ) {
				return new WP_Error( 'rrai_too_large', 'This page\'s Elementor data is larger than ReadRankAI reads (2 MB).', array( 'status' => 413 ) );
			}
			$settings         = get_post_meta( $post->ID, '_elementor_page_settings', true );
			$out['elementor'] = array(
				'data'          => json_decode( $raw, true ),
				'page_settings' => is_array( $settings ) ? $settings : array(),
				'version'       => (string) get_post_meta( $post->ID, '_elementor_version', true ),
				'data_sha256'   => hash( 'sha256', $raw ),
			);
		}
		return $out;
	}

	/**
	 * Route /styles: the site's look, read only. The theme, WordPress's merged global settings and styles (core,
	 * theme.json and the site editor's changes; for a classic theme what WordPress knows of it), and with Elementor
	 * the active kit's global colors, fonts and button settings.
	 *
	 * @return array
	 */
	public static function styles() {
		$theme = wp_get_theme();
		$out   = array(
			'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'theme'       => array(
				'name'       => (string) $theme->get( 'Name' ),
				'version'    => (string) $theme->get( 'Version' ),
				'stylesheet' => (string) get_stylesheet(),
				'template'   => (string) get_template(),
			),
			'global'      => array(
				'settings' => wp_get_global_settings(),
				'styles'   => wp_get_global_styles(),
			),
		);
		$kit = self::elementor_kit();
		if ( null !== $kit ) {
			$out['elementor'] = $kit;
		}
		return $out;
	}

	/**
	 * The active Elementor kit's global colors, fonts and button settings, or null without Elementor.
	 *
	 * @return array|null
	 */
	private static function elementor_kit() {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->kits_manager ) ) {
			return null;
		}
		$kit_id = (int) get_option( 'elementor_active_kit', 0 );
		$out    = array(
			'kit_id'            => $kit_id,
			'version'           => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '',
			'pro'               => defined( 'ELEMENTOR_PRO_VERSION' ),
			'system_colors'     => array(),
			'custom_colors'     => array(),
			'system_typography' => array(),
			'custom_typography' => array(),
			'button'            => array(),
		);
		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit_for_frontend();
			if ( $kit ) {
				$out['kit_id'] = (int) $kit->get_main_id();
				foreach ( array( 'system_colors', 'custom_colors', 'system_typography', 'custom_typography' ) as $key ) {
					$value       = $kit->get_settings( $key );
					$out[ $key ] = is_array( $value ) ? array_values( $value ) : array();
				}
				foreach ( (array) $kit->get_settings() as $key => $value ) {
					if ( 0 === strpos( (string) $key, 'button_' ) ) {
						$out['button'][ $key ] = $value;
					}
				}
			}
		} catch ( Throwable $e ) {
			$out['error'] = 'The Elementor kit could not be read.';
		}
		$out['button'] = (object) $out['button'];
		return $out;
	}

	/**
	 * Route /media/list: images in the media library. Body: search (title or alt text), ids, page, per_page (1 to 100).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function media_list( $request ) {
		$p        = RRAI_Connect_Rest::params( $request );
		$per_page = isset( $p['per_page'] ) ? (int) $p['per_page'] : 50;
		if ( $per_page < 1 || $per_page > 100 ) {
			return new WP_Error( 'rrai_invalid', 'per_page must be 1 to 100.', array( 'status' => 400 ) );
		}
		$page = isset( $p['page'] ) ? max( 1, (int) $p['page'] ) : 1;
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		$ids = isset( $p['ids'] ) && is_array( $p['ids'] ) ? array_slice( array_filter( array_map( 'absint', $p['ids'] ) ), 0, 100 ) : array();
		if ( $ids ) {
			$args['post__in'] = $ids;
			$args['orderby']  = 'post__in';
		}
		$search = isset( $p['search'] ) ? RRAI_Connect_Rest::text( $p['search'], 100 ) : '';
		if ( '' !== $search && ! $ids ) {
			// Title, caption or description through WordPress's search, alt text through its meta: one list.
			$by_text = get_posts( array_merge( $args, array( 's' => $search, 'posts_per_page' => 100, 'paged' => 1 ) ) );
			$by_alt  = get_posts(
				array_merge(
					$args,
					array(
						'posts_per_page' => 100,
						'paged'          => 1,
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one search, only when ReadRankAI asks.
							array(
								'key'     => '_wp_attachment_image_alt',
								'value'   => $search,
								'compare' => 'LIKE',
							),
						),
					)
				)
			);
			$found = array_values( array_unique( array_merge( $by_text, $by_alt ) ) );
			if ( ! $found ) {
				return array(
					'items' => array(),
					'total' => 0,
				);
			}
			$args['post__in'] = $found;
		}
		$query = new WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $aid ) {
			if ( ! current_user_can( 'read_post', $aid ) ) {
				continue;
			}
			$items[] = self::media_item( (int) $aid );
		}
		return array(
			'items' => $items,
			'total' => (int) $query->found_posts,
			'page'  => $page,
		);
	}

	/**
	 * One image of the media library as ReadRankAI reads it.
	 *
	 * @param int $id Attachment id.
	 * @return array
	 */
	public static function media_item( $id ) {
		$meta = wp_get_attachment_metadata( $id );
		$meta = is_array( $meta ) ? $meta : array();
		$file = get_attached_file( $id );
		$post = get_post( $id );
		return array(
			'id'       => $id,
			'url'      => (string) wp_get_attachment_url( $id ),
			'title'    => $post ? wp_specialchars_decode( $post->post_title, ENT_QUOTES ) : '',
			'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'  => $post ? (string) $post->post_excerpt : '',
			'width'    => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'   => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'mime'     => (string) get_post_mime_type( $id ),
			'filesize' => isset( $meta['filesize'] ) ? (int) $meta['filesize'] : ( $file && file_exists( $file ) ? (int) filesize( $file ) : 0 ),
		);
	}

	/**
	 * Why block markup cannot be a page ReadRankAI saves, or '' when it can: every block must be one of PAGE_BLOCKS,
	 * nothing may stand outside a block, and kses must keep every tag and attribute.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function blocks_refused( $content ) {
		if ( '' === trim( $content ) || ! has_blocks( $content ) ) {
			return 'The content must be blocks.';
		}
		$bad   = array();
		$check = function ( $blocks ) use ( &$check, &$bad ) {
			foreach ( $blocks as $block ) {
				if ( null === $block['blockName'] ) {
					if ( '' !== trim( (string) $block['innerHTML'] ) ) {
						$bad['content outside a block'] = true;
					}
					continue;
				}
				if ( ! in_array( $block['blockName'], self::PAGE_BLOCKS, true ) ) {
					$bad[ $block['blockName'] ] = true;
				}
				$check( $block['innerBlocks'] );
			}
		};
		$check( parse_blocks( $content ) );
		if ( $bad ) {
			return 'Only core blocks can be saved here, not: ' . implode( ', ', array_keys( $bad ) ) . '.';
		}
		$empty = (object) array(
			'post_title'   => '',
			'post_content' => '',
			'post_excerpt' => '',
		);
		if ( '' !== RRAI_Connect_Rest::kses_blocked( $empty, array( 'post_content' => $content ) ) ) {
			return 'The content holds HTML the ReadRankAI Agent cannot save.';
		}
		return '';
	}

	/**
	 * Route /pages/save: a new page as a draft, or a new version of a draft ReadRankAI made (id). Body: client_ref
	 * (required), id, title, content (core blocks), slug, parent, seo (title, description, focus_keyword). A status
	 * other than draft is refused: the site owner publishes pages in WordPress.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function pages_save( $request ) {
		$p   = RRAI_Connect_Rest::params( $request );
		$id  = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$ref = RRAI_Connect_Rest::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		if ( '' === $ref ) {
			return new WP_Error( 'rrai_invalid', 'A page needs a client_ref.', array( 'status' => 400 ) );
		}
		if ( isset( $p['status'] ) && 'draft' !== $p['status'] ) {
			return new WP_Error( 'rrai_invalid', 'Pages are saved as drafts only; the site owner publishes them in WordPress.', array( 'status' => 400 ) );
		}
		if ( 0 === $id ) {
			$earlier = RRAI_Connect_Rest::find_ref( $ref, 'page' );
			if ( $earlier ) {
				$out           = self::page_reply( $earlier );
				$out['reused'] = true;
				return $out;
			}
		} else {
			$post = get_post( $id );
			if ( ! $post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				return new WP_Error( 'rrai_not_found', 'No such page.', array( 'status' => 404 ) );
			}
			if ( ! self::is_ours( $post ) || ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'rrai_forbidden', 'ReadRankAI changes only the draft pages it made.', array( 'status' => 403 ) );
			}
			if ( 'draft' !== $post->post_status ) {
				return new WP_Error( 'rrai_published', 'This page is no longer a draft; ReadRankAI does not save over it.', array( 'status' => 409 ) );
			}
		}
		if ( ! current_user_can( 'edit_pages' ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot write pages.', array( 'status' => 403 ) );
		}
		$postarr = array(
			'post_type'   => 'page',
			'post_status' => 'draft',
		);
		if ( $id > 0 ) {
			$postarr['ID'] = $id;
		}
		if ( isset( $p['title'] ) ) {
			$postarr['post_title'] = RRAI_Connect_Rest::text( $p['title'], 300 );
		}
		if ( 0 === $id && empty( $postarr['post_title'] ) ) {
			return new WP_Error( 'rrai_invalid', 'A new page needs a title.', array( 'status' => 400 ) );
		}
		if ( isset( $p['content'] ) || 0 === $id ) {
			$content = isset( $p['content'] ) && is_string( $p['content'] ) ? $p['content'] : '';
			$why     = self::blocks_refused( $content );
			if ( '' !== $why ) {
				return new WP_Error( 'rrai_invalid', $why . ' Nothing was saved.', array( 'status' => 400 ) );
			}
			$postarr['post_content'] = $content;
		}
		if ( isset( $p['slug'] ) && is_string( $p['slug'] ) && '' !== $p['slug'] ) {
			$postarr['post_name'] = sanitize_title( $p['slug'] );
		}
		if ( isset( $p['parent'] ) ) {
			$parent = absint( $p['parent'] );
			if ( $parent > 0 && 'page' !== get_post_type( $parent ) ) {
				return new WP_Error( 'rrai_invalid', 'The parent must be a page.', array( 'status' => 400 ) );
			}
			$postarr['post_parent'] = $parent;
		}
		if ( 0 === $id ) {
			$postarr['post_author'] = RRAI_Connect_Rest::default_author();
		}
		// An update keeps every field it is not sent (wp_insert_post would empty the content, slug and parent).
		$saved = $id > 0 ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'rrai_save_failed', $saved->get_error_message(), array( 'status' => 500 ) );
		}
		update_post_meta( $saved, RRAI_Connect_Rest::REF_META, $ref );
		RRAI_Connect_Owned::add( $saved, $ref );
		self::write_seo( $saved, isset( $p['seo'] ) && is_array( $p['seo'] ) ? $p['seo'] : array() );
		return self::page_reply( get_post( $saved ) );
	}

	/**
	 * Writes the SEO title, description and focus keyword for the active SEO plugin.
	 *
	 * @param int   $id  Post id.
	 * @param array $seo Sent fields.
	 */
	public static function write_seo( $id, $seo ) {
		if ( ! $seo ) {
			return;
		}
		$active = RRAI_Connect_Rest::seo_plugins();
		foreach ( RRAI_Connect_Rest::SEO_META as $plugin => $fields ) {
			if ( '' === $active[ $plugin ] ) {
				continue;
			}
			foreach ( $fields as $field => $key ) {
				if ( isset( $seo[ $field ] ) ) {
					update_post_meta( $id, $key, wp_slash( RRAI_Connect_Rest::text( $seo[ $field ], 'description' === $field ? 400 : 200 ) ) );
				}
			}
		}
	}

	/**
	 * The reply for a saved page.
	 *
	 * @param WP_Post $post Page.
	 * @return array
	 */
	public static function page_reply( $post ) {
		return array(
			'page' => array(
				'id'           => (int) $post->ID,
				'status'       => $post->post_status,
				'title'        => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
				'slug'         => $post->post_name,
				'link'         => (string) get_permalink( $post ),
				'edit_link'    => admin_url( 'post.php?post=' . (int) $post->ID . '&action=edit' ),
				'modified_gmt' => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
				'client_ref'   => (string) get_post_meta( $post->ID, RRAI_Connect_Rest::REF_META, true ),
			),
		);
	}

	/**
	 * The signature of a preview link.
	 *
	 * @param int $id  Post id.
	 * @param int $exp Unix time it expires.
	 * @return string
	 */
	private static function preview_sig( $id, $exp ) {
		return hash_hmac( 'sha256', "preview\n" . (int) $id . "\n" . (int) $exp, RRAI_Connect_Signer::get_key() );
	}

	/**
	 * Whether a post may be previewed: a draft or pending post or page ReadRankAI made, without a password.
	 *
	 * @param WP_Post|null $post Post.
	 * @return bool
	 */
	private static function previewable( $post ) {
		return $post && in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) && in_array( $post->post_status, array( 'draft', 'pending' ), true )
			&& self::is_ours( $post ) && ! RRAI_Connect_Rest::is_protected( $post );
	}

	/**
	 * Route /preview/link: a signed address that shows ReadRankAI's draft as a logged-out visitor would see it,
	 * for 30 minutes. Body: id.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function preview_link( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! self::previewable( $post ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'rrai_forbidden', 'A preview link is made only for drafts ReadRankAI made.', array( 'status' => 403 ) );
		}
		$exp = time() + self::PREVIEW_TTL;
		return array(
			'url'     => add_query_arg(
				array(
					'rrai_preview' => $id,
					'rrai_exp'     => $exp,
					'rrai_sig'     => self::preview_sig( $id, $exp ),
				),
				home_url( '/' )
			),
			'expires' => $exp,
		);
	}

	/**
	 * The post a valid preview link asks for, false for an invalid link, null when the request is no preview.
	 *
	 * @return WP_Post|false|null
	 */
	private static function preview_post() {
		static $memo = 0;
		if ( 0 !== $memo ) {
			return $memo;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a signed link, checked below.
		if ( ! isset( $_GET['rrai_preview'] ) ) {
			$memo = null;
			return $memo;
		}
		$id  = absint( wp_unslash( $_GET['rrai_preview'] ) );
		$exp = isset( $_GET['rrai_exp'] ) ? absint( wp_unslash( $_GET['rrai_exp'] ) ) : 0;
		$sig = isset( $_GET['rrai_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['rrai_sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$memo = false;
		$now  = time();
		if ( '' === RRAI_Connect_Signer::get_key() || $id < 1 || $exp < $now || $exp > $now + self::PREVIEW_TTL + 60 || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return $memo;
		}
		if ( ! hash_equals( self::preview_sig( $id, $exp ), $sig ) ) {
			return $memo;
		}
		$post = get_post( $id );
		if ( self::previewable( $post ) ) {
			$memo = $post;
		}
		return $memo;
	}

	/**
	 * A valid preview link asks WordPress for that one draft (whatever the address); an invalid one for nothing.
	 *
	 * @param array $vars Query variables.
	 * @return array
	 */
	public static function preview_request( $vars ) {
		$post = self::preview_post();
		if ( null === $post ) {
			return $vars;
		}
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_filter( 'show_admin_bar', '__return_false' );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		if ( false === $post ) {
			return array( 'error' => '404' );
		}
		$vars = 'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array( 'p' => $post->ID );
		// A status asked for by name passes WP_Query's check for logged-out visitors (only this one draft).
		$vars['post_status'] = $post->post_status;
		$vars['post_type']   = $post->post_type;
		return $vars;
	}

	/**
	 * Headers of a preview answer, valid or not: never cached, never indexed. An invalid link is a 404.
	 */
	public static function preview_template() {
		$post = self::preview_post();
		if ( null === $post ) {
			return;
		}
		RRAI_Connect_Cache::never_cache();
		if ( false === $post ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
		}
	}

	/**
	 * Route /posts/unpublish: a post or page ReadRankAI made goes back to draft. Body: id. Its content is not saved
	 * again (only the status changes), and the page caches are purged.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function unpublish( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) || 'trash' === $post->post_status ) {
			return new WP_Error( 'rrai_not_found', 'No such post or page.', array( 'status' => 404 ) );
		}
		if ( ! self::is_ours( $post ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'rrai_forbidden', 'ReadRankAI unpublishes only the posts and pages it made.', array( 'status' => 403 ) );
		}
		$before = $post->post_status;
		if ( ! in_array( $before, array( 'publish', 'future', 'private' ), true ) ) {
			return array(
				'id'      => $id,
				'status'  => $before,
				'already' => true,
			);
		}
		$url = (string) get_permalink( $post );
		self::set_status( $id, 'draft' );
		RRAI_Connect_Owned::log( 'unpublish', $post, (string) get_post_status( $id ), '/posts/unpublish' );
		return array(
			'id'     => $id,
			'status' => get_post_status( $id ),
			'before' => $before,
			'purged' => RRAI_Connect_Cache::purge( $id, $url ),
		);
	}

	/**
	 * Changes only a post's status. The content is the post's own, so kses is not run on it again for this one save
	 * (it would rewrite markup the agent did not send).
	 *
	 * @param int    $id     Post id.
	 * @param string $status New status.
	 */
	public static function set_status( $id, $status ) {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		wp_update_post(
			array(
				'ID'          => (int) $id,
				'post_status' => $status,
			)
		);
		if ( $kses ) {
			kses_init_filters();
		}
	}
}
