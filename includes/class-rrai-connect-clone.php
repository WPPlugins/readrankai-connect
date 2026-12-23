<?php
/**
 * Template clone, Gutenberg: "copy the look, replace the words". (Elementor pages: class-rrai-connect-clone-elementor.php,
 * through the same three routes.) /templates/list names the pages (and saved patterns)
 * a new page can copy, and whether each one is clone-ready; /templates/structure lists the slots of one; /pages/clone
 * makes a new draft page from it with every word replaced.
 *
 * Rules (plan _design/plugin-1.4-plan.md, section 12, and decision B of 2026-12-17):
 * - The template's old words are never kept: every text slot must be filled or removed, or nothing is saved. A
 *   template with a block whose words the clone does not understand (any third-party block, an HTML block, a
 *   shortcode, a form, an embed, a table with merged cells or an image in a cell) is not clone-ready, with the reason.
 * - Tables (1.4.0, decided 2026-12-20): a WordPress table is one slot; the copy keeps its design (its tags and each
 *   column's cell attributes) with new cells: the template's columns, 1 to MAX_TABLE_ROWS rows. New tables (a table
 *   block in the theme's table style) can be placed after any section of the template.
 * - Images: a template image is kept only when it is a logo or an icon; every other image gets a library image or is
 *   flagged, and the draft is not ready while one is flagged.
 * - Shared parts are decided by what they are, never by their words: a synced pattern used on two or more published
 *   pages, a template part, a theme pattern and a navigation menu stay references and are named in the answer; a
 *   synced pattern used only on the template is part of its content (copied in, its words replaced). When it cannot be
 *   told, the template is not clone-ready. A form or shortcode that appears identically (same block, same settings)
 *   on two or more published items is a shared part too and stays as it is (2026-12-17).
 * - The template is only read: nothing here writes to it.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Templates and the Gutenberg clone.
 */
class RRAI_Connect_Clone {

	/** Post meta of a copy: the template it was made from (for /pages/clone update). */
	const TEMPLATE_META = '_rrai_clone_template';

	/** Post meta of a copy: the sum of its title and content as ReadRankAI saved them (for /pages/clone update). */
	const SUM_META = '_rrai_clone_sum';

	const MAX_REPEAT = 20;
	const MAX_DEPTH  = 5;     // Synced patterns inside synced patterns.
	const MAX_TEXT   = 5000;  // Characters in one slot.
	// Tables (1.4.0, decided 2026-12-20): a template's table is copied with new cells; new tables after a section.
	const MAX_TABLE_ROWS = 50;
	const MAX_TABLE_COLS = 8;
	const MAX_CELL       = 500; // Characters in one table cell or caption.
	const MAX_NEW_TABLES = 3;
	// The shortcodes taken out of the new words in this request (decided 2026-12-21: a visitor must never see a raw
	// shortcode), for the answer of /pages/clone. In a table: table (the slot's path, or "new 1" to "new 3"), part (head,
	// body, foot, caption), row, column; elsewhere: slot (its path; null for the page title), part (title, heading,
	// paragraph, button, list item, caption, text). Then shortcode (its name).
	public static $codes_removed = array();
	// Tags a table cell of the template may hold (its words are replaced; an image or any other tag: not copied).
	const CELL_TAGS = array( 'a', 'abbr', 'b', 'br', 'code', 'em', 'i', 'kbd', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u' );
	const USES_SCAN  = 50;    // Published items read to count a synced pattern's uses.
	// Blocks holding words the clone replaces.
	const TEXT_BLOCKS = array( 'core/heading', 'core/paragraph', 'core/list-item', 'core/button' );
	// Blocks copied with their children (their own words, where they have any, are slots too).
	const CONTAINERS = array( 'core/group', 'core/columns', 'core/column', 'core/list', 'core/buttons', 'core/quote', 'core/details', 'core/cover', 'core/media-text' );
	// Blocks without words: copied as they are.
	const PLAIN = array( 'core/separator', 'core/spacer', 'core/image', 'core/site-logo', 'core/site-title', 'core/site-tagline', 'core/social-links', 'core/social-link' );
	// References to the site's shared parts: kept as references.
	const SHARED = array(
		'core/template-part' => 'template_part',
		'core/pattern'       => 'theme_pattern',
		'core/navigation'    => 'navigation',
	);
	// Forms and shortcodes: one that appears identically (the same block, the same settings) on two or more published
	// items is one of the site's shared parts (a site-wide contact form) and stays as it is (decision of 2026-12-17).
	// Used only on the template, it is not clone-ready. An HTML block counts only when it holds a form.
	const FORMS = array( 'core/shortcode', 'core/html', 'wpforms/form-selector', 'contact-form-7/contact-form-selector', 'gravityforms/form', 'jetpack/contact-form', 'ninja-forms/form', 'fluentfom/guten-block', 'formidable/simple-form', 'forminator/forms', 'mailchimp-for-wp/form', 'kadence/form', 'uagb/forms' );
	// Block plugins by their namespace, for the reason shown in the picker.
	const VENDORS = array(
		'uagb'           => 'Spectra',
		'spectra'        => 'Spectra',
		'kadence'        => 'Kadence',
		'generateblocks' => 'GenerateBlocks',
		'stackable'      => 'Stackable',
		'ugb'            => 'Stackable',
		'wpforms'        => 'WPForms',
		'contact-form-7' => 'Contact Form 7',
		'jetpack'        => 'Jetpack',
		'rank-math'      => 'Rank Math',
		'yoast'          => 'Yoast',
		'yoast-seo'      => 'Yoast',
	);
	// Astra's per-page layout settings, copied with the look when Astra is the theme.
	const ASTRA_META = array( 'ast-banner-title-visibility', 'ast-breadcrumbs-content', 'ast-content-background-meta', 'ast-featured-img', 'ast-global-header-display', 'ast-hfb-above-header-display', 'ast-hfb-below-header-display', 'ast-hfb-mobile-header-display', 'ast-main-header-display', 'ast-page-background-enabled', 'ast-page-background-meta', 'ast-site-content-layout', 'footer-sml-layout', 'header-above-stick-meta', 'site-content-layout', 'site-content-style', 'site-post-title', 'site-sidebar-layout', 'site-sidebar-style', 'stick-header-meta', 'theme-transparent-header-meta' );
	const INLINE     = array(
		'strong' => array(),
		'em'     => array(),
		'b'      => array(),
		'i'      => array(),
		'br'     => array(),
		'code'   => array(),
		'a'      => array( 'href' => true ),
	);

	/**
	 * Route /templates/list: published pages and saved patterns a new page can copy. Body: page, per_page (1 to 50).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function templates_list( $request ) {
		$p        = RRAI_Connect_Rest::params( $request );
		$per_page = isset( $p['per_page'] ) ? (int) $p['per_page'] : 20;
		$page     = isset( $p['page'] ) ? max( 1, (int) $p['page'] ) : 1;
		if ( $per_page < 1 || $per_page > 50 ) {
			return new WP_Error( 'rrai_invalid', 'per_page must be 1 to 50.', array( 'status' => 400 ) );
		}
		$q   = new WP_Query(
			array(
				'post_type'           => array( 'page', 'wp_block' ),
				'post_status'         => 'publish',
				'has_password'        => false,
				'posts_per_page'      => $per_page,
				'paged'               => $page,
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
			)
		);
		$out = array();
		foreach ( $q->posts as $post ) {
			if ( RRAI_Connect_Pages::is_ours( $post ) ) {
				continue; // ReadRankAI's own pages are not templates.
			}
			$a     = self::analyze( $post );
			$out[] = array(
				'id'          => (int) $post->ID,
				'type'        => 'wp_block' === $post->post_type ? 'pattern' : 'page',
				'synced'      => 'wp_block' === $post->post_type ? 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true ) : null,
				'title'       => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
				'link'        => 'page' === $post->post_type ? (string) get_permalink( $post ) : '',
				'builder'     => RRAI_Connect_Pages::builder( $post ),
				'sections'    => $a['sections'],
				'words'       => $a['words'],
				'clone_ready' => ! $a['reasons'],
				'reasons'     => $a['reasons'],
				'shared'      => $a['shared'],
				'modified'    => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			);
		}
		return array(
			'templates' => $out,
			'total'     => (int) $q->found_posts,
			'pages'     => (int) $q->max_num_pages,
		);
	}

	/**
	 * Route /templates/structure: the slots of one template, read only. Body: id, repeats (path => count, optional:
	 * the slots are then those of the copy with the repeats applied).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function templates_structure( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$post = self::template( isset( $p['id'] ) ? absint( $p['id'] ) : 0 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$a = self::analyze( $post );
		if ( $a['reasons'] ) {
			return self::not_ready( $a );
		}
		if ( 'elementor' === RRAI_Connect_Pages::builder( $post ) ) {
			return RRAI_Connect_Clone_Elementor::structure( $post, $a, $p );
		}
		$blocks = $a['blocks'];
		if ( isset( $p['repeats'] ) ) {
			$blocks = self::repeat( $blocks, $p['repeats'], $a['repeatable'] );
			if ( is_wp_error( $blocks ) ) {
				return $blocks;
			}
		}
		$slots = array();
		$rep   = array();
		self::walk( $blocks, '', $slots, $rep );
		return array(
			'id'          => (int) $post->ID,
			'builder'     => 'gutenberg',
			'clone_ready' => true,
			'shared'      => $a['shared'],
			'slots'       => array_values( $slots ),
			'repeatable'  => isset( $p['repeats'] ) ? array_values( $rep ) : array_values( $a['repeatable'] ),
		);
	}

	/**
	 * Route /pages/clone: a new draft page in the template's look with every word replaced. Body: template_id,
	 * client_ref, title, slug, parent, seo, repeats (path in the template => count), slots (path in the copy => value:
	 * a string for text, a string or {text, url} for a button, {id, alt} for an image, {head, body, foot, caption} for a
	 * table, null to leave the block out), tables (new tables after a section, see new_tables).
 * A retry with the same client_ref answers the page made before (reused). With update true it rewrites that draft
 * instead (1.4.0, agreed with ReadRankAI's Citation Engine, so retries never pile drafts up in the Trash): only while
 * it is still ReadRankAI's draft of the same template, unchanged since ReadRankAI saved it (else 409, nothing changed).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function clone_page( $request ) {
		$p   = RRAI_Connect_Rest::params( $request );
		$ref = RRAI_Connect_Rest::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		if ( '' === $ref ) {
			return new WP_Error( 'rrai_invalid', 'A page needs a client_ref.', array( 'status' => 400 ) );
		}
		$earlier = RRAI_Connect_Rest::find_ref( $ref, 'page' );
		if ( $earlier && empty( $p['update'] ) ) {
			$out           = RRAI_Connect_Pages::page_reply( $earlier );
			$out['reused'] = true;
			return $out;
		}
		if ( $earlier ) {
			$why = self::can_update( $earlier, isset( $p['template_id'] ) ? absint( $p['template_id'] ) : 0 );
			if ( is_wp_error( $why ) ) {
				return $why;
			}
		}
		self::$codes_removed = array();
		$title               = isset( $p['title'] ) ? RRAI_Connect_Rest::text( $p['title'], 300 ) : '';
		$title               = self::no_codes(
			$title,
			array(
				'slot' => null,
				'part' => 'title',
			)
		);
		if ( '' === $title ) {
			return new WP_Error( 'rrai_invalid', 'A new page needs a title.', array( 'status' => 400 ) );
		}
		$post = self::template( isset( $p['template_id'] ) ? absint( $p['template_id'] ) : 0 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$a = self::analyze( $post );
		if ( $a['reasons'] ) {
			return self::not_ready( $a );
		}
		$tables = self::new_tables( $p, count( $a['blocks'] ) );
		if ( is_wp_error( $tables ) ) {
			return $tables;
		}
		if ( 'elementor' === RRAI_Connect_Pages::builder( $post ) ) {
			return RRAI_Connect_Clone_Elementor::clone_page( $post, $a, $p, $ref, $title, $earlier, $tables );
		}
		$blocks = $a['blocks'];
		if ( isset( $p['repeats'] ) ) {
			$blocks = self::repeat( $blocks, $p['repeats'], $a['repeatable'] );
			if ( is_wp_error( $blocks ) ) {
				return $blocks;
			}
		}
		$fill = isset( $p['slots'] ) && is_array( $p['slots'] ) ? $p['slots'] : array();
		$done = self::fill( $blocks, $fill, $tables );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$content = implode( "\n\n", array_map( 'serialize_block', $done['blocks'] ) );
		$empty   = (object) array(
			'post_title'   => '',
			'post_content' => '',
			'post_excerpt' => '',
		);
		if ( '' !== RRAI_Connect_Rest::kses_blocked( $empty, array( 'post_content' => $content ) ) ) {
			return new WP_Error( 'rrai_invalid', 'The copy holds HTML the ReadRankAI Agent cannot save. Nothing was saved.', array( 'status' => 400 ) );
		}
		$postarr = array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => $title,
			'post_content' => $content,
			'post_author'  => RRAI_Connect_Rest::default_author(),
			'meta_input'   => self::look_meta( $post ),
		);
		if ( $earlier ) {
			$postarr['ID'] = (int) $earlier->ID;
			unset( $postarr['post_author'] );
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
		$saved = $earlier ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'rrai_save_failed', $saved->get_error_message(), array( 'status' => 500 ) );
		}
		update_post_meta( $saved, RRAI_Connect_Rest::REF_META, $ref );
		RRAI_Connect_Owned::add( $saved, $ref );
		self::mark_saved( $saved, (int) $post->ID );
		RRAI_Connect_Pages::write_seo( $saved, isset( $p['seo'] ) && is_array( $p['seo'] ) ? $p['seo'] : array() );
		$out             = RRAI_Connect_Pages::page_reply( get_post( $saved ) );
		$out['reused']   = false;
		$out['updated']  = (bool) $earlier;
		$out['template'] = (int) $post->ID;
		$out['ready']    = ! $done['flagged'];
		$out['flagged']  = $done['flagged'];
		$out['logos']    = $done['logos'];
		$out['shared']   = $a['shared'];
		$out['tables']   = count( $tables );

		$out['shortcodes_removed'] = self::$codes_removed;
		return $out;
	}

	/**
	 * Whether /pages/clone may rewrite an earlier copy (update true): it is still a draft ReadRankAI made, of the same
	 * template, and nobody changed it since ReadRankAI saved it (its title and content, or Elementor data, as saved).
	 *
	 * @param WP_Post $earlier  The copy made before with this client_ref.
	 * @param int     $template Template id asked for.
	 * @return true|WP_Error
	 */
	private static function can_update( $earlier, $template ) {
		if ( 'draft' !== $earlier->post_status ) {
			return new WP_Error( 'rrai_not_draft', 'This page is no longer a draft, so ReadRankAI does not change it.', array( 'status' => 409 ) );
		}
		if ( ! RRAI_Connect_Pages::is_ours( $earlier ) || ! current_user_can( 'edit_post', $earlier->ID ) ) {
			return new WP_Error( 'rrai_forbidden', 'ReadRankAI updates only the drafts it made.', array( 'status' => 403 ) );
		}
		if ( (int) get_post_meta( $earlier->ID, self::TEMPLATE_META, true ) !== $template ) {
			return new WP_Error( 'rrai_other_template', 'This draft was made from another template; a draft in a new design needs a new client_ref.', array( 'status' => 409 ) );
		}
		if ( ! hash_equals( (string) get_post_meta( $earlier->ID, self::SUM_META, true ), self::sum( $earlier->ID ) ) ) {
			return new WP_Error( 'rrai_edited', 'This draft was changed in WordPress since ReadRankAI saved it, so it was not overwritten.', array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * Records a copy as ReadRankAI saved it: its template and the sum of what it holds (see can_update).
	 *
	 * @param int $id       Copy.
	 * @param int $template Template id.
	 */
	public static function mark_saved( $id, $template ) {
		clean_post_cache( $id );
		update_post_meta( $id, self::TEMPLATE_META, (int) $template );
		update_post_meta( $id, self::SUM_META, self::sum( $id ) );
	}

	/**
	 * The sum of a copy's title and content (Elementor: its Elementor data), to see whether anyone changed it.
	 *
	 * @param int $id Copy.
	 * @return string
	 */
	private static function sum( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return '';
		}
		$body = 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ? (string) get_post_meta( $id, '_elementor_data', true ) : $post->post_content;
		return hash( 'sha256', $post->post_title . "\0" . $body );
	}

	/**
	 * The template: a published page or saved pattern, without a password, the agent may read.
	 *
	 * @param int $id Post id.
	 * @return WP_Post|WP_Error
	 */
	private static function template( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'wp_block' ), true ) || 'publish' !== $post->post_status || '' !== $post->post_password || ! current_user_can( 'read_post', $id ) ) {
			return new WP_Error( 'rrai_unavailable', 'This page is not available as a template.', array( 'status' => 404 ) );
		}
		return $post;
	}

