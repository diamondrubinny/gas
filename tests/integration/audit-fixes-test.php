<?php
/**
 * Regression tests for the full-system audit (2.24.1).
 * Run: wp eval-file tests/integration/audit-fixes-test.php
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
add_filter( 'pre_wp_mail', '__return_true' ); // No real mail from a test.
$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin->ID );
$p    = $wpdb->prefix . 'gas_';
$call = static function ( $method, $route, $body = null, $query = array() ) {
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
$clear_limits = static function () use ( $wpdb ) {
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%gsm\_%'" );
	wp_cache_flush();
};
$clear_limits();
$tag = 'aud' . wp_generate_password( 6, false );

// ---- Database errors: none of the dashboards may raise one (MySQL 8 rejected
// ---- "next_quarterly <> ''" on a DATE column; SQLite accepted it). ----------
$wpdb->suppress_errors( true );
$eq = GSM_Equipment_Service::create( array( 'name' => "Audit eq $tag", 'building' => 'B', 'next_quarterly' => gmdate( 'Y-m-d', time() - 5 * DAY_IN_SECONDS ) ) );
$t( 'equipment created', is_int( $eq ) && $eq > 0, is_wp_error( $eq ) ? $eq->get_error_message() : '' );
$wpdb->last_error = '';
list( $s, $d ) = $call( 'GET', '/dashboard' );
$t( 'dashboard: no database error', 200 === $s && '' === $wpdb->last_error, $wpdb->last_error );
$list = isset( $d['deadlines'] ) ? $d['deadlines'] : ( isset( $d['upcoming'] ) ? $d['upcoming'] : null );
$found = false;
foreach ( (array) $d as $v ) {
	if ( is_array( $v ) && false !== strpos( (string) wp_json_encode( $v ), "Audit eq $tag" ) ) {
		$found = true;
	}
}
$t( 'dashboard: the overdue item is in the deadline list', $found );
$wpdb->last_error = '';
$tok = GSM_REST_BI::public_token();
list( $s, $stats ) = $call( 'GET', '/bi/public', null, array( 'token' => $tok ) );
$t( 'public dashboard: no database error, overdue counted', 200 === $s && '' === $wpdb->last_error && false !== strpos( (string) wp_json_encode( $stats ), 'overdue' ), $s . ' ' . $wpdb->last_error . ' ' . substr( (string) wp_json_encode( $stats ), 0, 200 ) );
$wpdb->last_error = '';
if ( method_exists( 'GSM_Comm', 'run_reminders' ) ) {
	delete_option( 'gsm_reminders_last' );
	GSM_Comm::run_reminders();
	$t( 'reminders job: no database error', '' === $wpdb->last_error, $wpdb->last_error );
}

// ---- Faults: an update keeps what was not sent ------------------------------
$f = GSM_Faults_Service::create( array( 'equipment_id' => $eq, 'description' => 'audit fault', 'priority' => 'urgent' ) );
GSM_Faults_Service::update( $f, array( 'status' => 'resolved' ) );
$row = GSM_Faults_Repo::get( $f );
$t( 'fault: resolving keeps the priority', 'urgent' === $row['priority'] && 'resolved' === $row['status'], wp_json_encode( array( $row['priority'], $row['status'] ) ) );
GSM_Faults_Service::update( $f, array( 'priority' => 'high' ) );
$row = GSM_Faults_Repo::get( $f );
$t( 'fault: changing the priority does not reopen it', 'resolved' === $row['status'] && 'high' === $row['priority'], wp_json_encode( array( $row['priority'], $row['status'] ) ) );
GSM_Faults_Service::update( $f, array( 'status' => '', 'description' => 'edited' ) );
$row = GSM_Faults_Repo::get( $f );
$t( 'fault: an empty status keeps the stored one', 'resolved' === $row['status'] && 'edited' === $row['description'] );
$f2 = GSM_Faults_Service::create( array( 'equipment_id' => $eq, 'description' => 'defaults' ) );
$row = GSM_Faults_Repo::get( $f2 );
$t( 'fault: a new fault still defaults to open / normal', 'open' === $row['status'] && 'normal' === $row['priority'] );

// ---- Over-long text is cut, not rejected (MySQL refuses the row) ------------
$long = str_repeat( 'א', 80 );
$e2   = GSM_Equipment_Service::create( array( 'name' => "Long $tag", 'phone' => $long, 'floor' => $long, 'work_pressure' => $long ) );
$t( 'equipment with over-long fields is saved', is_int( $e2 ) && $e2 > 0, is_wp_error( $e2 ) ? $e2->get_error_message() : '' );
$row = is_int( $e2 ) ? GSM_Equipment_Repo::get( $e2 ) : array();
$t( 'over-long fields are cut to the column length, on a character boundary', isset( $row['floor'] ) && 50 === mb_strlen( $row['floor'] ) && mb_check_encoding( $row['floor'], 'UTF-8' ), isset( $row['floor'] ) ? (string) mb_strlen( $row['floor'] ) : 'no row' );
$r3 = GSM_Equipment_Service::update( $eq, array( 'phone' => $long ) );
$t( 'update with an over-long field succeeds', true === $r3, is_wp_error( $r3 ) ? $r3->get_error_message() : '' );
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}audit" );
GSM_Audit::log( 'update', 'equipment', $eq, str_repeat( 'שם ארוך ', 60 ), 'בדיקה' );
$t( 'audit row with a very long Hebrew name is written', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}audit" ) === $before + 1, $wpdb->last_error );

// ---- Quarterly dates never move backwards ----------------------------------
$e3 = GSM_Equipment_Service::create( array( 'name' => "Dates $tag" ) );
foreach ( array( '2026-06-10', '2026-03-10', '2025-12-10' ) as $day ) {
	GSM_Inspections_Service::create( array( 'equipment_id' => $e3, 'type' => 'quarterly', 'inspection_date' => $day, 'items' => array() ) );
}
$row = GSM_Equipment_Repo::get( $e3 );
$days = GSM_Inspections_Service::cadence( 'quarterly' );
$t( 'history imported newest-first keeps the newest date', '2026-06-10' === substr( (string) $row['last_quarterly'], 0, 10 ) && gmdate( 'Y-m-d', strtotime( '2026-06-10 UTC' ) + $days * DAY_IN_SECONDS ) === substr( (string) $row['next_quarterly'], 0, 10 ), wp_json_encode( array( $row['last_quarterly'], $row['next_quarterly'] ) ) );
GSM_Inspections_Service::create( array( 'equipment_id' => $e3, 'type' => 'quarterly', 'inspection_date' => '2026-09-01', 'items' => array() ) );
$row = GSM_Equipment_Repo::get( $e3 );
$t( 'a newer inspection still advances the dates', '2026-09-01' === substr( (string) $row['last_quarterly'], 0, 10 ) );

// ---- The cadence setting is the one that is used ---------------------------
$old_q = get_option( 'gsm_quarterly_days', null );
update_option( 'gsm_quarterly_days', 180 );
GSM_Inspections_Service::create( array( 'equipment_id' => $e3, 'type' => 'quarterly', 'inspection_date' => '2026-10-01', 'items' => array() ) );
$row = GSM_Equipment_Repo::get( $e3 );
$t( 'the "quarterly days" setting drives the next date', '2027-03-30' === substr( (string) $row['next_quarterly'], 0, 10 ), (string) $row['next_quarterly'] );
if ( null === $old_q ) {
	delete_option( 'gsm_quarterly_days' );
} else {
	update_option( 'gsm_quarterly_days', $old_q );
}
// Saving the inspection settings keeps the extra e-mail list it does not send.
$cfg = get_option( 'gsm_inspection_config', array() );
$cfg = is_array( $cfg ) ? $cfg : array();
$cfg['rules']['extraEmails'] = array( 'keep@example.test' );
update_option( 'gsm_inspection_config', $cfg );
list( $s ) = $call( 'POST', '/inspection-config', array( 'rules' => array( 'reminderBeforeDays' => 0, 'notifyPI' => true ), 'checklists' => array( 'quarterly' => array( array( 'text' => 'x' ) ), 'monthly' => array() ) ) );
$cfg = get_option( 'gsm_inspection_config', array() );
$t( 'inspection settings: extra e-mails survive a save, 0 days is accepted', 200 === $s && array( 'keep@example.test' ) === $cfg['rules']['extraEmails'] && 0 === (int) $cfg['rules']['reminderBeforeDays'], wp_json_encode( $cfg['rules'] ) );

// ---- Public scan log --------------------------------------------------------
wp_set_current_user( 0 );
$n0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}scans" );
$call( 'POST', '/scans', array( 'equipment_id' => 99999999 ) );
$t( 'scan log ignores equipment that does not exist', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}scans" ) === $n0 );
for ( $i = 0; $i < 40; $i++ ) {
	$call( 'POST', '/scans', array( 'equipment_id' => $eq ) );
}
$n1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}scans" ) - $n0;
$t( 'scan log is rate limited', $n1 > 0 && $n1 <= 30, (string) $n1 );
wp_set_current_user( $admin->ID );
$clear_limits();

// ---- Lockout cannot be triggered from another site -------------------------
wp_set_current_user( 0 );
for ( $i = 0; $i < 7; $i++ ) {
	$call( 'POST', '/auth/passkey', array() );
	$call( 'POST', '/auth/passkey', array( 'token' => str_repeat( 'a', 32 ), 'id' => 'x' ) );
}
$t( 'passkey login without a server challenge does not count as a failure', 0 === (int) get_transient( GSM_Auth::login_key() ), (string) get_transient( GSM_Auth::login_key() ) );
GSM_SSO::complete( 'code', str_repeat( '0', 32 ), '' );
$t( 'SSO callback without a matching state is not a counted failure', false === GSM_SSO::$state_ok );

// ---- wp-login.php / XML-RPC share the limit --------------------------------
$clear_limits();
GSM_Auth::$app_login = false;
for ( $i = 0; $i < 5; $i++ ) {
	wp_authenticate( 'admin', 'wrong-' . $i );
}
$t( 'core login failures are counted', 5 === (int) get_transient( GSM_Auth::login_key() ), (string) get_transient( GSM_Auth::login_key() ) );
$res = wp_authenticate( 'admin', 'still-wrong' );
$t( 'core login is refused once over the limit', is_wp_error( $res ) && 'gsm_login_locked' === $res->get_error_code(), is_wp_error( $res ) ? $res->get_error_code() : 'user' );
$clear_limits();
wp_set_current_user( $admin->ID );

// ---- Array where text was expected: no PHP warning --------------------------
$warn = array();
set_error_handler( static function ( $no, $str ) use ( &$warn ) { $warn[] = $str; return true; } );
wp_set_current_user( 0 );
$call( 'POST', '/auth/login', array( 'user' => 'admin', 'password' => array( 'x' ) ) );
wp_set_current_user( $admin->ID );
$call( 'POST', '/users', array( 'name' => array( 'a' ), 'email' => array( 'b' ), 'role' => array( 'c' ), 'password' => array( 'd' ) ) );
restore_error_handler();
$t( 'arrays sent as text raise no PHP warning', 0 === count( $warn ), implode( ' | ', array_slice( $warn, 0, 2 ) ) );
$clear_limits();

// ---- Passkey registration: crafted CBOR does not crash ----------------------
$threw = false;
try {
	$pem = GSM_Passkeys::cose_to_pem( array( 1 => 2, 3 => -7, -1 => 1, -2 => array( 'bytes' => array( 1 ) ), -3 => array( 'bytes' => array( 2 ) ) ) );
} catch ( Throwable $e ) {
	$threw = true;
}
$t( 'crafted passkey key data is rejected without a fatal error', ! $threw && empty( $pem ) );

// ---- Mandatory 2FA also gates the wp-admin backup page ----------------------
$src = file_get_contents( WP_PLUGIN_DIR . '/gas-safety-manager/admin/class-gsm-admin-migration.php' );
$t( 'wp-admin migration page uses the full manager gate', false === strpos( $src, "current_user_can( 'gsm_manage_all' )" ) && substr_count( $src, 'GSM_Auth::can_manage()' ) >= 5 );

// ---- reCAPTCHA: keys can be replaced while enforcement is on ----------------
$old_c = get_option( 'gsm_captcha', null );
update_option( 'gsm_captcha', array( 'site_key' => 'old-site', 'secret' => 'old-secret', 'enabled' => true, 'login' => true, 'bridge' => true, 'enforce' => true, 'tested_at' => '2026-01-01 00:00:00', 'min_score' => 0.5 ) );
list( $s, $d ) = $call( 'POST', '/captcha', array( 'site_key' => '6L' . str_repeat( 'n', 38 ), 'secret' => '6L' . str_repeat( 's', 38 ), 'enabled' => true, 'enforce' => true ) );
$c = get_option( 'gsm_captcha' );
$t( 'new reCAPTCHA keys are saved and enforcement drops to monitor', 200 === $s && '6L' . str_repeat( 'n', 38 ) === $c['site_key'] && empty( $c['enforce'] ), $s . ' ' . wp_json_encode( is_array( $d ) && isset( $d['message'] ) ? $d['message'] : '' ) );
if ( null === $old_c ) {
	delete_option( 'gsm_captcha' );
} else {
	update_option( 'gsm_captcha', $old_c );
}

// ---- Users list: passkey count; reset removes application passwords --------
$uid = wp_insert_user( array( 'user_login' => "u$tag", 'user_pass' => wp_generate_password( 20 ), 'user_email' => "u$tag@example.test", 'role' => 'gsm_pi' ) );
update_user_meta( $uid, 'gsm_pk_' . substr( hash( 'sha256', 'k' ), 0, 40 ), array( 'id' => 'k', 'pem' => 'x', 'count' => 0, 'name' => 'Phone', 'created' => current_time( 'mysql' ) ) );
WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'old' ) );
list( $s, $d ) = $call( 'GET', '/users' );
$me = null;
foreach ( (array) $d as $u ) {
	if ( (int) $u['id'] === (int) $uid ) {
		$me = $u;
	}
}
$t( 'users list reports passkeys for a user without 2FA', $me && empty( $me['twofa'] ) && (int) $me['passkeys'] >= 1, wp_json_encode( $me ) );
list( $s ) = $call( 'POST', '/users/' . $uid . '/2fa-reset' );
$t( 'reset removes passkeys and application passwords', 200 === $s && 0 === GSM_Passkeys::count_for( $uid ) && 0 === count( WP_Application_Passwords::get_user_application_passwords( $uid ) ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );

// ---- Privacy: more places, prefix warning, request emptied ------------------
$name = "דנה בדיקה$tag";
$wpdb->insert( $p . 'comm_log', array( 'created_at' => current_time( 'mysql' ), 'kind' => 'test', 'channel' => 'email', 'recipient' => 'x@example.test', 'subject' => "תזכורת עבור $name", 'status' => 'sent', 'ref' => '' ) );
$cid = (int) $wpdb->insert_id;
$e4  = GSM_Equipment_Service::create( array( 'name' => "Priv $tag", 'notes' => "נמסר ל$name אתמול" ) );
$wpdb->insert( $p . 'deletion_requests', array( 'created_at' => current_time( 'mysql' ), 'user_id' => 0, 'email' => "dana$tag@example.test", 'reason' => 'please', 'status' => 'open' ) );
$rid = (int) $wpdb->insert_id;
$scan = GSM_Privacy_Requests::process( array( $name ), false );
$t( 'privacy scan finds the name in the send-log subject', $scan['total_matches'] >= 1 && false !== strpos( wp_json_encode( $scan['locations'], JSON_UNESCAPED_UNICODE ), 'נושא' ), wp_json_encode( $scan, JSON_UNESCAPED_UNICODE ) );
$t( 'privacy scan warns about the name glued to a Hebrew prefix', $scan['prefixed_rows'] >= 1, wp_json_encode( $scan['prefixed'], JSON_UNESCAPED_UNICODE ) );
list( $s, $d ) = $call( 'POST', '/privacy-requests/' . $rid . '/anonymize', array( 'identifiers' => array( $name ) ) );
$req = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}deletion_requests WHERE id = %d", $rid ), ARRAY_A );
$t( 'handled request keeps no email or free text', 200 === $s && 'done' === $req['status'] && '' === (string) $req['email'] && '' === (string) $req['reason'], $s . ' ' . wp_json_encode( $req ) );
$sub = (string) $wpdb->get_var( $wpdb->prepare( "SELECT subject FROM {$p}comm_log WHERE id = %d", $cid ) );
$t( 'the send-log subject was anonymized', false === strpos( $sub, $name ) && false !== strpos( $sub, 'משתמש נמחק' ), $sub );
$wpdb->delete( $p . 'comm_log', array( 'id' => $cid ) );
$wpdb->delete( $p . 'deletion_requests', array( 'id' => $rid ) );

// ---- Restore points: automatic ones do not push out manual ones -------------
$manual = GSM_Restore_Service::snapshot( "manual $tag", 'manual' );
for ( $i = 0; $i < GSM_Restore_Service::KEEP + 2; $i++ ) {
	GSM_Restore_Service::snapshot( "auto $tag $i", 'auto' );
}
$still = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}restore_points WHERE id = %d", (int) $manual['id'] ) );
$autos = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}restore_points WHERE kind <> 'manual'" );
$t( 'manual restore point survives a run of automatic ones', 1 === $still && $autos <= GSM_Restore_Service::KEEP, "manual=$still autos=$autos" );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}restore_points WHERE label LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );

// ---- Excel serial dates, checklist lines with commas -----------------------
$m = new ReflectionMethod( 'GSM_REST_Import', 'to_iso_date' );
$m->setAccessible( true );
$t( 'Excel date serial is converted', '2026-02-01' === $m->invoke( null, '46054' ) && '2026-02-01' === $m->invoke( null, '01/02/2026' ) && '' === $m->invoke( null, '12' ), $m->invoke( null, '46054' ) );
$rows = GSM_REST_Inspection_Config::rows_to_items( array( 'בדיקת ברזים', ' שסתומים ומחברים' ), array( array( 'בדיקת לחץ', '' ), array( '2', 'בדיקת צנרת', 'כולל מחברים' ) ), 'quarterly' );
$texts = wp_list_pluck( $rows['quarterly'], 'text' );
$t( 'checklist: a comma inside a line does not cut the item', in_array( 'בדיקת ברזים, שסתומים ומחברים', $texts, true ) && in_array( 'בדיקת לחץ', $texts, true ) && in_array( 'בדיקת צנרת, כולל מחברים', $texts, true ), wp_json_encode( $texts, JSON_UNESCAPED_UNICODE ) );

// ---- Legacy: the type column decides the inspection type -------------------
$m = new ReflectionMethod( 'GSM_Legacy', 'convert' );
$m->setAccessible( true );
$out = $m->invoke( null, 'inspections', array( 'type' => 'חודשית', 'notes' => 'לקראת הביקורת הרבעונית יש להחליף וסת', '_name' => 'ביקורת' ) );
$t( 'legacy inspection type comes from the type column, not the notes', is_array( $out ) && 'monthly' === $out['type'], wp_json_encode( $out, JSON_UNESCAPED_UNICODE ) );

// ---- Cleanup ----------------------------------------------------------------
foreach ( array( $eq, $e2, $e3, $e4 ) as $id ) {
	if ( is_int( $id ) ) {
		$wpdb->delete( $p . 'faults', array( 'equipment_id' => $id ) );
		$wpdb->delete( $p . 'inspections', array( 'equipment_id' => $id ) );
		$wpdb->delete( $p . 'scans', array( 'equipment_id' => $id ) );
		$wpdb->delete( $p . 'equipment', array( 'id' => $id ) );
	}
}
$clear_limits();
echo 0 === $fails ? "all passed\n" : "$fails FAILED\n";
