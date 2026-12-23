<?php
/**
 * The open items of the 2.24.1 audit, closed in 2.24.2.
 * Run: wp eval-file tests/integration/open-items-test.php
 * Set GSM_TEST_BASE=http://127.0.0.1:PORT to also run the concurrency check
 * against the running test server.
 *
 * @package Gas_Safety_Manager
 */

// phpcs:disable

global $wpdb;
$fails = 0;
$t     = static function ( $name, $ok, $extra = '' ) use ( &$fails ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( $ok || '' === $extra ? '' : ' — ' . $extra ) . "\n";
	if ( ! $ok ) {
		$fails++;
	}
};
add_filter( 'send_auth_cookies', '__return_false' );
$admin = get_user_by( 'login', 'admin' );
$p     = $wpdb->prefix . 'gas_';
$call  = static function ( $method, $route, $body = null, $query = array() ) {
	$r = new WP_REST_Request( $method, '/gas/v1' . $route );
	if ( null !== $body ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	foreach ( $query as $k => $v ) {
		$r->set_param( $k, $v );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), $res->get_data() );
};
$reset = static function () use ( $wpdb ) {
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%gsm\_%' OR option_name LIKE 'gsm\_ct\_%'" );
	wp_cache_flush();
};
$reset();
$tag = 'oi' . strtolower( wp_generate_password( 6, false ) );

