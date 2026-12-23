<?php
/**
 * Template clone, Elementor: the same three routes as the Gutenberg clone (class-rrai-connect-clone.php), for pages
 * built with Elementor. "Copy the look, replace the words": the template's Elementor data is copied, every word a
 * widget shows is a slot ReadRankAI fills, and the copy is saved through Elementor's own document save (plan point 5),
 * so its CSS, revisions, version and plain-text content are Elementor's own.
 *
 * Rules (plan _design/plugin-1.4-plan.md, sections 4 and 12, decision B of 2026-12-17):
 * - Widgets the copy understands: heading, text editor (paragraphs and lists only), button, image, icon list, icon box,
 *   image box, divider, spacer and icon, in sections, columns and containers. Anything else (another widget, a widget
 *   this site's Elementor does not have, such as Elementor Pro's on a site without Pro, Elementor 4's atomic elements,
 *   a background slideshow or video) makes the template "not clone-ready", with the reason: its words would stay.
 * - Every element of the copy gets a new Elementor id (and every icon list item a new item id).
 * - Images: an image shown as a logo or an icon is kept; every other image and background image gets a library image or
 *   is flagged. Elementor shows a library image's own alt text, so a library image needs alt text there.
 * - Shared parts: Elementor Pro's global widgets and template widgets stay references (when Pro is active), and a
 *   shortcode widget or a form in an HTML widget that appears identically on two or more published Elementor pages
 *   stays as it is (2026-12-17). Kit styles (global colors and fonts) stay references by themselves.
 * - The page settings are copied with the look, without the ones that would set the new page's title, status, excerpt,
 *   featured image or order. The template is only read.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Elementor clone.
 */
class RRAI_Connect_Clone_Elementor {

	const CONTAINERS = array( 'section', 'column', 'container' );
	const WIDGETS    = array( 'heading', 'text-editor', 'button', 'image', 'icon-list', 'icon-box', 'image-box', 'divider', 'spacer', 'icon' );
	// Elementor Pro's references to the site's shared parts, by widget: the setting that names the part.
	const SHARED = array(
		'global'   => array( 'global_widget', 'templateID' ),
		'template' => array( 'elementor_template', 'template_id' ),
	);
	// Page settings that would change the new page itself, not its look.
	const SKIP_SETTINGS = array( 'post_title', 'post_excerpt', 'post_status', 'post_featured_image', 'menu_order', 'post_name', 'post_date', 'post_author', 'post_parent', 'post_password', 'comment_status', 'ping_status' );
	const LABELS        = array(
		'html'             => 'an HTML widget',
		'shortcode'        => 'a shortcode widget',
		'image-gallery'    => 'a gallery',
		'image-carousel'   => 'an image carousel',
		'video'            => 'a video',
		'audio'            => 'an audio player',
		'google_maps'      => 'a map',
		'tabs'             => 'tabs',
		'accordion'        => 'an accordion',
		'toggle'           => 'a toggle',
		'nested-tabs'      => 'tabs',
		'nested-accordion' => 'an accordion',
		'testimonial'      => 'a testimonial',
		'counter'          => 'a counter',
		'progress'         => 'a progress bar',
		'alert'            => 'an alert',
		'social-icons'     => 'social icons',
		'star-rating'      => 'a star rating',
		'rating'           => 'a rating',
	);

