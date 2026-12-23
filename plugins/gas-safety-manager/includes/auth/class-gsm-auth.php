<?php
/**
 * Authentication & authorization helpers.
 *
 * Two audiences use the API:
 *   1. Logged-in staff (admin / lab manager / PI) — authorized by WP
 *      capabilities + REST nonce.
 *   2. Field users hitting the public bridge — authorized by a QR token
 *      (per-item read), never by identity.
 *
 * This class centralizes the permission_callback logic so controllers stay
 * declarative.
 *
 * @package GasSafetyManager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GSM_Auth
 */
class GSM_Auth {

	const LOGIN_MAX    = 5;   // Failed sign-ins per address per window.
	const LOGIN_WINDOW = 600; // Seconds.

	/**
	 * Attempt number of the password check now in progress (0 = none).
	 *
	 * @var int
	 */
	private static $attempt = 0;

	/**
	 * Counter name for the caller's address.
	 *
	 * @return string
	 */
	public static function login_key() {
		return 'login|' . self::client_ip();
	}

	/**
	 * Count a sign-in attempt BEFORE it is checked, atomically. Counting
	 * afterwards let requests sent together all pass the same check.
	 *
	 * @return int Attempts in this window, this one included.
	 */
	public static function login_hit() {
		return GSM_Rate_Limit::bump( self::login_key(), self::LOGIN_WINDOW );
	}

	/**
	 * The attempt was not a failure (it succeeded, or never really started).
	 *
	 * @return void
	 */
	public static function login_unhit() {
		GSM_Rate_Limit::drop( self::login_key(), self::LOGIN_WINDOW );
	}

	/**
	 * Failed attempts so far in this window.
	 *
	 * @return int
	 */
	public static function login_fails() {
		return max( 0, GSM_Rate_Limit::peek( self::login_key(), self::LOGIN_WINDOW ) );
	}

	/**
	 * Is the caller's address over the limit?
	 *
	 * @return bool
	 */
	public static function login_locked() {
		return self::login_fails() >= self::LOGIN_MAX;
	}

	/**
	 * Forget the failures of the caller's address (full, successful sign-in).
	 *
	 * @return void
	 */
	public static function login_reset() {
		GSM_Rate_Limit::clear( self::login_key() );
	}

	/**
	 * Every password check (the app, wp-login.php, XML-RPC) goes through
	 * the `authenticate` filter. Priority 1: count the attempt first.
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username Login.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public static function attempt_begin( $user, $username = '', $password = '' ) {
		// No password: recognized by an existing cookie, not a sign-in.
		self::$attempt = '' === (string) $password ? 0 : self::login_hit();
		return $user;
	}

	/**
	 * Priority 100, after every other check: refuse when over the limit (so
	 * the answer never depends on whether the password was right), and give
	 * the count back when the attempt was not a failure.
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username Login.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public static function limit_login( $user, $username = '', $password = '' ) {
		$n             = self::$attempt;
		self::$attempt = 0;
		if ( ! $n ) {
			return $user;
		}
		if ( $n > self::LOGIN_MAX ) {
			self::login_unhit(); // Refused, not checked: do not extend the count.
			return new WP_Error( 'gsm_login_locked', __( 'יותר מדי ניסיונות. נסה שוב בעוד מספר דקות.', 'gas-safety-manager' ) );
		}
		// Right password (possibly waiting for the second step, or a
		// deactivated account): not a failed guess.
		if ( $user instanceof WP_User || ( is_wp_error( $user ) && in_array( $user->get_error_code(), array( 'gsm_2fa_required', 'gsm_inactive', 'gsm_2fa_locked' ), true ) ) ) {
			self::login_unhit();
		}
		return $user;
	}

	/**
	 * Can the current user manage everything (admin)?
	 *
	 * @return bool
	 */
	public static function can_manage() {
		// A manager who still has to set up mandatory 2FA cannot do manager work.
		return self::active_now() && current_user_can( 'gsm_manage_all' ) && ! ( class_exists( 'GSM_2FA' ) && GSM_2FA::setup_required() );
	}

	/**
	 * Can the current user edit equipment/inspections/faults
	 * (lab manager or admin)?
	 *
	 * @return bool
	 */
	public static function can_edit() {
		return self::active_now() && ( current_user_can( 'gsm_edit_equipment' ) || current_user_can( 'gsm_manage_all' ) );
	}

	/**
	 * Can the current user view / report (PI, lab manager, or admin)?
	 *
	 * @return bool
	 */
	public static function can_report() {
		return self::active_now() && (
			current_user_can( 'gsm_report' )
			|| current_user_can( 'gsm_edit_equipment' )
			|| current_user_can( 'gsm_manage_all' )
		);
	}

	/**
	 * Machine role key for the current (or given) user.
	 *
	 * @param WP_User|null $user Optional user; defaults to current.
	 * @return string manager|ahmat|lab_manager|pi|user
	 */
	public static function role_key( $user = null ) {
		$u = $user ? $user : wp_get_current_user();
		if ( ! $u || ! $u->ID ) {
			return 'guest';
		}
		if ( user_can( $u, 'gsm_manage_all' ) ) {
			return 'manager';
		}
		// A user could in principle hold more than one role; pick by the
		// inspection capability that defines their primary duty.
		$quarterly = user_can( $u, 'gsm_inspect_quarterly' );
		$monthly   = user_can( $u, 'gsm_inspect_monthly' );
		if ( $quarterly && ! $monthly ) {
			return 'ahmat';
		}
		if ( user_can( $u, 'gsm_edit_equipment' ) ) {
			return 'lab_manager';
		}
		if ( user_can( $u, 'gsm_report' ) ) {
			return 'pi';
		}
		return 'user';
	}

