<?php
/**
 * Purges a post or page from the page caches after ReadRankAI changed it, so visitors and AI crawlers see the new
 * version at once. Each cache plugin is reached only through its own public purge function or action, and only when
 * it is active: LiteSpeed Cache (on Hostinger), WP Rocket, W3 Total Cache, WP Super Cache and SiteGround Optimizer.
 * WordPress's own object cache for the post is always cleared.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The page cache purge.
 */
class RRAI_Connect_Cache {

	/**
	 * Purges one post or page everywhere it is cached.
	 *
	 * @param int    $post_id Post id.
	 * @param string $url     Its public address before the change (a post that is now a draft has another one).
	 * @return string[] What was purged: wordpress, litespeed, wp-rocket, w3tc, wp-super-cache, siteground.
	 */
	public static function purge( $post_id, $url = '' ) {
		$post_id = (int) $post_id;
		$done    = array();
		clean_post_cache( $post_id );
		$done[] = 'wordpress';
		if ( has_action( 'litespeed_purge_post' ) ) {
			do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action.
			$done[] = 'litespeed';
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
			$done[] = 'wp-rocket';
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
			$done[] = 'w3tc';
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $post_id );
			$done[] = 'wp-super-cache';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( '' !== $url ? $url : (string) get_permalink( $post_id ) );
			$done[] = 'siteground';
		}
		return $done;
	}

	/**
	 * Tells WordPress and the cache plugins never to keep the page being answered (the signed preview).
	 */
	public static function never_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant every page cache plugin reads.
		}
		do_action( 'litespeed_control_set_nocache', 'ReadRankAI preview' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own action.
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
	}
}
