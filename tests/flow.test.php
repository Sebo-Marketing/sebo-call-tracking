<?php
// php tests/flow.test.php — a call, then its qualification, through the real
// handlers with WordPress stubbed: what is held, what is sent, and when.
declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
const SEBO_CT_OPTION = 'sebo_call_tracking';
const SEBO_CT_NS     = 'sebo-call-tracking/v1';
const SEBO_CT_FILE   = __FILE__;

$GLOBALS['options']    = array();
$GLOBALS['transients'] = array();
$GLOBALS['sent']       = array();
function add_action( ...$a ): void {}
function register_rest_route( ...$a ): void {}
function register_activation_hook( ...$a ): void {}
function is_multisite(): bool { return false; }
function get_current_blog_id(): int { return 1; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
$GLOBALS['site_options'] = array();
function get_site_option( $k, $d = false ) { return $GLOBALS['site_options'][ $k ] ?? $d; }
function get_site_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_site_transient( $k, $v, $t ): void { $GLOBALS['transients'][ $k ] = $v; }
function sanitize_text_field( $v ): string { return trim( (string) $v ); }
function esc_url_raw( $v ): string { return (string) $v; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function home_url( $p = '' ): string { return 'https://example.com' . $p; }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function is_wp_error( $v ): bool { return false; }
function wp_remote_post( $url, $args ) { $GLOBALS['sent'][] = json_decode( $args['body'], true ); return array( 'code' => 204 ); }
function wp_remote_retrieve_response_code( $r ): int { return $r['code']; }
function wp_remote_retrieve_body( $r ): string { return ''; }

class Fake_DB {
	public $base_prefix = 'wp_';
	public array $log   = array();
	public array $sessions = array(); // client_id => session_id
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	public function insert( $table, $row ) { $row['id'] = count( $this->log ) + 1; $this->log[] = $row; }
	public function get_row( $q, $mode = null ) {
		[ $sql, $args ] = $q;
		if ( str_contains( $sql, 'sebo_ct_sessions' ) ) {
			return isset( $this->sessions[ $args[0] ] ) ? array( 'session_id' => $this->sessions[ $args[0] ], 'seen_at' => '2026-12-14 10:00:00' ) : null;
		}
		// First call since the cutoff ($args[2]), else the first on record.
		$rows   = array_filter( $this->log, static fn( $r ) => $r['blog_id'] === $args[0] && $r['contact_id'] === $args[1] && in_array( $r['status'], array( 'held', 'sent', 'not-counted' ), true ) );
		$recent = array_filter( $rows, static fn( $r ) => $r['created_at'] >= $args[2] );
		return array_values( $recent ?: $rows )[0] ?? null;
	}
	public array $callers = array();
	public function query( $q ) { // INSERT IGNORE into the callers table.
		$key = $q[1][0] . '|' . $q[1][1];
		if ( isset( $this->callers[ $key ] ) ) {
			return 0;
		}
		$this->callers[ $key ] = $q[1][2];
		return 1;
	}
	public function get_var( $q ) {
		[ $sql, $args ] = $q;
		if ( str_contains( $sql, 'sebo_ct_callers' ) ) {
			return isset( $this->callers[ $args[0] . '|' . $args[1] ] ) ? '1' : null;
		}
		foreach ( $this->log as $row ) {
			if ( $row['blog_id'] === $args[0] && $row['contact_id'] === $args[1] && 'qualified' === $row['status'] ) {
				return '1';
			}
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new Fake_DB();

require __DIR__ . '/../inc/install.php';
require __DIR__ . '/../inc/settings.php';
require __DIR__ . '/../inc/sessions.php';
require __DIR__ . '/../inc/ga4.php';
require __DIR__ . '/../inc/webhook.php';
require __DIR__ . '/../inc/qualified.php';

$n = 0;
function t( string $name, bool $ok ): void {
	global $n;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $name\n" );
		exit( 1 );
	}
	$n++;
}
function settings( array $s ): void {
	$GLOBALS['options'][ SEBO_CT_OPTION ] = $s + array( 'destinations' => array( array( 'measurement_id' => 'G-ABC123', 'api_secret' => 's' ) ), 'call_value' => '250' );
	$GLOBALS['transients'] = array();
	$GLOBALS['sent']       = array();
}
function call( string $contact, string $cid ): array {
	return array(
		'contact_id' => $contact,
		'contact'    => array( 'lastAttributionSource' => array( 'gaClientId' => "GA1.1.$cid", 'url' => 'https://example.com/chapter-7/?gclid=G1', 'utmSource' => 'google', 'gclid' => 'G1' ) ),
	);
}
$db = $GLOBALS['wpdb'];

// --- "every" (the default): unchanged from 1.3.
settings( array() );
$db->sessions['111111111.1765700000'] = '1765700001';
$r = sebo_ct_process_call( call( 'c1', '111111111.1765700000' ) );
t( 'every: sent', 'sent' === $r['status'] && 1 === count( $GLOBALS['sent'] ) );
$ev = $GLOBALS['sent'][0]['events'][0];
t( 'every: phone_call with value and session', 'phone_call' === $ev['name'] && 250.0 === (float) $ev['params']['value'] && 1765700001 === $ev['params']['session_id'] );
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c1' ), false, 1 );
t( 'every: qualified ignored', 'qualified-off' === $r['status'] && 1 === count( $GLOBALS['sent'] ) );

// --- "qualified": the call is held, then sent when tagged, dated to the call.
settings( array( 'mode' => 'qualified' ) );
$db->sessions['222222222.1765700000'] = '1765700002';
$r = sebo_ct_process_call( call( 'c2', '222222222.1765700000' ) );
t( 'qualified: held, nothing sent', 'held' === $r['status'] && 0 === count( $GLOBALS['sent'] ) );
$held_time = $r['call']['time'];
// The caller comes back to the site later: a new session.
$db->sessions['222222222.1765700000'] = '1765799999';
// The tag webhook carries only the contact (GHL may send its latest visit too).
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c2', 'customData' => array( 'key' => 'x' ) ), false, 1 );
t( 'qualified: sent', 'qualified' === $r['status'] && 1 === count( $GLOBALS['sent'] ) );
$body = $GLOBALS['sent'][0];
$ev   = $body['events'][0];
t( 'qualified: event name', 'qualified_lead' === $ev['name'] );
t( 'qualified: client ID from the call', '222222222.1765700000' === $body['client_id'] );
t( 'qualified: session of the call, not the later visit', 1765700002 === $ev['params']['session_id'] );
t( 'qualified: dated to the call', (int) ( $held_time * 1000000 ) === $body['timestamp_micros'] );
t( 'qualified: value', 250.0 === (float) $ev['params']['value'] && 'USD' === $ev['params']['currency'] );
t( 'qualified: lead type call', 'call' === $ev['params']['lead_type'] && 'G1' === $ev['params']['gclid'] && 'google' === $ev['params']['call_source'] );
// Tag added again: once per contact.
$GLOBALS['transients'] = array();
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c2' ), false, 1 );
t( 'qualified: repeat ignored', 'qualified-repeat' === $r['status'] && 1 === count( $GLOBALS['sent'] ) );

// A call held more than 71 hours ago: sent now, without the old session.
settings( array( 'mode' => 'qualified' ) );
$db->sessions['333333333.1765700000'] = '1765700003';
sebo_ct_process_call( call( 'c3', '333333333.1765700000' ) );
foreach ( $db->log as &$row ) {
	if ( 'c3' === $row['contact_id'] ) {
		$d = json_decode( $row['detail'], true );
		$d['call']['time'] -= 4 * 86400;
		$row['detail'] = json_encode( $d );
		$row['created_at'] = gmdate( 'Y-m-d H:i:s', (int) $d['call']['time'] );
	}
}
unset( $row );
$db->sessions['333333333.1765700000'] = '1765788888';
$before = microtime( true );
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c3' ), false, 1 );
$body = $GLOBALS['sent'][0];
t( 'late: sent, flagged', 'qualified' === $r['status'] && true === $r['late'] );
t( 'late: dated now', $body['timestamp_micros'] >= (int) ( $before * 1000000 ) );
t( 'late: latest session', 1765788888 === $body['events'][0]['params']['session_id'] );

// An old call and a recent one: the recent call gets the credit.
settings( array( 'mode' => 'qualified' ) );
$db->sessions['777777777.1765700000'] = '1765700007';
sebo_ct_process_call( call( 'c7', '777777777.1765700000' ) );
$i = array_key_last( $db->log );
$d = json_decode( $db->log[ $i ]['detail'], true );
$d['call']['time'] -= 10 * 86400;
$db->log[ $i ]['detail']     = json_encode( $d );
$db->log[ $i ]['created_at'] = gmdate( 'Y-m-d H:i:s', (int) $d['call']['time'] );
$GLOBALS['transients'] = array();
$db->sessions['777777777.1765700000'] = '1765777777';
$second = sebo_ct_process_call( call( 'c7', '777777777.1765700000' ) );
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c7' ), false, 1 );
t( 'two calls: recent one, not late', 'qualified' === $r['status'] && false === $r['late'] );
t( 'two calls: its session and time', 1765777777 === $GLOBALS['sent'][0]['events'][0]['params']['session_id'] && (int) ( $second['call']['time'] * 1000000 ) === $GLOBALS['sent'][0]['timestamp_micros'] );

// A form lead: no call on record, sent from the contact's latest visit.
settings( array( 'mode' => 'qualified' ) );
$db->sessions['444444444.1765700000'] = '1765700004';
$r = sebo_ct_process_qualified( call( 'f4', '444444444.1765700000' ), false, 1 );
t( 'form: sent', 'qualified' === $r['status'] && 'form' === $GLOBALS['sent'][0]['events'][0]['params']['lead_type'] );
// A form lead with no visit on record.
$r = sebo_ct_process_qualified( array( 'contact_id' => 'f5' ), false, 1 );
t( 'form without visit: not sent', 'no-visit' === $r['status'] && 1 === count( $GLOBALS['sent'] ) );

// --- "both": phone_call at once (no value), qualified_lead later (value).
settings( array( 'mode' => 'both' ) );
$db->sessions['555555555.1765700000'] = '1765700005';
$r = sebo_ct_process_call( call( 'c6', '555555555.1765700000' ) );
$ev = $GLOBALS['sent'][0]['events'][0];
t( 'both: phone_call now, no value', 'sent' === $r['status'] && 'phone_call' === $ev['name'] && ! isset( $ev['params']['value'] ) );
$r = sebo_ct_process_qualified( array( 'contact_id' => 'c6' ), false, 1 );
$ev = $GLOBALS['sent'][1]['events'][0];
t( 'both: qualified_lead later, with value', 'qualified' === $r['status'] && 'qualified_lead' === $ev['name'] && 250.0 === (float) $ev['params']['value'] );
t( 'both: same session', 1765700005 === $ev['params']['session_id'] );

// --- Call length and status (1.4.1).
foreach ( array( '86' => 86, ' 0 ' => 0, '86.4' => 86, '12 seconds' => 12, '1:26' => 86, '1:01:05' => 3665, '' => null, '{{phone_call.duration}}' => null, '-5' => null, 'abc' => null ) as $raw => $want ) {
	t( "seconds: '$raw'", $want === sebo_ct_parse_seconds( (string) $raw ) );
}
t( 'seconds: not text', null === sebo_ct_parse_seconds( array( 5 ) ) && 86 === sebo_ct_parse_seconds( 86 ) && null === sebo_ct_parse_seconds( null ) );
foreach ( array( 'completed' => 'answered', 'No-Answer' => 'missed', 'no answer' => 'missed', 'busy' => 'missed', 'canceled' => 'missed', 'voicemail' => 'voicemail', 'in-progress' => 'in_progress', '' => '', '{{x}}' => '', '+18015551234' => '' ) as $raw => $want ) {
	t( "status: '$raw'", $want === sebo_ct_parse_call_status( (string) $raw ) );
}
foreach ( array( 0 => 'Under 30 sec', 29 => 'Under 30 sec', 30 => '30-59 sec', 59 => '30-59 sec', 60 => '1-2 min', 119 => '1-2 min', 120 => '2-5 min', 300 => '5-10 min', 600 => 'Over 10 min' ) as $secs => $want ) {
	t( "range: $secs", $want === sebo_ct_length_range( $secs ) );
}
t( 'range: unknown', '' === sebo_ct_length_range( null ) );
foreach ( array( '' => array( 60, 0 ), '0' => array( 60, 0 ), '45' => array( 45, 45 ), '-5' => array( 60, 0 ), 'x' => array( 60, 0 ), '99999' => array( 3600, 3600 ) ) as $raw => [ $length, $first ] ) {
	t( "minimum: '$raw'", $length === sebo_ct_min_seconds( array( 'count' => 'length', 'min_seconds' => (string) $raw ) ) && $first === sebo_ct_min_seconds( array( 'count' => 'first', 'min_seconds' => (string) $raw ) ) );
}
t( 'minimum: only where it applies', 0 === sebo_ct_min_seconds( array( 'count' => 'every', 'min_seconds' => '60' ) ) && 0 === sebo_ct_min_seconds( array( 'count' => 'qualified', 'min_seconds' => '60' ) ) );
t( 'other event names fit GA4', 'phone_call_short' === sebo_ct_other_event_name( 'phone_call', 'short' ) && 40 === strlen( sebo_ct_other_event_name( str_repeat( 'a', 40 ), 'repeat' ) ) );

// Settings saved before 1.4.1.
foreach ( array( 'every' => array( 'every', '1' ), 'qualified' => array( 'qualified', '' ), 'both' => array( 'qualified', '1' ) ) as $mode => $want ) {
	settings( array( 'mode' => $mode ) );
	$s = sebo_ct_site_settings();
	t( "upgrade: $mode", $want === array( sebo_ct_count( $s ), $s['send_others'] ) );
}
settings( array( 'mode' => 'both', 'count' => 'first', 'send_others' => '' ) );
t( 'upgrade: saved again wins', 'first' === sebo_ct_count( sebo_ct_site_settings() ) && '' === sebo_ct_site_settings()['send_others'] );

$k   = 0;
$run = static function ( array $settings, array $custom ) use ( &$k, $db ): array {
	$k++;
	settings( $settings );
	$cid                   = ( 600000000 + $k ) . '.1765700000';
	$db->sessions[ $cid ] = '1765700009';
	$before = microtime( true );
	$r      = sebo_ct_process_call( call( "L$k", $cid ) + array( 'customData' => $custom ) );
	$body   = $GLOBALS['sent'][0] ?? null;
	return array( $r, $body['events'][0] ?? null, $body, $before );
};

// No call fields (today's workflows): the same event as before.
[ $r, $ev ] = $run( array(), array() );
t( 'no fields: unchanged', 'phone_call' === $ev['name'] && ! isset( $ev['params']['call_length'], $ev['params']['call_status'] ) && 250.0 === (float) $ev['params']['value'] );
// Fields but no minimum: details added, everything still phone_call.
[ $r, $ev, $body, $before ] = $run( array(), array( 'call_duration' => '86', 'call_status' => 'completed' ) );
t( 'fields: range and status', '1-2 min' === $ev['params']['call_length'] && 'answered' === $ev['params']['call_status'] && 'phone_call' === $ev['name'] );
t( 'fields: dated to the start of the call', abs( $body['timestamp_micros'] / 1000000 - ( $before - 86 ) ) < 2 );
t( 'fields: seconds logged, not sent', 86 === $r['seconds'] && ! isset( $ev['params']['seconds'] ) );
[ , $ev ] = $run( array(), array( 'call_duration' => '4', 'call_status' => 'no-answer' ) );
t( 'no minimum: a missed call still counts', 'phone_call' === $ev['name'] && 'missed' === $ev['params']['call_status'] );

// With a minimum of 60 seconds.
$min = array( 'count' => 'length', 'min_seconds' => '60' );
foreach ( array(
	array( '60', 'completed', 'phone_call' ),
	array( '59', 'completed', 'phone_call_short' ),
	array( '0', 'no-answer', 'phone_call_short' ),
	array( '95', 'voicemail', 'phone_call_short' ),
	array( '', 'no-answer', 'phone_call_short' ),
	array( '', '', 'phone_call' ),
	array( '', 'completed', 'phone_call' ),
	array( '61', '', 'phone_call' ),
) as [ $secs, $status, $want ] ) {
	[ $r, $ev ] = $run( $min, array( 'call_duration' => $secs, 'call_status' => $status ) );
	t( "minimum 60: '$secs' '$status'", $want === $ev['name'] && 'sent' === $r['status'] && ( 'phone_call' === $want ) === isset( $ev['params']['value'] ) && $want === $r['event'] );
}
[ , $ev ] = $run( $min + array( 'event_name' => 'ghl_call' ), array( 'call_duration' => '5' ) );
t( 'minimum: follows a custom event name', 'ghl_call_short' === $ev['name'] );

// Held calls: a short one is held too, and its details go with the lead.
[ $r ] = $run( array( 'count' => 'qualified', 'send_others' => '', 'min_seconds' => '60' ), array( 'call_duration' => '45', 'call_status' => 'completed' ) );
t( 'qualified: short call held', 'held' === $r['status'] && 'qualified_lead' === $r['event'] );
sebo_ct_process_qualified( array( 'contact_id' => "L$k" ), false, 1 );
$ev = $GLOBALS['sent'][0]['events'][0];
t( 'qualified: carries length and status', 'qualified_lead' === $ev['name'] && '30-59 sec' === $ev['params']['call_length'] && 'answered' === $ev['params']['call_status'] );
// A call held by 1.4.0, before the update: no length on record.
$run( array( 'mode' => 'qualified' ), array() );
$i = array_key_last( $db->log );
$d = json_decode( $db->log[ $i ]['detail'], true );
unset( $d['seconds'], $d['call_status'], $d['call']['seconds'], $d['call']['call_status'], $d['call']['started'] );
$db->log[ $i ]['detail'] = json_encode( $d );
$r = sebo_ct_process_qualified( array( 'contact_id' => "L$k" ), false, 1 );
t( 'qualified: a call held before the update', 'qualified' === $r['status'] && ! isset( $GLOBALS['sent'][0]['events'][0]['params']['call_length'] ) );

// Duplicates: same call twice is ignored; a quick call back is not.
settings( $min );
$db->sessions['699999999.1765700000'] = '1765700010';
$ring = static fn( string $start, string $secs ) => sebo_ct_process_call( call( 'D1', '699999999.1765700000' ) + array( 'customData' => array( 'call_duration' => $secs, 'call_status' => 'completed', 'call_start_time' => $start ) ) );
t( 'repeat delivery ignored, call back counted', 'phone_call_short' === $ring( '2026-12-15 10:00:00', '5' )['event'] && 'duplicate' === $ring( '2026-12-15 10:00:00', '5' )['status'] && 'phone_call' === $ring( '2026-12-15 10:00:20', '80' )['event'] );
// Other calls off: logged, not sent.
[ $r, $ev ] = $run( $min + array( 'send_others' => '' ), array( 'call_duration' => '5', 'call_status' => 'completed' ) );
t( 'length: short call only logged', 'not-counted' === $r['status'] && 'short' === $r['why'] && null === $ev );
[ $r, $ev ] = $run( $min + array( 'send_others' => '' ), array( 'call_duration' => '90' ) );
t( 'length: long call still sent', 'sent' === $r['status'] && 'phone_call' === $ev['name'] );

// --- First-time callers.
$db->callers = array();
$ring = static function ( array $settings, string $contact, array $custom, array $top = array() ) use ( $db ): array {
	settings( $settings );
	$db->sessions['688888888.1765700000'] = '1765700011';
	$r  = sebo_ct_process_call( $top + call( $contact, '688888888.1765700000' ) + array( 'customData' => $custom ) );
	$ev = $GLOBALS['sent'][0]['events'][0] ?? null;
	return array( $r['status'], $ev['name'] ?? null, isset( $ev['params']['value'] ) );
};
$first = array( 'count' => 'first' );
$good  = array( 'call_duration' => '90', 'call_status' => 'completed' );
t( 'first: counts', array( 'sent', 'phone_call', true ) === $ring( $first, 'F1', $good ) );
t( 'first: second call is a repeat', array( 'sent', 'phone_call_repeat', false ) === $ring( $first, 'F1', $good ) );
t( 'first: repeat only logged when off', array( 'not-counted', null, false ) === $ring( $first + array( 'send_others' => '' ), 'F1', $good ) );
t( 'first: missed, then a good call', array( 'sent', 'phone_call_short', false ) === $ring( $first, 'F2', array( 'call_duration' => '0', 'call_status' => 'no-answer' ) ) && array( 'sent', 'phone_call', true ) === $ring( $first, 'F2', $good ) );
$first60 = $first + array( 'min_seconds' => '60' );
t( 'first with minimum: short, then long', 'phone_call_short' === $ring( $first60, 'F3', array( 'call_duration' => '20' ) )[1] && 'phone_call' === $ring( $first60, 'F3', $good )[1] && 'phone_call_repeat' === $ring( $first60, 'F3', $good )[1] );
t( 'first: no call fields still works', 'phone_call' === $ring( $first, 'F4', array() )[1] && 'phone_call_repeat' === $ring( $first, 'F4', array() )[1] );
t( 'first: no contact ID counts', 'phone_call' === $ring( $first, '', $good )[1] && 'phone_call' === $ring( $first, '', $good )[1] );
t( 'first: history kept under other choices', 'phone_call' === $ring( array(), 'F5', $good )[1] && 'phone_call_repeat' === $ring( $first, 'F5', $good )[1] );
settings( $first );
sebo_ct_process_call( array( 'contact_id' => 'F6', 'customData' => $good ) );
t( 'first: an earlier call with no website visit', 'phone_call_repeat' === $ring( $first, 'F6', $good )[1] );
settings( $first );
t( 'first: a test notes nothing', 'phone_call' === sebo_ct_process_call( call( 'F7', '688888888.1765700000' ), true )['event'] && 'phone_call' === $ring( $first, 'F7', $good )[1] );
$GLOBALS['site_options']['sebo_ct_callers_since'] = strtotime( '2026-12-01T00:00:00Z' );
t( 'first: in GHL before calls were recorded', 'phone_call_repeat' === $ring( $first, 'F8', $good, array( 'date_created' => '2026-08-01T16:28:20.638Z' ) )[1] );
t( 'first: new contact, or no date', 'phone_call' === $ring( $first, 'F9', $good, array( 'date_created' => '2026-12-14T16:28:20.638Z' ) )[1] && 'phone_call' === $ring( $first, 'F10', $good, array( 'date_created' => 'x' ) )[1] );
$GLOBALS['site_options'] = array();

// The caller's number never leaves the site.
[ , , $body ] = $run( array(), array( 'call_from' => '+18015551234', 'call_to_tracking_number' => '+18725550100' ) );
t( 'caller number not sent; tracking number is', ! str_contains( json_encode( $body ), '8015551234' ) && '+18725550100' === $body['events'][0]['params']['tracking_number'] );

echo "ok: $n checks\n";