	/**
	 * The answer for a template that is not clone-ready.
	 *
	 * @param array $a Analysis.
	 * @return WP_Error
	 */
	private static function not_ready( $a ) {
		return new WP_Error(
			'rrai_not_clone_ready',
			'This template is not clone-ready: ' . implode( '; ', $a['reasons'] ) . '.',
			array(
				'status'  => 409,
				'reasons' => $a['reasons'],
			)
		);
	}

	/**
	 * Reads a template: its blocks with own synced patterns copied in, what it shares, why it is not clone-ready (empty
	 * when it is), its sections, words and repeatable parts.
	 *
	 * @param WP_Post $post Template.
	 * @return array
	 */
	public static function analyze( $post ) {
		$a = array(
			'reasons'    => array(),
			'shared'     => array(),
			'blocks'     => array(),
			'sections'   => 0,
			'words'      => 0,
			'repeatable' => array(),
		);
		$builder = RRAI_Connect_Pages::builder( $post );
		if ( 'elementor' === $builder ) {
			return RRAI_Connect_Clone_Elementor::analyze( $post );
		}
		if ( 'classic' === $builder || ! has_blocks( $post->post_content ) ) {
			$a['reasons'][] = 'classic editor content, not blocks';
			return $a;
		}
		$reasons = array();
		$shared  = array();
		$seen    = array( (int) $post->ID => true );
		$blocks  = self::resolve( parse_blocks( $post->post_content ), (int) $post->ID, 0, $seen, $reasons, $shared );
		$content = implode( "\n\n", array_map( 'serialize_block', $blocks ) );
		$empty   = (object) array(
			'post_title'   => '',
			'post_content' => '',
			'post_excerpt' => '',
		);
		if ( '' !== RRAI_Connect_Rest::kses_blocked( $empty, array( 'post_content' => $content ) ) ) {
			$reasons['kses'] = 'HTML the ReadRankAI Agent cannot save (WordPress would remove it)';
		}
		$slots = array();
		$rep   = array();
		$bad   = self::walk( $blocks, '', $slots, $rep );
		foreach ( $bad as $why ) {
			$reasons[ $why ] = $why;
		}
		if ( ! $slots && ! $reasons ) {
			$reasons['empty'] = 'no words to replace';
		}
		$words = 0;
		foreach ( $slots as $slot ) {
			if ( isset( $slot['text'] ) ) {
				$words += count( preg_split( '/\s+/u', trim( $slot['text'] ), -1, PREG_SPLIT_NO_EMPTY ) );
			}
		}
		$a['reasons']    = array_values( $reasons );
		$a['shared']     = array_values( $shared );
		$a['blocks']     = $blocks;
		$a['sections']   = count( $blocks );
		$a['words']      = $words;
		$a['repeatable'] = $rep;
		return $a;
	}

