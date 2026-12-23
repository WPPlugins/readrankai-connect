<?php
/**
 * Article and FAQ schema (JSON-LD) for posts ReadRankAI saved with schema. FAQPage is printed for posts with
 * questions and answers. Article is printed only when neither Rank Math nor Yoast is active, because both already
 * print Article schema for every post and two would compete.
 *
 * Since 1.4.0 the schema follows the page as it is when it is shown: a stored question is printed only while the
 * question and its answer are visible in the content (not hidden by the hidden attribute, an inline display: none or
 * visibility: hidden, aria-hidden or a known hiding class), so a question edited or removed in WordPress drops out at
 * once; the stored list is a hint, never the source. And the plugin never prints a second FAQPage or Article: the
 * page is read as a whole before it is sent, and when anything on it (Rank Math, Yoast, a FAQ block, the theme)
 * already has FAQPage or an Article type, the plugin's own is left out.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the stored schema in the page head.
 */
class RRAI_Connect_Schema {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 99 );
	}

	/**
	 * Classes that hide an element from every visitor or on some devices: a question inside one is not visible.
	 */
	const HIDDEN_CLASSES = array( 'hidden', 'screen-reader-text', 'sr-only', 'visually-hidden', 'elementor-hidden-desktop', 'elementor-hidden-tablet', 'elementor-hidden-mobile', 'uag-hide-desktop', 'uag-hide-tab', 'uag-hide-mob' );

	/**
	 * Schema types that count as Article (Rank Math and Yoast print some of these).
	 */
	const ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report', 'SocialMediaPosting', 'LiveBlogPosting', 'AdvertiserContentArticle', 'SatiricalArticle', 'OpinionNewsArticle', 'AnalysisNewsArticle', 'ReportageNewsArticle', 'ReviewNewsArticle', 'BackgroundNewsArticle', 'AskPublicQuestionArticle' );

	/**
	 * Objects waiting to be added to the page being sent.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Page output held back until the page is complete.
	 *
	 * @var string
	 */
	private static $held = '';

	/**
	 * Which schema this plugin prints on this site.
	 *
	 * @return array
	 */
	public static function outputs() {
		$seo = RRAI_Connect_Rest::seo_plugins();
		return array(
			'article' => 'none' === $seo['active'],
			'faq'     => true,
		);
	}

	/**
	 * The schema stored with a post: array( 'article' => bool, 'faq' => list ), or null.
	 *
	 * @param int $post_id Post id.
	 * @return array|null
	 */
	public static function stored( $post_id ) {
		$raw  = get_post_meta( $post_id, RRAI_Connect_Rest::SCHEMA_META, true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	/**
	 * The JSON-LD objects for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function objects( $post ) {
		$data = self::stored( $post->ID );
		if ( ! $data ) {
			return array();
		}
		$out = array();
		// article_fix: added by the Fix Center for a page that had no Article schema when it was checked.
		if ( ! empty( $data['article'] ) && ( self::outputs()['article'] || ! empty( $data['article_fix'] ) ) ) {
			$article = array(
				'@context'         => 'https://schema.org',
				'@type'            => 'Article',
				'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
				'datePublished'    => get_post_time( 'c', true, $post ),
				'dateModified'     => get_post_modified_time( 'c', true, $post ),
				'mainEntityOfPage' => get_permalink( $post ),
				'author'           => array(
					'@type' => 'Person',
					'name'  => get_the_author_meta( 'display_name', (int) $post->post_author ),
				),
				'publisher'        => array(
					'@type' => 'Organization',
					'name'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				),
			);
			$excerpt = has_excerpt( $post ) ? wp_strip_all_tags( get_the_excerpt( $post ) ) : '';
			if ( '' !== $excerpt ) {
				$article['description'] = $excerpt;
			}
			$image = get_the_post_thumbnail_url( $post, 'full' );
			if ( $image ) {
				$article['image'] = $image;
			}
			$icon = get_site_icon_url( 512 );
			if ( $icon ) {
				$article['publisher']['logo'] = array(
					'@type' => 'ImageObject',
					'url'   => $icon,
				);
			}
			$out[] = $article;
		}
		$faq = isset( $data['faq'] ) && is_array( $data['faq'] ) ? $data['faq'] : array();
		if ( $faq ) {
			$items   = array();
			$visible = self::visible_text( (string) $post->post_content );
			foreach ( $faq as $item ) {
				if ( ! is_array( $item ) || empty( $item['question'] ) || empty( $item['answer'] ) ) {
					continue;
				}
				// Only a question and answer a visitor sees on the page now.
				$q = self::squash( (string) $item['question'] );
				$a = self::squash( (string) $item['answer'] );
				if ( '' === $q || '' === $a || false === strpos( $visible, $q ) || false === strpos( $visible, $a ) ) {
					continue;
				}
				$items[] = array(
					'@type'          => 'Question',
					'name'           => (string) $item['question'],
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => (string) $item['answer'],
					),
				);
			}
			if ( $items ) {
				$out[] = array(
					'@context'   => 'https://schema.org',
					'@type'      => 'FAQPage',
					'mainEntity' => $items,
				);
			}
		}
		return $out;
	}

	/**
	 * Letters and digits only, lower case: how a question or answer is compared with the page (markup, spacing,
	 * punctuation and formatting do not count).
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	public static function squash( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( preg_replace( '/<[^>]+>/', ' ', (string) $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $text );
	}

	/**
	 * The text of some HTML a visitor sees, squashed: without scripts, styles, comments, and elements hidden by the
	 * hidden attribute, aria-hidden, an inline display: none or visibility: hidden, or a class in HIDDEN_CLASSES.
	 * (A rule in a stylesheet is not seen here: that needs the page rendered.)
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function visible_text( $html ) {
		if ( '' === trim( $html ) ) {
			return '';
		}
		if ( ! class_exists( 'DOMDocument' ) ) {
			// Without the DOM extension: drop elements with a hiding attribute by pattern (no nesting needed for the
			// usual single hidden wrapper), then the tags.
			$html = (string) preg_replace( '#<(script|style|template|noscript)\b.*?</\1>#is', ' ', $html );
			$html = (string) preg_replace( '#<!--.*?-->#s', ' ', $html );
			$html = (string) preg_replace( '#<(\w+)\b[^>]*(?:\shidden\b|aria-hidden=["\']true|display\s*:\s*none|visibility\s*:\s*hidden)[^>]*>.*?</\1>#is', ' ', $html );
			return self::squash( $html );
		}
		$doc  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new DOMXPath( $doc );
		$lower = "translate(@style,'ABCDEFGHIJKLMNOPQRSTUVWXYZ ','abcdefghijklmnopqrstuvwxyz')";
		$parts = array( '//script', '//style', '//template', '//noscript', '//*[@hidden]', "//*[@aria-hidden='true']", "//*[contains($lower,'display:none')]", "//*[contains($lower,'visibility:hidden')]" );
		foreach ( self::HIDDEN_CLASSES as $class ) {
			$parts[] = "//*[contains(concat(' ',normalize-space(@class),' '),' $class ')]";
		}
		$nodes = $xpath->query( implode( ' | ', $parts ) );
		$drop  = array();
		if ( $nodes ) {
			foreach ( $nodes as $node ) {
				$drop[] = $node;
			}
		}
		foreach ( $drop as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		$text = '';
		if ( $body ) {
			// Text node by text node with a space between, so words of separate elements never run together.
			foreach ( $xpath->query( './/text()', $body ) as $t ) {
				$text .= ' ' . $t->nodeValue;
			}
		}
		return self::squash( $text );
	}

	/**
	 * On a single post or page with schema to print: holds the page back until it is complete (add()).
	 */
	public static function start() {
		if ( is_admin() || is_feed() || ! is_singular( RRAI_Connect_Rest::CONTENT_TYPES ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		self::$pending = self::objects( $post );
		if ( self::$pending ) {
			self::$held = '';
			ob_start( array( __CLASS__, 'add' ) );
		}
	}

	/**
	 * The schema types already on a page: JSON-LD (with @graph and type lists) and microdata.
	 *
	 * @param string $html Page.
	 * @return string[]
	 */
	public static function page_types( $html ) {
		$types = array();
		if ( preg_match_all( '#<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m ) ) {
			foreach ( $m[1] as $json ) {
				$data = json_decode( trim( $json ), true );
				$walk = function ( $node ) use ( &$walk, &$types ) {
					if ( ! is_array( $node ) ) {
						return;
					}
					if ( isset( $node['@type'] ) ) {
						foreach ( (array) $node['@type'] as $type ) {
							if ( is_string( $type ) ) {
								$types[ $type ] = true;
							}
						}
					}
					foreach ( $node as $value ) {
						if ( is_array( $value ) ) {
							$walk( $value );
						}
					}
				};
				$walk( $data );
			}
		}
		if ( preg_match_all( '#itemtype=["\']https?://schema\.org/([A-Za-z]+)["\']#i', $html, $m ) ) {
			foreach ( $m[1] as $type ) {
				$types[ $type ] = true;
			}
		}
		return array_keys( $types );
	}

	/**
	 * Output buffer callback: once the page is complete, adds the plugin's objects before </head>, without a type
	 * the page already has (FAQPage, or any Article type).
	 *
	 * @param string $chunk Output.
	 * @param int    $phase PHP_OUTPUT_HANDLER_* flags.
	 * @return string
	 */
	public static function add( $chunk, $phase ) {
		self::$held .= (string) $chunk;
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) && ! ( $phase & PHP_OUTPUT_HANDLER_END ) ) {
			return '';
		}
		$html          = self::$held;
		self::$held    = '';
		$objects       = self::$pending;
		self::$pending = array();
		$pos           = stripos( $html, '</head>' );
		if ( false === $pos || ! $objects ) {
			return $html;
		}
		$have = self::page_types( $html );
		$tags = '';
		foreach ( $objects as $object ) {
			$type = isset( $object['@type'] ) ? (string) $object['@type'] : '';
			if ( 'FAQPage' === $type && in_array( 'FAQPage', $have, true ) ) {
				continue;
			}
			if ( 'Article' === $type && array_intersect( self::ARTICLE_TYPES, $have ) ) {
				continue;
			}
			$tags .= wp_get_inline_script_tag(
				wp_json_encode( $object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ),
				array(
					'type'  => 'application/ld+json',
					'class' => 'rrai-connect-schema',
				)
			);
		}
		return '' === $tags ? $html : substr( $html, 0, $pos ) . $tags . substr( $html, $pos );
	}
}
