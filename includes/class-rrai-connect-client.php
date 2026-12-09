<?php
/**
 * Signed requests from this site to ReadRankAI (connect, status events, health, deactivate).
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends signed messages to ReadRankAI and checks the signed reply.
 */
class RRAI_Connect_Client {

	const ROUTE         = '/wp-connect.php';
	const STATUS_OPTION = 'rrai_connect_status';
	const AUTH_OPTION   = 'rrai_connect_auth';

	/**
	 * ReadRankAI's address. A site owner may point it elsewhere only with the RRAI_CONNECT_API constant.
	 *
	 * @return string
	 */
	public static function api_base() {
		$base = defined( 'RRAI_CONNECT_API' ) ? (string) RRAI_CONNECT_API : 'https://readrankai.com';
		return untrailingslashit( esc_url_raw( $base ) );
	}

	/**
	 * Details about this site that ReadRankAI shows in Agent settings. "user" is the default author (the
	 * administrator who connected: id and display name) with what ReadRankAI can do through the ReadRankAI Agent user:
	 * publish, upload, edit others' posts, and create tags ("terms", as WordPress core allows with assign_terms).
	 *
	 * @return array
	 */
	public static function health() {
		$user  = get_userdata( RRAI_Connect_Rest::default_author() );
		$agent = RRAI_Connect_Agent::user();
		$can   = static function ( $cap ) use ( $agent ) {
			return $agent ? user_can( $agent, $cap ) : false;
		};
		return array(
			'plugin'     => RRAI_CONNECT_VERSION,
			'wordpress'  => get_bloginfo( 'version' ),
			'php'        => PHP_VERSION,
			'seo'        => RRAI_Connect_Rest::seo_plugins(),
			'site_url'   => home_url( '/' ),
			'name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'timezone'   => wp_timezone_string(),
			'permalinks' => '' !== (string) get_option( 'permalink_structure' ),
			'user'       => $user ? array(
				'id'          => (int) $user->ID,
				'name'        => $user->display_name,
				'publish'     => $can( 'publish_posts' ),
				'upload'      => $can( 'upload_files' ),
				'edit_others' => $can( 'edit_others_posts' ),
				'terms'       => $can( get_taxonomy( 'post_tag' )->cap->assign_terms ),
			) : null,
			'agent'      => $agent ? array(
				'id'   => (int) $agent->ID,
				'name' => $agent->display_name,
				'role' => RRAI_Connect_Agent::ROLE,
			) : null,
			'schema'     => RRAI_Connect_Schema::outputs(),
		);
	}

	/**
	 * Forgets the connection on this site: the key and its settings go, the scheduled events stop, and the
	 * ReadRankAI Agent user loses its role (the user stays, so its media keep their author). Signed requests fail at
	 * once. Used by Disconnect, and when ReadRankAI no longer knows the key (it was rotated or removed there).
	 */
	public static function forget() {
		delete_option( RRAI_Connect_Signer::KEY_OPTION );
		delete_option( RRAI_Connect_Signer::USER_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_option( RRAI_Connect_Events::QUEUE_OPTION );
		delete_option( self::AUTH_OPTION );
		RRAI_Connect_Events::unschedule();
		RRAI_Connect_Agent::revoke();
	}

	/**
	 * Sends one signed message. Returns array( 'ok' => bool, 'code' => HTTP status, 'data' => reply, 'error' => text ).
	 *
	 * @param string $type    connect, events, health, deactivate or disconnect.
	 * @param array  $payload Extra fields of the message.
	 * @param int    $timeout Seconds to wait.
	 * @return array
	 */
	public static function send( $type, $payload, $timeout = 8 ) {
		$key = RRAI_Connect_Signer::get_key();
		if ( '' === $key ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'data'  => null,
				'error' => 'no_key',
			);
		}
		$body = wp_json_encode(
			array_merge(
				$payload,
				array(
					'type'     => $type,
					'site_url' => home_url( '/' ),
					'plugin'   => RRAI_CONNECT_VERSION,
				)
			)
		);
		$body = (string) $body;
		// Some hosts drop custom headers, so the signature travels inside the request: first as an envelope in the
		// body, then (if that is refused on the way) in the query string. The form that worked goes first next time.
		$modes = 'query' === get_option( self::AUTH_OPTION ) ? array( 'query', 'envelope' ) : array( 'envelope', 'query' );
		$out   = null;
		foreach ( $modes as $mode ) {
			$out   = self::send_as( $mode, $key, $body, $timeout );
			$retry = ! $out['ok'] && 0 !== $out['code'] && ( 'bad_json' === $out['error'] || ( 'bad_signature' === $out['error'] && in_array( $out['reason'], array( 'headers', 'body_changed', 'body_empty' ), true ) ) );
			if ( ! $retry ) {
				break;
			}
		}
		if ( $out['ok'] && get_option( self::AUTH_OPTION ) !== $mode ) {
			update_option( self::AUTH_OPTION, $mode, false );
		}
		// ReadRankAI no longer has this key (rotated, disconnected or the agent deleted there, reason "revoked"): this
		// site stops accepting it at once, so an old key never keeps working here. The settings page then asks for the
		// current key. Any other refusal, and a 503 when ReadRankAI has a problem of its own, keeps the key (1.3.2).
		if ( 401 === $out['code'] && 'unknown_key' === $out['error'] && 'revoked' === $out['reason'] ) {
			self::forget();
			$out['gone'] = true;
			update_option(
				self::STATUS_OPTION,
				array(
					'ok'    => false,
					'error' => 'unknown_key',
					'code'  => 401,
					'time'  => time(),
					'gone'  => true,
				),
				false
			);
		}
		return $out;
	}