	/**
	 * The template's blocks as the clone copies them: whitespace between blocks dropped, synced patterns used only on
	 * the template copied in, shared parts kept as references (and listed), anything the clone does not understand
	 * named in $reasons.
	 *
	 * @param array $blocks   Parsed blocks.
	 * @param int   $template Template id.
	 * @param int   $depth    Pattern depth.
	 * @param array $seen     Patterns being read (a pattern inside itself cannot be told).
	 * @param array $reasons  Why it is not clone-ready.
	 * @param array $shared   Shared parts kept as references.
	 * @return array
	 */
	private static function resolve( $blocks, $template, $depth, &$seen, &$reasons, &$shared ) {
		$out = array();
		foreach ( $blocks as $block ) {
			$name = $block['blockName'];
			if ( null === $name ) {
				if ( '' !== trim( (string) $block['innerHTML'] ) ) {
					$reasons['freeform'] = 'content outside blocks (classic content)';
				}
				continue;
			}
			if ( 'core/block' === $name ) {
				$ref = isset( $block['attrs']['ref'] ) ? (int) $block['attrs']['ref'] : 0;
				$pat = $ref > 0 ? get_post( $ref ) : null;
				if ( ! $pat || 'wp_block' !== $pat->post_type || 'publish' !== $pat->post_status || isset( $seen[ $ref ] ) || $depth >= self::MAX_DEPTH ) {
					$reasons[ 'pattern' . $ref ] = 'a synced pattern (' . $ref . ') that cannot be read, so it cannot be told whether it is shared';
					continue;
				}
				$uses = self::pattern_uses( $ref );
				if ( null === $uses ) {
					$reasons[ 'pattern' . $ref ] = 'a synced pattern ("' . wp_specialchars_decode( $pat->post_title, ENT_QUOTES ) . '") whose uses could not all be counted, so it cannot be told whether it is shared';
					continue;
				}
				if ( $uses >= 2 ) {
					$shared[ 'block' . $ref ] = array(
						'kind'  => 'synced_pattern',
						'id'    => $ref,
						'title' => wp_specialchars_decode( $pat->post_title, ENT_QUOTES ),
						'uses'  => $uses,
					);
					$out[] = $block;
					continue;
				}
				// Used only here: part of this page's content, copied in so its words are replaced.
				$seen[ $ref ] = true;
				foreach ( self::resolve( parse_blocks( $pat->post_content ), $template, $depth + 1, $seen, $reasons, $shared ) as $inner ) {
					$out[] = $inner;
				}
				unset( $seen[ $ref ] );
				continue;
			}
			if ( isset( self::SHARED[ $name ] ) ) {
				$key            = $name . wp_json_encode( $block['attrs'] );
				$shared[ $key ] = array(
					'kind'  => self::SHARED[ $name ],
					'id'    => isset( $block['attrs']['ref'] ) ? (int) $block['attrs']['ref'] : null,
					'slug'  => isset( $block['attrs']['slug'] ) ? (string) $block['attrs']['slug'] : '',
					'title' => isset( $block['attrs']['slug'] ) ? (string) $block['attrs']['slug'] : $name,
					'uses'  => null,
				);
				$out[] = $block;
				continue;
			}
			$form = self::form_kind( $block );
			if ( null !== $form ) {
				$uses = self::component_uses( $block, $template, $seen );
				if ( null === $uses ) {
					$reasons[ 'form' . md5( serialize_block( $block ) ) ] = 'a ' . $form . ' whose uses could not all be counted, so it cannot be told whether it is shared';
					continue;
				}
				if ( $uses >= 2 ) {
					$shared[ 'form' . md5( serialize_block( $block ) ) ] = array(
						'kind'  => $form,
						'id'    => null,
						'block' => $name,
						'title' => self::form_title( $block ),
						'uses'  => $uses,
					);
					$block['rrai_shared'] = true; // Kept as it is: no slots, no repeats inside (serialize_block ignores the key).
					$out[]                = $block;
					continue;
				}
				// Used only here: not clone-ready, with the reason below.
			}
			if ( 0 !== strpos( $name, 'core/' ) ) {
				$ns                     = strtok( $name, '/' );
				$reasons[ 'ns' . $ns ] = 'a block of ' . ( isset( self::VENDORS[ $ns ] ) ? self::VENDORS[ $ns ] : 'another plugin' ) . ' (' . $name . ')';
				continue;
			}
			if ( 'core/table' === $name ) {
				$grid = self::table_grid( $block );
				if ( is_string( $grid ) ) {
					$reasons[ 'table:' . $grid ] = $grid;
					continue;
				}
			} elseif ( ! in_array( $name, self::TEXT_BLOCKS, true ) && ! in_array( $name, self::CONTAINERS, true ) && ! in_array( $name, self::PLAIN, true ) ) {
				$labels           = array(
					'core/html'      => 'an HTML block',
					'core/shortcode' => 'a shortcode block',
					'core/embed'     => 'an embed',
					'core/form'      => 'a form',
					'core/gallery'   => 'a gallery',
					'core/freeform'  => 'classic content',
				);
				$reasons[ $name ] = ( isset( $labels[ $name ] ) ? $labels[ $name ] : 'a block the clone does not copy (' . $name . ')' ) . ' (not cloned in 1.4)';
				continue;
			}
			$html = (string) $block['innerHTML'];
			if ( '' !== $html && ! empty( $GLOBALS['shortcode_tags'] ) && preg_match( '/' . get_shortcode_regex() . '/', $html ) ) {
				$reasons['shortcode'] = 'a shortcode in the text';
			}
			if ( preg_match( '/<(form|input|textarea|select|iframe|script|object|embed|video|audio)\b/i', $html ) ) {
				$reasons['embedded'] = 'a form, video or embedded content';
			}
			if ( 'core/cover' === $name && isset( $block['attrs']['backgroundType'] ) && 'image' !== $block['attrs']['backgroundType'] ) {
				$reasons['covervideo'] = 'a cover with a video background';
			}
			if ( 'core/media-text' === $name && isset( $block['attrs']['mediaType'] ) && 'image' !== $block['attrs']['mediaType'] ) {
				$reasons['mtvideo'] = 'a media and text block with a video';
			}
			$block['innerBlocks'] = self::resolve( $block['innerBlocks'], $template, $depth, $seen, $reasons, $shared );
			$out[]                = $block;
		}
		return $out;
	}

