<?php
/**
 * The ReadRankAI block (1.4.0): an answer, FAQ or table ReadRankAI adds to an existing post or page at a chosen
 * place, and takes out again in one click. On a block page it is a core Group block (named "ReadRankAI: Answer",
 * "ReadRankAI: FAQ" or "ReadRankAI: Table" in the editor's list view) holding core blocks only, so it looks like the
 * theme, the owner can edit it like any group, and it stays readable without the plugin. On a classic post it is
 * plain HTML in a div.
 *
 * Exactness: the block's markup is put into the stored content at one byte position and nothing else in the content
 * is rewritten. kses checks the inserted markup (the agent has no unfiltered_html); the rest of the page is the
 * owner's own content and is kept exactly as it is (an embed the agent could not save itself stays). Removing takes
 * out exactly the block and the line break it came with, so the page is byte for byte what it was. When the owner
 * edited the block since, it is not removed blindly: the answer says so, and the copy kept from before the insert is
 * put back only when ReadRankAI asks for it (restore_kept). Elementor pages get the block in 1.4.1.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inserting and removing the ReadRankAI block.
 */
class RRAI_Connect_Block {

	const META  = '_rrai_blocks'; // Block id => what was inserted, where, and the content before.
	const KEEP  = 20;             // Blocks remembered per post.
	const KINDS = array(
		'answer' => 'Answer',
		'faq'    => 'FAQ',
		'table'  => 'Table',
	);
	// The block delimiter pattern of WordPress's own block parser (WP_Block_Parser::next_token).
	const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * The blocks of some content with their byte positions: a tree of array( name, attrs, start, end, children ).
	 * start is where the opening comment begins, end where the closing comment ends.
	 *
	 * @param string $content Block markup.
	 * @return array Top-level blocks.
	 */
	public static function tree( $content ) {
		$root  = array( 'children' => array() );
		$stack = array( &$root );
		if ( preg_match_all( self::DELIMITER, $content, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m as $token ) {
				$name  = ( isset( $token['namespace'][0] ) && '' !== $token['namespace'][0] ? $token['namespace'][0] : 'core/' ) . $token['name'][0];
				$at    = $token[0][1];
				$after = $at + strlen( $token[0][0] );
				if ( isset( $token['closer'][0] ) && '/' === $token['closer'][0] ) {
					if ( count( $stack ) > 1 ) {
						$open        = &$stack[ count( $stack ) - 1 ];
						$open['end'] = $after;
						unset( $open );
						array_pop( $stack );
					}
					continue;
				}
				$attrs = isset( $token['attrs'][0] ) && '' !== $token['attrs'][0] ? json_decode( $token['attrs'][0], true ) : array();
				$node  = array(
					'name'     => $name,
					'attrs'    => is_array( $attrs ) ? $attrs : array(),
					'start'    => $at,
					'end'      => $after,
					'children' => array(),
				);
				$parent               = &$stack[ count( $stack ) - 1 ];
				$parent['children'][] = $node;
				if ( ! ( isset( $token['void'][0] ) && '/' === $token['void'][0] ) ) {
					$stack[] = &$parent['children'][ count( $parent['children'] ) - 1 ];
				}
				unset( $parent );
			}
		}
		return $root['children'];
	}

