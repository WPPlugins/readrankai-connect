<?php
/**
 * Elementor pages: the images and headings the page really shows come from Elementor's page data (_elementor_data),
 * not from the post content. The weekly site check reads them from there, and Fix Center fixes write there: alt text
 * (the media library's alt for library images, the widget's own alt for images inserted from a URL) and the level of
 * heading widgets. Every write answers with the page data it replaced, so a rollback puts it back exactly.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes Elementor page data.
 */
class RRAI_Connect_Elementor {

	const DATA_META  = '_elementor_data';
	const CACHE_META = '_elementor_element_cache';
	const MAX_DATA   = 2097152; // 2 MB of page data at most, so a rollback copy stays small.
	const LEVELS     = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );

	/**
	 * Whether the page is built with Elementor (and Elementor is active, so the page shows that data).
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_builder( $post_id ) {
		return defined( 'ELEMENTOR_VERSION' ) && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) && '' !== (string) get_post_meta( $post_id, self::DATA_META, true );
	}

	/**
	 * The page data as an array (elements), or null.
	 *
	 * @param int $post_id Post id.
	 * @return array|null
	 */
	public static function data( $post_id ) {
		$raw  = (string) get_post_meta( $post_id, self::DATA_META, true );
		$data = '' !== $raw && strlen( $raw ) <= self::MAX_DATA ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Calls $callback( &$element ) for every element, in page order.
	 *
	 * @param array    $elements Elements.
	 * @param callable $callback Callback.
	 */
	private static function walk( array &$elements, $callback ) {
		foreach ( $elements as &$el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$callback( $el );
			if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
				self::walk( $el['elements'], $callback );
			}
		}
		unset( $el );
	}

	/**
	 * The image settings of a widget that are shown as an image with alt text: key => array( id, url, alt ).
	 * Backgrounds are left out (they have no alt text).
	 *
	 * @param array $el Element.
	 * @return array
	 */
	private static function image_settings( array $el ) {
		$out      = array();
		$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
		foreach ( $settings as $key => $value ) {
			if ( ! is_string( $key ) || ! is_array( $value ) || ! isset( $value['url'] ) || ! is_string( $value['url'] ) || '' === $value['url'] ) {
				continue;
			}
			if ( 'image' !== $key && '_image' !== substr( $key, -6 ) ) {
				continue;
			}
			if ( false !== strpos( $key, 'background' ) || 0 === strpos( $key, 'bg_' ) || false !== strpos( $key, '_bg_' ) ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * A heading widget's level and text: array( level, text, kind ) or null. Classic "heading" widgets and the
	 * atomic "e-heading" ones of Elementor 4.
	 *
	 * @param array $el Element.
	 * @return array|null
	 */
	private static function heading( array $el ) {
		$type = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';
		$s    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
		if ( 'heading' === $type ) {
			$tag  = isset( $s['header_size'] ) && is_string( $s['header_size'] ) ? $s['header_size'] : 'h2';
			$text = isset( $s['title'] ) && is_string( $s['title'] ) ? $s['title'] : '';
			$kind = 'classic';
		} elseif ( 'e-heading' === $type ) {
			$tag  = isset( $s['tag']['value'] ) && is_string( $s['tag']['value'] ) ? $s['tag']['value'] : 'h2';
			$text = isset( $s['title']['value'] ) && is_string( $s['title']['value'] ) ? $s['title']['value'] : '';
			$kind = 'atomic';
		} else {
			return null;
		}
		if ( ! in_array( $tag, self::LEVELS, true ) ) {
			return null;
		}
		return array(
			'level' => (int) substr( $tag, 1 ),
			'text'  => trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ),
			'kind'  => $kind,
		);
	}

	/**
	 * The alt text an image shows on the page, as Elementor prints it (the media library's alt, else the widget's own).
	 *
	 * @param array $image Image setting (id, url, alt).
	 * @return string
	 */
	private static function alt_of( array $image ) {
		$id = isset( $image['id'] ) ? absint( $image['id'] ) : 0;
		if ( $id > 0 && wp_attachment_is_image( $id ) ) {
			return (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		}
		return isset( $image['alt'] ) && is_string( $image['alt'] ) ? $image['alt'] : '';
	}

	/**
	 * What the site check reads from an Elementor page: images (src, alt, attachment id, where, element, key, caption,
	 * the media title) and headings (level, text, element), in page order.
	 *
	 * @param int $post_id Post id.
	 * @return array|null
	 */
	public static function read( $post_id ) {
		$data = self::data( $post_id );
		if ( null === $data ) {
			return null;
		}
		$images   = array();
		$headings = array();
		self::walk(
			$data,
			function ( &$el ) use ( &$images, &$headings ) {
				if ( 'widget' !== ( isset( $el['elType'] ) ? $el['elType'] : '' ) || count( $images ) > 200 ) {
					return;
				}
				$id = isset( $el['id'] ) ? (string) $el['id'] : '';
				$h  = self::heading( $el );
				if ( $h ) {
					$headings[] = array(
						'level'   => $h['level'],
						'text'    => $h['text'],
						'element' => $id,
					);
				}
				foreach ( self::image_settings( $el ) as $key => $image ) {
					$aid      = isset( $image['id'] ) ? absint( $image['id'] ) : 0;
					$caption  = isset( $el['settings']['caption'] ) && is_string( $el['settings']['caption'] ) ? $el['settings']['caption'] : '';
					$images[] = array(
						'src'           => (string) $image['url'],
						'alt'           => self::alt_of( $image ),
						'attachment_id' => $aid > 0 && wp_attachment_is_image( $aid ) ? $aid : 0,
						'where'         => 'elementor',
						'element'       => $id,
						'key'           => (string) $key,
						'caption'       => '' !== $caption ? $caption : ( $aid > 0 ? (string) wp_get_attachment_caption( $aid ) : '' ),
						'media_title'   => $aid > 0 ? (string) get_the_title( $aid ) : '',
					);
				}
			}
		);
		return array(
			'images'   => $images,
			'headings' => $headings,
		);
	}

	/**
	 * Saves changed page data (slashed as Elementor saves it) and drops Elementor's cached widget output for the page.
	 *
	 * @param int   $post_id Post id.
	 * @param array $data    Elements.
	 */
	public static function save( $post_id, array $data ) {
		update_post_meta( $post_id, self::DATA_META, wp_slash( wp_json_encode( $data ) ) );
		self::flush( $post_id );
	}

	/**
	 * Drops Elementor's cached output of the page, so the next view prints the page data as it is now.
	 *
	 * @param int $post_id Post id.
	 */
	public static function flush( $post_id ) {
		delete_post_meta( $post_id, self::CACHE_META );
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) && method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/**
	 * Sets the alt text of images inserted from a URL (no media library item) in the page data.
	 *
	 * @param int   $post_id Post id.
	 * @param array $alts    "element|key" => alt text.
	 * @return array Changed "element|key" => alt text.
	 */
	public static function set_url_alts( $post_id, array $alts ) {
		$data = self::data( $post_id );
		if ( null === $data || ! $alts ) {
			return array();
		}
		$changed = array();
		self::walk(
			$data,
			function ( &$el ) use ( $alts, &$changed ) {
				$id = isset( $el['id'] ) ? (string) $el['id'] : '';
				foreach ( self::image_settings( $el ) as $key => $image ) {
					$k = $id . '|' . $key;
					if ( isset( $alts[ $k ] ) && empty( $image['id'] ) && '' === trim( isset( $image['alt'] ) && is_string( $image['alt'] ) ? $image['alt'] : '' ) ) {
						$el['settings'][ $key ]['alt'] = $alts[ $k ];
						$changed[ $k ]                 = $alts[ $k ];
					}
				}
			}
		);
		if ( $changed ) {
			self::save( $post_id, $data );
		}
		return $changed;
	}

	/**
	 * Rollback of a fix applied before 1.3.0 (the site kept no copy): from the page data sent back, only the heading
	 * levels and the alt texts of images inserted from a URL are put back, into the page data as it is now. Everything
	 * else in the page stays as it is. False when the data sent is not page data.
	 *
	 * @param int    $post_id Post id.
	 * @param string $raw     Page data sent back (JSON).
	 * @return bool
	 */
	public static function restore_fix_fields( $post_id, $raw ) {
		$sent = '' !== $raw && strlen( $raw ) <= self::MAX_DATA ? json_decode( $raw, true ) : null;
		$data = self::data( $post_id );
		if ( ! is_array( $sent ) || null === $data ) {
			return false;
		}
		$want = array();
		self::walk(
			$sent,
			function ( &$el ) use ( &$want ) {
				$id = isset( $el['id'] ) && is_string( $el['id'] ) ? $el['id'] : '';
				if ( ! preg_match( '/^[a-z0-9]{1,20}$/', $id ) ) {
					return;
				}
				$h = self::heading( $el );
				if ( $h ) {
					$want[ $id ]['level'] = 'h' . $h['level'];
				}
				foreach ( self::image_settings( $el ) as $key => $image ) {
					if ( empty( $image['id'] ) ) {
						$want[ $id ]['alt'][ $key ] = isset( $image['alt'] ) && is_string( $image['alt'] ) ? sanitize_text_field( $image['alt'] ) : '';
					}
				}
			}
		);
		$changed = false;
		self::walk(
			$data,
			function ( &$el ) use ( $want, &$changed ) {
				$id = isset( $el['id'] ) ? (string) $el['id'] : '';
				if ( ! isset( $want[ $id ] ) ) {
					return;
				}
				$h = self::heading( $el );
				if ( $h && isset( $want[ $id ]['level'] ) && 'h' . $h['level'] !== $want[ $id ]['level'] ) {
					if ( 'classic' === $h['kind'] ) {
						$el['settings']['header_size'] = $want[ $id ]['level'];
					} else {
						$el['settings']['tag'] = array(
							'$$type' => 'string',
							'value'  => $want[ $id ]['level'],
						);
					}
					$changed = true;
				}
				foreach ( self::image_settings( $el ) as $key => $image ) {
					if ( empty( $image['id'] ) && isset( $want[ $id ]['alt'][ $key ] ) ) {
						$now = isset( $image['alt'] ) && is_string( $image['alt'] ) ? $image['alt'] : '';
						if ( $now !== $want[ $id ]['alt'][ $key ] ) {
							$el['settings'][ $key ]['alt'] = $want[ $id ]['alt'][ $key ];
							$changed                       = true;
						}
					}
				}
			}
		);
		if ( $changed ) {
			self::save( $post_id, $data );
		}
		return true;
	}

	/**
	 * Sets the level of heading widgets.
	 *
	 * @param int   $post_id Post id.
	 * @param array $levels  Element id => h1 to h6.
	 * @return array Changed element id => level.
	 */
	public static function set_levels( $post_id, array $levels ) {
		$data = self::data( $post_id );
		if ( null === $data || ! $levels ) {
			return array();
		}
		$changed = array();
		self::walk(
			$data,
			function ( &$el ) use ( $levels, &$changed ) {
				$id = isset( $el['id'] ) ? (string) $el['id'] : '';
				$h  = '' !== $id && isset( $levels[ $id ] ) ? self::heading( $el ) : null;
				if ( ! $h || 'h' . $h['level'] === $levels[ $id ] ) {
					return;
				}
				if ( 'classic' === $h['kind'] ) {
					$el['settings']['header_size'] = $levels[ $id ];
				} else {
					$el['settings']['tag'] = array(
						'$$type' => 'string',
						'value'  => $levels[ $id ],
					);
				}
				$changed[ $id ] = $levels[ $id ];
			}
		);
		if ( $changed ) {
			self::save( $post_id, $data );
		}
		return $changed;
	}
}