	/**
	 * Inspection types the current (or given) user is allowed to perform.
	 *
	 * Rule: אחמ"ת → quarterly; lab manager / PI → monthly; manager → both.
	 * Everyone who can inspect at all may also file an ad-hoc inspection.
	 *
	 * @param WP_User|null $user Optional user; defaults to current.
	 * @return string[] Subset of quarterly|monthly|adhoc.
	 */
	public static function inspect_types( $user = null ) {
		$u     = $user ? $user : wp_get_current_user();
		$types = array();
		if ( ! $u || ! $u->ID ) {
			return $types;
		}
		$manage = user_can( $u, 'gsm_manage_all' );
		if ( $manage || user_can( $u, 'gsm_inspect_quarterly' ) ) {
			$types[] = 'quarterly';
		}
		if ( $manage || user_can( $u, 'gsm_inspect_monthly' ) ) {
			$types[] = 'monthly';
		}
		if ( ! empty( $types ) ) {
			$types[] = 'adhoc';
		}
		return $types;
	}

	/**
	 * Whether the current user may file an inspection of the given type.
	 *
	 * @param string $type Inspection type.
	 * @return bool
	 */
	public static function can_inspect_type( $type ) {
		return in_array( (string) $type, self::inspect_types(), true );
	}

	/**
	 * The current user is logged in and not deactivated. Every capability
	 * check goes through this, so a deactivated user loses API access at once
	 * (an existing session or a fresh wp-login.php login no longer helps).
	 *
	 * @return bool
	 */
	private static function active_now() {
		$id = get_current_user_id();
		return $id > 0 && self::is_active( $id );
	}

	/**
	 * authenticate filter (priority 30, after the password check): refuse
	 * sign-in for a deactivated user on every login path (wp-login.php, the
	 * app login, XML-RPC, application passwords).
	 *
	 * @param WP_User|WP_Error|null $user User being authenticated.
	 * @return WP_User|WP_Error|null
	 */
	public static function block_inactive_login( $user ) {
		if ( $user instanceof WP_User && ! self::is_active( $user ) ) {
			return new WP_Error( 'gsm_inactive', __( 'החשבון הושבת. פנו למנהל המערכת.', 'gas-safety-manager' ) );
		}
		return $user;
	}

	/**
	 * Whether a user is active (not deactivated by a manager).
	 * Active by default; only an explicit '0' meta deactivates.
	 *
	 * @param int|WP_User $user User or ID.
	 * @return bool
	 */
	public static function is_active( $user ) {
		$id = is_object( $user ) ? (int) $user->ID : (int) $user;
		if ( ! $id ) {
			return false;
		}
		return '0' !== (string) get_user_meta( $id, 'gsm_active', true );
	}

	/**
	 * permission_callback: require manage capability.
	 *
	 * @return bool|WP_Error
	 */
	public static function require_manage() {
		if ( self::can_manage() ) {
			return true;
		}
		return self::deny();
	}

	/**
	 * permission_callback: require edit capability.
	 *
	 * @return bool|WP_Error
	 */
	public static function require_edit() {
		if ( self::can_edit() ) {
			return true;
		}
		return self::deny();
	}

	/**
	 * permission_callback: require report/view capability.
	 *
	 * @return bool|WP_Error
	 */
	public static function require_report() {
		if ( self::can_report() ) {
			return true;
		}
		return self::deny();
	}

	/**
	 * Can the current user manage QR issuance? Manager (full) or an אחמ"ת,
	 * mirroring the old portal's "מנהל,אחמ"ת" restriction on that tab.
	 *
	 * @return bool
	 */
	public static function can_issuance() {
		return self::can_manage() || ( self::active_now() && 'ahmat' === self::role_key() );
	}

	/**
	 * permission_callback: require QR-issuance access.
	 *
	 * @return bool|WP_Error
	 */
	public static function require_issuance() {
		if ( self::can_issuance() ) {
			return true;
		}
		return self::deny();
	}

	/**
	 * A standard 401/403 error. We return 403 for logged-in-but-unauthorized,
	 * 401 when there is no authenticated user at all.
	 *
	 * @return WP_Error
	 */
	private static function deny() {
		if ( is_user_logged_in() ) {
			return new WP_Error(
				'gsm_forbidden',
				__( 'You do not have permission to perform this action.', 'gas-safety-manager' ),
				array( 'status' => 403 )
			);
		}
		return new WP_Error(
			'gsm_unauthorized',
			__( 'Authentication required.', 'gas-safety-manager' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Hash an IP address for privacy-preserving scan logs (Amendment 13).
	 * Uses a site-specific salt so hashes are not cross-site correlatable.
	 *
	 * @param string $ip Raw IP.
	 * @return string 64-char hash.
	 */
	public static function hash_ip( $ip ) {
		$salt = wp_salt( 'nonce' );
		return hash( 'sha256', $salt . '|' . $ip );
	}

	/**
	 * Best-effort client IP (behind proxies it may be the proxy).
	 * We only ever store the HASH of this, never the raw value.
	 *
	 * @return string
	 */
	public static function client_ip() {
		return GSM_Rate_Limit::client_ip();
	}
}
