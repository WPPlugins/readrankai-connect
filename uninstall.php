<?php
/**
 * Runs when the plugin is deleted (not when it is only deactivated, which keeps the settings). Removes everything the
 * plugin stored: its options, its cron events, its nonce table, the post meta it added (the ReadRankAI reference,
 * the Article and FAQ schema it prints, and the saved copies used for rollbacks), the ReadRankAI Agent user and its
 * role. The media the agent uploaded go to the administrator who connected (or the first administrator); when there
 * is no such user, the agent user stays without a role rather than its media being deleted. Posts, images and the
 * fields of Rank Math or Yoast stay. Images ReadRankAI uploaded for pages keep _rrai_ai_image, their AI-made note (being
 * honest that an image is AI-made must not disappear with the plugin); who approved it and when are removed. The plugin uses no transients. On a multisite network every site is cleaned.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * The agent user this plugin made (marked with _rrai_connect_agent), or 0.
 *
 * @return int
 */
function rrai_connect_uninstall_agent() {
	$rrai_connect_found = get_users(
		array(
			'meta_key'    => '_rrai_connect_agent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, on uninstall.
			'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- once, on uninstall.
			'number'      => 1,
			'fields'      => 'ID',
			'blog_id'     => 0,
			'count_total' => false,
		)
	);
	return $rrai_connect_found ? (int) $rrai_connect_found[0] : 0;
}

/**
 * Who gets the agent user's posts and media on the current site: the administrator who connected, else the first
 * administrator, else 0 (then nothing is deleted).
 *
 * @param int $agent Agent user id.
 * @return int
 */
function rrai_connect_uninstall_heir( $agent ) {
	$rrai_connect_id = (int) get_option( 'rrai_connect_user', 0 );
	if ( $rrai_connect_id > 0 && $rrai_connect_id !== $agent && is_user_member_of_blog( $rrai_connect_id ) ) {
		return $rrai_connect_id;
	}
	$rrai_connect_admins = get_users(
		array(
			'role'    => 'administrator',
			'exclude' => array( $agent ),
			'number'  => 1,
			'orderby' => 'ID',
			'fields'  => 'ID',
		)
	);
	return $rrai_connect_admins ? (int) $rrai_connect_admins[0] : 0;
}

/**
 * Removes what the plugin stored on the current site. Returns false when the agent user had to stay on this site.
 *
 * @param int $agent Agent user id (0 when there is none).
 * @return bool
 */
function rrai_connect_uninstall_site( $agent ) {
	global $wpdb;
	$rrai_connect_done = true;
	if ( $agent > 0 && is_user_member_of_blog( $agent ) ) {
		$rrai_connect_heir = rrai_connect_uninstall_heir( $agent );
		if ( $rrai_connect_heir > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( is_multisite() ) {
				remove_user_from_blog( $agent, get_current_blog_id(), $rrai_connect_heir );
			} else {
				wp_delete_user( $agent, $rrai_connect_heir );
			}
		} else {
			( new WP_User( $agent ) )->set_role( '' );
			$rrai_connect_done = false;
		}
	}
	remove_role( 'readrankai_agent' );
	foreach ( array( 'rrai_connect_key', 'rrai_connect_user', 'rrai_connect_agent', 'rrai_connect_status', 'rrai_connect_queue', 'rrai_connect_db', 'rrai_connect_auth', 'rrai_connect_version', 'rrai_connect_role_version', 'rrai_connect_made', 'rrai_connect_made_version', 'rrai_connect_log' ) as $rrai_connect_option ) {
		delete_option( $rrai_connect_option );
	}
	wp_clear_scheduled_hook( 'rrai_connect_retry' );
	wp_clear_scheduled_hook( 'rrai_connect_health' );
	foreach ( array( '_rrai_client_ref', '_rrai_schema', '_rrai_before', '_rrai_rolled', '_rrai_fix_before', '_rrai_fix_rolled', '_rrai_blocks', '_rrai_clone_template', '_rrai_clone_sum', '_rrai_approved_by', '_rrai_approved_gmt' ) as $rrai_connect_meta ) {
		delete_post_meta_by_key( $rrai_connect_meta );
	}
	$rrai_connect_table = $wpdb->prefix . 'rrai_connect_nonces';
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $rrai_connect_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table.
	return $rrai_connect_done;
}

$rrai_connect_agent = rrai_connect_uninstall_agent();
if ( is_multisite() ) {
	$rrai_connect_all = true;
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $rrai_connect_site ) {
		switch_to_blog( $rrai_connect_site );
		$rrai_connect_all = rrai_connect_uninstall_site( $rrai_connect_agent ) && $rrai_connect_all;
		restore_current_blog();
	}
	// The user is on no site any more: it is removed from the network too.
	if ( $rrai_connect_agent > 0 && $rrai_connect_all && ! get_blogs_of_user( $rrai_connect_agent ) ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		wpmu_delete_user( $rrai_connect_agent );
	}
} else {
	rrai_connect_uninstall_site( $rrai_connect_agent );
}
