<?php
/**
 * Fixes from the ReadRankAI Fix Center: the SEO title and description of Rank Math or Yoast, image alt text, Article
 * and FAQ schema, the canonical address and, on Elementor pages, heading levels, of one published post or page. Each
 * change answers with exactly what it replaced, and a rollback puts those values back. Content changes (alt text inside
 * the post) are saved as a revision; Elementor page data changes keep the page data they replaced.
 *
 * Since 1.3.0 the site keeps its own copy of what each fix replaced (post meta _rrai_fix_before, the newest 10 per page),
 * and a rollback puts back that copy. A rollback of a fix applied by an older version (no copy on the site) puts back
 * only the values that fix could have changed, cleaned like the fix itself: never anything else sent with it.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies and rolls back Fix Center changes (routes /fix/apply and /fix/rollback, signed like every other route).
 */
class RRAI_Connect_Fixes {

	const KINDS        = array( 'seo_meta', 'alt', 'schema', 'canonical', 'headings' );
	const ALT_META     = '_wp_attachment_image_alt';
	const MAX_IMAGES   = 60;
	const BEFORE_META  = '_rrai_fix_before';  // The site's own copies of what fixes replaced (1.3.0).
	const ROLLED_META  = '_rrai_fix_rolled';  // Copies already put back (a repeated rollback answers "already").
	const BEFORE_KEEP  = 10;                  // Fixes of one page that keep a copy.
	const BEFORE_BYTES = 4194304;             // At most 4 MB of copies per page (Elementor page data can be large).

