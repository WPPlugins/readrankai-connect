<?php
/**
 * The ReadRankAI Agent user. Signed requests from ReadRankAI run as this user, never as the administrator who
 * connected. Its role (readrankai_agent) holds content capabilities only: write and publish posts, edit posts, pages
 * and media, upload files and read private posts. It cannot delete anything, save unfiltered HTML, manage categories,
 * or reach plugins, themes, users or settings, and it cannot log in. Even when someone gives the user more rights in
 * WordPress, it keeps only the capabilities listed here.
 *
 * Connect creates the user (or reuses it) and gives it the role; Disconnect and deactivating take the role away, so
 * the user can do nothing; activating again on a connected site gives it back. Deleting the plugin deletes the user
 * and the role, and its media go to the default author.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The dedicated user and its role.
 */
class RRAI_Connect_Agent {

	const ROLE        = 'readrankai_agent';
	// The role's version: when the stored one differs, the role is set to exactly CAPS once (rrai_connect_role_check).
	const ROLE_VERSION        = '2';
	const ROLE_VERSION_OPTION = 'rrai_connect_role_version';
	const LOGIN       = 'readrankai-agent';
	const USER_OPTION = 'rrai_connect_agent';   // The agent user's id.
	const MARK_META   = '_rrai_connect_agent';  // Marks the user this plugin made (never another user with that login).
	const CAPS        = array(
		'read',
		'upload_files',
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'publish_posts',
		'read_private_posts',
		'edit_pages',
		'edit_others_pages',
		'edit_published_pages',
	);

