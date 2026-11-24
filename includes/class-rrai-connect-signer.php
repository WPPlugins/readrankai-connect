<?php
/**
 * The connection key and the request signatures used in both directions.
 *
 * Every request carries the key id, the Unix time, a nonce (32 hex characters, used once) and a signature
 * (HMAC-SHA256 with the whole connection key over "v1\n<time>\n<nonce>\n<METHOD>\n<route>\n<sha256 of the payload>").
 * Some hosts drop custom headers, so these travel inside the request: as an envelope body
 * {"rrai": {"v", "key", "time", "nonce", "signature", "checksum", "bytes"}, "payload": "<the message as JSON>"}, or in
 * the query string (rrai_key, rrai_time, rrai_nonce, rrai_signature, rrai_checksum, rrai_bytes). Requests with the
 * headers X-RRAI-Key, X-RRAI-Time, X-RRAI-Nonce and X-RRAI-Signature (plugin 1.0.1 and earlier) are still accepted.
 * Replies are signed over "v1-reply\n<request nonce>\n<time>\n<sha256 of the reply payload>" and go back the way the
 * request came. A request older or newer than five minutes, or with a nonce seen before, is refused.
 *
 * @package ReadRankAI_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Key storage, signatures and replay protection.
 */
class RRAI_Connect_Signer {

	const KEY_OPTION  = 'rrai_connect_key';
	const USER_OPTION = 'rrai_connect_user';
	const WINDOW      = 300;
	const DB_VERSION  = '1';

	/**
	 * The saved connection key, or an empty string.
	 *
	 * @return string
	 */
	public static function get_key() {
		$key = get_option( self::KEY_OPTION, '' );
		return ( is_string( $key ) && self::valid_key( $key ) ) ? $key : '';
	}

