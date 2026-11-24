<?php
/**
 * Article and FAQ schema (JSON-LD) for posts ReadRankAI saved with schema. FAQPage is printed for posts with
 * questions and answers. Article is printed only when neither Rank Math nor Yoast is active, because both already
 * print Article schema for every post and two would compete.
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
		add_action( 'wp_head', array( __CLASS__, 'print_schema' ), 30 );
	}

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
			$items = array();
			foreach ( $faq as $item ) {
				if ( ! is_array( $item ) || empty( $item['question'] ) || empty( $item['answer'] ) ) {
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
	 * Prints the schema on a single post or page.
	 */
	public static function print_schema() {
		if ( ! is_singular( RRAI_Connect_Rest::CONTENT_TYPES ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		foreach ( self::objects( $post ) as $object ) {
			wp_print_inline_script_tag(
				wp_json_encode( $object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ),
				array(
					'type'  => 'application/ld+json',
					'class' => 'rrai-connect-schema',
				)
			);
		}
	}
}