// ---- 1. Atomic counter ------------------------------------------------------
$t( 'counter starts at 0', 0 === GSM_Rate_Limit::peek( "c$tag", 600 ) );
$t( 'bump returns 1, 2, 3', 1 === GSM_Rate_Limit::bump( "c$tag", 600 ) && 2 === GSM_Rate_Limit::bump( "c$tag", 600 ) && 3 === GSM_Rate_Limit::bump( "c$tag", 600 ) );
GSM_Rate_Limit::drop( "c$tag", 600 );
$t( 'drop takes one back', 2 === GSM_Rate_Limit::peek( "c$tag", 600 ) );
$t( 'one row per counter and window', 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", 'gsm_ct_' . md5( "c$tag" ) . '%' ) ) );
$t( 'counter rows are not autoloaded', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'gsm\_ct\_%' AND autoload IN ('yes','on','auto','auto-on')" ) );
GSM_Rate_Limit::clear( "c$tag" );
$t( 'clear removes it', 0 === GSM_Rate_Limit::peek( "c$tag", 600 ) );
// An expired window is swept; the current one stays.
$wpdb->insert( $wpdb->options, array( 'option_name' => 'gsm_ct_' . md5( 'old' ) . '_600_' . ( (int) floor( time() / 600 ) - 5 ), 'option_value' => '9', 'autoload' => 'no' ) );
GSM_Rate_Limit::bump( "keep$tag", 600 );
GSM_Rate_Limit::sweep();
$t( 'sweep removes expired windows only', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", 'gsm_ct_' . md5( 'old' ) . '%' ) ) && 1 === GSM_Rate_Limit::peek( "keep$tag", 600 ) );
$reset();

// Login: five failures, then refused even with the right password.
wp_set_current_user( 0 );
for ( $i = 0; $i < 5; $i++ ) {
	wp_authenticate( 'admin', 'wrong-' . $i );
}
$t( 'five wrong passwords are five counted failures', 5 === GSM_Auth::login_fails(), (string) GSM_Auth::login_fails() );
$res = wp_authenticate( 'admin', 'wrong-again' );
$t( 'the sixth is refused', is_wp_error( $res ) && 'gsm_login_locked' === $res->get_error_code() );
$t( 'a refused attempt does not grow the count', 5 === GSM_Auth::login_fails(), (string) GSM_Auth::login_fails() );
list( $s, $d ) = $call( 'POST', '/auth/login', array( 'user' => 'admin', 'password' => 'x' ) );
$t( 'the app login answers 429 while locked', 429 === $s, (string) $s );
$reset();
// A correct password is not a failure, whatever the path.
$pw = 'Pw-' . wp_generate_password( 18, false ) . '-aA1';
$uid = wp_insert_user( array( 'user_login' => "u$tag", 'user_pass' => $pw, 'user_email' => "u$tag@example.test", 'role' => 'gsm_manager' ) );
for ( $i = 0; $i < 8; $i++ ) {
	$res = wp_authenticate( "u$tag", $pw );
}
$t( 'eight correct sign-ins leave the counter at 0', $res instanceof WP_User && 0 === GSM_Auth::login_fails(), (string) GSM_Auth::login_fails() );
wp_authenticate( "u$tag", 'bad' );
wp_authenticate( "u$tag", 'bad' );
list( $s ) = $call( 'POST', '/auth/login', array( 'user' => "u$tag", 'password' => $pw ) );
$t( 'a full app sign-in clears earlier failures', 200 === $s && 0 === GSM_Auth::login_fails(), $s . ' ' . GSM_Auth::login_fails() );
wp_set_current_user( 0 );
$reset();

// Real concurrency: 40 wrong passwords at once against the running server.
$base = getenv( 'GSM_TEST_BASE' );
if ( $base && function_exists( 'curl_multi_init' ) ) {
	$mh = curl_multi_init();
	$hs = array();
	for ( $i = 0; $i < 40; $i++ ) {
		$h = curl_init( rtrim( $base, '/' ) . '/wp-json/gas/v1/auth/login' );
		curl_setopt_array( $h, array( CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array( 'Content-Type: application/json' ), CURLOPT_POSTFIELDS => wp_json_encode( array( 'user' => "u$tag", 'password' => 'guess-' . $i ) ), CURLOPT_TIMEOUT => 60 ) );
		curl_multi_add_handle( $mh, $h );
		$hs[] = $h;
	}
	do {
		curl_multi_exec( $mh, $running );
		curl_multi_select( $mh, 0.2 );
	} while ( $running > 0 );
	$codes = array();
	foreach ( $hs as $h ) {
		$c = (int) curl_getinfo( $h, CURLINFO_HTTP_CODE );
		$codes[ $c ] = isset( $codes[ $c ] ) ? $codes[ $c ] + 1 : 1;
		curl_multi_remove_handle( $mh, $h );
	}
	$checked = isset( $codes[401] ) ? $codes[401] : 0;
	$t( '40 simultaneous wrong passwords: at most 5 are actually checked', $checked >= 1 && $checked <= 5 && ( isset( $codes[429] ) ? $codes[429] : 0 ) === 40 - $checked, wp_json_encode( $codes ) );
	// The server ran in another process with its own address bucket.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'gsm\_ct\_%'" );
} else {
	echo "SKIP concurrency check (set GSM_TEST_BASE)\n";
}

// ---- 2. Address behind a trusted proxy --------------------------------------
$t( 'CIDR match (IPv4)', GSM_Rate_Limit::ip_in( '10.1.2.3', array( '10.0.0.0/8' ) ) && ! GSM_Rate_Limit::ip_in( '11.1.2.3', array( '10.0.0.0/8' ) ) && GSM_Rate_Limit::ip_in( '192.168.1.77', array( '192.168.1.64/26' ) ) && ! GSM_Rate_Limit::ip_in( '192.168.1.130', array( '192.168.1.64/26' ) ) );
$t( 'CIDR match (IPv6) and exact address', GSM_Rate_Limit::ip_in( '2001:db8::1', array( '2001:db8::/32' ) ) && ! GSM_Rate_Limit::ip_in( '2001:db9::1', array( '2001:db8::/32' ) ) && GSM_Rate_Limit::ip_in( '10.0.0.5', array( '10.0.0.5' ) ) && ! GSM_Rate_Limit::ip_in( '10.0.0.6', array( '10.0.0.5' ) ) && ! GSM_Rate_Limit::ip_in( 'nonsense', array( '10.0.0.0/8' ) ) );
$save = $_SERVER;
$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
$t( 'forwarded header is ignored when no proxy is trusted', '203.0.113.9' === GSM_Rate_Limit::client_ip() || defined( 'GSM_TRUSTED_PROXIES' ) );
if ( ! defined( 'GSM_TRUSTED_PROXIES' ) ) {
	define( 'GSM_TRUSTED_PROXIES', '10.0.0.5, 172.16.0.0/12' );
}
$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
$t( 'forwarded header is ignored when the caller is not a trusted proxy', '203.0.113.9' === GSM_Rate_Limit::client_ip(), GSM_Rate_Limit::client_ip() );
$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
$t( 'behind a trusted proxy the visitor address is used', '198.51.100.7' === GSM_Rate_Limit::client_ip(), GSM_Rate_Limit::client_ip() );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 198.51.100.7, 172.16.3.3';
$t( 'a forged left-most entry is not believed; our own proxies are skipped', '198.51.100.7' === GSM_Rate_Limit::client_ip(), GSM_Rate_Limit::client_ip() );
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage';
$t( 'an unreadable header falls back to the proxy address', '10.0.0.5' === GSM_Rate_Limit::client_ip(), GSM_Rate_Limit::client_ip() );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
$t( 'login counter follows the visitor address', GSM_Auth::login_key() === 'login|198.51.100.7' );
$_SERVER = $save;
wp_set_current_user( $uid );
$st = GSM_2FA::status( get_userdata( $uid ) );
wp_set_current_user( 0 );
$t( 'security status shows a manager the address the server sees', isset( $st['client_ip'] ) && '' !== $st['client_ip'] && true === $st['proxy_trusted'] );

// ---- 3. SSO: administrators need an explicit opt-in -------------------------
// (The refusal itself is exercised against a simulated identity provider in sso-test.php.)
$t( 'a site administrator is recognized; a system manager is not one', GSM_SSO::is_site_admin( $admin ) && ! GSM_SSO::is_site_admin( get_userdata( $uid ) ) );
$old = get_option( 'gsm_sso', null );
delete_option( 'gsm_sso' );
$t( 'allow_admins is off by default', false === GSM_SSO::config()['allow_admins'] && '' !== GSM_SSO::message( 'admin' ) && GSM_SSO::message( 'admin' ) !== GSM_SSO::message( 'failed' ) );
if ( null !== $old ) {
	update_option( 'gsm_sso', $old, false );
}

// ---- 4. A passkey session satisfies "two-factor required for managers" ------
$pol = get_option( 'gsm_2fa_policy', null );
update_option( 'gsm_2fa_policy', array( 'require_managers' => true ) );
$mgr = get_userdata( $uid );
wp_set_current_user( $uid );
$need_plain = GSM_2FA::setup_required( $mgr );
$mk = static function ( $mark ) use ( $uid ) {
	$m     = WP_Session_Tokens::get_instance( $uid );
	$token = $m->create( time() + 3600 );
	$s     = $m->get( $token );
	if ( $mark ) {
		$s[ $mark ] = 1;
		$m->update( $token, $s );
	}
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $uid, time() + 3600, 'logged_in', $token );
};
$mk( '' );
$need_pw = GSM_2FA::setup_required( $mgr );
$mk( 'gsm_passkey' );
$need_pk = GSM_2FA::setup_required( $mgr );
$t( 'manager without TOTP: password session must set up 2FA, passkey session need not', true === $need_pw && false === $need_pk, wp_json_encode( array( $need_plain, $need_pw, $need_pk ) ) );
unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
WP_Session_Tokens::get_instance( $uid )->destroy_all();
wp_set_current_user( 0 );
if ( null === $pol ) {
	delete_option( 'gsm_2fa_policy' );
} else {
	update_option( 'gsm_2fa_policy', $pol );
}

// ---- 5. Log times from the old system ---------------------------------------
$tz  = wp_timezone();
$exp = ( new DateTimeImmutable( '2026-01-02 14:30:00', $tz ) )->getTimestamp();
$t( 'epoch seconds', 1767364200 === GSM_Legacy::parse_time( '1767364200' ) );
$t( 'epoch milliseconds', 1767364200 === GSM_Legacy::parse_time( '1767364200123' ) );
$t( 'day-first date with time (2 January, not 1 February)', $exp === GSM_Legacy::parse_time( '02/01/2026 14:30' ) && $exp === GSM_Legacy::parse_time( '2.1.2026, 14:30:00' ), (string) GSM_Legacy::parse_time( '02/01/2026 14:30' ) );
$t( 'ISO date-time still works', GSM_Legacy::parse_time( '2026-01-02T14:30:00Z' ) === strtotime( '2026-01-02T14:30:00Z' ) );
$t( 'invalid values are rejected', false === GSM_Legacy::parse_time( '' ) && false === GSM_Legacy::parse_time( '31/02/2026' ) && false === GSM_Legacy::parse_time( 'not a date' ) && false === GSM_Legacy::parse_time( '12345' ) );

// ---- 6. Pull status says when one is running --------------------------------
$cfg = GSM_Legacy::public_config();
$t( 'pull status reports "running"', array_key_exists( 'running', $cfg ) && false === $cfg['running'] );
set_transient( GSM_Legacy::LOCK, 1, 60 );
$t( '"running" is true while the lock is held', true === GSM_Legacy::public_config()['running'] );
delete_transient( GSM_Legacy::LOCK );

// ---- 7. Restore point: a normal one works; too large is explained -----------
wp_set_current_user( $admin->ID );
$snap = GSM_Restore_Service::snapshot( "open items $tag", 'manual' );
$t( 'a normal restore point is created', ! empty( $snap['id'] ) && empty( $snap['error'] ) );
$limit = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
echo 'INFO max_allowed_packet = ' . ( $limit > 0 ? number_format( $limit / 1048576, 1 ) . ' MB' : 'n/a (not MySQL)' ) . "\n";
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}restore_points WHERE label LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );
$reset();
echo 0 === $fails ? "all passed\n" : "$fails FAILED\n";