	/**
	 * How many published items (pages, posts, templates, template parts, other patterns) and block widgets use a synced
	 * pattern, or null when more were found than were read (then it cannot be told).
	 *
	 * @param int $ref Pattern id.
	 * @return int|null
	 */
	private static function pattern_uses( $ref ) {
		$types   = array_values( array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), array( 'page', 'post', 'wp_block', 'wp_template', 'wp_template_part' ) ) ) );
		$q       = new WP_Query(
			array(
				'post_type'           => $types,
				'post_status'         => 'publish',
				's'                   => '"ref":' . (int) $ref,
				'sentence'            => true,
				'search_columns'      => array( 'post_content' ),
				'posts_per_page'      => self::USES_SCAN,
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
			)
		);
		$pattern = '/<!--\s+wp:block\s+\{[^}]*"ref":' . (int) $ref . '(?![0-9])/';
		$uses    = 0;
		foreach ( $q->posts as $p ) {
			if ( preg_match( $pattern, $p->post_content ) ) {
				++$uses;
			}
		}
		if ( (int) $q->found_posts > count( $q->posts ) && $uses < 2 ) {
			return null;
		}
		$widgets = get_option( 'widget_block', array() );
		foreach ( is_array( $widgets ) ? $widgets : array() as $w ) {
			if ( is_array( $w ) && isset( $w['content'] ) && preg_match( $pattern, (string) $w['content'] ) ) {
				++$uses;
			}
		}
		return $uses;
	}

	/**
	 * Whether a block is a form or a shortcode: 'form', 'shortcode', or null. A paragraph counts as a shortcode only when
	 * its whole text is one shortcode the site runs; an HTML block counts only when it holds a form.
	 *
	 * @param array $block Block.
	 * @return string|null
	 */
	private static function form_kind( $block ) {
		$name = $block['blockName'];
		if ( 'core/paragraph' === $name ) {
			$text = trim( wp_strip_all_tags( (string) $block['innerHTML'] ) );
			return '' !== $text && ! empty( $GLOBALS['shortcode_tags'] ) && preg_match( '/^' . get_shortcode_regex() . '$/s', $text ) ? 'shortcode' : null;
		}
		if ( ! in_array( $name, self::FORMS, true ) ) {
			return null;
		}
		if ( 'core/html' === $name ) {
			return preg_match( '/<form\b/i', (string) $block['innerHTML'] ) ? 'form' : null;
		}
		return 'core/shortcode' === $name ? 'shortcode' : 'form';
	}

	/**
	 * A form's or shortcode's name for the answer: the shortcode as written (at most 80 characters), or the block's name
	 * with its form id.
	 *
	 * @param array $block Block.
	 * @return string
	 */
	private static function form_title( $block ) {
		$text = trim( wp_strip_all_tags( (string) $block['innerHTML'] ) );
		if ( 'core/shortcode' === $block['blockName'] || 'core/paragraph' === $block['blockName'] ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 80 ) : substr( $text, 0, 80 );
		}
		foreach ( array( 'formId', 'id', 'form_id', 'formID' ) as $k ) {
			if ( isset( $block['attrs'][ $k ] ) && is_scalar( $block['attrs'][ $k ] ) ) {
				return $block['blockName'] . ' #' . $block['attrs'][ $k ];
			}
		}
		return $block['blockName'];
	}

	/**
	 * How many published items (the template counted when it is a page) hold the same block, identical in name,
	 * settings and content; or null when more items were found than were read (then it cannot be told).
	 *
	 * @param array $block    Block.
	 * @param int   $template Template id.
	 * @param array $seen     Template and the patterns being read (not counted again).
	 * @return int|null
	 */
	private static function component_uses( $block, $template, $seen ) {
		$whole = serialize_block( $block );
		// What to search for: the longest line of its content, or (a block without content) its opening comment.
		$lines = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $block['innerHTML'] ) ), 'strlen' );
		usort(
			$lines,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$key = $lines ? (string) reset( $lines ) : 'wp:' . strip_core_block_namespace( $block['blockName'] ) . ( $block['attrs'] ? ' ' . serialize_block_attributes( $block['attrs'] ) : '' );
		$key = ltrim( function_exists( 'mb_substr' ) ? mb_substr( $key, 0, 200 ) : substr( $key, 0, 200 ), '-' );
		if ( '' === trim( $key ) ) {
			return null;
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$q     = new WP_Query(
			array(
				'post_type'           => $types,
				'post_status'         => 'publish',
				's'                   => $key,
				'sentence'            => true,
				'search_columns'      => array( 'post_content' ),
				'posts_per_page'      => self::USES_SCAN,
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
			)
		);
		$uses  = 'wp_block' === get_post_type( $template ) ? 0 : 1;
		foreach ( $q->posts as $p ) {
			if ( (int) $p->ID !== (int) $template && ! isset( $seen[ (int) $p->ID ] ) && self::holds( parse_blocks( $p->post_content ), $whole ) ) {
				++$uses;
			}
		}
		if ( (int) $q->found_posts > count( $q->posts ) && $uses < 2 ) {
			return null;
		}
		return $uses;
	}

	/**
	 * Whether blocks (at any depth) hold a block that serializes exactly as $whole.
	 *
	 * @param array  $blocks Blocks.
	 * @param string $whole  Serialized block.
	 * @return bool
	 */
	private static function holds( $blocks, $whole ) {
		foreach ( $blocks as $b ) {
			if ( null !== $b['blockName'] && serialize_block( $b ) === $whole ) {
				return true;
			}
			if ( ! empty( $b['innerBlocks'] ) && self::holds( $b['innerBlocks'], $whole ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Walks blocks: collects the slots (path => slot) and the repeatable parts, and returns why a block's markup could
	 * not be read (empty when every slot could).
	 *
	 * @param array  $blocks Blocks.
	 * @param string $prefix Path of the parent ('' at the top).
	 * @param array  $slots  Slots found.
	 * @param array  $rep    Repeatable parts found.
	 * @return array
	 */
	private static function walk( $blocks, $prefix, &$slots, &$rep ) {
		$bad = array();
		foreach ( array_values( $blocks ) as $i => $block ) {
			$path = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$name = $block['blockName'];
			if ( ! empty( $block['rrai_shared'] ) ) {
				continue; // A shared form or shortcode: kept as it is.
			}
			if ( in_array( $name, array( 'core/heading', 'core/paragraph', 'core/list-item' ), true ) ) {
				$t = self::text_of( $block, '' );
				if ( null === $t ) {
					$bad[] = 'markup the clone cannot read in ' . $name;
				} elseif ( '' !== self::plain( $t ) ) {
					$slots[ $path ] = array(
						'path'   => $path,
						'kind'   => 'text',
						'block'  => $name,
						'tag'    => 'core/heading' === $name ? 'h' . ( isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2 ) : ( 'core/list-item' === $name ? 'li' : 'p' ),
						'text'   => self::plain( $t ),
						'length' => self::len( self::plain( $t ) ),
					);
				}
			} elseif ( 'core/button' === $name ) {
				$t = self::text_of( $block, '' );
				if ( null === $t ) {
					$bad[] = 'markup the clone cannot read in core/button';
				} else {
					$url            = self::attr_of( $block, 0, array( 'a', 'button' ), 'href' );
					$slots[ $path ] = array(
						'path'   => $path,
						'kind'   => 'button',
						'block'  => $name,
						'text'   => self::plain( $t ),
						'length' => self::len( self::plain( $t ) ),
						'url'    => null === $url ? '' : $url,
					);
				}
			} elseif ( 'core/table' === $name ) {
				$grid = self::table_grid( $block );
				if ( is_array( $grid ) ) {
					$slots[ $path ] = self::table_slot( $path, $grid );
				} else {
					$bad[] = 'markup the clone cannot read in core/table';
				}
			} elseif ( in_array( $name, array( 'core/image', 'core/cover', 'core/media-text' ), true ) ) {
				$src = self::attr_of( $block, 0, array( 'img' ), 'src' );
				if ( null !== $src ) {
					$logo           = 'core/image' === $name && self::is_logo( $block );
					$slots[ $path ] = array(
						'path'  => $path,
						'kind'  => $logo ? 'logo' : 'image',
						'block' => $name,
						'image' => array(
							'id'  => self::image_id( $block ),
							'url' => $src,
							'alt' => (string) self::attr_of( $block, 0, array( 'img' ), 'alt' ),
						),
					);
				} elseif ( 'core/media-text' === $name || ( 'core/image' === $name ) ) {
					$bad[] = 'an image the clone cannot read in ' . $name;
				}
				if ( 'core/image' === $name ) {
					$c = self::text_of( $block, 'caption' );
					if ( null !== $c && '' !== self::plain( $c ) ) {
						$slots[ $path . ':caption' ] = array(
							'path'   => $path . ':caption',
							'kind'   => 'text',
							'block'  => $name,
							'tag'    => 'figcaption',
							'text'   => self::plain( $c ),
							'length' => self::len( self::plain( $c ) ),
						);
					}
				}
			}
			foreach ( array( 'core/quote' => 'cite', 'core/details' => 'summary' ) as $bn => $sub ) {
				if ( $bn === $name ) {
					$c = self::text_of( $block, $sub );
					if ( null !== $c && '' !== self::plain( $c ) ) {
						$slots[ $path . ':' . $sub ] = array(
							'path'   => $path . ':' . $sub,
							'kind'   => 'text',
							'block'  => $name,
							'tag'    => $sub,
							'text'   => self::plain( $c ),
							'length' => self::len( self::plain( $c ) ),
						);
					}
				}
			}
			if ( $block['innerBlocks'] ) {
				$n    = count( $block['innerBlocks'] );
				$same = count( array_unique( array_map( array( __CLASS__, 'shape' ), $block['innerBlocks'] ) ) ) === 1;
				$min  = in_array( $name, array( 'core/list', 'core/buttons' ), true ) ? 1 : 2;
				if ( $n >= $min && $same && self::gaps_blank( $block ) ) {
					$rep[ $path ] = array(
						'path'  => $path,
						'block' => $name,
						'count' => $n,
						'max'   => self::MAX_REPEAT,
					);
				}
				$bad = array_merge( $bad, self::walk( $block['innerBlocks'], $path, $slots, $rep ) );
			}
		}
		return array_unique( $bad );
	}

	/**
	 * A block's shape: its name and its children's shapes (words and attributes do not count).
	 *
	 * @param array $block Block.
	 * @return string
	 */
	public static function shape( $block ) {
		$kind = 'core/image' === $block['blockName'] && self::is_logo( $block ) ? '#logo' : '';
		return $block['blockName'] . $kind . '(' . implode( ',', array_map( array( __CLASS__, 'shape' ), $block['innerBlocks'] ) ) . ')';
	}

	/**
	 * Whether the markup between a block's children is only whitespace (so children can be repeated or left out).
	 *
	 * @param array $block Block.
	 * @return bool
	 */
	private static function gaps_blank( $block ) {
		$nulls = array_keys( $block['innerContent'], null, true );
		if ( count( $nulls ) < 2 ) {
			return true;
		}
		for ( $k = $nulls[0] + 1; $k < end( $nulls ); $k++ ) {
			if ( null !== $block['innerContent'][ $k ] && '' !== trim( $block['innerContent'][ $k ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The regular expression for a block's text, and which innerContent chunk holds it: [chunk index, pattern], or
	 * null. The pattern's groups: 1 before the text, the named group "t" the text, the last group after it.
	 *
	 * @param array  $block Block.
	 * @param string $sub   '' for the block's own text, or caption, cite, summary.
	 * @return array|null
	 */
	private static function text_rule( $block, $sub ) {
		$name = $block['blockName'];
		$last = count( $block['innerContent'] ) - 1;
		if ( '' === $sub && in_array( $name, array( 'core/heading', 'core/paragraph' ), true ) && 0 === $last ) {
			return array( 0, '/^(\s*<(?:p|h[1-6])\b[^>]*>)(?P<t>.*)(<\/(?:p|h[1-6])>\s*)$/s' );
		}
		if ( '' === $sub && 'core/list-item' === $name ) {
			return array( 0, '/^(\s*<li\b[^>]*>)(?P<t>.*?)(<\/li>\s*|\s*)$/s' );
		}
		if ( '' === $sub && 'core/button' === $name && 0 === $last ) {
			return array( 0, '/^(.*?<(?:a|button)\b[^>]*>)(?P<t>.*)(<\/(?:a|button)>.*)$/s' );
		}
		if ( 'caption' === $sub && 'core/image' === $name && 0 === $last ) {
			return array( 0, '/^(.*<figcaption\b[^>]*>)(?P<t>.*)(<\/figcaption>.*)$/s' );
		}
		if ( 'cite' === $sub && 'core/quote' === $name ) {
			return array( $last, '/^(.*<cite\b[^>]*>)(?P<t>.*)(<\/cite>.*)$/s' );
		}
		if ( 'summary' === $sub && 'core/details' === $name ) {
			return array( 0, '/^(.*?<summary\b[^>]*>)(?P<t>.*?)(<\/summary>.*)$/s' );
		}
		return null;
	}

	/**
	 * A block's text (its HTML), or null when its markup cannot be read.
	 *
	 * @param array  $block Block.
	 * @param string $sub   Which text.
	 * @return string|null
	 */
	private static function text_of( $block, $sub ) {
		$rule = self::text_rule( $block, $sub );
		if ( ! $rule || ! is_string( $block['innerContent'][ $rule[0] ] ) || ! preg_match( $rule[1], $block['innerContent'][ $rule[0] ], $m ) ) {
			return null;
		}
		return $m['t'];
	}

	/**
	 * Replaces a block's text (HTML already safe).
	 *
	 * @param array  $block Block.
	 * @param string $sub   Which text.
	 * @param string $html  New text.
	 * @return bool
	 */
	private static function set_text( &$block, $sub, $html ) {
		$rule = self::text_rule( $block, $sub );
		if ( ! $rule || ! is_string( $block['innerContent'][ $rule[0] ] ) || ! preg_match( $rule[1], $block['innerContent'][ $rule[0] ], $m, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		$chunk                                = $block['innerContent'][ $rule[0] ];
		$block['innerContent'][ $rule[0] ] = substr( $chunk, 0, $m['t'][1] ) . $html . substr( $chunk, $m['t'][1] + strlen( $m['t'][0] ) );
		self::sync_html( $block );
		return true;
	}

	/**
	 * innerHTML again from innerContent.
	 *
	 * @param array $block Block.
	 */
	private static function sync_html( &$block ) {
		$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
	}

	/**
	 * An attribute of the first matching tag in one innerContent chunk, or null.
	 *
	 * @param array  $block Block.
	 * @param int    $k     Chunk.
	 * @param array  $tags  Tag names.
	 * @param string $attr  Attribute.
	 * @return string|null
	 */
	private static function attr_of( $block, $k, $tags, $attr ) {
		if ( ! isset( $block['innerContent'][ $k ] ) || ! is_string( $block['innerContent'][ $k ] ) ) {
			return null;
		}
		$t = new WP_HTML_Tag_Processor( $block['innerContent'][ $k ] );
		while ( $t->next_tag() ) {
			if ( in_array( strtolower( $t->get_tag() ), $tags, true ) ) {
				$v = $t->get_attribute( $attr );
				return is_string( $v ) ? $v : null;
			}
		}
		return null;
	}

	/**
	 * The library id of a block's image, or 0.
	 *
	 * @param array $block Block.
	 * @return int
	 */
	private static function image_id( $block ) {
		$a = $block['attrs'];
		return (int) ( 'core/media-text' === $block['blockName'] ? ( isset( $a['mediaId'] ) ? $a['mediaId'] : 0 ) : ( isset( $a['id'] ) ? $a['id'] : 0 ) );
	}

	/**
	 * Whether an image block is a logo or an icon: marked as one (its class, alt text or library title says logo or
	 * icon) or shown at 96 pixels or less.
	 *
	 * @param array $block Image block.
	 * @return bool
	 */
	private static function is_logo( $block ) {
		$a     = $block['attrs'];
		$id    = self::image_id( $block );
		$marks = ( isset( $a['className'] ) ? $a['className'] : '' ) . ' ' . (string) self::attr_of( $block, 0, array( 'img' ), 'alt' ) . ' ' . (string) self::attr_of( $block, 0, array( 'img' ), 'class' ) . ' ' . ( $id > 0 ? get_the_title( $id ) : '' );
		if ( preg_match( '/(^|[^a-z])(logo|icon)s?([^a-z]|$)/i', $marks ) ) {
			return true;
		}
		$w = isset( $a['width'] ) ? (int) $a['width'] : 0;
		$h = isset( $a['height'] ) ? (int) $a['height'] : 0;
		if ( ! $w && $id > 0 ) {
			$meta = wp_get_attachment_metadata( $id );
			$w    = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0;
			$h    = is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		}
		return $w > 0 && $w <= 96 && ( $h <= 96 );
	}

	/**
	 * Visible text of some HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( $html ) {
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Length in characters.
	 *
	 * @param string $s Text.
	 * @return int
	 */
	public static function len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	/**
	 * Applies repeat counts (paths in the template) to a copy of its blocks: child i of a repeated part is a copy of the
	 * template's child i modulo their number.
	 *
	 * @param array $blocks     Blocks.
	 * @param mixed $repeats    path => count.
	 * @param array $repeatable The template's repeatable parts.
	 * @return array|WP_Error
	 */
	private static function repeat( $blocks, $repeats, $repeatable ) {
		if ( ! is_array( $repeats ) ) {
			return new WP_Error( 'rrai_invalid', 'repeats must be an object of path => count.', array( 'status' => 400 ) );
		}
		foreach ( $repeats as $path => $count ) {
			if ( ! isset( $repeatable[ (string) $path ] ) || ! is_int( $count ) || $count < 1 || $count > self::MAX_REPEAT ) {
				return new WP_Error( 'rrai_invalid', 'Cannot repeat ' . $path . ' ' . wp_json_encode( $count ) . ' times: only a repeatable part, 1 to ' . self::MAX_REPEAT . ' times.', array( 'status' => 400 ) );
			}
		}
		$out = array();
		foreach ( array_values( $blocks ) as $i => $block ) {
			$out[] = self::repeat_child( $block, (string) $i, $repeats );
		}
		return $out;
	}

	/**
	 * A block with the repeats inside it applied (its path is its template path; a repeated child keeps its own
	 * template path, so repeats inside it apply to every copy).
	 *
	 * @param array  $block   Block.
	 * @param string $path    Template path.
	 * @param array  $repeats path => count.
	 * @return array
	 */
	private static function repeat_child( $block, $path, $repeats ) {
		$kids = array();
		foreach ( array_values( $block['innerBlocks'] ) as $j => $child ) {
			$kids[] = array( $path . '.' . $j, $child );
		}
		if ( isset( $repeats[ $path ] ) && $kids ) {
			$n    = count( $kids );
			$take = array();
			for ( $k = 0; $k < $repeats[ $path ]; $k++ ) {
				$take[] = $kids[ $k % $n ];
			}
			$kids = $take;
		}
		$new = array();
		foreach ( $kids as $kid ) {
			$new[] = self::repeat_child( $kid[1], $kid[0], $repeats );
		}
		return self::with_children( $block, $new );
	}

	/**
	 * A container with a new list of children: the markup before the first child and after the last stays, the gap
	 * between children is the template's first gap.
	 *
	 * @param array $block    Block.
	 * @param array $children New children.
	 * @return array
	 */
	private static function with_children( $block, $children ) {
		$nulls = array_keys( $block['innerContent'], null, true );
		if ( ! $nulls || count( $nulls ) === count( $children ) ) {
			$block['innerBlocks'] = array_values( $children ); // Same number: the markup around them stays as it is.
			return $block;
		}
		$first = $nulls[0];
		$last  = end( $nulls );
		$open  = array_slice( $block['innerContent'], 0, $first );
		$close = array_slice( $block['innerContent'], $last + 1 );
		$gap   = count( $nulls ) >= 2 ? implode( '', array_filter( array_slice( $block['innerContent'], $first + 1, $nulls[1] - $first - 1 ), 'is_string' ) ) : "\n\n";
		$mid   = array();
		foreach ( array_values( $children ) as $k => $unused ) {
			if ( $k > 0 ) {
				$mid[] = $gap;
			}
			$mid[] = null;
		}
		$block['innerContent'] = array_merge( $open, $mid, $close );
		$block['innerBlocks']  = array_values( $children );
		self::sync_html( $block );
		return $block;
	}

	/**
	 * Fills the copy: every text and button slot gets its new words or is left out (null), every image gets a library
	 * image or is flagged; logos are kept. Paths that are not slots, and slots left unfilled, are refused.
	 *
	 * @param array $blocks Copy of the template (repeats applied).
	 * @param array $fill   path => value.
	 * @param array $tables New tables (new_tables).
	 * @return array|WP_Error blocks, flagged, logos.
	 */
	private static function fill( $blocks, $fill, $tables = array() ) {
		$slots = array();
		$rep   = array();
		self::walk( $blocks, '', $slots, $rep );
		$paths = array();
		self::block_paths( $blocks, '', $paths );
		$unknown = array();
		foreach ( $fill as $path => $value ) {
			$path = (string) $path;
			if ( null === $value ? ! isset( $paths[ $path ] ) : ! isset( $slots[ $path ] ) ) {
				$unknown[] = $path;
			}
		}
		if ( $unknown ) {
			return new WP_Error(
				'rrai_slots_unknown',
				'These paths are not slots of the template: ' . implode( ', ', $unknown ) . '. Nothing was saved.',
				array(
					'status'  => 400,
					'unknown' => $unknown,
				)
			);
		}
		$removed = array();
		foreach ( $fill as $path => $value ) {
			if ( null === $value ) {
				$removed[] = (string) $path;
				$parent    = self::block_at( $blocks, substr( (string) $path, 0, (int) strrpos( '.' . $path, '.' ) - 1 ) );
				if ( $parent && ! self::gaps_blank( $parent ) ) {
					return new WP_Error( 'rrai_invalid', 'The block ' . $path . ' cannot be left out (the markup around it is not only whitespace). Nothing was saved.', array( 'status' => 400 ) );
				}
			}
		}
		$inside  = static function ( $path ) use ( $removed ) {
			$block = explode( ':', $path )[0];
			foreach ( $removed as $r ) {
				if ( $block === $r || 0 === strpos( $block, $r . '.' ) ) {
					return true;
				}
			}
			return false;
		};
		$missing = array();
		$flagged = array();
		$logos   = array();
		$values  = array();
		foreach ( $slots as $path => $slot ) {
			$path = (string) $path; // PHP keeps a path such as "2" as a number.
			if ( $inside( $path ) ) {
				continue;
			}
			if ( 'logo' === $slot['kind'] ) {
				$logos[] = $path;
				continue;
			}
			if ( 'image' === $slot['kind'] ) {
				if ( ! isset( $fill[ $path ] ) ) {
					$flagged[] = $path;
					continue;
				}
				$v = $fill[ $path ];
				$m = is_array( $v ) && isset( $v['id'] ) ? absint( $v['id'] ) : 0;
				if ( $m <= 0 || ! wp_attachment_is_image( $m ) ) {
					return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ' needs an image from the media library (id). Nothing was saved.', array( 'status' => 400 ) );
				}
				$alt = is_array( $v ) && isset( $v['alt'] ) && is_string( $v['alt'] ) ? sanitize_text_field( $v['alt'] ) : (string) get_post_meta( $m, '_wp_attachment_image_alt', true );
				if ( '' === trim( $alt ) ) {
					return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ': the image needs alt text (send alt, or set it in the media library). Nothing was saved.', array( 'status' => 400 ) );
				}
				$values[ $path ] = array(
					'id'  => $m,
					'alt' => $alt,
				);
				continue;
			}
			if ( ! array_key_exists( $path, $fill ) || null === $fill[ $path ] ) {
				$missing[] = $path;
				continue;
			}
			if ( 'table' === $slot['kind'] ) {
				$t = self::table_fill( $slot, $fill[ $path ], $path );
				if ( is_wp_error( $t ) ) {
					return $t;
				}
				$values[ $path ] = array( 'table' => $t );
				continue;
			}
			$v    = $fill[ $path ];
			$text = 'button' === $slot['kind'] && is_array( $v ) ? ( isset( $v['text'] ) ? $v['text'] : null ) : $v;
			if ( is_string( $text ) ) {
				$text = self::no_codes(
					$text,
					array(
						'slot' => $path,
						'part' => self::text_part( $slot['kind'], $slot['tag'] ?? '' ),
					)
				);
			}
			$html = is_string( $text ) ? self::inline( $text, 'button' === $slot['kind'] || in_array( $slot['tag'] ?? '', array( 'summary', 'cite', 'figcaption' ), true ) ) : '';
			if ( '' === self::plain( $html ) ) {
				$missing[] = $path;
				continue;
			}
			$values[ $path ] = array( 'html' => $html );
			if ( 'button' === $slot['kind'] && is_array( $v ) && isset( $v['url'] ) ) {
				$url = esc_url_raw( (string) $v['url'] );
				if ( '' === $url ) {
					return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ': the button address is not a valid address. Nothing was saved.', array( 'status' => 400 ) );
				}
				$values[ $path ]['url'] = $url;
			}
		}
		if ( $missing ) {
			return new WP_Error(
				'rrai_slots_missing',
				'The template\'s words would stay in these slots: ' . implode( ', ', $missing ) . '. Send new words for each, or null to leave the block out. Nothing was saved.',
				array(
					'status'  => 400,
					'missing' => $missing,
				)
			);
		}
		$blocks = self::apply( $blocks, '', $values, $removed, $tables );
		return array(
			'blocks'  => $blocks,
			'flagged' => $flagged,
			'logos'   => $logos,
		);
	}

	/**
	 * The block at a path, or null ('' is the top, which has no parent block).
	 *
	 * @param array  $blocks Blocks.
	 * @param string $path   Path.
	 * @return array|null
	 */
	private static function block_at( $blocks, $path ) {
		if ( '' === $path ) {
			return null;
		}
		$block = null;
		foreach ( explode( '.', $path ) as $i ) {
			$list = null === $block ? $blocks : $block['innerBlocks'];
			if ( ! isset( $list[ (int) $i ] ) ) {
				return null;
			}
			$block = $list[ (int) $i ];
		}
		return $block;
	}

	/**
	 * Every block path of a copy.
	 *
	 * @param array  $blocks Blocks.
	 * @param string $prefix Parent path.
	 * @param array  $paths  Found.
	 */
	private static function block_paths( $blocks, $prefix, &$paths ) {
		foreach ( array_values( $blocks ) as $i => $block ) {
			$path           = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$paths[ $path ] = true;
			self::block_paths( $block['innerBlocks'], $path, $paths );
		}
	}

	/**
	 * Writes the new words and images into the copy and leaves out the removed blocks.
	 *
	 * @param array  $blocks  Blocks.
	 * @param string $prefix  Parent path.
	 * @param array  $values  path => html (and url) or image.
	 * @param array  $removed Paths left out.
	 * @param array  $tables  New tables, placed after their section (top level only).
	 * @return array
	 */
	private static function apply( $blocks, $prefix, $values, $removed, $tables = array() ) {
		$out = array();
		foreach ( array_values( $blocks ) as $i => $block ) {
			$path = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$add  = '' === $prefix ? self::tables_after( $tables, $i ) : array();
			if ( in_array( $path, $removed, true ) ) {
				array_push( $out, ...$add );
				continue;
			}
			if ( isset( $values[ $path ]['table'] ) ) {
				self::set_table( $block, $values[ $path ]['table'] );
			}
			if ( isset( $values[ $path ]['html'] ) ) {
				self::set_text( $block, '', $values[ $path ]['html'] );
				if ( isset( $values[ $path ]['url'] ) ) {
					self::set_attr( $block, 0, array( 'a' ), 'href', $values[ $path ]['url'] );
					if ( isset( $block['attrs']['url'] ) ) {
						$block['attrs']['url'] = $values[ $path ]['url'];
					}
				}
			}
			if ( isset( $values[ $path ]['id'] ) ) {
				self::set_image( $block, $values[ $path ]['id'], $values[ $path ]['alt'] );
			}
			foreach ( array( 'caption', 'cite', 'summary' ) as $sub ) {
				if ( isset( $values[ $path . ':' . $sub ]['html'] ) ) {
					self::set_text( $block, $sub, $values[ $path . ':' . $sub ]['html'] );
				}
			}
			if ( $block['innerBlocks'] ) {
				$block = self::with_children( $block, self::apply( $block['innerBlocks'], $path, $values, $removed ) );
			}
			$out[] = $block;
			array_push( $out, ...$add );
		}
		return $out;
	}

	/**
	 * Sets an attribute on the first matching tag of one innerContent chunk.
	 *
	 * @param array  $block Block.
	 * @param int    $k     Chunk.
	 * @param array  $tags  Tag names.
	 * @param string $attr  Attribute.
	 * @param string $value Value.
	 */
	private static function set_attr( &$block, $k, $tags, $attr, $value ) {
		if ( ! isset( $block['innerContent'][ $k ] ) || ! is_string( $block['innerContent'][ $k ] ) ) {
			return;
		}
		$t = new WP_HTML_Tag_Processor( $block['innerContent'][ $k ] );
		while ( $t->next_tag() ) {
			if ( in_array( strtolower( $t->get_tag() ), $tags, true ) ) {
				$t->set_attribute( $attr, $value );
				break;
			}
		}
		$block['innerContent'][ $k ] = $t->get_updated_html();
		self::sync_html( $block );
	}

	/**
	 * Puts a library image into an image, cover or media and text block: the block's attributes and its img tag change
	 * together (id, address, alt and the wp-image class), so the editor reads the block as valid.
	 *
	 * @param array  $block Block.
	 * @param int    $id    Attachment id.
	 * @param string $alt   Alt text.
	 */
	private static function set_image( &$block, $id, $alt ) {
		$name = $block['blockName'];
		$a    = $block['attrs'];
		$size = 'core/media-text' === $name ? ( isset( $a['mediaSizeSlug'] ) ? $a['mediaSizeSlug'] : 'full' ) : ( isset( $a['sizeSlug'] ) ? $a['sizeSlug'] : 'full' );
		$url  = 'core/cover' === $name ? (string) wp_get_attachment_url( $id ) : (string) wp_get_attachment_image_url( $id, $size );
		if ( '' === $url ) {
			$url = (string) wp_get_attachment_url( $id );
		}
		$t = new WP_HTML_Tag_Processor( $block['innerContent'][0] );
		while ( $t->next_tag() ) {
			$tag = strtolower( $t->get_tag() );
			if ( 'a' === $tag && 'core/image' === $name ) {
				$dest = isset( $a['linkDestination'] ) ? $a['linkDestination'] : '';
				if ( 'media' === $dest ) {
					$t->set_attribute( 'href', (string) wp_get_attachment_url( $id ) );
				} elseif ( 'attachment' === $dest ) {
					$t->set_attribute( 'href', (string) get_attachment_link( $id ) );
				}
				continue;
			}
			if ( 'img' !== $tag ) {
				continue;
			}
			$t->set_attribute( 'src', $url );
			$t->set_attribute( 'alt', $alt );
			$t->remove_attribute( 'srcset' );
			$t->remove_attribute( 'sizes' );
			$class = (string) $t->get_attribute( 'class' );
			if ( preg_match( '/\bwp-image-\d+\b/', $class ) ) {
				$t->set_attribute( 'class', preg_replace( '/\bwp-image-\d+\b/', 'wp-image-' . $id, $class ) );
			} else {
				$t->add_class( 'wp-image-' . $id );
			}
			break;
		}
		$block['innerContent'][0] = $t->get_updated_html();
		if ( 'core/media-text' === $name ) {
			$block['attrs']['mediaId'] = $id;
			if ( isset( $a['mediaLink'] ) ) {
				$block['attrs']['mediaLink'] = (string) get_attachment_link( $id );
			}
		} else {
			$block['attrs']['id'] = $id;
		}
		if ( 'core/cover' === $name ) {
			$block['attrs']['url'] = $url;
		}
		foreach ( array( 'url', 'alt' ) as $key ) {
			if ( 'core/cover' !== $name && isset( $a[ $key ] ) ) {
				$block['attrs'][ $key ] = 'url' === $key ? $url : $alt;
			}
		}
		if ( 'core/cover' === $name && isset( $a['alt'] ) ) {
			$block['attrs']['alt'] = $alt;
		}
		self::sync_html( $block );
	}

	/**
	 * A template's table as the copy reads it (1.4.0, decided 2026-12-20): the figure and table tags with their
	 * attributes, each section's rows and cells (each cell's own tag and attributes, so every column keeps its alignment),
	 * and the caption. Anything else in the table is a reason (a string): merged cells, an image in a cell, rows of
	 * different lengths, more than MAX_TABLE_COLS columns, or markup the copy does not read.
	 *
	 * @param array $block A core/table block.
	 * @return array|string
	 */
	private static function table_grid( $block ) {
		$unread = 'a table the copy cannot read';
		if ( $block['innerBlocks'] || 1 !== count( $block['innerContent'] ) || ! is_string( $block['innerContent'][0] ) ) {
			return $unread;
		}
		if ( ! preg_match( '/^(\s*)(<figure\b[^>]*>)(.*)<\/figure>(\s*)$/is', $block['innerContent'][0], $m ) ) {
			return $unread;
		}
		$html = $m[3];
		preg_match_all( '/<(\/?)([a-zA-Z][a-zA-Z0-9]*)((?:\s+[^\s=>\/"\']+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*\/?>/', $html, $tok, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$grid  = array(
			'lead'     => $m[1],
			'figure'   => $m[2],
			'table'    => '',
			'sections' => array(),
			'caption'  => null,
			'trail'    => $m[4],
			'columns'  => 0,
		);
		$frame = array( 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'figcaption', 'caption', 'colgroup', 'col', 'figure' );
		$names = array(
			'thead' => 'head',
			'tbody' => 'body',
			'tfoot' => 'foot',
		);
		$pos   = 0;
		$state = 'start';
		$sec   = '';
		$n     = count( $tok );
		for ( $i = 0; $i < $n; $i++ ) {
			$close = '/' === $tok[ $i ][1][0];
			$tag   = strtolower( $tok[ $i ][2][0] );
			$at    = $tok[ $i ][0][1];
			$raw   = $tok[ $i ][0][0];
			if ( '' !== trim( substr( $html, $pos, $at - $pos ) ) || ! in_array( $tag, $frame, true ) ) {
				return $unread; // Words or other tags between the table's own tags.
			}
			$pos = $at + strlen( $raw );
			if ( 'start' === $state && ! $close && 'table' === $tag ) {
				$grid['table'] = $raw;
				$state         = 'table';
			} elseif ( 'table' === $state && ! $close && isset( $names[ $tag ] ) && ! isset( $grid['sections'][ $names[ $tag ] ] ) && ( 'thead' !== $tag || ! $grid['sections'] ) && ( 'tfoot' === $tag || ! isset( $grid['sections']['foot'] ) ) ) {
				$sec                      = $names[ $tag ];
				$grid['sections'][ $sec ] = array(
					'open' => $raw,
					'rows' => array(),
				);
				$state                    = 'section';
			} elseif ( 'section' === $state && ! $close && 'tr' === $tag ) {
				$grid['sections'][ $sec ]['rows'][] = array(
					'open'  => $raw,
					'cells' => array(),
				);
				$state                              = 'row';
			} elseif ( 'row' === $state && ! $close && ( 'td' === $tag || 'th' === $tag ) ) {
				$cell = self::table_text( $html, $tok, $i, $tag );
				if ( is_string( $cell ) ) {
					return $cell;
				}
				foreach ( array( 'colspan', 'rowspan' ) as $span ) {
					$t = new WP_HTML_Tag_Processor( $raw );
					$t->next_tag();
					$v = $t->get_attribute( $span );
					if ( null !== $v && '1' !== trim( (string) $v ) ) {
						return 'a table with merged cells';
					}
				}
				$r = count( $grid['sections'][ $sec ]['rows'] ) - 1;
				$grid['sections'][ $sec ]['rows'][ $r ]['cells'][] = array(
					'open' => $raw,
					'tag'  => $tag,
					'html' => $cell[0],
				);
				$i   = $cell[1];
				$pos = $tok[ $i ][0][1] + strlen( $tok[ $i ][0][0] );
			} elseif ( 'row' === $state && $close && 'tr' === $tag ) {
				$state = 'section';
			} elseif ( 'section' === $state && $close && array_search( $sec, $names, true ) === $tag ) {
				$state = 'table';
			} elseif ( 'table' === $state && $close && 'table' === $tag ) {
				$state = 'after';
			} elseif ( 'after' === $state && ! $close && 'figcaption' === $tag && null === $grid['caption'] ) {
				$cell = self::table_text( $html, $tok, $i, $tag );
				if ( is_string( $cell ) ) {
					return $cell;
				}
				$grid['caption'] = array(
					'open' => $raw,
					'html' => $cell[0],
				);
				$i               = $cell[1];
				$pos             = $tok[ $i ][0][1] + strlen( $tok[ $i ][0][0] );
			} else {
				return $unread;
			}
		}
		if ( 'after' !== $state || '' !== trim( substr( $html, $pos ) ) || empty( $grid['sections']['body']['rows'] ) ) {
			return $unread;
		}
		$widths = array();
		foreach ( $grid['sections'] as $s ) {
			foreach ( $s['rows'] as $row ) {
				$widths[ count( $row['cells'] ) ] = true;
			}
		}
		if ( 1 !== count( $widths ) || isset( $widths[0] ) ) {
			return 'a table with rows of different lengths';
		}
		$grid['columns'] = (int) key( $widths );
		if ( $grid['columns'] > self::MAX_TABLE_COLS ) {
			return 'a table with more than ' . self::MAX_TABLE_COLS . ' columns';
		}
		return $grid;
	}

	/**
	 * The words of one table cell or caption: [its HTML, the index of its closing tag], or the reason it cannot be read.
	 * Only the inline tags of CELL_TAGS may be inside.
	 *
	 * @param string $html The figure's inside.
	 * @param array  $tok  Its tags.
	 * @param int    $i    The opening tag.
	 * @param string $tag  td, th or figcaption.
	 * @return array|string
	 */
	private static function table_text( $html, $tok, $i, $tag ) {
		$from = $tok[ $i ][0][1] + strlen( $tok[ $i ][0][0] );
		$n    = count( $tok );
		for ( $j = $i + 1; $j < $n; $j++ ) {
			$name = strtolower( $tok[ $j ][2][0] );
			if ( $name === $tag && '/' === $tok[ $j ][1][0] ) {
				return array( substr( $html, $from, $tok[ $j ][0][1] - $from ), $j );
			}
			if ( 'img' === $name ) {
				return 'an image in a table cell';
			}
			if ( ! in_array( $name, self::CELL_TAGS, true ) ) {
				return 'a table the copy cannot read';
			}
		}
		return 'a table the copy cannot read';
	}

	/**
	 * A table slot: the template's cells as text, by section, and how many rows the copy may have.
	 *
	 * @param string $path Path.
	 * @param array  $grid The table (table_grid).
	 * @return array
	 */
	private static function table_slot( $path, $grid ) {
		$slot  = array(
			'path'     => $path,
			'kind'     => 'table',
			'block'    => 'core/table',
			'columns'  => $grid['columns'],
			'head'     => array(),
			'body'     => array(),
			'foot'     => array(),
			'caption'  => null === $grid['caption'] ? null : self::plain( $grid['caption']['html'] ),
			'max_rows' => self::MAX_TABLE_ROWS,
		);
		$words = array();
		foreach ( $grid['sections'] as $k => $s ) {
			foreach ( $s['rows'] as $row ) {
				$cells = array();
				foreach ( $row['cells'] as $cell ) {
					$cells[] = self::plain( $cell['html'] );
				}
				$slot[ $k ][] = $cells;
				$words        = array_merge( $words, $cells );
			}
		}
		$words[]        = (string) $slot['caption'];
		$slot['text']   = trim( implode( ' ', array_filter( $words, 'strlen' ) ) );
		$slot['length'] = self::len( $slot['text'] );
		return $slot;
	}

	/**
	 * Checks the new cells of a table slot: {head, body, foot, caption}. Columns come from the template; the body may
	 * have 1 to MAX_TABLE_ROWS rows; the header and footer have the template's number of rows (none when it has none); a
	 * caption the template has gets new words or null (left out).
	 *
	 * @param array  $slot The slot.
	 * @param mixed  $v    The value sent.
	 * @param string $path Path.
	 * @return array|WP_Error head, body, foot (rows of cell HTML), caption (HTML or null).
	 */
	private static function table_fill( $slot, $v, $path ) {
		$err = static function ( $why ) use ( $path ) {
			return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ' (a table): ' . $why . ' Nothing was saved.', array( 'status' => 400 ) );
		};
		if ( ! is_array( $v ) || array_diff( array_keys( $v ), array( 'head', 'body', 'foot', 'caption' ) ) ) {
			return $err( 'send {head, body, foot, caption}: rows of cells, ' . $slot['columns'] . ' to a row.' );
		}
		$out = array(
			'head'    => array(),
			'body'    => array(),
			'foot'    => array(),
			'caption' => null,
		);
		foreach ( array( 'head', 'body', 'foot' ) as $k ) {
			$want = count( $slot[ $k ] );
			$rows = isset( $v[ $k ] ) ? $v[ $k ] : null;
			if ( 'body' !== $k && 0 === $want ) {
				if ( null !== $rows && array() !== $rows ) {
					return $err( 'the template\'s table has no ' . ( 'head' === $k ? 'header' : 'footer' ) . ' row.' );
				}
				continue;
			}
			if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || ( 'body' === $k ? ( ! $rows || count( $rows ) > self::MAX_TABLE_ROWS ) : count( $rows ) !== $want ) ) {
				return $err( 'body' === $k ? 'send 1 to ' . self::MAX_TABLE_ROWS . ' rows.' : 'send ' . $want . ' ' . ( 'head' === $k ? 'header' : 'footer' ) . ' row' . ( 1 === $want ? '' : 's' ) . ', as the template has.' );
			}
			$cells = self::table_cells( $rows, $slot['columns'], $path, $k );
			if ( is_string( $cells ) ) {
				return $err( $cells );
			}
			$out[ $k ] = $cells;
		}
		if ( null !== $slot['caption'] ) {
			if ( ! array_key_exists( 'caption', $v ) ) {
				return $err( 'send new words for the caption, or null to leave it out.' );
			}
			if ( null !== $v['caption'] ) {
				$cap = is_string( $v['caption'] ) ? self::inline( self::no_codes( $v['caption'], self::cell( $path, 'caption', null, null ) ), true ) : '';
				if ( '' === self::plain( $cap ) ) {
					return $err( 'the caption must be text, or null to leave it out.' );
				}
				$out['caption'] = $cap;
			}
		} elseif ( isset( $v['caption'] ) ) {
			return $err( 'the template\'s table has no caption.' );
		}
		if ( ! self::table_has_words( array_merge( $out['head'], $out['body'], $out['foot'] ) ) ) {
			return $err( 'every cell is blank.' );
		}
		return $out;
	}

	/**
	 * Rows of new cells as safe HTML, or why not (a string).
	 *
	 * @param array  $rows  Rows sent.
	 * @param int    $cols  Cells in a row.
	 * @param string $table The table, for the shortcodes taken out: the slot's path, or "new 1" to "new 3".
	 * @param string $part  head, body or foot.
	 * @return array|string
	 */
	private static function table_cells( $rows, $cols, $table = '', $part = 'body' ) {
		$out = array();
		foreach ( $rows as $r => $row ) {
			if ( ! is_array( $row ) || array_values( $row ) !== $row || count( $row ) !== $cols ) {
				return 'every row needs ' . $cols . ' cell' . ( 1 === $cols ? '' : 's' ) . ' (the columns of the table).';
			}
			$cells = array();
			foreach ( $row as $c => $cell ) {
				if ( ! is_string( $cell ) || self::len( $cell ) > self::MAX_CELL ) {
					return 'every cell must be text of up to ' . self::MAX_CELL . ' characters.';
				}
				$cell    = self::no_codes( $cell, self::cell( $table, $part, $r + 1, $c + 1 ) );
				$cells[] = '' === trim( $cell ) ? '' : self::inline( $cell, false );
			}
			$out[] = $cells;
		}
		return $out;
	}

	/**
	 * Whether any cell of some rows has words.
	 *
	 * @param array $rows Rows of cell HTML.
	 * @return bool
	 */
	private static function table_has_words( $rows ) {
		foreach ( $rows as $row ) {
			foreach ( $row as $cell ) {
				if ( '' !== self::plain( $cell ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Writes new cells into a table copied from the template: each row takes the template's row at the same place (its
	 * cells' tags and attributes, so each column keeps its alignment), repeating the template's rows when the copy has
	 * more; the figure, table and section tags stay as they are.
	 *
	 * @param array $block A core/table block.
	 * @param array $t     Checked cells (table_fill).
	 */
	private static function set_table( &$block, $t ) {
		$g = self::table_grid( $block );
		if ( ! is_array( $g ) ) {
			return;
		}
		$out = $g['figure'] . $g['table'];
		foreach ( array(
			'head' => 'thead',
			'body' => 'tbody',
			'foot' => 'tfoot',
		) as $k => $tag ) {
			if ( ! $t[ $k ] || ! isset( $g['sections'][ $k ] ) ) {
				continue;
			}
			$sec  = $g['sections'][ $k ];
			$out .= $sec['open'];
			foreach ( $t[ $k ] as $r => $cells ) {
				$row  = $sec['rows'][ $r % count( $sec['rows'] ) ];
				$out .= $row['open'];
				foreach ( $cells as $c => $html ) {
					$out .= $row['cells'][ $c ]['open'] . $html . '</' . $row['cells'][ $c ]['tag'] . '>';
				}
				$out .= '</tr>';
			}
			$out .= '</' . $tag . '>';
		}
		$out .= '</table>';
		if ( null !== $t['caption'] && null !== $g['caption'] ) {
			$out .= $g['caption']['open'] . $t['caption'] . '</figcaption>';
		}
		$block['innerContent'][0] = $g['lead'] . $out . '</figure>' . $g['trail'];
		self::sync_html( $block );
	}

	/**
	 * The new tables of /pages/clone (1.4.0, for the Citation Engine's price and comparison tables): tables, a list of
	 * up to MAX_NEW_TABLES of {after (a section of the template: its top-level path), head (optional, a row of cells),
	 * rows (1 to MAX_TABLE_ROWS rows of 1 to MAX_TABLE_COLS cells), caption (optional)}. The block editor gets a
	 * WordPress table block in the theme's table style; Elementor a Text Editor widget with a plain HTML table.
	 *
	 * @param array $p   Request.
	 * @param int   $top Sections of the template.
	 * @return array|WP_Error after (int), head (cell HTML or null), rows, caption (HTML or null).
	 */
	public static function new_tables( $p, $top ) {
		if ( ! isset( $p['tables'] ) ) {
			return array();
		}
		$err  = static function ( $why ) {
			return new WP_Error( 'rrai_invalid', 'tables: ' . $why . ' Nothing was saved.', array( 'status' => 400 ) );
		};
		$list = $p['tables'];
		if ( ! is_array( $list ) || array_values( $list ) !== $list || count( $list ) > self::MAX_NEW_TABLES ) {
			return $err( 'send a list of up to ' . self::MAX_NEW_TABLES . ' tables.' );
		}
		$out = array();
		foreach ( $list as $k => $t ) {
			$n = 'table ' . ( $k + 1 ) . ': ';
			if ( ! is_array( $t ) || array_diff( array_keys( $t ), array( 'after', 'head', 'rows', 'caption' ) ) ) {
				return $err( $n . 'send {after, head, rows, caption}.' );
			}
			$after = isset( $t['after'] ) ? $t['after'] : null;
			if ( is_int( $after ) ) {
				$after = (string) $after;
			}
			if ( ! is_string( $after ) || ! preg_match( '/^\d{1,4}$/', $after ) || (int) $after >= $top ) {
				return $err( $n . 'after must be one of the template\'s sections (0 to ' . ( $top - 1 ) . ').' );
			}
			$rows = isset( $t['rows'] ) ? $t['rows'] : null;
			if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || ! $rows || count( $rows ) > self::MAX_TABLE_ROWS ) {
				return $err( $n . 'send 1 to ' . self::MAX_TABLE_ROWS . ' rows.' );
			}
			$cols = is_array( $rows[0] ) ? count( $rows[0] ) : 0;
			if ( $cols < 1 || $cols > self::MAX_TABLE_COLS ) {
				return $err( $n . 'a row has 1 to ' . self::MAX_TABLE_COLS . ' cells.' );
			}
			$cells = self::table_cells( $rows, $cols, 'new ' . ( $k + 1 ), 'body' );
			if ( is_string( $cells ) ) {
				return $err( $n . $cells );
			}
			$head = null;
			if ( isset( $t['head'] ) ) {
				$h = self::table_cells( array( $t['head'] ), $cols, 'new ' . ( $k + 1 ), 'head' );
				if ( is_string( $h ) ) {
					return $err( $n . 'the header: ' . $h );
				}
				$head = $h[0];
			}
			$cap = null;
			if ( isset( $t['caption'] ) ) {
				if ( ! is_string( $t['caption'] ) || self::len( $t['caption'] ) > self::MAX_CELL ) {
					return $err( $n . 'the caption must be text of up to ' . self::MAX_CELL . ' characters.' );
				}
				$cap = self::no_codes( $t['caption'], self::cell( 'new ' . ( $k + 1 ), 'caption', null, null ) );
				$cap = '' === trim( $cap ) ? null : self::inline( $cap, true );
			}
			if ( ! self::table_has_words( null === $head ? $cells : array_merge( array( $head ), $cells ) ) ) {
				return $err( $n . 'every cell is blank.' );
			}
			$out[] = array(
				'after'   => (int) $after,
				'head'    => $head,
				'rows'    => $cells,
				'caption' => $cap,
			);
		}
		return $out;
	}

	/**
	 * A new table's HTML: for the block editor the table block's own markup (as the editor saves it, so it opens as a
	 * valid block in the theme's table style); for Elementor a plain table in a box that scrolls sideways on a phone.
	 *
	 * @param array $t         A checked new table (new_tables).
	 * @param bool  $elementor For an Elementor Text Editor.
	 * @return string
	 */
	public static function table_html( $t, $elementor ) {
		$rows = '';
		foreach ( $t['rows'] as $row ) {
			$rows .= '<tr><td>' . implode( '</td><td>', $row ) . '</td></tr>';
		}
		$head  = null === $t['head'] ? '' : '<thead><tr><th>' . implode( '</th><th>', $t['head'] ) . '</th></tr></thead>';
		$table = $head . '<tbody>' . $rows . '</tbody></table>';
		if ( $elementor ) {
			return '<div style="overflow:auto"><table>' . ( null === $t['caption'] ? '' : '<caption>' . $t['caption'] . '</caption>' ) . $table . '</div>';
		}
		return '<figure class="wp-block-table"><table class="has-fixed-layout">' . $table . ( null === $t['caption'] ? '' : '<figcaption class="wp-element-caption">' . $t['caption'] . '</figcaption>' ) . '</figure>';
	}

	/**
	 * The new tables placed after one section, as table blocks.
	 *
	 * @param array $tables New tables.
	 * @param int   $i      The section.
	 * @return array
	 */
	private static function tables_after( $tables, $i ) {
		$out = array();
		foreach ( $tables as $t ) {
			if ( $t['after'] === $i ) {
				$parsed = parse_blocks( "<!-- wp:table -->\n" . self::table_html( $t, false ) . "\n<!-- /wp:table -->" );
				$out[]  = $parsed[0];
			}
		}
		return $out;
	}

	/**
	 * Where a table's words are, for the shortcodes taken out (see $codes_removed).
	 *
	 * @param string   $table The slot's path, or "new 1" to "new 3".
	 * @param string   $part  head, body, foot or caption.
	 * @param int|null $row   Row in its part, from 1 (null for the caption).
	 * @param int|null $col   Column, from 1 (null for the caption).
	 * @return array
	 */
	private static function cell( $table, $part, $row, $col ) {
		return array(
			'table'  => $table,
			'part'   => $part,
			'row'    => $row,
			'column' => $col,
		);
	}

	/**
	 * What a text slot is, in the owner's words, for the shortcodes taken out: heading, paragraph, button, list item,
	 * caption or text.
	 *
	 * @param string $kind The slot's kind (text, button, item).
	 * @param string $tag  The slot's tag (h1 to h6, p, li, div for an Elementor text editor, figcaption, ...).
	 * @return string
	 */
	public static function text_part( $kind, $tag ) {
		if ( 'button' === $kind ) {
			return 'button';
		}
		if ( 'item' === $kind || 'li' === $tag ) {
			return 'list item';
		}
		if ( preg_match( '/^h[1-6]$/', (string) $tag ) ) {
			return 'heading';
		}
		if ( 'p' === $tag || 'div' === $tag ) {
			return 'paragraph';
		}
		return 'figcaption' === $tag ? 'caption' : 'text';
	}

	/**
	 * Takes the shortcodes out of new words (decided 2026-12-21: a visitor must never see a raw shortcode, and none may
	 * run): every shortcode registered on the site (an enclosing one keeps its words), an escaped one ([[gallery]],
	 * which WordPress would show as text), and any other in shortcode form with attributes or a slash ([form id="5"],
	 * [/form], [x /]). Plain words in brackets ("[sic]") stay, and inline() writes their "[" so nothing runs. Each one
	 * taken out is recorded with where it was.
	 *
	 * @param string $text  Words sent.
	 * @param array  $where Where they go: a table cell (cell()), or slot and part.
	 * @return string
	 */
	public static function no_codes( $text, $where ) {
		$found = array();
		$out   = self::strip_codes( $text, $found );
		if ( ! $found ) {
			return $text;
		}
		foreach ( array_values( array_unique( $found ) ) as $name ) {
			self::$codes_removed[] = $where + array( 'shortcode' => $name );
		}
		return trim( preg_replace( '/[ \t]{2,}/', ' ', $out ) );
	}

	/**
	 * Text without its shortcodes (see no_codes); the name of each one taken out is added to $found.
	 *
	 * @param string $text  Text.
	 * @param array  $found Names taken out.
	 * @return string
	 */
	private static function strip_codes( $text, &$found ) {
		if ( ! empty( $GLOBALS['shortcode_tags'] ) ) {
			$text = preg_replace_callback(
				'/' . get_shortcode_regex() . '/s',
				static function ( $m ) use ( &$found ) {
					$found[] = self::code_name( $m[2] );
					if ( '[' === $m[1] && ']' === $m[6] ) {
						return '';
					}
					return isset( $m[5] ) && '' !== $m[5] ? self::strip_codes( $m[5], $found ) : '';
				},
				$text
			);
		}
		return preg_replace_callback(
			'/\[\[?(\/?)([A-Za-z][\w-]*)([^\[\]]*?)(\/?)\]\]?/',
			static function ( $m ) use ( &$found ) {
				if ( '/' !== $m[1] && '/' !== $m[4] && ! preg_match( '/[="\']/', $m[3] ) ) {
					return $m[0];
				}
				$found[] = self::code_name( $m[2] );
				return '';
			},
			$text
		);
	}

	/**
	 * A shortcode's name as the answer gives it: letters, digits, _ and -, up to 50.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function code_name( $name ) {
		$n = substr( preg_replace( '/[^\w-]/', '', (string) $name ), 0, 50 );
		return '' === $n ? 'shortcode' : $n;
	}

	/**
	 * New words as safe HTML: plain text is escaped; a few inline tags (bold, italic, a link, a line break, code) are
	 * kept when sent. "[" is written as an entity, so no shortcode can run.
	 *
	 * @param string $text   Words.
	 * @param bool   $simple No links (button, summary, quote source, caption).
	 * @return string
	 */
	public static function inline( $text, $simple ) {
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_TEXT, 'UTF-8' ) : substr( $text, 0, self::MAX_TEXT );
		$tags = self::INLINE;
		if ( $simple ) {
			unset( $tags['a'], $tags['code'] );
		}
		// A script or style goes with its text, as wp_strip_all_tags() does: WordPress 6.7's kses would keep the text, 7.2's
		// would not, and the same words must give the same draft on every WordPress.
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
		if ( preg_match( '/<\/?(strong|em|b|i|br|code|a)\b/i', $text ) ) {
			$html = wp_kses( $text, $tags );
		} else {
			$html = esc_html( $text );
		}
		return str_replace( '[', '&#91;', $html );
	}

	/**
	 * The template's page settings that belong to its look: its page template and, with Astra, Astra's layout settings.
	 *
	 * @param WP_Post $post Template.
	 * @return array
	 */
	public static function look_meta( $post ) {
		$meta = array();
		if ( 'page' !== $post->post_type ) {
			return $meta;
		}
		$tpl = (string) get_post_meta( $post->ID, '_wp_page_template', true );
		if ( '' !== $tpl && 'default' !== $tpl ) {
			$meta['_wp_page_template'] = $tpl;
		}
		if ( 'astra' === get_template() ) {
			foreach ( self::ASTRA_META as $key ) {
				if ( metadata_exists( 'post', $post->ID, $key ) ) {
					$meta[ $key ] = get_post_meta( $post->ID, $key, true );
				}
			}
		}
		return $meta;
	}
}
