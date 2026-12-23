<?php
/**
 * Lightweight per-IP rate limiter (transient-based, no third party).
 *
 * Fixed-window approximation: each bucket counts hits from one IP within a
 * window. Used to protect public and abuse-prone endpoints (fault reporting,
 * bridge, attachment download, broadcast).
 *
 * @package GasSafetyManager
 * @author  Diamond Rubinny
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GSM_Rate_Limit
 */
class GSM_Rate_Limit {

	/**
	 * Return true when the caller has exceeded the limit for this bucket.
	 *
	 * @param string $bucket      Logical action name (e.g. 'report-fault').
	 * @param int    $max         Max hits allowed per window.
	 * @param int    $window_secs Window length in seconds.
	 * @return bool True = blocked (too many), false = allowed (and counted).
	 */
	public static function too_many( $bucket, $max, $window_secs ) {
		// Counted by the database in one statement (see bump()), so requests
		// sent together cannot all read the same "still under the limit".
		$name = self::bucket( $bucket );
		if ( self::bump( $name, $window_secs ) > (int) $max ) {
			self::drop( $name, $window_secs );
			return true;
		}
		return false;
	}

	/**
	 * Counter name of a bucket for the caller's address.
	 *
	 * @param string $bucket Logical action name.
	 * @return string
	 */
	public static function bucket( $bucket ) {
		return 'rl|' . (string) $bucket . '|' . self::client_ip();
	}

	/**
	 * Best-effort client IP (never trusted for security decisions, only for
	 * coarse rate buckets). Prefers REMOTE_ADDR.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		$ip = is_string( $ip ) ? trim( $ip ) : '0.0.0.0';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';

		// Behind a reverse proxy / CDN the server sees the proxy's address
		// for every visitor, so everyone would share one bucket. The
		// forwarded header is read ONLY when the request really comes from a
		// proxy the site owner listed in wp-config.php:
		// define( 'GSM_TRUSTED_PROXIES', '10.0.0.5, 192.168.1.0/24' );
		// Anyone can send that header, so it is never trusted by default.
		$trusted = self::trusted_proxies();
		if ( $trusted && self::ip_in( $ip, $trusted ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$hops = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );
			// Walk from the nearest hop outwards; the first address that is
			// not one of our own proxies is the visitor.
			for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {
				if ( ! filter_var( $hops[ $i ], FILTER_VALIDATE_IP ) ) {
					break;
				}
				if ( ! self::ip_in( $hops[ $i ], $trusted ) ) {
					return $hops[ $i ];
				}
			}
		}
		return $ip;
	}

	/**
	 * Proxies listed in GSM_TRUSTED_PROXIES (addresses or CIDR ranges).
	 *
	 * @return string[]
	 */
	public static function trusted_proxies() {
		if ( ! defined( 'GSM_TRUSTED_PROXIES' ) || ! is_string( GSM_TRUSTED_PROXIES ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', GSM_TRUSTED_PROXIES ) ) ) );
	}

	/**
	 * Is an address inside any of the given addresses / CIDR ranges?
	 *
	 * @param string   $ip   Address (IPv4 or IPv6).
	 * @param string[] $list Addresses or ranges.
	 * @return bool
	 */
	public static function ip_in( $ip, $list ) {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return false;
		}
		foreach ( (array) $list as $range ) {
			$parts = explode( '/', (string) $range, 2 );
			$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? min( (int) $parts[1], 8 * strlen( $net ) ) : 8 * strlen( $net );
			$full = intdiv( $bits, 8 );
			$rest = $bits % 8;
			if ( 0 !== strncmp( $bin, $net, $full ) ) {
				continue;
			}
			if ( 0 === $rest || ( ( ord( $bin[ $full ] ) ^ ord( $net[ $full ] ) ) & ( 0xFF << ( 8 - $rest ) & 0xFF ) ) === 0 ) {
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------------
	// Atomic counter
	// ------------------------------------------------------------------
	// A transient is read, then written: requests that arrive together all
	// read the same value, so a limit of 5 could be passed many times over.
	// These counters are incremented by the database in one statement.

	/**
	 * Row name for a counter in the current window.
	 *
	 * @param string $name   Counter name.
	 * @param int    $window Window in seconds.
	 * @return string
	 */
	private static function row( $name, $window ) {
		$window = max( 1, (int) $window );
		return 'gsm_ct_' . md5( (string) $name ) . '_' . $window . '_' . (int) floor( time() / $window );
	}

	/**
	 * Add one and return the new value.
	 *
	 * @param string $name   Counter name.
	 * @param int    $window Window in seconds (fixed windows).
	 * @return int
	 */
	public static function bump( $name, $window ) {
		global $wpdb;
		$k = self::row( $name, $window );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $k ) );
		if ( ! $n ) {
			// First hit in this window. Two requests can both get here: the
			// unique key lets one insert win, the other adds to it.
			$hide = $wpdb->suppress_errors( true );
			$made = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", $k ) );
			$wpdb->suppress_errors( $hide );
			if ( ! $made ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $k ) );
			}
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $k ) );
		// phpcs:enable
	}

	/**
	 * Take one back (the attempt turned out not to be a failure).
	 *
	 * @param string $name   Counter name.
	 * @param int    $window Window in seconds.
	 * @return void
	 */
	public static function drop( $name, $window ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s", self::row( $name, $window ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Current value, without changing it.
	 *
	 * @param string $name   Counter name.
	 * @param int    $window Window in seconds.
	 * @return int
	 */
	public static function peek( $name, $window ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::row( $name, $window ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Clear a counter (all windows).
	 *
	 * @param string $name Counter name.
	 * @return void
	 */
	public static function clear( $name ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'gsm_ct_' . md5( (string) $name ) . '_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Remove counters whose window has passed. Runs with the daily job.
	 *
	 * @return int Rows removed.
	 */
	public static function sweep() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'gsm_ct_' ) . '%' ) );
		$gone  = 0;
		foreach ( $names as $k ) {
			if ( preg_match( '/_(\d+)_(\d+)$/', $k, $m ) && ( (int) $m[2] + 2 ) * (int) $m[1] < time() ) {
				$gone += (int) $wpdb->delete( $wpdb->options, array( 'option_name' => $k ) );
			}
		}
		// phpcs:enable
		return $gone;
	}

	/**
	 * Standard WP_Error for a throttled request.
	 *
	 * @return WP_Error
	 */
	public static function error() {
		return new WP_Error( 'gsm_rate_limited', __( 'יותר מדי בקשות. נסו שוב בעוד מספר דקות.', 'gas-safety-manager' ), array( 'status' => 429 ) );
	}
}