	/**
	 * Sends one signed message in one form (envelope or query) and checks the signed reply.
	 *
	 * @param string $mode    envelope or query.
	 * @param string $key     Connection key.
	 * @param string $body    The message as JSON.
	 * @param int    $timeout Seconds to wait.
	 * @return array
	 */
	private static function send_as( $mode, $key, $body, $timeout ) {
		$time  = time();
		$nonce = RRAI_Connect_Signer::new_nonce();
		$sig   = RRAI_Connect_Signer::sign( $key, $time, $nonce, 'POST', self::ROUTE, $body );
		$kid   = RRAI_Connect_Signer::key_id( $key );
		$url   = self::api_base() . self::ROUTE;
		if ( 'query' === $mode ) {
			$url .= '?' . RRAI_Connect_Signer::auth_query( $kid, $time, $nonce, $sig, $body );
			$send = $body;
		} else {
			$send = RRAI_Connect_Signer::envelope( $kid, $time, $nonce, $sig, $body );
		}
		$reply = wp_remote_post(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'user-agent'  => 'ReadRankAI-Connect/' . RRAI_CONNECT_VERSION . '; ' . home_url( '/' ),
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => $send,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $reply ) ) {
			return array(
				'ok'     => false,
				'code'   => 0,
				'data'   => null,
				'error'  => 'unreachable',
				'reason' => '',
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $reply );
		$raw  = (string) wp_remote_retrieve_body( $reply );
		$data = json_decode( $raw, true );
		if ( 200 !== $code ) {
			return array(
				'ok'     => false,
				'code'   => $code,
				'data'   => is_array( $data ) ? $data : null,
				'error'  => is_array( $data ) && isset( $data['error'] ) ? sanitize_key( $data['error'] ) : 'refused',
				'reason' => is_array( $data ) && isset( $data['reason'] ) ? sanitize_key( $data['reason'] ) : '',
				'skew'   => is_array( $data ) && isset( $data['server_time'] ) ? $time - (int) $data['server_time'] : null,
				'via'    => $mode,
			);
		}
		// Only a reply signed with this key comes from ReadRankAI (signature in the reply envelope, else its headers).
		$signed = RRAI_Connect_Signer::reply_parts(
			$raw,
			(string) wp_remote_retrieve_header( $reply, 'x-rrai-time' ),
			(string) wp_remote_retrieve_header( $reply, 'x-rrai-signature' )
		);
		if ( ! $signed || ! RRAI_Connect_Signer::fresh_time( $signed['time'] ) || ! hash_equals( RRAI_Connect_Signer::sign_reply( $key, $nonce, (int) $signed['time'], $signed['payload'] ), $signed['signature'] ) ) {
			return array(
				'ok'     => false,
				'code'   => $code,
				'data'   => null,
				'error'  => 'bad_reply',
				'reason' => '',
				'via'    => $mode,
			);
		}
		$data = json_decode( $signed['payload'], true );
		return array(
			'ok'     => true,
			'code'   => $code,
			'data'   => is_array( $data ) ? $data : array(),
			'error'  => '',
			'reason' => '',
			'via'    => $mode,
		);
	}

	/**
	 * Tells ReadRankAI this site is connected (with its health) and stores the outcome for the settings page.
	 *
	 * @return array The send() result.
	 */
	public static function connect() {
		$result = self::send( 'connect', array( 'health' => self::health() ) );
		if ( ! empty( $result['gone'] ) ) {
			return $result; // The key was forgotten (send()); the stored outcome says so.
		}
		update_option(
			self::STATUS_OPTION,
			array(
				'ok'     => $result['ok'],
				'error'  => $result['error'],
				'reason' => isset( $result['reason'] ) ? $result['reason'] : '',
				'code'   => (int) $result['code'],
				'skew'   => isset( $result['skew'] ) ? $result['skew'] : null,
				'agent'  => $result['ok'] && isset( $result['data']['agent'] ) ? sanitize_text_field( (string) $result['data']['agent'] ) : '',
				'time'   => time(),
			),
			false
		);
		return $result;
	}
}