	/**
	 * Hooks: the capability ceiling and the login block.
	 */
	public static function init() {
		add_filter( 'user_has_cap', array( __CLASS__, 'limit_caps' ), 999, 4 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'limit_meta_caps' ), 999, 3 );
		add_filter( 'authenticate', array( __CLASS__, 'block_login' ), 999 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'no_app_passwords' ), 10, 2 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'no_password_reset' ), 10, 2 );
	}

	/**
	 * The agent user's id, or 0.
	 *
	 * @return int
	 */
	public static function id() {
		$id = (int) get_option( self::USER_OPTION, 0 );
		return ( $id > 0 && get_user_meta( $id, self::MARK_META, true ) ) ? $id : 0;
	}

	/**
	 * Whether a user is the agent user.
	 *
	 * @param mixed $user WP_User or user id.
	 * @return bool
	 */
	public static function is_agent( $user ) {
		$id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		return $id > 0 && self::id() === $id;
	}

	/**
	 * The agent user when it exists and has its role on this site, or null. Never a network super admin: if someone
	 * made it one, signed requests are refused.
	 *
	 * @return WP_User|null
	 */
	public static function user() {
		$id   = self::id();
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( ! $user || ( is_multisite() && is_super_admin( $id ) ) ) {
			return null;
		}
		return in_array( self::ROLE, (array) $user->roles, true ) ? $user : null;
	}

	/**
	 * Creates the role, or sets its capabilities to exactly the list when it exists with others.
	 */
	public static function ensure_role() {
		$role = get_role( self::ROLE );
		if ( ! $role ) {
			add_role( self::ROLE, 'ReadRankAI Agent', array_fill_keys( self::CAPS, true ) );
			update_option( self::ROLE_VERSION_OPTION, self::ROLE_VERSION );
			return;
		}
		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			if ( ! in_array( $cap, self::CAPS, true ) ) {
				$role->remove_cap( $cap );
			}
		}
		foreach ( self::CAPS as $cap ) {
			if ( empty( $role->capabilities[ $cap ] ) ) {
				$role->add_cap( $cap );
			}
		}
		update_option( self::ROLE_VERSION_OPTION, self::ROLE_VERSION );
	}

	/**
	 * Makes sure the agent user exists with its role on this site. Returns its id, or 0 when it could not be made.
	 *
	 * @return int
	 */
	public static function grant() {
		self::ensure_role();
		$id = self::id();
		if ( 0 === $id ) {
			// A user this plugin made before, whose id option was lost.
			$found = get_users(
				array(
					'meta_key'    => self::MARK_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, on Connect.
					'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- once, on Connect.
					'number'      => 1,
					'fields'      => 'ID',
					'blog_id'     => 0,
					'count_total' => false,
				)
			);
			$id    = $found ? (int) $found[0] : 0;
		}
		if ( 0 === $id ) {
			$login = self::LOGIN;
			$i     = 2;
			while ( $i < 20 && username_exists( $login ) ) {
				$login = self::LOGIN . '-' . $i; // A user of the site already has the name: never take it over.
				++$i;
			}
			$made = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_pass'    => wp_generate_password( 64, true, true ),
					'user_email'   => '',
					'display_name' => 'ReadRankAI Agent',
					'nickname'     => 'ReadRankAI Agent',
					'description'  => __( 'Used by the ReadRankAI Connect plugin. It cannot log in.', 'readrankai-connect' ),
					'role'         => self::ROLE,
				)
			);
			if ( is_wp_error( $made ) ) {
				return 0;
			}
			$id = (int) $made;
			update_user_meta( $id, self::MARK_META, '1' );
		}
		update_option( self::USER_OPTION, $id, false );
		$user = new WP_User( $id );
		if ( array( self::ROLE ) !== array_values( (array) $user->roles ) ) {
			$user->set_role( self::ROLE ); // Also adds the user to this site of a network.
		}
		return $id;
	}

	/**
	 * Takes the role away: the user stays (its media keep their author) but can do nothing.
	 */
	public static function revoke() {
		$id = self::id();
		if ( $id > 0 ) {
			$user = new WP_User( $id );
			if ( $user->exists() && $user->roles ) {
				$user->set_role( '' );
			}
		}
	}

	/**
	 * The agent user keeps only its own capabilities, whatever else it was given.
	 *
	 * @param array   $allcaps All capabilities of the user.
	 * @param array   $caps    Capabilities asked for.
	 * @param array   $args    Arguments.
	 * @param WP_User $user    User.
	 * @return array
	 */
	public static function limit_caps( $allcaps, $caps, $args, $user ) {
		if ( $user instanceof WP_User && self::is_agent( $user ) ) {
			$allowed = in_array( self::ROLE, (array) $user->roles, true ) ? self::CAPS : array();
			$allcaps = array_intersect_key( (array) $allcaps, array_fill_keys( $allowed, true ) );
		}
		return $allcaps;
	}

	/**
	 * The same ceiling one step earlier: every capability check of the agent user that needs a capability outside its
	 * list is refused. This also holds on a network for a super admin, where WordPress skips user_has_cap.
	 *
	 * @param array  $caps    Primitive capabilities the check needs.
	 * @param string $cap     Capability checked.
	 * @param int    $user_id User id.
	 * @return array
	 */
	public static function limit_meta_caps( $caps, $cap, $user_id ) {
		if ( ! self::is_agent( $user_id ) ) {
			return $caps;
		}
		$user    = get_userdata( $user_id );
		$allowed = ( $user && in_array( self::ROLE, (array) $user->roles, true ) ) ? self::CAPS : array();
		foreach ( (array) $caps as $need ) {
			if ( 'exist' !== $need && ! in_array( $need, $allowed, true ) ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	}

	/**
	 * The agent user cannot log in (password, XML-RPC or any other login form).
	 *
	 * @param WP_User|WP_Error|null $user The user being logged in.
	 * @return WP_User|WP_Error|null
	 */
	public static function block_login( $user ) {
		if ( $user instanceof WP_User && self::is_agent( $user ) ) {
			return new WP_Error( 'rrai_agent_login', __( 'This user is used by the ReadRankAI Connect plugin and cannot log in.', 'readrankai-connect' ) );
		}
		return $user;
	}

	/**
	 * No application passwords for the agent user.
	 *
	 * @param bool    $available Whether they are available.
	 * @param WP_User $user      User.
	 * @return bool
	 */
	public static function no_app_passwords( $available, $user ) {
		return self::is_agent( $user ) ? false : $available;
	}

	/**
	 * No password reset for the agent user.
	 *
	 * @param bool $allow   Whether a reset is allowed.
	 * @param int  $user_id User id.
	 * @return bool
	 */
	public static function no_password_reset( $allow, $user_id ) {
		return self::is_agent( $user_id ) ? false : $allow;
	}
}