	/**
	 * The published post or page a fix is for, when the ReadRankAI Agent user may edit it.
	 *
	 * @param array $p Request body.
	 * @return WP_Post|WP_Error
	 */
	private static function target( $p ) {
		$id   = isset( $p['post_id'] ) ? absint( $p['post_id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) || 'publish' !== $post->post_status ) {
			return new WP_Error( 'rrai_not_found', 'No such published post or page.', array( 'status' => 404 ) );
		}
		if ( ! empty( $post->post_password ) ) {
			return new WP_Error( 'rrai_protected', 'The page is password protected.', array( 'status' => 409 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot edit this page.', array( 'status' => 403 ) );
		}
		return $post;
	}

	/**
	 * One meta value as it is now, to put back on rollback.
	 *
	 * @param int    $object_id Post or attachment id.
	 * @param string $key       Meta key.
	 * @return array
	 */
	private static function meta_before( $object_id, $key ) {
		return array(
			'object_id' => (int) $object_id,
			'key'       => $key,
			'existed'   => metadata_exists( 'post', $object_id, $key ),
			'value'     => (string) get_post_meta( $object_id, $key, true ),
		);
	}

	/**
	 * The meta keys a fix may change (and a rollback may put back) for an object.
	 *
	 * @param int $object_id Post or attachment id.
	 * @param int $post_id   The post the fix is for.
	 * @return array
	 */
	private static function allowed_keys( $object_id, $post_id ) {
		if ( (int) $object_id === (int) $post_id ) {
			$keys = array( RRAI_Connect_Rest::SCHEMA_META, RRAI_Connect_Elementor::DATA_META );
			foreach ( array( 'rankmath', 'yoast' ) as $plugin ) {
				$keys[] = RRAI_Connect_Rest::SEO_META[ $plugin ]['title'];
				$keys[] = RRAI_Connect_Rest::SEO_META[ $plugin ]['description'];
				$keys[] = RRAI_Connect_Rest::SEO_EXTRA[ $plugin ]['canonical'];
			}
			return $keys;
		}
		return 'attachment' === get_post_type( $object_id ) ? array( self::ALT_META ) : array();
	}

	/**
	 * Plain text of a field, without tags and line breaks, at most $max characters.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Characters.
	 * @return string
	 */
	private static function line( $value, $max ) {
		$text = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * Route /fix/apply: one change to one post or page. Answers with what it replaced.
	 *
	 * @param array $p Request body: kind, post_id and the kind's fields.
	 * @return array|WP_Error
	 */
	public static function apply( $p ) {
		$kind = isset( $p['kind'] ) && is_string( $p['kind'] ) ? $p['kind'] : '';
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new WP_Error( 'rrai_invalid', 'Unknown fix.', array( 'status' => 400 ) );
		}
		$post = self::target( $p );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id       = (int) $post->ID;
		$seo      = RRAI_Connect_Rest::seo_plugins()['active'];
		$replaced = array(
			'meta'     => array(),
			'revision' => 0,
		);
		$applied  = array();
		$skipped  = array();

		if ( 'seo_meta' === $kind || 'canonical' === $kind ) {
			if ( 'none' === $seo ) {
				return new WP_Error( 'rrai_no_seo_plugin', 'Neither Rank Math nor Yoast is active.', array( 'status' => 409 ) );
			}
			$fields = array();
			if ( 'seo_meta' === $kind ) {
				foreach ( array(
					'title'       => 200,
					'description' => 320,
				) as $field => $max ) {
					if ( isset( $p[ $field ] ) && '' !== self::line( $p[ $field ], $max ) ) {
						$fields[ RRAI_Connect_Rest::SEO_META[ $seo ][ $field ] ] = array( $field, self::line( $p[ $field ], $max ) );
					}
				}
			} else {
				$url  = isset( $p['canonical'] ) && is_string( $p['canonical'] ) ? esc_url_raw( $p['canonical'] ) : '';
				$host = wp_parse_url( home_url(), PHP_URL_HOST );
				if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
					return new WP_Error( 'rrai_invalid', 'The canonical address must be on this site.', array( 'status' => 400 ) );
				}
				$fields[ RRAI_Connect_Rest::SEO_EXTRA[ $seo ]['canonical'] ] = array( 'canonical', $url );
			}
			if ( ! $fields ) {
				return new WP_Error( 'rrai_invalid', 'Nothing to change.', array( 'status' => 400 ) );
			}
			foreach ( $fields as $key => $field ) {
				$replaced['meta'][] = self::meta_before( $id, $key );
				update_post_meta( $id, $key, wp_slash( $field[1] ) );
				$applied[ $field[0] ] = $field[1];
			}
		} elseif ( 'headings' === $kind ) {
			if ( ! RRAI_Connect_Elementor::is_builder( $id ) ) {
				return new WP_Error( 'rrai_invalid', 'Heading levels are changed here on Elementor pages only.', array( 'status' => 409 ) );
			}
			$levels = array();
			foreach ( isset( $p['levels'] ) && is_array( $p['levels'] ) ? array_slice( $p['levels'], 0, 60, true ) : array() as $element => $level ) {
				if ( is_string( $element ) && preg_match( '/^[a-z0-9]{1,20}$/', $element ) && in_array( $level, RRAI_Connect_Elementor::LEVELS, true ) ) {
					$levels[ $element ] = $level;
				}
			}
			$before  = self::meta_before( $id, RRAI_Connect_Elementor::DATA_META );
			$changed = RRAI_Connect_Elementor::set_levels( $id, $levels );
			if ( ! $changed ) {
				return new WP_Error( 'rrai_invalid', 'No heading of this page needed a change.', array( 'status' => 409 ) );
			}
			$replaced['meta'][] = $before;
			$applied            = $changed;
		} elseif ( 'schema' === $kind ) {
			$before             = self::meta_before( $id, RRAI_Connect_Rest::SCHEMA_META );
			$replaced['meta'][] = $before;
			$data               = json_decode( $before['value'], true );
			$data               = is_array( $data ) ? $data : array();
			if ( ! empty( $p['article'] ) ) {
				// The page had no Article schema when it was checked: printed even when an SEO plugin is active.
				$data['article']     = true;
				$data['article_fix'] = true;
				$applied['article']  = true;
			}
			if ( isset( $p['faq'] ) && is_array( $p['faq'] ) ) {
				$faq = array();
				foreach ( array_slice( $p['faq'], 0, 20 ) as $item ) {
					$q = is_array( $item ) && isset( $item['question'] ) ? self::line( $item['question'], 300 ) : '';
					$a = is_array( $item ) && isset( $item['answer'] ) ? sanitize_textarea_field( (string) $item['answer'] ) : '';
					if ( '' !== $q && '' !== $a ) {
						$faq[] = array(
							'question' => $q,
							'answer'   => $a,
						);
					}
				}
				if ( $faq ) {
					$data['faq']    = $faq;
					$applied['faq'] = count( $faq );
				}
			}
			if ( ! $applied ) {
				return new WP_Error( 'rrai_invalid', 'Nothing to change.', array( 'status' => 400 ) );
			}
			update_post_meta( $id, RRAI_Connect_Rest::SCHEMA_META, wp_slash( wp_json_encode( $data ) ) );
		} else {
			$images = isset( $p['images'] ) && is_array( $p['images'] ) ? array_slice( $p['images'], 0, self::MAX_IMAGES ) : array();
			$inline = array();
			// Elementor pages: the media library items and the URL images the page data really shows.
			$el_urls = array();
			$el_ids  = array();
			$el_page = RRAI_Connect_Elementor::is_builder( $id ) ? RRAI_Connect_Elementor::read( $id ) : null;
			foreach ( $el_page ? $el_page['images'] : array() as $im ) {
				if ( $im['attachment_id'] > 0 ) {
					$el_ids[ $im['attachment_id'] ] = true;
				}
			}
			$el_done = false;
			foreach ( $images as $image ) {
				if ( ! is_array( $image ) || ! isset( $image['where'] ) || 'elementor' !== $image['where'] || ! $el_page ) {
					continue;
				}
				$aid = isset( $image['attachment_id'] ) ? absint( $image['attachment_id'] ) : 0;
				$alt = isset( $image['alt'] ) ? self::line( $image['alt'], 250 ) : '';
				if ( '' === $alt ) {
					continue;
				}
				if ( $aid > 0 && isset( $el_ids[ $aid ] ) ) {
					if ( ! current_user_can( 'edit_post', $aid ) ) {
						$skipped[ 'att:' . $aid ] = 'forbidden';   // The agent may not edit this image.
						continue;
					}
					$replaced['meta'][] = self::meta_before( $aid, self::ALT_META );
					update_post_meta( $aid, self::ALT_META, wp_slash( $alt ) );
					$applied[ 'att:' . $aid ] = $alt;
					$el_done                  = true;
				} elseif ( 0 === $aid && isset( $image['element'], $image['key'] ) && is_string( $image['element'] ) && is_string( $image['key'] ) ) {
					$el_urls[ $image['element'] . '|' . $image['key'] ] = $alt;
				}
			}
			if ( $el_urls ) {
				$before  = self::meta_before( $id, RRAI_Connect_Elementor::DATA_META );
				$changed = RRAI_Connect_Elementor::set_url_alts( $id, $el_urls );
				if ( $changed ) {
					$replaced['meta'][] = $before;
					foreach ( $changed as $k => $v ) {
						$applied[ 'el:' . $k ] = $v;
					}
				}
			}
			if ( $el_done ) {
				RRAI_Connect_Elementor::flush( $id );
			}
			foreach ( $images as $image ) {
				$aid = is_array( $image ) && isset( $image['attachment_id'] ) ? absint( $image['attachment_id'] ) : 0;
				$alt = is_array( $image ) && isset( $image['alt'] ) ? self::line( $image['alt'], 250 ) : '';
				if ( $aid <= 0 || '' === $alt || ! wp_attachment_is_image( $aid ) || ( isset( $image['where'] ) && 'elementor' === $image['where'] ) ) {
					continue;
				}
				if ( isset( $image['where'] ) && 'featured' === $image['where'] ) {
					if ( (int) get_post_thumbnail_id( $id ) !== $aid ) {
						continue;
					}
					if ( ! current_user_can( 'edit_post', $aid ) ) {
						$skipped[ 'att:' . $aid ] = 'forbidden';   // The agent may not edit this image.
						continue;
					}
					$replaced['meta'][] = self::meta_before( $aid, self::ALT_META );
					update_post_meta( $aid, self::ALT_META, wp_slash( $alt ) );
					$applied[ 'att:' . $aid ] = $alt;
				} else {
					$inline[ $aid ] = $alt;
				}
			}
			if ( $inline ) {
				// Images in the content carry their own alt attribute: set it where it is empty, as a new revision.
				$tags    = new WP_HTML_Tag_Processor( $post->post_content );
				$changed = 0;
				$wants   = array();
				while ( $tags->next_tag( 'img' ) ) {
					$class = (string) $tags->get_attribute( 'class' );
					if ( ! preg_match( '/\bwp-image-(\d+)\b/', $class, $m ) || ! isset( $inline[ (int) $m[1] ] ) ) {
						continue;
					}
					$now = $tags->get_attribute( 'alt' );
					if ( is_string( $now ) && '' !== trim( $now ) ) {
						continue;
					}
					$tags->set_attribute( 'alt', $inline[ (int) $m[1] ] );
					$wants[ 'img:' . $m[1] ] = $inline[ (int) $m[1] ];
					++$changed;
				}
				// The alt text inside the content means saving the post. The agent has no unfiltered_html, so kses runs
				// on that save: when the post holds HTML kses would remove, the content is left as it is.
				$blocked = $changed ? RRAI_Connect_Rest::kses_blocked( $post, array( 'post_content' => $tags->get_updated_html() ) ) : '';
				if ( '' !== $blocked ) {
					foreach ( array_keys( $wants ) as $k ) {
						$skipped[ $k ] = $blocked;
					}
					$changed = 0;
				} else {
					$applied += $wants;
				}
				if ( $changed ) {
					$replaced['revision'] = self::save_revision( $id );
					if ( ! $replaced['revision'] ) {
						$replaced['content'] = $post->post_content;
					}
					$result = wp_update_post(
						array(
							'ID'           => $id,
							'post_content' => wp_slash( $tags->get_updated_html() ),
						),
						true
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
			}
			if ( ! $applied ) {
				if ( in_array( RRAI_Connect_Rest::KSES_REASON, $skipped, true ) ) {
					return new WP_Error( 'rrai_kses', RRAI_Connect_Rest::kses_message(), array( 'status' => 409 ) );
				}
				if ( $skipped ) {
					return new WP_Error( 'rrai_forbidden', 'The ReadRankAI Agent user cannot edit these images.', array( 'status' => 403 ) );
				}
				return new WP_Error( 'rrai_invalid', 'No image of this page needed alt text.', array( 'status' => 409 ) );
			}
		}
		$out = array(
			'ok'        => true,
			'kind'      => $kind,
			'post_id'   => $id,
			'seo'       => $seo,
			'applied'   => $applied,
			'replaced'  => $replaced,
			'before_id' => self::keep( $id, $replaced ),
		);
		if ( $skipped ) {
			$out['skipped'] = $skipped;
			if ( in_array( RRAI_Connect_Rest::KSES_REASON, $skipped, true ) ) {
				$out['message'] = RRAI_Connect_Rest::kses_message();
			}
		}
		return $out;
	}

	/**
	 * A fingerprint of what a fix replaced, to find the site's copy of it when only the values are sent back.
	 *
	 * @param array $replaced What the fix replaced.
	 * @return string
	 */
	private static function fingerprint( $replaced ) {
		return md5( (string) wp_json_encode( $replaced ) );
	}

	/**
	 * Keeps the site's own copy of what a fix replaced and returns its id.
	 *
	 * @param int   $post_id  The page the fix is for.
	 * @param array $replaced What the fix replaced.
	 * @return string
	 */
	private static function keep( $post_id, $replaced ) {
		$list   = get_post_meta( $post_id, self::BEFORE_META, true );
		$list   = is_array( $list ) ? array_values( $list ) : array();
		$id     = wp_generate_uuid4();
		$list[] = array(
			'id'       => $id,
			'hash'     => self::fingerprint( $replaced ),
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'replaced' => $replaced,
		);
		$list   = array_slice( $list, -self::BEFORE_KEEP );
		$size   = strlen( maybe_serialize( $list ) );
		while ( $size > self::BEFORE_BYTES && isset( $list[1] ) ) {
			array_shift( $list );
			$size = strlen( maybe_serialize( $list ) );
		}
		update_post_meta( $post_id, self::BEFORE_META, wp_slash( $list ) );
		return $id;
	}

	/**
	 * A meta value sent back for a fix applied before 1.3.0, cleaned like the fix that changed it. Null when the
	 * value cannot be one this plugin wrote (it is then left as it is).
	 *
	 * @param string $key   Meta key.
	 * @param string $value Value sent.
	 * @return string|null
	 */
	private static function clean_meta( $key, $value ) {
		$text_keys = array( self::ALT_META );
		$url_keys  = array();
		foreach ( array( 'rankmath', 'yoast' ) as $plugin ) {
			$text_keys[] = RRAI_Connect_Rest::SEO_META[ $plugin ]['title'];
			$text_keys[] = RRAI_Connect_Rest::SEO_META[ $plugin ]['description'];
			$url_keys[]  = RRAI_Connect_Rest::SEO_EXTRA[ $plugin ]['canonical'];
		}
		if ( in_array( $key, $text_keys, true ) ) {
			return sanitize_text_field( $value );
		}
		if ( in_array( $key, $url_keys, true ) ) {
			if ( '' === $value ) {
				return '';
			}
			$url = esc_url_raw( $value );
			return ( '' !== $url && wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) ? $url : null;
		}
		if ( RRAI_Connect_Rest::SCHEMA_META === $key ) {
			if ( '' === $value ) {
				return '';
			}
			$data = json_decode( $value, true );
			if ( ! is_array( $data ) ) {
				return null;
			}
			$out = array();
			foreach ( array( 'article', 'article_fix' ) as $flag ) {
				if ( isset( $data[ $flag ] ) ) {
					$out[ $flag ] = ! empty( $data[ $flag ] );
				}
			}
			if ( isset( $data['faq'] ) && is_array( $data['faq'] ) ) {
				$out['faq'] = array();
				foreach ( array_slice( $data['faq'], 0, 20 ) as $item ) {
					$q = is_array( $item ) && isset( $item['question'] ) ? self::line( $item['question'], 300 ) : '';
					$a = is_array( $item ) && isset( $item['answer'] ) && is_scalar( $item['answer'] ) ? sanitize_textarea_field( (string) $item['answer'] ) : '';
					if ( '' !== $q && '' !== $a ) {
						$out['faq'][] = array(
							'question' => $q,
							'answer'   => function_exists( 'mb_substr' ) ? mb_substr( $a, 0, 2000 ) : substr( $a, 0, 2000 ),
						);
					}
				}
			}
			return (string) wp_json_encode( $out );
		}
		return null;
	}

	/**
	 * Saves the post as it is now as a revision and returns its id (0 when revisions are off).
	 *
	 * @param int $id Post id.
	 * @return int
	 */
	private static function save_revision( $id ) {
		if ( ! wp_revisions_enabled( get_post( $id ) ) ) {
			return 0;
		}
		$rev = wp_save_post_revision( $id );
		if ( ! $rev ) {
			// No change since the newest revision: that one is the post as it is now.
			$list = wp_get_post_revisions(
				$id,
				array(
					'numberposts' => 1,
					'orderby'     => 'ID',
					'order'       => 'DESC',
				)
			);
			$rev  = $list ? (int) key( $list ) : 0;
		}
		return (int) $rev;
	}

	/**
	 * Route /fix/rollback: puts back what /fix/apply replaced (meta values, and the content from its revision). Body:
	 * post_id, and before_id (1.3.0) or replaced (as /fix/apply answered it). The site's own copy is used when there is
	 * one (found by before_id, or by the replaced values); without one (a fix applied before 1.3.0) the values sent are
	 * cleaned first and only the fields a fix can change are put back.
	 *
	 * @param array $p Request body.
	 * @return array|WP_Error
	 */
	public static function rollback( $p ) {
		$post = self::target( $p );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id     = (int) $post->ID;
		$sent   = isset( $p['replaced'] ) && is_array( $p['replaced'] ) ? $p['replaced'] : array();
		$bid    = isset( $p['before_id'] ) && is_string( $p['before_id'] ) ? $p['before_id'] : '';
		$hash   = self::fingerprint( $sent );
		$list   = get_post_meta( $id, self::BEFORE_META, true );
		$list   = is_array( $list ) ? array_values( $list ) : array();
		$rolled = get_post_meta( $id, self::ROLLED_META, true );
		$rolled = is_array( $rolled ) ? $rolled : array();
		$at     = null;
		foreach ( $list as $i => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'], $item['hash'], $item['replaced'] ) ) {
				continue;
			}
			if ( '' !== $bid ? $item['id'] === $bid : $item['hash'] === $hash ) {
				$at = $i;
			}
		}
		if ( null === $at ) {
			if ( in_array( '' !== $bid ? $bid : $hash, $rolled, true ) ) {
				return array(
					'ok'       => true,
					'post_id'  => $id,
					'restored' => array(),
					'already'  => true,
				);
			}
			if ( '' !== $bid ) {
				return new WP_Error( 'rrai_not_found', 'There is no saved copy of this fix to go back to.', array( 'status' => 404 ) );
			}
			return self::restore( $id, $sent, false );
		}
		$entry  = $list[ $at ];
		$result = self::restore( $id, (array) $entry['replaced'], true );
		if ( ! is_wp_error( $result ) ) {
			array_splice( $list, $at, 1 );
			update_post_meta( $id, self::BEFORE_META, wp_slash( $list ) );
			$rolled[] = (string) $entry['id'];
			$rolled[] = (string) $entry['hash'];
			update_post_meta( $id, self::ROLLED_META, array_slice( $rolled, -40 ) );
		}
		return $result;
	}

	/**
	 * Puts back what a fix replaced.
	 *
	 * @param int   $id       The page the fix is for.
	 * @param array $replaced What the fix replaced.
	 * @param bool  $trusted  The site's own copy (put back as it is), or values sent back (cleaned first).
	 * @return array|WP_Error
	 */
	private static function restore( $id, $replaced, $trusted ) {
		$restored = array();
		$skipped  = array();
		foreach ( isset( $replaced['meta'] ) && is_array( $replaced['meta'] ) ? array_slice( $replaced['meta'], 0, self::MAX_IMAGES + 5 ) : array() as $m ) {
			$object = is_array( $m ) && isset( $m['object_id'] ) ? absint( $m['object_id'] ) : 0;
			$key    = is_array( $m ) && isset( $m['key'] ) && is_string( $m['key'] ) ? $m['key'] : '';
			if ( $object <= 0 || ! in_array( $key, self::allowed_keys( $object, $id ), true ) ) {
				continue;
			}
			if ( $object !== $id && self::ALT_META === $key && ! current_user_can( 'edit_post', $object ) ) {
				continue;
			}
			$value    = isset( $m['value'] ) && is_scalar( $m['value'] ) ? (string) $m['value'] : '';
			$elements = RRAI_Connect_Elementor::DATA_META === $key;
			if ( $trusted ) {
				if ( empty( $m['existed'] ) ) {
					delete_post_meta( $object, $key );
				} else {
					update_post_meta( $object, $key, wp_slash( $value ) );
				}
			} elseif ( $elements ) {
				// Only the heading levels and image alt texts of the page data sent are put back.
				if ( empty( $m['existed'] ) || ! RRAI_Connect_Elementor::restore_fix_fields( $object, $value ) ) {
					$skipped[] = $object . ':' . $key;
					continue;
				}
			} elseif ( empty( $m['existed'] ) ) {
				delete_post_meta( $object, $key );
			} else {
				$value = self::clean_meta( $key, $value );
				if ( null === $value ) {
					$skipped[] = $object . ':' . $key;
					continue;
				}
				update_post_meta( $object, $key, wp_slash( $value ) );
			}
			if ( $elements ) {
				RRAI_Connect_Elementor::flush( $object );
			}
			$restored[] = $object . ':' . $key;
		}
		// Putting the content back saves the post, and kses runs on that save (the agent has no unfiltered_html): when
		// the post as it is now, or the version to put back, holds HTML kses would remove, the content is left as it is
		// and the meta above is still put back.
		$message = '';
		$rev     = isset( $replaced['revision'] ) ? absint( $replaced['revision'] ) : 0;
		$post    = get_post( $id );
		if ( $rev > 0 ) {
			$revision = wp_get_post_revision( $rev );
			if ( ! $revision || (int) $revision->post_parent !== $id ) {
				return new WP_Error( 'rrai_invalid', 'That revision is not of this page.', array( 'status' => 409 ) );
			}
			$fields = array(
				'post_title'   => $revision->post_title,
				'post_content' => $revision->post_content,
				'post_excerpt' => $revision->post_excerpt,
			);
			if ( '' !== RRAI_Connect_Rest::kses_blocked( $post, $fields ) ) {
				$skipped[] = 'revision:' . $rev;
				$message   = RRAI_Connect_Rest::kses_message();
			} elseif ( ! wp_restore_post_revision( $rev ) ) {
				return new WP_Error( 'rrai_failed', 'The revision could not be restored.', array( 'status' => 500 ) );
			} else {
				$restored[] = 'revision:' . $rev;
			}
		} elseif ( isset( $replaced['content'] ) && is_string( $replaced['content'] ) ) {
			$content = wp_kses_post( $replaced['content'] );
			if ( '' !== RRAI_Connect_Rest::kses_blocked( $post, array( 'post_content' => $content ) ) ) {
				$skipped[] = 'content';
				$message   = RRAI_Connect_Rest::kses_message();
			} else {
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => wp_slash( $content ),
					)
				);
				$restored[] = 'content';
			}
		}
		$out = array(
			'ok'       => true,
			'post_id'  => $id,
			'restored' => $restored,
		);
		if ( $skipped ) {
			$out['skipped'] = $skipped;
		}
		if ( '' !== $message ) {
			$out['message'] = $message;
		}
		return $out;
	}
}