	/**
	 * A heading's text as it is compared: tags out, entities decoded, spaces collapsed, lower case.
	 *
	 * @param string $html Heading HTML.
	 * @return string
	 */
	private static function heading_text( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Where a place is in the content: array( offset, sep ) with sep "after" (the block goes in as "\n\n" + markup)
	 * or "before" (markup + "\n\n"), or a WP_Error.
	 *
	 * @param string $content Content.
	 * @param array  $place   after_heading (text), position (index among top-level blocks, 0 is the start) or end.
	 * @param bool   $blocks  Whether the content is blocks.
	 * @return array|WP_Error
	 */
	private static function locate( $content, $place, $blocks ) {
		if ( isset( $place['after_heading'] ) && is_string( $place['after_heading'] ) && '' !== trim( $place['after_heading'] ) ) {
			$want  = self::heading_text( $place['after_heading'] );
			$found = array();
			if ( $blocks ) {
				$walk = function ( $nodes ) use ( &$walk, &$found, $content, $want ) {
					foreach ( $nodes as $node ) {
						if ( 'core/heading' === $node['name'] && self::heading_text( substr( $content, $node['start'], $node['end'] - $node['start'] ) ) === $want ) {
							$found[] = $node['end'];
						}
						$walk( $node['children'] );
					}
				};
				$walk( self::tree( $content ) );
			} elseif ( preg_match_all( '#<h([1-6])\b[^>]*>(.*?)</h\1>#is', $content, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $m as $h ) {
					if ( self::heading_text( $h[2][0] ) === $want ) {
						$found[] = $h[0][1] + strlen( $h[0][0] );
					}
				}
			}
			if ( ! $found ) {
				return new WP_Error( 'rrai_no_place', 'No heading with that text on this page.', array( 'status' => 409 ) );
			}
			if ( count( $found ) > 1 ) {
				return new WP_Error( 'rrai_ambiguous', 'That heading text is on this page ' . count( $found ) . ' times; send the position instead.', array( 'status' => 409 ) );
			}
			return array( $found[0], 'after' );
		}
		if ( ! empty( $place['end'] ) ) {
			return array( strlen( $content ), '' === $content ? '' : 'after' );
		}
		if ( isset( $place['position'] ) && is_int( $place['position'] ) && $place['position'] >= 0 ) {
			$n = $place['position'];
			if ( 0 === $n ) {
				return array( 0, '' === $content ? '' : 'before' );
			}
			if ( ! $blocks ) {
				return new WP_Error( 'rrai_invalid', 'On a classic post the place is after a heading, the start (position 0) or the end.', array( 'status' => 400 ) );
			}
			$top = self::tree( $content );
			if ( $n < count( $top ) ) {
				return array( $top[ $n ]['start'], 'before' );
			}
			if ( count( $top ) === $n ) {
				return array( strlen( $content ), 'after' );
			}
			return new WP_Error( 'rrai_invalid', 'The page has ' . count( $top ) . ' blocks; position must be 0 to ' . count( $top ) . '.', array( 'status' => 400 ) );
		}
		return new WP_Error( 'rrai_invalid', 'place must be after_heading, position or end.', array( 'status' => 400 ) );
	}

	/**
	 * The markup of a ReadRankAI block.
	 *
	 * @param string $id     Block id.
	 * @param string $kind   answer, faq or table.
	 * @param string $inner  Core blocks.
	 * @param bool   $blocks Block page (a Group block) or classic post (plain HTML).
	 * @return string
	 */
	private static function markup( $id, $kind, $inner, $blocks ) {
		$class = 'rrai-block rrai-' . $id;
		if ( ! $blocks ) {
			$html = trim( (string) preg_replace( '/<!--\s+\/?wp:[^>]*?-->\s*/s', '', $inner ) );
			return '<div class="' . $class . '">' . "\n" . $html . "\n" . '</div>';
		}
		$attrs = array(
			'metadata'  => array( 'name' => 'ReadRankAI: ' . self::KINDS[ $kind ] ),
			'className' => $class,
			'layout'    => array( 'type' => 'constrained' ),
		);
		return '<!-- wp:group ' . serialize_block_attributes( $attrs ) . " -->\n" . '<div class="wp-block-group ' . $class . '">' . $inner . "</div>\n<!-- /wp:group -->";
	}

	/**
	 * The post a block route may change, or a WP_Error: a published post or page, or a draft ReadRankAI made, that
	 * the agent can edit, without a password, not built with Elementor.
	 *
	 * @param array $p Body.
	 * @return WP_Post|WP_Error
	 */
	private static function target( $p ) {
		$id   = isset( $p['id'] ) ? absint( $p['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, RRAI_Connect_Rest::CONTENT_TYPES, true ) || RRAI_Connect_Rest::is_protected( $post ) ) {
			return new WP_Error( 'rrai_unavailable', 'This post or page is not available to ReadRankAI.', array( 'status' => 404 ) );
		}
		$ok = 'publish' === $post->post_status || ( 'draft' === $post->post_status && RRAI_Connect_Pages::is_ours( $post ) );
		if ( ! $ok || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'rrai_unavailable', 'This post or page is not available to ReadRankAI.', array( 'status' => 404 ) );
		}
		if ( 'elementor' === RRAI_Connect_Pages::builder( $post ) ) {
			return new WP_Error( 'rrai_elementor', 'This page is built with Elementor; the ReadRankAI block comes to Elementor pages in plugin 1.4.1.', array( 'status' => 422 ) );
		}
		return $post;
	}

	/**
	 * The blocks remembered for a post.
	 *
	 * @param int $id Post id.
	 * @return array
	 */
	private static function records( $id ) {
		$list = get_post_meta( $id, self::META, true );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Saves a post's content exactly as given. Only the agent's own block is new in it, and that was checked with
	 * kses before; the rest is the owner's content, which kses must not rewrite. WordPress keeps a revision.
	 *
	 * @param int    $id      Post id.
	 * @param string $content Content.
	 */
	private static function save_content( $id, $content ) {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		wp_update_post(
			wp_slash(
				array(
					'ID'           => (int) $id,
					'post_content' => $content,
				)
			)
		);
		if ( $kses ) {
			kses_init_filters();
		}
	}

	/**
	 * Purges the page caches for a published post.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	private static function purge( $post ) {
		return 'publish' === $post->post_status ? RRAI_Connect_Cache::purge( $post->ID ) : array();
	}

	/**
	 * Route /block/insert. Body: id, client_ref, kind (answer, faq, table), content (core blocks), place
	 * (after_heading: text | position: n | end: true).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function insert( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$post = self::target( $p );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$ref = RRAI_Connect_Rest::ref( isset( $p['client_ref'] ) ? $p['client_ref'] : '' );
		if ( '' === $ref ) {
			return new WP_Error( 'rrai_invalid', 'A block needs a client_ref.', array( 'status' => 400 ) );
		}
		$records = self::records( $post->ID );
		foreach ( $records as $bid => $rec ) {
			if ( isset( $rec['client_ref'] ) && $rec['client_ref'] === $ref ) {
				return array(
					'id'       => (int) $post->ID,
					'block_id' => (string) $bid,
					'reused'   => true,
				);
			}
		}
		$kind = isset( $p['kind'] ) && is_string( $p['kind'] ) ? $p['kind'] : '';
		if ( ! isset( self::KINDS[ $kind ] ) ) {
			return new WP_Error( 'rrai_invalid', 'kind must be answer, faq or table.', array( 'status' => 400 ) );
		}
		$inner = isset( $p['content'] ) && is_string( $p['content'] ) ? $p['content'] : '';
		$why   = RRAI_Connect_Pages::blocks_refused( $inner );
		if ( '' !== $why ) {
			return new WP_Error( 'rrai_invalid', $why . ' Nothing was changed.', array( 'status' => 400 ) );
		}
		$content = (string) $post->post_content;
		$blocks  = has_blocks( $content ) || '' === trim( $content );
		$where   = self::locate( $content, isset( $p['place'] ) && is_array( $p['place'] ) ? $p['place'] : array(), $blocks );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		list( $offset, $sep ) = $where;
		$bid                  = 'b' . substr( hash( 'sha256', wp_generate_password( 32, false ) . $post->ID ), 0, 10 );
		$markup               = self::markup( $bid, $kind, $inner, $blocks );
		$piece                = 'after' === $sep ? "\n\n" . $markup : ( 'before' === $sep ? $markup . "\n\n" : $markup );
		self::save_content( $post->ID, substr( $content, 0, $offset ) . $piece . substr( $content, $offset ) );
		$records[ $bid ] = array(
			'client_ref' => $ref,
			'kind'       => $kind,
			'mode'       => $blocks ? 'blocks' : 'classic',
			'sep'        => $sep,
			'text'       => RRAI_Connect_Schema::squash( $markup ),
			'before'     => $content,
			'at'         => time(),
		);
		if ( count( $records ) > self::KEEP ) {
			$records = array_slice( $records, -self::KEEP, null, true );
		}
		update_post_meta( $post->ID, self::META, wp_slash( $records ) );
		return array(
			'id'       => (int) $post->ID,
			'block_id' => $bid,
			'kind'     => $kind,
			'purged'   => self::purge( get_post( $post->ID ) ),
		);
	}

	/**
	 * Where a block is in the content now: array( start, end ), or null when it is gone.
	 *
	 * @param string $content Content.
	 * @param string $bid     Block id.
	 * @param string $mode    blocks or classic.
	 * @return array|null
	 */
	private static function find( $content, $bid, $mode ) {
		$class = 'rrai-' . $bid;
		if ( 'blocks' === $mode ) {
			$hit  = null;
			$walk = function ( $nodes ) use ( &$walk, &$hit, $class ) {
				foreach ( $nodes as $node ) {
					$cls = isset( $node['attrs']['className'] ) && is_string( $node['attrs']['className'] ) ? $node['attrs']['className'] : '';
					if ( null === $hit && 'core/group' === $node['name'] && in_array( $class, preg_split( '/\s+/', $cls ), true ) ) {
						$hit = array( $node['start'], $node['end'] );
					}
					$walk( $node['children'] );
				}
			};
			$walk( self::tree( $content ) );
			return $hit;
		}
		if ( ! preg_match( '#<div class="rrai-block ' . preg_quote( $class, '#' ) . '">#', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$start = $m[0][1];
		$depth = 0;
		if ( preg_match_all( '#<(/?)div\b[^>]*>#i', $content, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $start ) ) {
			foreach ( $tags as $tag ) {
				$depth += '/' === $tag[1][0] ? -1 : 1;
				if ( 0 === $depth ) {
					return array( $start, $tag[0][1] + strlen( $tag[0][0] ) );
				}
			}
		}
		return null;
	}

	/**
	 * Route /block/remove. Body: id, block_id, restore_kept (put back the page as it was before the insert, when the
	 * owner has edited the block since).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function remove( $request ) {
		$p    = RRAI_Connect_Rest::params( $request );
		$post = self::target( $p );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$bid     = isset( $p['block_id'] ) && is_string( $p['block_id'] ) ? $p['block_id'] : '';
		$records = self::records( $post->ID );
		if ( '' === $bid || ! isset( $records[ $bid ] ) ) {
			return new WP_Error( 'rrai_not_found', 'No ReadRankAI block with that id on this page.', array( 'status' => 404 ) );
		}
		$rec = $records[ $bid ];
		if ( ! empty( $p['restore_kept'] ) ) {
			self::save_content( $post->ID, (string) $rec['before'] );
			unset( $records[ $bid ] );
			update_post_meta( $post->ID, self::META, wp_slash( $records ) );
			return array(
				'id'            => (int) $post->ID,
				'block_id'      => $bid,
				'restored_kept' => true,
				'purged'        => self::purge( $post ),
			);
		}
		$content = (string) $post->post_content;
		$span    = self::find( $content, $bid, (string) $rec['mode'] );
		if ( null === $span ) {
			unset( $records[ $bid ] );
			update_post_meta( $post->ID, self::META, wp_slash( $records ) );
			return array(
				'id'       => (int) $post->ID,
				'block_id' => $bid,
				'already'  => true,
			);
		}
		list( $start, $end ) = $span;
		if ( RRAI_Connect_Schema::squash( substr( $content, $start, $end - $start ) ) !== (string) $rec['text'] ) {
			return new WP_Error( 'rrai_block_edited', 'The block was edited in WordPress since ReadRankAI added it, so it is not removed blindly. Send restore_kept to put back the page as it was before the block (later edits to the page are then lost), or remove it in WordPress.', array( 'status' => 409 ) );
		}
		if ( 'after' === $rec['sep'] && "\n\n" === substr( $content, max( 0, $start - 2 ), 2 ) ) {
			$start -= 2;
		} elseif ( 'before' === $rec['sep'] && "\n\n" === substr( $content, $end, 2 ) ) {
			$end += 2;
		} elseif ( preg_match( '/(\r\n|\n)$/', substr( $content, 0, $start ) ) && preg_match( '/^(\r\n|\n)/', substr( $content, $end ), $nl ) ) {
			// The owner's editor rewrote the line breaks since (the Classic Editor saves every line break as "\r\n" and
			// drops blank lines around headings): the block's own line goes, so no empty line is left where it was.
			$end += strlen( $nl[1] );
		}
		$new = substr( $content, 0, $start ) . substr( $content, $end );
		self::save_content( $post->ID, $new );
		unset( $records[ $bid ] );
		update_post_meta( $post->ID, self::META, wp_slash( $records ) );
		return array(
			'id'       => (int) $post->ID,
			'block_id' => $bid,
			'removed'  => true,
			'exact'    => $new === (string) $rec['before'],
			'purged'   => self::purge( $post ),
		);
	}
}
