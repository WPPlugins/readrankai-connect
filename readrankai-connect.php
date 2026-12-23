<?php
/**
 * Plugin Name:       ReadRankAI Connect
 * Plugin URI:        https://readrankai.com/rank-agents/
 * Description:       Connects this site to ReadRankAI Rank Agents with a signed connection key: publish and schedule posts, update an existing post with one-click rollback, fill Rank Math or Yoast fields, upload featured images, add Article and FAQ schema, apply the fixes you approve in the Fix Center (with one-click rollback), and report post status changes as they happen.
 * Version:           1.4.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            ReadRankAI
 * Author URI:        https://readrankai.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       readrankai-connect
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RRAI_CONNECT_VERSION', '1.4.0' );
define( 'RRAI_CONNECT_FILE', __FILE__ );
define( 'RRAI_CONNECT_DIR', plugin_dir_path( __FILE__ ) );

require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-signer.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-agent.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-client.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-rest.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-events.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-schema.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-elementor.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-fixes.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-cache.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-pages.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-block.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-owned.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-clone.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-clone-elementor.php';
require_once RRAI_CONNECT_DIR . 'includes/class-rrai-connect-admin.php';

/**
 * Creates the table of used request nonces. A site that was connected before (the plugin was deactivated, then
 * activated again) gives the ReadRankAI Agent user its role back, schedules the health event (and a retry if events wait) and
 * tells ReadRankAI it is back. Nothing is created, scheduled or sent before someone connects.
 */
function rrai_connect_activate() {
	RRAI_Connect_Signer::create_table();
	update_option( 'rrai_connect_version', RRAI_CONNECT_VERSION );
	if ( RRAI_Connect_Signer::get_key() ) {
		RRAI_Connect_Agent::grant();
		RRAI_Connect_Events::schedule();
		RRAI_Connect_Client::connect();
	}
}
register_activation_hook( __FILE__, 'rrai_connect_activate' );

/**
 * Tells ReadRankAI the plugin is off, so its agents publish with the application password until it is back. The
 * ReadRankAI Agent user loses its role while the plugin is off (the key stays, so activating again reconnects).
 */
function rrai_connect_deactivate() {
	if ( RRAI_Connect_Signer::get_key() ) {
		RRAI_Connect_Client::send( 'deactivate', array(), 3 );
	}
	RRAI_Connect_Events::unschedule();
	RRAI_Connect_Agent::revoke();
}
register_deactivation_hook( __FILE__, 'rrai_connect_deactivate' );

/**
 * After an update (WordPress runs no activation then). Versions before 1.3.1 retry on a recurring five minute schedule;
 * 1.3.1 removes it and schedules a single retry only while events wait, so the events are scheduled again. 1.3.1 runs
 * signed requests as the ReadRankAI Agent user: a connected site gets that user now, and the administrator who
 * connected stays the default author of new posts. The key and everything else stay as they are. Runs on init: the
 * user's description is translated, and translations load at init.
 */
function rrai_connect_upgrade() {
	if ( get_option( 'rrai_connect_version' ) === RRAI_CONNECT_VERSION ) {
		return;
	}
	RRAI_Connect_Events::unschedule();
	if ( RRAI_Connect_Signer::get_key() ) {
		RRAI_Connect_Agent::grant();
		RRAI_Connect_Events::schedule();
	}
	update_option( 'rrai_connect_version', RRAI_CONNECT_VERSION );
}
add_action( 'init', 'rrai_connect_upgrade' );

/**
 * The ReadRankAI Agent role's rights change with some versions (1.4.0 adds page rights). Its version is kept apart from
 * the plugin's and checked on every load, so an update sets the role once even though WordPress runs no activation
 * then. Only a connected site has the role.
 */
function rrai_connect_role_check() {
	if ( get_option( RRAI_Connect_Agent::ROLE_VERSION_OPTION ) !== RRAI_Connect_Agent::ROLE_VERSION && get_role( RRAI_Connect_Agent::ROLE ) ) {
		RRAI_Connect_Agent::ensure_role();
	}
}
add_action( 'init', 'rrai_connect_role_check', 11 );

RRAI_Connect_Agent::init();
RRAI_Connect_Rest::init();
RRAI_Connect_Events::init();
RRAI_Connect_Schema::init();
RRAI_Connect_Pages::init();
RRAI_Connect_Owned::init();
if ( is_admin() ) {
	RRAI_Connect_Admin::init();
}