	/**
	 * Whether a value has the form of a connection key: rr_live_ and 52 lower case letters or digits.
	 *
	 * @param mixed $key Value to check.
	 * @return bool
	 */
	public static function valid_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^rr_live_[a-z0-9]{52}$/', $key );
	}

	/**
	 * The key id: the 12 characters after the prefix. It names the key without revealing it.
	 *
	 * @param string $key Connection key.
	 * @return string
	 */
	public static function key_id( $key ) {
		return substr( $key, 8, 12 );
	}

	/**
	 * The signature of a request.
	 *
	 * @param string $key    Connection key.
	 * @param int    $time   Unix time.
	 * @param string $nonce  Request nonce.
	 * @param string $method HTTP method.
	 * @param string $route  REST route or path, for example /readrankai/v1/health.
	 * @param string $body   Raw request body.
	 * @return string
	 */
	public static function sign( $key, $time, $nonce, $method, $route, $body ) {
		$text = 'v1' . "\n" . (int) $time . "\n" . $nonce . "\n" . strtoupper( $method ) . "\n" . $route . "\n" . hash( 'sha256', (string) $body );
		return hash_hmac( 'sha256', $text, $key );
	}

	/**
	 * The signature of a reply to the request that carried $nonce.
	 *
	 * @param string $key   Connection key.
	 * @param string $nonce Nonce of the request answered.
	 * @param int    $time  Unix time of the reply.
	 * @param string $body  Raw reply body.
	 * @return string
	 */
	public static function sign_reply( $key, $nonce, $time, $body ) {
		$text = 'v1-reply' . "\n" . $nonce . "\n" . (int) $time . "\n" . hash( 'sha256', (string) $body );
		return hash_hmac( 'sha256', $text, $key );
	}

	/**
	 * A signed request body in the envelope form: the signature fields travel in the body, because some hosts drop
	 * custom headers. The payload (the message as a JSON string) is what is signed.
	 *
	 * @param string $kid     Key id.
	 * @param int    $time    Unix time.
	 * @param string $nonce   Nonce.
	 * @param string $sig     Signature over the payload.
	 * @param string $payload The message as JSON.
	 * @return string
	 */
	public static function envelope( $kid, $time, $nonce, $sig, $payload ) {
		return (string) wp_json_encode(
			array(
				'rrai'    => array(
					'v'         => 1,
					'key'       => $kid,
					'time'      => (int) $time,
					'nonce'     => $nonce,
					'signature' => $sig,
					'checksum'  => hash( 'sha256', (string) $payload ),
					'bytes'     => strlen( (string) $payload ),
				),
				'payload' => (string) $payload,
			)
		);
	}

	/**
	 * The signature fields as a query string (the fallback form; the body is then the payload itself).
	 *
	 * @param string $kid     Key id.
	 * @param int    $time    Unix time.
	 * @param string $nonce   Nonce.
	 * @param string $sig     Signature over the payload.
	 * @param string $payload The message as JSON.
	 * @return string
	 */
	public static function auth_query( $kid, $time, $nonce, $sig, $payload ) {
		return http_build_query(
			array(
				'rrai_key'       => $kid,
				'rrai_time'      => (int) $time,
				'rrai_nonce'     => $nonce,
				'rrai_signature' => $sig,
				'rrai_checksum'  => hash( 'sha256', (string) $payload ),
				'rrai_bytes'     => strlen( (string) $payload ),
			)
		);
	}

	/**
	 * Whether a body is an envelope; returns it decoded, or null.
	 *
	 * @param string $body Body.
	 * @return array|null
	 */
	public static function open_envelope( $body ) {
		if ( '' === $body || '{' !== $body[0] || false === strpos( $body, '"rrai"' ) ) {
			return null;
		}
		$json = json_decode( $body, true );
		return ( is_array( $json ) && isset( $json['rrai'], $json['payload'] ) && is_array( $json['rrai'] ) && is_string( $json['payload'] ) ) ? $json : null;
	}

	/**
	 * The signature of a reply: from its envelope, else from its headers. Returns array( time, signature, payload ) or null.
	 *
	 * @param string $raw         Reply body.
	 * @param string $head_time   X-RRAI-Time header.
	 * @param string $head_sig    X-RRAI-Signature header.
	 * @return array|null
	 */
	public static function reply_parts( $raw, $head_time, $head_sig ) {
		$env = self::open_envelope( $raw );
		if ( $env ) {
			return array(
				'time'      => isset( $env['rrai']['time'] ) ? (string) $env['rrai']['time'] : '',
				'signature' => isset( $env['rrai']['signature'] ) ? (string) $env['rrai']['signature'] : '',
				'payload'   => $env['payload'],
			);
		}
		if ( '' === $head_sig ) {
			return null;
		}
		return array(
			'time'      => $head_time,
			'signature' => $head_sig,
			'payload'   => $raw,
		);
	}

	/**
	 * A new random nonce of 32 hex characters.
	 *
	 * @return string
	 */
	public static function new_nonce() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Whether $time is within the allowed clock difference.
	 *
	 * @param mixed $time Unix time as sent.
	 * @return bool
	 */
	public static function fresh_time( $time ) {
		if ( ! is_string( $time ) && ! is_int( $time ) ) {
			return false;
		}
		if ( ! preg_match( '/^\d{9,11}$/', (string) $time ) ) {
			return false;
		}
		return abs( time() - (int) $time ) <= self::WINDOW;
	}

	/**
	 * Name of the table of used nonces.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rrai_connect_nonces';
	}

	/**
	 * Creates the nonce table (on activation and when the stored version is older).
	 */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta( "CREATE TABLE {$table} (\n nonce char(32) NOT NULL,\n seen bigint(20) unsigned NOT NULL,\n PRIMARY KEY  (nonce),\n KEY seen (seen)\n) {$charset};" );
		update_option( 'rrai_connect_db', self::DB_VERSION, false );
	}

	/**
	 * Records a nonce. False when it was used before (a replayed request).
	 *
	 * @param string $nonce Request nonce.
	 * @return bool
	 */
	public static function use_nonce( $nonce ) {
		global $wpdb;
		if ( get_option( 'rrai_connect_db' ) !== self::DB_VERSION ) {
			self::create_table();
		}
		$table = self::table();
		// A unique key makes this atomic: a second request with the same nonce inserts nothing.
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (nonce, seen) VALUES (%s, %d)', $table, $nonce, time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own nonce table; a cache would defeat replay protection.
		if ( 1 === wp_rand( 1, 50 ) ) {
			self::prune();
		}
		return 1 === (int) $added;
	}

	/**
	 * Deletes nonces older than twice the time window (they can no longer pass the time check).
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE seen < %d', $table, time() - 2 * self::WINDOW ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own nonce table.
	}

	/**
	 * Drops the nonce table (uninstall).
	 */
	public static function drop_table() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, removed on uninstall.
	}
}
