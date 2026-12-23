<?php
/**
 * Settings, ReadRankAI Connect: paste the connection key from ReadRankAI (Rank Agents, Agent settings), connect,
 * check the connection, disconnect. Administrators only.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings page.
 */
class RRAI_Connect_Admin {

	const SLUG = 'readrankai-connect';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_rrai_connect_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_rrai_connect_check', array( __CLASS__, 'check' ) );
		add_action( 'admin_post_rrai_connect_disconnect', array( __CLASS__, 'disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RRAI_CONNECT_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy' ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings, Privacy): what the plugin sends to ReadRankAI.
	 */
	public static function privacy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = array(
			__( 'This site uses the ReadRankAI Connect plugin to connect to ReadRankAI (https://readrankai.com), a service that writes articles for this site and suggests fixes for its pages. Until an administrator pastes a connection key and clicks Connect, the plugin sends nothing and ReadRankAI can read nothing through it.', 'readrankai-connect' ),
			__( 'After Connect, the plugin sends ReadRankAI: the site address, name and time zone; the WordPress, PHP and plugin versions and which SEO plugin is active; the user id and display name of the administrator who connected and of the ReadRankAI Agent user the plugin adds; and, when a post is published, scheduled, moved to the trash, deleted or edited, its id, status, address and dates (not its title or content).', 'readrankai-connect' ),
			__( 'After Connect, ReadRankAI also reads posts and pages through the plugin, to write articles and to find and apply fixes: their titles, excerpts, addresses, dates, word counts, authors (id and display name), categories, tags, featured images and SEO fields, and, from the content of published posts and pages, the text of every heading and every image with its address, alt text and caption. It also reads the names of the categories and tags, and the id and display name of each user who can publish posts. When ReadRankAI asks for one item, it reads the full content of a published post or page, or of a draft ReadRankAI made, to make new pages in the design of an existing page and to add blocks to it; it also reads the site\'s theme and global styles and the media library list (each image\'s address, title, alt text, caption, size and type). The plugin never sends a post password, and nothing from a password-protected post, another person\'s draft, or a pending, scheduled or private post.', 'readrankai-connect' ),
			__( 'ReadRankAI writes to the site through the plugin as well: the posts and draft pages it creates (with their content, SEO fields, featured image and schema), changes to posts you chose to refresh, the fixes and blocks you approve, and, when you ask, unpublishing or moving to the Trash a post or page it made. The site keeps a copy of each value it replaces, so the change can be undone.', 'readrankai-connect' ),
			__( 'The plugin sets no cookies and collects nothing from visitors. Visitors see only the schema (JSON-LD) it adds to the page head and the ReadRankAI blocks the site owner approved. A preview link that ReadRankAI asks for shows one draft to whoever opens it, for 30 minutes; ReadRankAI\'s server opens it to check the draft.', 'readrankai-connect' ),
			/* translators: %s: address of ReadRankAI's privacy policy. */
			sprintf( __( 'ReadRankAI\'s privacy policy: %s', 'readrankai-connect' ), 'https://readrankai.com/privacy-policy/' ),
		);
		$html = '';
		foreach ( $text as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		wp_add_privacy_policy_content( __( 'ReadRankAI Connect', 'readrankai-connect' ), wp_kses_post( $html ) );
	}

	/**
	 * The message code leaves the address once the page is shown, so a reload does not show the notice again.
	 * Notices are printed only on this plugin's own settings page, never on other admin screens.
	 *
	 * @param array $args Query args WordPress removes from the address.
	 * @return array
	 */
	public static function removable_args( $args ) {
		$args[] = 'rrai_msg';
		return $args;
	}

	/**
	 * Settings, ReadRankAI Connect.
	 */
	public static function menu() {
		add_options_page(
			__( 'ReadRankAI Connect', 'readrankai-connect' ),
			__( 'ReadRankAI Connect', 'readrankai-connect' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'page' )
		);
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'readrankai-connect' ) . '</a>' );
		return $links;
	}

	/**
	 * Back to the settings page with a message code.
	 *
	 * @param string $code Message code.
	 */
	private static function back( $code ) {
		wp_safe_redirect( add_query_arg( 'rrai_msg', $code, admin_url( 'options-general.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Stops unless the user is an administrator (each handler checks its nonce first).
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'readrankai-connect' ), 403 );
		}
	}

	/**
	 * Saves the key, makes the current administrator the default author of new posts, gives the ReadRankAI Agent user
	 * its role (creating the user the first time) and tells ReadRankAI.
	 */
	public static function save() {
		check_admin_referer( 'rrai_connect_save' );
		self::guard();
		$key = isset( $_POST['rrai_connect_key'] ) ? sanitize_text_field( wp_unslash( $_POST['rrai_connect_key'] ) ) : '';
		$key = strtolower( trim( $key ) );
		if ( ! RRAI_Connect_Signer::valid_key( $key ) ) {
			self::back( 'bad_key' );
		}
		if ( ! current_user_can( 'publish_posts' ) || ! current_user_can( 'upload_files' ) ) {
			self::back( 'no_caps' );
		}
		if ( 0 === RRAI_Connect_Agent::grant() ) {
			self::back( 'no_agent' );
		}
		update_option( RRAI_Connect_Signer::KEY_OPTION, $key, false );
		update_option( RRAI_Connect_Signer::USER_OPTION, get_current_user_id(), false );
		RRAI_Connect_Signer::create_table();
		RRAI_Connect_Events::schedule();
		$result = RRAI_Connect_Client::connect();
		self::back( $result['ok'] ? 'connected' : 'connect_failed' );
	}

	/**
	 * Checks the connection again (and gives the ReadRankAI Agent user its role back if something removed it).
	 */
	public static function check() {
		check_admin_referer( 'rrai_connect_check' );
		self::guard();
		if ( '' !== RRAI_Connect_Signer::get_key() ) {
			RRAI_Connect_Agent::grant();
		}
		$result = RRAI_Connect_Client::connect();
		self::back( $result['ok'] ? 'checked' : 'connect_failed' );
	}

	/**
	 * Removes the key and takes the ReadRankAI Agent user's role away, so ReadRankAI can do nothing on this site from
	 * that moment. ReadRankAI is told, so its agents use the application password method again.
	 */
	public static function disconnect() {
		check_admin_referer( 'rrai_connect_disconnect' );
		self::guard();
		RRAI_Connect_Client::send( 'disconnect', array(), 5 );
		RRAI_Connect_Client::forget();
		self::back( 'disconnected' );
	}

	/**
	 * Plain text for an error code from ReadRankAI.
	 *
	 * @param array $status The stored outcome of the last connect: error code, and from ReadRankAI the reason and clock difference.
	 * @return string
	 */
	private static function error_text( $status ) {
		$code   = isset( $status['error'] ) ? (string) $status['error'] : '';
		$reason = isset( $status['reason'] ) ? (string) $status['reason'] : '';
		$why    = array(
			'key'          => __( 'ReadRankAI received this message unchanged, so the key on this site is not the agent\'s current key. Copy the key again from Agent settings in ReadRankAI (or make a new one there), paste it here and click Connect.', 'readrankai-connect' ),
			'body_changed' => __( 'The message was changed on its way to ReadRankAI, so the signature no longer matched. A firewall, proxy or security plugin on this site or host is rewriting outgoing requests. Allow requests to readrankai.com, then click Check connection.', 'readrankai-connect' ),
			'body_empty'   => __( 'The message reached ReadRankAI without its content. A firewall, proxy or security plugin on this site or host dropped it. Allow requests to readrankai.com, then click Check connection.', 'readrankai-connect' ),
			'headers'      => __( 'The message reached ReadRankAI without its signature. A firewall or proxy on this site or host removed it. Allow requests to readrankai.com, then click Check connection.', 'readrankai-connect' ),
			'route'        => __( 'The message was signed for a different ReadRankAI address. Update this plugin to the latest version.', 'readrankai-connect' ),
		);
		if ( 'bad_signature' === $code && isset( $why[ $reason ] ) ) {
			return $why[ $reason ];
		}
		if ( 'clock' === $code && isset( $status['skew'] ) && null !== $status['skew'] ) {
			/* translators: %d: seconds between this server's clock and ReadRankAI's. */
			return sprintf( __( 'This server\'s clock is %d seconds off from ReadRankAI\'s (at most 300 are allowed). Ask your host to correct the server time.', 'readrankai-connect' ), (int) $status['skew'] );
		}
		$texts = array(
			'unreachable'   => __( 'ReadRankAI could not be reached from this site. Check that your host allows outgoing HTTPS requests, then click Check connection.', 'readrankai-connect' ),
			'unknown_key'   => __( 'ReadRankAI does not know this key. It may have been rotated: copy the current key from Agent settings in ReadRankAI.', 'readrankai-connect' ),
			'server_error'  => __( 'ReadRankAI had a problem of its own and could not check the key just now. The key stays on this site; click Check connection again in a few minutes.', 'readrankai-connect' ),
			'bad_signature' => __( 'ReadRankAI refused the signature. Copy the key again from Agent settings in ReadRankAI. If it still fails, Agent settings shows the reason ReadRankAI found.', 'readrankai-connect' ),
			'replay'        => __( 'ReadRankAI received the same message twice. Click Check connection.', 'readrankai-connect' ),
			'site_mismatch' => __( 'This key belongs to an agent for a different website. Use the key of the agent connected to this site.', 'readrankai-connect' ),
			'clock'         => __( 'This server\'s clock is more than five minutes off. Ask your host to correct the server time.', 'readrankai-connect' ),
			'bad_reply'     => __( 'The reply did not carry a valid ReadRankAI signature.', 'readrankai-connect' ),
		);
		return isset( $texts[ $code ] ) ? $texts[ $code ] : __( 'ReadRankAI did not accept the connection. Try again in a minute.', 'readrankai-connect' );
	}

	/**
	 * The settings page.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key    = RRAI_Connect_Signer::get_key();
		$status = get_option( RRAI_Connect_Client::STATUS_OPTION, array() );
		$status = is_array( $status ) ? $status : array();
		$user   = get_userdata( (int) get_option( RRAI_Connect_Signer::USER_OPTION, 0 ) );
		$agent  = RRAI_Connect_Agent::user();
		$seo    = RRAI_Connect_Rest::seo_plugins();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which message to show.
		$msg     = isset( $_GET['rrai_msg'] ) ? sanitize_key( wp_unslash( $_GET['rrai_msg'] ) ) : '';
		$notices = array(
			'connected'    => array( 'success', __( 'Connected. Rank Agents can now publish to this site through the plugin.', 'readrankai-connect' ) ),
			'checked'      => array( 'success', __( 'The connection works.', 'readrankai-connect' ) ),
			'disconnected' => array( 'success', __( 'Disconnected. The key was removed from this site and the ReadRankAI Agent user can no longer do anything here.', 'readrankai-connect' ) ),
			'bad_key'      => array( 'error', __( 'That is not a ReadRankAI connection key. It starts with rr_live_ and is 60 characters long.', 'readrankai-connect' ) ),
			'no_caps'      => array( 'error', __( 'Connect while logged in as a user who can publish posts and upload files.', 'readrankai-connect' ) ),
			'no_agent'     => array( 'error', __( 'The ReadRankAI Agent user could not be created on this site, so nothing was connected. Try again, or ask your host whether new users can be added.', 'readrankai-connect' ) ),
		);
		if ( '' === $key && '' === $msg && ! empty( $status['gone'] ) ) {
			$msg             = 'gone';
			$notices[ $msg ] = array( 'warning', __( 'ReadRankAI no longer knows the key this site had (it was changed or removed in ReadRankAI), so this site stopped accepting it. Paste the current key from Agent settings and click Connect.', 'readrankai-connect' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'ReadRankAI Connect', 'readrankai-connect' ); ?></h1>
			<?php if ( isset( $notices[ $msg ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $msg ][1] ); ?></p></div>
			<?php elseif ( 'connect_failed' === $msg ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( self::error_text( $status ) ); ?></p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Rank Agents in ReadRankAI write articles for this site. With this plugin they publish and schedule posts, fill in your SEO plugin\'s title, description and focus keyword, upload featured images with alt text, add Article and FAQ schema, apply the Fix Center fixes you approve, and learn about status changes as they happen.', 'readrankai-connect' ); ?></p>
			<p><?php esc_html_e( 'Connecting lets ReadRankAI create and edit posts, pages and media as the ReadRankAI Agent user, which this plugin adds to your site. That user cannot change plugins, themes, users or settings, cannot delete anything, cannot save scripts or other unfiltered HTML, and cannot log in. Disconnect stops it immediately.', 'readrankai-connect' ); ?></p>

			<?php if ( '' !== $key ) : ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'readrankai-connect' ); ?></th>
						<td>
							<?php if ( ! empty( $status['ok'] ) ) : ?>
								<strong><?php esc_html_e( 'Connected', 'readrankai-connect' ); ?></strong>
								<?php if ( ! empty( $status['agent'] ) ) : ?>
									<?php
									/* translators: %s: name of the Rank Agent in ReadRankAI. */
									echo ' &middot; ' . esc_html( sprintf( __( 'Agent: %s', 'readrankai-connect' ), $status['agent'] ) );
									?>
								<?php endif; ?>
							<?php else : ?>
								<strong><?php esc_html_e( 'Key saved, not confirmed by ReadRankAI', 'readrankai-connect' ); ?></strong>
								<?php if ( ! empty( $status['error'] ) ) : ?>
									<p class="description"><?php echo esc_html( self::error_text( $status ) ); ?></p>
									<p class="description">
										<?php
										/* translators: 1: HTTP status code, 2: error code, 3: reason code. Shown for support. */
										echo esc_html( sprintf( __( 'Details for support: HTTP %1$d, %2$s, %3$s.', 'readrankai-connect' ), isset( $status['code'] ) ? (int) $status['code'] : 0, (string) $status['error'], ! empty( $status['reason'] ) ? (string) $status['reason'] : '-' ) );
										?>
									</p>
								<?php endif; ?>
							<?php endif; ?>
							<?php if ( ! empty( $status['time'] ) ) : ?>
								<p class="description">
									<?php
									/* translators: %s: how long ago, for example "5 mins". */
									echo esc_html( sprintf( __( 'Last checked %s ago.', 'readrankai-connect' ), human_time_diff( (int) $status['time'] ) ) );
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection key', 'readrankai-connect' ); ?></th>
						<td><code><?php echo esc_html( 'rr_live_' . str_repeat( '•', 12 ) . substr( $key, -4 ) ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Works as', 'readrankai-connect' ); ?></th>
						<td><?php echo $agent ? esc_html( $agent->display_name . ' (' . $agent->user_login . ')' ) : esc_html__( 'No ReadRankAI Agent user: click Check connection', 'readrankai-connect' ); ?>
							<p class="description"><?php esc_html_e( 'ReadRankAI creates and edits posts, pages and media as this user. It cannot change plugins, themes, users or settings, and it cannot log in.', 'readrankai-connect' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default author', 'readrankai-connect' ); ?></th>
						<td><?php echo $user ? esc_html( $user->display_name ) : esc_html__( 'No user: connect again', 'readrankai-connect' ); ?>
							<p class="description"><?php esc_html_e( 'The administrator who connected is the author of new posts. Each agent can choose another author in ReadRankAI.', 'readrankai-connect' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'SEO plugin', 'readrankai-connect' ); ?></th>
						<td>
							<?php
							if ( 'rankmath' === $seo['active'] ) {
								esc_html_e( 'Rank Math', 'readrankai-connect' );
							} elseif ( 'yoast' === $seo['active'] ) {
								esc_html_e( 'Yoast SEO', 'readrankai-connect' );
							} else {
								esc_html_e( 'None found. Article schema is added by this plugin.', 'readrankai-connect' );
							}
							?>
						</td>
					</tr>
				</table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
					<input type="hidden" name="action" value="rrai_connect_check">
					<?php wp_nonce_field( 'rrai_connect_check' ); ?>
					<?php submit_button( __( 'Check connection', 'readrankai-connect' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="rrai_connect_disconnect">
					<?php wp_nonce_field( 'rrai_connect_disconnect' ); ?>
					<?php submit_button( __( 'Disconnect', 'readrankai-connect' ), 'delete', 'submit', false ); ?>
				</form>
				<h2><?php esc_html_e( 'Use a new key', 'readrankai-connect' ); ?></h2>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rrai_connect_save">
				<?php wp_nonce_field( 'rrai_connect_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="rrai_connect_key"><?php esc_html_e( 'Connection key', 'readrankai-connect' ); ?></label></th>
						<td>
							<input type="password" class="regular-text code" id="rrai_connect_key" name="rrai_connect_key" autocomplete="off" spellcheck="false" placeholder="rr_live_...">
							<p class="description"><?php esc_html_e( 'In ReadRankAI open Rank Agents, then the agent for this site, then Agent settings, and copy the connection key.', 'readrankai-connect' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Connect', 'readrankai-connect' ) ); ?>
			</form>
		</div>
		<?php
	}
}