	/**
	 * Whether Elementor is active with the parts the clone uses.
	 *
	 * @return bool
	 */
	public static function active() {
		return defined( 'ELEMENTOR_VERSION' ) && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents, \Elementor\Plugin::$instance->elements_manager, \Elementor\Plugin::$instance->widgets_manager );
	}

	/**
	 * Reads an Elementor template: the same keys as RRAI_Connect_Clone::analyze ('blocks' holds the elements), plus
	 * 'settings' (the page settings the copy takes).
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
			'settings'   => array(),
		);
		if ( ! self::active() ) {
			$a['reasons'][] = 'an Elementor page, and Elementor is not active';
			return $a;
		}
		$type = (string) get_post_meta( $post->ID, '_elementor_template_type', true );
		if ( '' !== $type && 'wp-page' !== $type ) {
			$a['reasons'][] = 'an Elementor document of type ' . $type . ' (only pages are copied)';
			return $a;
		}
		$data = RRAI_Connect_Elementor::data( $post->ID );
		if ( null === $data ) {
			$a['reasons'][] = 'Elementor page data the copy cannot read (missing or over 2 MB)';
			return $a;
		}
		if ( ! class_exists( '\Elementor\User' ) || ! \Elementor\User::is_current_user_can_edit_post_type( 'page' ) ) {
			$a['reasons'][] = 'Elementor does not let the ReadRankAI Agent edit pages (Elementor, Role Manager)';
			return $a;
		}
		$reasons  = array();
		$shared   = array();
		$elements = self::check( $data, (int) $post->ID, $reasons, $shared );
		$settings = self::page_settings( $post->ID );
		if ( self::kses_changes( array( $elements, $settings ) ) ) {
			$reasons['kses'] = 'HTML the ReadRankAI Agent cannot save (Elementor would remove it)';
		}
		$slots = array();
		$rep   = array();
		foreach ( self::walk( $elements, '', $slots, $rep ) as $why ) {
			$reasons[ $why ] = $why;
		}
		self::page_slots( $settings, $slots );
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
		$a['blocks']     = $elements;
		$a['sections']   = count( $elements );
		$a['words']      = $words;
		$a['repeatable'] = $rep;
		$a['settings']   = $settings;
		return $a;
	}

	/**
	 * Route /templates/structure for an Elementor template (it is clone-ready: checked by the caller).
	 *
	 * @param WP_Post $post Template.
	 * @param array   $a    Analysis.
	 * @param array   $p    Body.
	 * @return array|WP_Error
	 */
	public static function structure( $post, $a, $p ) {
		$elements = $a['blocks'];
		if ( isset( $p['repeats'] ) ) {
			$elements = self::repeat( $elements, $p['repeats'], $a['repeatable'] );
			if ( is_wp_error( $elements ) ) {
				return $elements;
			}
		}
		$slots = array();
		$rep   = array();
		self::walk( $elements, '', $slots, $rep );
		self::page_slots( $a['settings'], $slots );
		return array(
			'id'          => (int) $post->ID,
			'builder'     => 'elementor',
			'clone_ready' => true,
			'shared'      => $a['shared'],
			'slots'       => array_values( $slots ),
			'repeatable'  => isset( $p['repeats'] ) ? array_values( $rep ) : array_values( $a['repeatable'] ),
		);
	}

	/**
	 * Route /pages/clone for an Elementor template (clone-ready, the reference new: checked by the caller). The same body
	 * as for Gutenberg; slot paths are those of /templates/structure.
	 *
	 * @param WP_Post $post  Template.
	 * @param array   $a     Analysis.
	 * @param array   $p     Body.
	 * @param string  $ref   Client reference.
	 * @param string  $title Title.
	 * @param WP_Post $earlier The draft to rewrite (update true, checked by the caller), or null for a new one.
	 * @param array   $tables  New tables (RRAI_Connect_Clone::new_tables, checked by the caller): each a new section of
	 *                         the template's kind after its section, holding a Text Editor widget with a plain HTML table.
	 * @return array|WP_Error
	 */
	public static function clone_page( $post, $a, $p, $ref, $title, $earlier = null, $tables = array() ) {
		$elements = $a['blocks'];
		if ( isset( $p['repeats'] ) ) {
			$elements = self::repeat( $elements, $p['repeats'], $a['repeatable'] );
			if ( is_wp_error( $elements ) ) {
				return $elements;
			}
		}
		$fill = isset( $p['slots'] ) && is_array( $p['slots'] ) ? $p['slots'] : array();
		$done = self::fill( $elements, $a['settings'], $fill, $tables );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$elements = self::finish( $done['elements'], self::ids( $a['blocks'] ) );
		if ( self::kses_changes( array( $elements, $done['settings'] ) ) ) {
			return new WP_Error( 'rrai_invalid', 'The copy holds HTML the ReadRankAI Agent cannot save. Nothing was saved.', array( 'status' => 400 ) );
		}
		$postarr = array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => $title,
			'post_author' => RRAI_Connect_Rest::default_author(),
		);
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
		if ( $earlier ) {
			// The same draft again: its title, slug and parent, the template's look, then the elements through Elementor.
			unset( $postarr['post_type'], $postarr['post_status'], $postarr['post_author'] );
			$postarr['ID'] = (int) $earlier->ID;
			$upd          = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $upd ) ) {
				return new WP_Error( 'rrai_save_failed', $upd->get_error_message(), array( 'status' => 500 ) );
			}
			foreach ( RRAI_Connect_Clone::look_meta( $post ) as $key => $value ) {
				update_post_meta( $upd, $key, wp_slash( $value ) );
			}
			$doc = \Elementor\Plugin::$instance->documents->get( (int) $upd, false );
		} else {
			$doc = \Elementor\Plugin::$instance->documents->create( 'wp-page', wp_slash( $postarr ), wp_slash( RRAI_Connect_Clone::look_meta( $post ) ) );
		}
		if ( is_wp_error( $doc ) || ! is_object( $doc ) || ! method_exists( $doc, 'get_main_id' ) || (int) $doc->get_main_id() <= 0 ) {
			return new WP_Error( 'rrai_save_failed', 'Elementor did not ' . ( $earlier ? 'open the draft' : 'make the page' ) . '. Nothing was saved.', array( 'status' => 500 ) );
		}
		$saved = (int) $doc->get_main_id();
		// ReadRankAI's from here on, so whatever happens next the draft can be found and removed.
		update_post_meta( $saved, RRAI_Connect_Rest::REF_META, $ref );
		RRAI_Connect_Owned::add( $saved, $ref );
		// Elementor's content check for users without manage_options walks the page settings as if they were elements,
		// and reads every element's widget type: the settings go in their own save, and the elements that are no
		// widgets carry an empty widget type, which Elementor does not keep (it stores only its own keys).
		$ok = true;
		if ( $done['settings'] ) {
			$ok = $doc->save( array( 'settings' => $done['settings'] ) );
		}
		$ok = $ok && $doc->save( array( 'elements' => self::typed( $elements ) ) );
		$stored = RRAI_Connect_Elementor::data( $saved );
		if ( ! $ok || null === $stored || count( self::ids( $stored ) ) !== count( self::ids( $elements ) ) ) {
			return new WP_Error( 'rrai_save_failed', 'Elementor did not save the whole copy. The draft (' . $saved . ') is ReadRankAI\'s and can be removed.', array( 'status' => 500 ) );
		}
		RRAI_Connect_Clone::mark_saved( $saved, (int) $post->ID );
		RRAI_Connect_Pages::write_seo( $saved, isset( $p['seo'] ) && is_array( $p['seo'] ) ? $p['seo'] : array() );
		$out             = RRAI_Connect_Pages::page_reply( get_post( $saved ) );
		$out['reused']   = false;
		$out['updated']  = (bool) $earlier;
		$out['template'] = (int) $post->ID;
		$out['builder']  = 'elementor';
		$out['ready']    = ! $done['flagged'];
		$out['flagged']  = $done['flagged'];
		$out['logos']    = $done['logos'];
		$out['shared']   = $a['shared'];
		$out['tables']   = count( $tables );

		$out['shortcodes_removed'] = RRAI_Connect_Clone::$codes_removed;
		return $out;
	}

	/**
	 * The template's elements as the copy takes them: shared parts marked (kept as they are), anything the copy does not
	 * understand named in $reasons.
	 *
	 * @param array $elements Elements.
	 * @param int   $template Template id.
	 * @param array $reasons  Why it is not clone-ready.
	 * @param array $shared   Shared parts kept as they are.
	 * @return array
	 */
	private static function check( $elements, $template, &$reasons, &$shared ) {
		$out = array();
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				$reasons['data'] = 'Elementor page data the copy cannot read';
				continue;
			}
			$type = isset( $el['elType'] ) ? (string) $el['elType'] : '';
			$s    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
			if ( ! isset( $el['elements'] ) || ! is_array( $el['elements'] ) ) {
				$el['elements'] = array();
			}
			foreach ( $s as $key => $value ) {
				if ( ( false !== strpos( (string) $key, 'slideshow_gallery' ) || false !== strpos( (string) $key, 'video_link' ) ) && ! empty( $value ) ) {
					$reasons['bgmedia'] = 'a background slideshow or video';
				}
			}
			if ( 'widget' === $type ) {
				$w = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';
				if ( isset( self::SHARED[ $w ] ) ) {
					$k  = self::SHARED[ $w ][1]; // A global widget keeps its templateID on the element, a template widget in its settings.
					$id = absint( isset( $el[ $k ] ) ? $el[ $k ] : ( isset( $s[ $k ] ) ? $s[ $k ] : 0 ) );
					if ( ! self::registered( $w ) || $id <= 0 ) {
						$reasons[ 'pro' . $w ] = 'Elementor Pro widgets on a site without Elementor Pro (' . $w . ')';
						continue;
					}
					$shared[ $w . $id ] = array(
						'kind'  => self::SHARED[ $w ][0],
						'id'    => $id,
						'title' => wp_specialchars_decode( get_the_title( $id ), ENT_QUOTES ),
						'uses'  => null,
					);
					$el['rrai_shared'] = true;
					$out[]             = $el;
					continue;
				}
				$form = self::form_kind( $el );
				if ( null !== $form ) {
					$uses = self::uses( $el, $template );
					if ( null === $uses ) {
						$reasons[ 'form' . md5( wp_json_encode( $s ) ) ] = 'a ' . $form . ' whose uses could not all be counted, so it cannot be told whether it is shared';
						continue;
					}
					if ( $uses >= 2 ) {
						$shared[ 'form' . md5( $w . wp_json_encode( self::form_value( $el ) ) ) ] = array(
							'kind'   => $form,
							'id'     => null,
							'widget' => $w,
							'title'  => self::cut( trim( wp_strip_all_tags( self::form_value( $el ) ) ), 80 ),
							'uses'   => $uses,
						);
						$el['rrai_shared'] = true;
						$out[]             = $el;
						continue;
					}
				}
				if ( ! self::registered( $w ) ) {
					$reasons[ 'missing' . $w ] = 'a widget this site\'s Elementor does not have (' . $w . '; Elementor Pro or an add-on that is off)';
					continue;
				}
				if ( ! in_array( $w, self::WIDGETS, true ) ) {
					$reasons[ 'w' . $w ] = ( isset( self::LABELS[ $w ] ) ? self::LABELS[ $w ] : 'an Elementor widget the copy does not understand (' . $w . ')' ) . ' (not cloned in 1.4)';
					continue;
				}
				if ( 'text-editor' === $w ) {
					$html = (string) self::setting( $el, 'editor' );
					if ( preg_match( '/<(img|table|iframe|form|input|textarea|select|script|object|embed|video|audio|figure)\b/i', $html ) || ( ! empty( $GLOBALS['shortcode_tags'] ) && preg_match( '/' . get_shortcode_regex() . '/', $html ) ) ) {
						$reasons['rich'] = 'a text editor with images, tables, embeds or shortcodes';
					}
				}
				$out[] = $el;
				continue;
			}
			if ( ! in_array( $type, self::CONTAINERS, true ) ) {
				$reasons[ 'el' . $type ] = 0 === strpos( $type, 'e-' ) ? 'Elementor 4 atomic elements (' . $type . ', not cloned in 1.4)' : 'an Elementor element the copy does not understand (' . $type . ')';
				continue;
			}
			$el['elements'] = self::check( $el['elements'], $template, $reasons, $shared );
			if ( 'section' === $type ) {
				$el['rrai_cols'] = count( $el['elements'] ); // Column widths are made equal again when the number changes.
			}
			$out[] = $el;
		}
		return $out;
	}

	/**
	 * Whether this site's Elementor has a widget type. Without Elementor Pro, Elementor registers an empty stand-in under
	 * the name of each Pro widget (it shows "upgrade" in the editor and nothing on the page): that is not the widget.
	 *
	 * @param string $w Widget type.
	 * @return bool
	 */
	private static function registered( $w ) {
		if ( '' === $w ) {
			return false;
		}
		$type = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $w );
		return null !== $type && ! is_a( $type, 'Elementor\Modules\Promotions\Widgets\Pro_Widget_Promotion' );
	}

	/**
	 * Whether a widget is a shortcode or a form: 'shortcode' (a shortcode widget), 'form' (an HTML widget holding a form)
	 * or null.
	 *
	 * @param array $el Element.
	 * @return string|null
	 */
	private static function form_kind( $el ) {
		$w = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';
		$v = trim( self::form_value( $el ) );
		if ( '' === $v ) {
			return null;
		}
		if ( 'shortcode' === $w ) {
			return 'shortcode';
		}
		return 'html' === $w && preg_match( '/<form\b/i', $v ) ? 'form' : null;
	}

	/**
	 * The words of a shortcode or HTML widget.
	 *
	 * @param array $el Element.
	 * @return string
	 */
	private static function form_value( $el ) {
		$w = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';
		$k = 'shortcode' === $w ? 'shortcode' : 'html';
		return isset( $el['settings'][ $k ] ) && is_string( $el['settings'][ $k ] ) ? $el['settings'][ $k ] : '';
	}

	/**
	 * How many published items with Elementor data (the template counted) hold the same shortcode or HTML widget, with
	 * the same words; or null when more items were found than were read (then it cannot be told).
	 *
	 * @param array $el       Element.
	 * @param int   $template Template id.
	 * @return int|null
	 */
	private static function uses( $el, $template ) {
		$w     = (string) $el['widgetType'];
		$value = self::form_value( $el );
		// What to search for: the longest piece of the stored JSON without a backslash (the database's own escaping
		// of backslashes differs), then each candidate's data is compared exactly.
		$pieces = explode( '\\', substr( (string) wp_json_encode( $value ), 1, -1 ) );
		usort(
			$pieces,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$key = self::cut( (string) reset( $pieces ), 200 );
		if ( strlen( trim( $key ) ) < 3 ) {
			return null;
		}
		$q    = new WP_Query(
			array(
				'post_type'           => array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) ),
				'post_status'         => 'publish',
				'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when a template holds a shortcode or form, at most USES_SCAN items.
					array(
						'key'     => RRAI_Connect_Elementor::DATA_META,
						'value'   => $key,
						'compare' => 'LIKE',
					),
				),
				'posts_per_page'      => RRAI_Connect_Clone::USES_SCAN,
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
			)
		);
		$uses = 1;
		foreach ( $q->posts as $p ) {
			if ( (int) $p->ID !== (int) $template && self::holds( RRAI_Connect_Elementor::data( $p->ID ), $w, $value ) ) {
				++$uses;
			}
		}
		if ( (int) $q->found_posts > count( $q->posts ) && $uses < 2 ) {
			return null;
		}
		return $uses;
	}

	/**
	 * Whether elements (at any depth) hold a widget of this type with exactly these words.
	 *
	 * @param array|null $elements Elements.
	 * @param string     $w        Widget type.
	 * @param string     $value    Words.
	 * @return bool
	 */
	private static function holds( $elements, $w, $value ) {
		foreach ( is_array( $elements ) ? $elements : array() as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( isset( $el['widgetType'] ) && $w === $el['widgetType'] && self::form_value( $el ) === $value ) {
				return true;
			}
			if ( ! empty( $el['elements'] ) && self::holds( $el['elements'], $w, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A widget's setting as Elementor shows it (its saved value, else the widget's default).
	 *
	 * @param array  $el  Element.
	 * @param string $key Setting.
	 * @return mixed
	 */
	private static function setting( $el, $key ) {
		if ( isset( $el['settings'] ) && is_array( $el['settings'] ) && array_key_exists( $key, $el['settings'] ) ) {
			return $el['settings'][ $key ];
		}
		$data = array(
			'id'         => isset( $el['id'] ) ? (string) $el['id'] : 'x',
			'elType'     => $el['elType'],
			'settings'   => array(),
			'elements'   => array(),
			'widgetType' => isset( $el['widgetType'] ) ? $el['widgetType'] : '',
		);
		$inst = \Elementor\Plugin::$instance->elements_manager->create_element_instance( $data );
		return $inst ? $inst->get_settings( $key ) : null;
	}

	/**
	 * The template's page settings the copy takes (those for the look).
	 *
	 * @param int $id Template id.
	 * @return array
	 */
	private static function page_settings( $id ) {
		$s = get_post_meta( $id, '_elementor_page_settings', true );
		if ( ! is_array( $s ) ) {
			return array();
		}
		foreach ( self::SKIP_SETTINGS as $k ) {
			unset( $s[ $k ] );
		}
		return $s;
	}

	/**
	 * Whether Elementor's own HTML filter for users without unfiltered_html would change something (other than how a
	 * character is written: "&" and "&amp;" are the same text).
	 *
	 * @param mixed $data Data.
	 * @return bool
	 */
	private static function kses_changes( $data ) {
		$same = true;
		map_deep(
			$data,
			static function ( $v ) use ( &$same ) {
				if ( is_string( $v ) && $same && html_entity_decode( wp_kses_post( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) {
					$same = false;
				}
				return $v;
			}
		);
		return ! $same;
	}

	/**
	 * Walks elements: collects the slots (path => slot) and the repeatable parts, and returns why an image could not be
	 * read (empty when every one could).
	 *
	 * @param array  $elements Elements.
	 * @param string $prefix   Path of the parent ('' at the top).
	 * @param array  $slots    Slots found.
	 * @param array  $rep      Repeatable parts found.
	 * @return array
	 */
	private static function walk( $elements, $prefix, &$slots, &$rep ) {
		$bad = array();
		foreach ( array_values( $elements ) as $i => $el ) {
			$path = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			if ( ! empty( $el['rrai_shared'] ) ) {
				continue;
			}
			$w = 'widget' === $el['elType'] ? (string) $el['widgetType'] : '';
			foreach ( self::images( $el ) as $key => $image ) {
				if ( null === $image ) {
					$bad[] = 'an image setting the copy does not understand (' . $key . ')';
					continue;
				}
				$kind                       = 'background' === $image['kind'] ? 'background' : ( self::is_logo( $el, $image ) ? 'logo' : 'image' );
				$slots[ $path . ':' . $key ] = array(
					'path'    => $path . ':' . $key,
					'kind'    => $kind,
					'widget'  => '' !== $w ? $w : $el['elType'],
					'setting' => $key,
					'image'   => array(
						'id'  => $image['id'],
						'url' => $image['url'],
						'alt' => $image['alt'],
					),
				);
			}
			foreach ( self::texts( $el ) as $key => $t ) {
				$slot = array(
					'path'    => $path . ':' . $key,
					'kind'    => $t['kind'],
					'widget'  => $w,
					'setting' => $key,
				);
				if ( isset( $t['tag'] ) ) {
					$slot['tag'] = $t['tag'];
				}
				$slot['text']   = $t['text'];
				$slot['length'] = RRAI_Connect_Clone::len( $t['text'] );
				if ( isset( $t['url'] ) ) {
					$slot['url'] = $t['url'];
				}
				$slots[ $slot['path'] ] = $slot;
			}
			if ( 'icon-list' === $w ) {
				$items                         = self::items( $el );
				$rep[ $path . ':icon_list' ] = array(
					'path'   => $path . ':icon_list',
					'widget' => $w,
					'count'  => count( $items ),
					'max'    => RRAI_Connect_Clone::MAX_REPEAT,
				);
				if ( ! $items ) {
					unset( $rep[ $path . ':icon_list' ] );
				}
			}
			$kids = $el['elements'];
			if ( count( $kids ) >= 2 && count( array_unique( array_map( array( __CLASS__, 'shape' ), $kids ) ) ) === 1 ) {
				$rep[ $path ] = array(
					'path'   => $path,
					'widget' => $el['elType'],
					'count'  => count( $kids ),
					'max'    => RRAI_Connect_Clone::MAX_REPEAT,
				);
			}
			if ( $kids ) {
				$bad = array_merge( $bad, self::walk( $kids, $path, $slots, $rep ) );
			}
		}
		return array_values( array_unique( $bad ) );
	}

	/**
	 * Background images in the page settings: slots "page:<setting>".
	 *
	 * @param array $settings Page settings.
	 * @param array $slots    Slots.
	 */
	private static function page_slots( $settings, &$slots ) {
		foreach ( $settings as $key => $value ) {
			if ( false !== strpos( (string) $key, 'image' ) && is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) && '' !== $value['url'] ) {
				$slots[ 'page:' . $key ] = array(
					'path'    => 'page:' . $key,
					'kind'    => 'background',
					'widget'  => 'page',
					'setting' => (string) $key,
					'image'   => array(
						'id'  => isset( $value['id'] ) ? absint( $value['id'] ) : 0,
						'url' => $value['url'],
						'alt' => '',
					),
				);
			}
		}
	}

	/**
	 * An element's shape: its type and its children's shapes (words and settings do not count; a logo does).
	 *
	 * @param array $el Element.
	 * @return string
	 */
	public static function shape( $el ) {
		$logo = '';
		foreach ( self::images( $el ) as $image ) {
			if ( null !== $image && 'image' === $image['kind'] && self::is_logo( $el, $image ) ) {
				$logo = '#logo';
			}
		}
		$w = 'widget' === $el['elType'] ? ':' . $el['widgetType'] : '';
		return $el['elType'] . $w . $logo . '(' . implode( ',', array_map( array( __CLASS__, 'shape' ), $el['elements'] ) ) . ')';
	}

	/**
	 * The images an element shows: setting => array( kind (image or background), id, url, alt ), or null for an image
	 * setting the copy does not understand. The image and image box widgets' own image (with the widget's default
	 * placeholder when none was chosen), and every background image.
	 *
	 * @param array $el Element.
	 * @return array
	 */
	private static function images( $el ) {
		$out = array();
		$w   = 'widget' === $el['elType'] ? (string) $el['widgetType'] : '';
		if ( in_array( $w, array( 'image', 'image-box' ), true ) ) {
			$v = self::setting( $el, 'image' );
			if ( is_array( $v ) && isset( $v['url'] ) && is_string( $v['url'] ) && '' !== $v['url'] ) {
				$id           = isset( $v['id'] ) ? absint( $v['id'] ) : 0;
				$out['image'] = array(
					'kind' => 'image',
					'id'   => $id,
					'url'  => $v['url'],
					'alt'  => $id > 0 ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : ( isset( $v['alt'] ) && is_string( $v['alt'] ) ? $v['alt'] : '' ),
				);
			}
		}
		foreach ( isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array() as $key => $v ) {
			$key = (string) $key;
			if ( isset( $out[ $key ] ) || false === strpos( $key, 'image' ) || ! is_array( $v ) || ! isset( $v['url'] ) || ! is_string( $v['url'] ) || '' === $v['url'] ) {
				continue;
			}
			$out[ $key ] = false !== strpos( $key, 'background' ) ? array(
				'kind' => 'background',
				'id'   => isset( $v['id'] ) ? absint( $v['id'] ) : 0,
				'url'  => $v['url'],
				'alt'  => '',
			) : null;
		}
		return $out;
	}

	/**
	 * Whether an image widget's image is a logo or an icon: marked as one (the widget's CSS classes, or the library
	 * item's alt text, caption or title say logo or icon) or shown at 96 pixels or less.
	 *
	 * @param array $el    Element.
	 * @param array $image Image.
	 * @return bool
	 */
	private static function is_logo( $el, $image ) {
		if ( 'image' !== $image['kind'] ) {
			return false;
		}
		$id    = (int) $image['id'];
		$s     = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
		$marks = ( isset( $s['_css_classes'] ) && is_string( $s['_css_classes'] ) ? $s['_css_classes'] : '' ) . ' ' . $image['alt'] . ' ' . ( $id > 0 ? get_the_title( $id ) . ' ' . wp_get_attachment_caption( $id ) : '' );
		if ( preg_match( '/(^|[^a-z])(logo|icon)s?([^a-z]|$)/i', $marks ) ) {
			return true;
		}
		if ( isset( $s['width']['unit'], $s['width']['size'] ) && 'px' === $s['width']['unit'] && is_numeric( $s['width']['size'] ) && (float) $s['width']['size'] > 0 ) {
			return (float) $s['width']['size'] <= 96;
		}
		$meta = $id > 0 ? wp_get_attachment_metadata( $id ) : null;
		$w    = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$h    = is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		return $w > 0 && $w <= 96 && $h <= 96;
	}

	/**
	 * The words a widget shows: setting => array( kind, tag, text, url ) (an icon list's items as "icon_list.<n>").
	 *
	 * @param array $el Element.
	 * @return array
	 */
	private static function texts( $el ) {
		if ( 'widget' !== $el['elType'] ) {
			return array();
		}
		$w   = (string) $el['widgetType'];
		$out = array();
		$add = static function ( $key, $kind, $tag, $html, $url = null ) use ( &$out ) {
			$text = RRAI_Connect_Clone::plain( is_string( $html ) ? $html : '' );
			if ( '' === $text ) {
				return;
			}
			$out[ $key ] = array(
				'kind' => $kind,
				'tag'  => $tag,
				'text' => $text,
			);
			if ( null !== $url ) {
				$out[ $key ]['url'] = $url;
			}
		};
		$link = static function ( $v ) {
			return is_array( $v ) && isset( $v['url'] ) && is_string( $v['url'] ) ? $v['url'] : '';
		};
		if ( 'heading' === $w ) {
			$tag = self::setting( $el, 'header_size' );
			$add( 'title', 'text', is_string( $tag ) && preg_match( '/^(h[1-6]|div|span|p)$/', $tag ) ? $tag : 'h2', self::setting( $el, 'title' ) );
		} elseif ( 'text-editor' === $w ) {
			$add( 'editor', 'text', 'div', self::setting( $el, 'editor' ) );
		} elseif ( 'button' === $w ) {
			$add( 'text', 'button', null, self::setting( $el, 'text' ), $link( self::setting( $el, 'link' ) ) );
		} elseif ( 'image' === $w ) {
			if ( 'custom' === self::setting( $el, 'caption_source' ) ) {
				$add( 'caption', 'text', 'figcaption', self::setting( $el, 'caption' ) );
			}
		} elseif ( 'icon-list' === $w ) {
			foreach ( self::items( $el ) as $k => $item ) {
				$add( 'icon_list.' . $k, 'item', null, isset( $item['text'] ) ? $item['text'] : '', $link( isset( $item['link'] ) ? $item['link'] : null ) );
			}
		} elseif ( in_array( $w, array( 'icon-box', 'image-box' ), true ) ) {
			$tag = self::setting( $el, 'title_size' );
			$add( 'title_text', 'text', is_string( $tag ) && preg_match( '/^(h[1-6]|div|span|p)$/', $tag ) ? $tag : 'h3', self::setting( $el, 'title_text' ) );
			$add( 'description_text', 'text', 'p', self::setting( $el, 'description_text' ) );
		} elseif ( 'divider' === $w && 'line_text' === self::setting( $el, 'look' ) ) {
			$add( 'text', 'text', 'span', self::setting( $el, 'text' ) );
		}
		foreach ( $out as $key => $t ) {
			if ( null === $t['tag'] ) {
				unset( $out[ $key ]['tag'] );
			}
		}
		return $out;
	}

	/**
	 * An icon list's items as Elementor shows them.
	 *
	 * @param array $el Element.
	 * @return array
	 */
	private static function items( $el ) {
		$v = self::setting( $el, 'icon_list' );
		return is_array( $v ) ? array_values( array_filter( $v, 'is_array' ) ) : array();
	}

	/**
	 * Applies repeat counts (paths in the template) to a copy of its elements: child i of a repeated part is a copy of
	 * the template's child i modulo their number; the same for an icon list's items ("<path>:icon_list").
	 *
	 * @param array $elements   Elements.
	 * @param mixed $repeats    path => count.
	 * @param array $repeatable The template's repeatable parts.
	 * @return array|WP_Error
	 */
	private static function repeat( $elements, $repeats, $repeatable ) {
		if ( ! is_array( $repeats ) ) {
			return new WP_Error( 'rrai_invalid', 'repeats must be an object of path => count.', array( 'status' => 400 ) );
		}
		foreach ( $repeats as $path => $count ) {
			if ( ! isset( $repeatable[ (string) $path ] ) || ! is_int( $count ) || $count < 1 || $count > RRAI_Connect_Clone::MAX_REPEAT ) {
				return new WP_Error( 'rrai_invalid', 'Cannot repeat ' . $path . ' ' . wp_json_encode( $count ) . ' times: only a repeatable part, 1 to ' . RRAI_Connect_Clone::MAX_REPEAT . ' times.', array( 'status' => 400 ) );
			}
		}
		$out = array();
		foreach ( array_values( $elements ) as $i => $el ) {
			$out[] = self::repeat_el( $el, (string) $i, $repeats );
		}
		return $out;
	}

	/**
	 * An element with the repeats inside it applied.
	 *
	 * @param array  $el      Element.
	 * @param string $path    Template path.
	 * @param array  $repeats path => count.
	 * @return array
	 */
	private static function repeat_el( $el, $path, $repeats ) {
		$kids = array();
		foreach ( array_values( $el['elements'] ) as $j => $child ) {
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
			$new[] = self::repeat_el( $kid[1], $kid[0], $repeats );
		}
		$el['elements'] = $new;
		if ( isset( $repeats[ $path . ':icon_list' ] ) ) {
			$items = self::items( $el );
			$take  = array();
			for ( $k = 0; $k < $repeats[ $path . ':icon_list' ]; $k++ ) {
				$take[] = $items[ $k % count( $items ) ];
			}
			$el['settings']['icon_list'] = $take;
		}
		return $el;
	}

	/**
	 * Every element path and icon list item path of a copy (the parts that can be left out with null).
	 *
	 * @param array  $elements Elements.
	 * @param string $prefix   Parent path.
	 * @param array  $paths    Found.
	 */
	private static function paths( $elements, $prefix, &$paths ) {
		foreach ( array_values( $elements ) as $i => $el ) {
			$path           = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$paths[ $path ] = true;
			if ( 'widget' === $el['elType'] && 'icon-list' === $el['widgetType'] ) {
				foreach ( array_keys( self::items( $el ) ) as $k ) {
					$paths[ $path . ':icon_list.' . $k ] = true;
				}
			}
			self::paths( $el['elements'], $path, $paths );
		}
	}

	/**
	 * Fills the copy: every text, button and list item slot gets its new words or its part is left out (null), every
	 * image and background gets a library image or is flagged; logos are kept. Paths that are not slots, and slots left
	 * unfilled, are refused.
	 *
	 * @param array $elements Copy of the template (repeats applied).
	 * @param array $settings Page settings.
	 * @param array $fill     path => value.
	 * @param array $tables   New tables.
	 * @return array|WP_Error elements, settings, flagged, logos.
	 */
	private static function fill( $elements, $settings, $fill, $tables = array() ) {
		$slots = array();
		$rep   = array();
		self::walk( $elements, '', $slots, $rep );
		self::page_slots( $settings, $slots );
		$paths = array();
		self::paths( $elements, '', $paths );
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
			}
		}
		$inside  = static function ( $path ) use ( $removed ) {
			$element = explode( ':', $path )[0];
			foreach ( $removed as $r ) {
				if ( $element === $r || 0 === strpos( $element, $r . '.' ) || $path === $r || 0 === strpos( $path, $r . '.' ) ) {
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
			$path = (string) $path;
			if ( $inside( $path ) ) {
				continue;
			}
			if ( 'logo' === $slot['kind'] ) {
				$logos[] = $path;
				continue;
			}
			if ( 'image' === $slot['kind'] || 'background' === $slot['kind'] ) {
				if ( ! isset( $fill[ $path ] ) ) {
					$flagged[] = $path;
					continue;
				}
				$v = $fill[ $path ];
				$m = is_array( $v ) && isset( $v['id'] ) ? absint( $v['id'] ) : 0;
				if ( $m <= 0 || ! wp_attachment_is_image( $m ) ) {
					return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ' needs an image from the media library (id). Nothing was saved.', array( 'status' => 400 ) );
				}
				if ( 'image' === $slot['kind'] ) {
					// Elementor shows a library image's own alt text, never one saved in the page.
					$alt = trim( (string) get_post_meta( $m, '_wp_attachment_image_alt', true ) );
					if ( '' === $alt ) {
						return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ': Elementor shows the image\'s alt text from the media library, and this image has none. Set it there first. Nothing was saved.', array( 'status' => 400 ) );
					}
					if ( is_array( $v ) && isset( $v['alt'] ) && is_string( $v['alt'] ) && trim( $v['alt'] ) !== $alt ) {
						return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ': Elementor shows the image\'s alt text from the media library ("' . $alt . '"), not another one. Send the image without alt, or change it in the media library. Nothing was saved.', array( 'status' => 400 ) );
					}
				}
				$values[ $path ] = array( 'id' => $m );
				continue;
			}
			if ( ! array_key_exists( $path, $fill ) || null === $fill[ $path ] ) {
				$missing[] = $path;
				continue;
			}
			$v      = $fill[ $path ];
			$linked = in_array( $slot['kind'], array( 'button', 'item' ), true );
			$text   = $linked && is_array( $v ) ? ( isset( $v['text'] ) ? $v['text'] : null ) : $v;
			$tag    = isset( $slot['tag'] ) ? $slot['tag'] : '';
			if ( is_string( $text ) ) {
				$text = RRAI_Connect_Clone::no_codes(
					$text,
					array(
						'slot' => $path,
						'part' => 'heading' === $slot['widget'] ? 'heading' : RRAI_Connect_Clone::text_part( $slot['kind'], $tag ),
					)
				);
			}
			$html = is_string( $text ) ? self::words( $text, $tag, $linked || in_array( $tag, array( 'figcaption', 'span' ), true ) || ( 'heading' === $slot['widget'] ) ) : '';
			if ( '' === RRAI_Connect_Clone::plain( $html ) ) {
				$missing[] = $path;
				continue;
			}
			$values[ $path ] = array( 'html' => $html );
			if ( $linked && is_array( $v ) && isset( $v['url'] ) ) {
				$url = esc_url_raw( (string) $v['url'] );
				if ( '' === $url ) {
					return new WP_Error( 'rrai_invalid', 'Slot ' . $path . ': the address is not a valid address. Nothing was saved.', array( 'status' => 400 ) );
				}
				$values[ $path ]['url'] = $url;
			}
		}
		if ( $missing ) {
			return new WP_Error(
				'rrai_slots_missing',
				'The template\'s words would stay in these slots: ' . implode( ', ', $missing ) . '. Send new words for each, or null to leave the part out. Nothing was saved.',
				array(
					'status'  => 400,
					'missing' => $missing,
				)
			);
		}
		foreach ( $values as $path => $v ) {
			if ( 0 === strpos( $path, 'page:' ) ) {
				$settings[ substr( $path, 5 ) ] = self::library_image( $v['id'] );
			}
		}
		return array(
			'elements' => self::apply( $elements, '', $values, $removed, $tables ),
			'settings' => $settings,
			'flagged'  => $flagged,
			'logos'    => $logos,
		);
	}

	/**
	 * New words as safe HTML: in a text editor, paragraphs (split at blank lines), each with the few inline tags the
	 * Gutenberg clone allows; elsewhere one line.
	 *
	 * "[" is written as "&#x5B;", not as the "&#91;" of the Gutenberg clone: Elementor's element cache (on by default)
	 * keeps a text editor as a shortcode that the page expands with do_shortcode, which turns "&#91;" in its output
	 * back into "[", and WordPress's own do_shortcode on the_content then ran it ("[gallery]" became a gallery).
	 * do_shortcode never turns "&#x5B;" back, and a browser shows it as "[".
	 *
	 * @param string $text   Words.
	 * @param string $tag    Slot tag ('div' for a text editor).
	 * @param bool   $simple No links.
	 * @return string
	 */
	private static function words( $text, $tag, $simple ) {
		if ( 'div' !== $tag ) {
			return str_replace( '&#91;', '&#x5B;', RRAI_Connect_Clone::inline( $text, $simple ) );
		}
		$out = array();
		foreach ( preg_split( '/\R\s*\R/u', trim( $text ) ) as $para ) {
			$html = RRAI_Connect_Clone::inline( trim( $para ), false );
			if ( '' !== RRAI_Connect_Clone::plain( $html ) ) {
				$out[] = '<p>' . $html . '</p>';
			}
		}
		return str_replace( '&#91;', '&#x5B;', implode( "\n", $out ) );
	}

	/**
	 * A library image as Elementor stores it in a setting.
	 *
	 * @param int $id Attachment id.
	 * @return array
	 */
	private static function library_image( $id ) {
		return array(
			'url'    => (string) wp_get_attachment_url( $id ),
			'id'     => $id,
			'size'   => '',
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'source' => 'library',
		);
	}

	/**
	 * Writes the new words and images into the copy and leaves out the removed parts.
	 *
	 * @param array  $elements Elements.
	 * @param string $prefix   Parent path.
	 * @param array  $values   path => html (and url) or image id.
	 * @param array  $removed  Paths left out.
	 * @param array  $tables   New tables, placed after their section (top level only).
	 * @return array
	 */
	private static function apply( $elements, $prefix, $values, $removed, $tables = array() ) {
		$out = array();
		foreach ( array_values( $elements ) as $i => $el ) {
			$path = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$add  = '' === $prefix ? self::tables_after( $tables, $i, $el ) : array();
			if ( in_array( $path, $removed, true ) ) {
				array_push( $out, ...$add );
				continue;
			}
			if ( ! isset( $el['settings'] ) || ! is_array( $el['settings'] ) ) {
				$el['settings'] = array();
			}
			$w = 'widget' === $el['elType'] ? (string) $el['widgetType'] : '';
			if ( 'icon-list' === $w ) {
				$items = array();
				foreach ( self::items( $el ) as $k => $item ) {
					$ip = $path . ':icon_list.' . $k;
					if ( in_array( $ip, $removed, true ) ) {
						continue;
					}
					if ( isset( $values[ $ip ]['html'] ) ) {
						$item['text'] = $values[ $ip ]['html'];
					}
					if ( isset( $values[ $ip ]['url'] ) ) {
						$item['link']        = isset( $item['link'] ) && is_array( $item['link'] ) ? $item['link'] : array();
						$item['link']['url'] = $values[ $ip ]['url'];
					}
					$items[] = $item;
				}
				$el['settings']['icon_list'] = $items;
			}
			foreach ( $values as $vp => $v ) {
				$parts = explode( ':', $vp, 2 );
				if ( $parts[0] !== $path || ! isset( $parts[1] ) || 0 === strpos( $parts[1], 'icon_list.' ) ) {
					continue;
				}
				$key = $parts[1];
				if ( isset( $v['id'] ) ) {
					$el['settings'][ $key ] = self::library_image( $v['id'] );
					continue;
				}
				$el['settings'][ $key ] = $v['html'];
				if ( isset( $v['url'] ) ) {
					$l                         = self::setting( $el, 'link' );
					$el['settings']['link']        = is_array( $l ) ? $l : array();
					$el['settings']['link']['url'] = $v['url'];
				}
			}
			$el['elements'] = self::apply( $el['elements'], $path, $values, $removed );
			$out[]          = $el;
			array_push( $out, ...$add );
		}
		return $out;
	}

	/**
	 * The new tables placed after one section: each a new section of the same kind (a container, or a section with one
	 * full-width column) holding a Text Editor widget with a plain HTML table in a box that scrolls sideways (decided
	 * 2026-12-20). The table holds only table tags and the same inline tags as other new words, which WordPress's
	 * checks keep for the ReadRankAI Agent user (kses_changes checks it again before saving); "[" is written so no
	 * shortcode can run (see words()). Ids are given by finish().
	 *
	 * @param array $tables New tables.
	 * @param int   $i      The section.
	 * @param array $el     The template's section there.
	 * @return array
	 */
	private static function tables_after( $tables, $i, $el ) {
		$out = array();
		foreach ( $tables as $t ) {
			if ( $t['after'] !== $i ) {
				continue;
			}
			$widget = array(
				'id'         => '',
				'elType'     => 'widget',
				'widgetType' => 'text-editor',
				'isInner'    => false,
				'settings'   => array( 'editor' => str_replace( '&#91;', '&#x5B;', RRAI_Connect_Clone::table_html( $t, true ) ) ),
				'elements'   => array(),
			);
			if ( 'section' === ( isset( $el['elType'] ) ? $el['elType'] : '' ) ) {
				$out[] = array(
					'id'       => '',
					'elType'   => 'section',
					'isInner'  => false,
					'settings' => array(),
					'elements' => array(
						array(
							'id'       => '',
							'elType'   => 'column',
							'isInner'  => false,
							'settings' => array( '_column_size' => 100 ),
							'elements' => array( $widget ),
						),
					),
				);
			} else {
				$out[] = array(
					'id'       => '',
					'elType'   => 'container',
					'isInner'  => false,
					'settings' => array(),
					'elements' => array( $widget ),
				);
			}
		}
		return $out;
	}

	/**
	 * Every element id of some elements.
	 *
	 * @param array $elements Elements.
	 * @return array id => true
	 */
	private static function ids( $elements ) {
		$out = array();
		foreach ( is_array( $elements ) ? $elements : array() as $el ) {
			if ( is_array( $el ) ) {
				$out[ isset( $el['id'] ) ? (string) $el['id'] : '' ] = true;
				$out += self::ids( isset( $el['elements'] ) ? $el['elements'] : array() );
			}
		}
		return $out;
	}

	/**
	 * The copy made ready to save: every element and icon list item gets a new id (unlike any of the template's or of
	 * each other), a section whose number of columns changed gets equal columns again, and the clone's own marks go.
	 *
	 * @param array $elements Elements.
	 * @param array $taken    Ids in use.
	 * @return array
	 */
	private static function finish( $elements, $taken ) {
		$out = array();
		foreach ( $elements as $el ) {
			$el['id'] = self::new_id( $taken );
			if ( isset( $el['settings']['icon_list'] ) && is_array( $el['settings']['icon_list'] ) ) {
				foreach ( $el['settings']['icon_list'] as $k => $item ) {
					if ( is_array( $item ) ) {
						$el['settings']['icon_list'][ $k ]['_id'] = self::new_id( $taken );
					}
				}
			}
			if ( isset( $el['rrai_cols'] ) && $el['rrai_cols'] !== count( $el['elements'] ) && $el['elements'] ) {
				$size = (int) floor( 100 / count( $el['elements'] ) );
				foreach ( $el['elements'] as $k => $col ) {
					$el['elements'][ $k ]['settings']['_column_size'] = $size;
					$el['elements'][ $k ]['settings']['_inline_size'] = null;
				}
			}
			unset( $el['rrai_cols'], $el['rrai_shared'] );
			$el['elements'] = self::finish( $el['elements'], $taken );
			$out[]          = $el;
		}
		return $out;
	}

	/**
	 * A new Elementor id (as Elementor makes them: hexadecimal), not yet in use.
	 *
	 * @param array $taken Ids in use (the new one is added).
	 * @return string
	 */
	private static function new_id( &$taken ) {
		do {
			$id = dechex( wp_rand( 0x1000000, 0x7fffffff ) );
		} while ( isset( $taken[ $id ] ) );
		$taken[ $id ] = true;
		return $id;
	}

	/**
	 * Elements as handed to Elementor's save: elements that are no widgets carry an empty widget type (see clone_page).
	 *
	 * @param array $elements Elements.
	 * @return array
	 */
	private static function typed( $elements ) {
		foreach ( $elements as $k => $el ) {
			if ( 'widget' !== $el['elType'] ) {
				$elements[ $k ]['widgetType'] = '';
			}
			$elements[ $k ]['elements'] = self::typed( $el['elements'] );
		}
		return $elements;
	}

	/**
	 * At most $n characters.
	 *
	 * @param string $s Text.
	 * @param int    $n Characters.
	 * @return string
	 */
	private static function cut( $s, $n ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
	}
}
