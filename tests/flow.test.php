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
function add_filter( ...$a ): void {}
$GLOBALS['entry_meta'] = array();
function gform_get_meta( $id, $k ) { return $GLOBALS['entry_meta'][ $id ][ $k ] ?? false; }
function gform_update_meta( $id, $k, $v ): void { $GLOBALS['entry_meta'][ $id ][ $k ] = $v; }
class GFAPI { public static function get_field( $form, $id ) { return $form['fields'][ $id ] ?? false; } }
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
$GLOBALS['hub']      = array();
$GLOBALS['hub_says'] = array( 'code' => 202, 'body' => '{"status":"queued"}' );
$GLOBALS['cron']     = array();
function wp_salt( $s ): string { return 'salt'; }
function wp_schedule_single_event( $when, $hook, $args ): void { $GLOBALS['cron'][] = array( $when, $args ); }
function wp_remote_post( $url, $args ) {
	if ( str_contains( $url, '/api/ads-conversions' ) ) {
		$GLOBALS['hub'][] = array( 'url' => $url, 'auth' => $args['headers']['Authorization'], 'body' => json_decode( $args['body'], true ) );
		return $GLOBALS['hub_says'];
	}
 $GLOBALS['sent'][] = json_decode( $args['body'], true ); return array( 'code' => 204 ); }
function wp_remote_retrieve_response_code( $r ): int { return $r['code']; }
function wp_remote_retrieve_body( $r ): string { return $r['body'] ?? ''; }

class Fake_DB {
	public $base_prefix = 'wp_';
	public array $log   = array();
	public array $sessions = array(); // client_id => session_id
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	public int $insert_id = 0;
	public function insert( $table, $row ) { $row['id'] = $this->insert_id = count( $this->log ) + 1; $this->log[] = $row; }
	public function update( $table, $data, $where ) { $this->log[ $where['id'] - 1 ] = $data + $this->log[ $where['id'] - 1 ]; }
	public function get_row( $q, $mode = null ) {
		[ $sql, $args ] = $q;
		if ( str_contains( $sql, 'WHERE id = ' ) ) {
			return $this->log[ $args[0] - 1 ] ?? null;
		}
		if ( str_contains( $sql, 'sebo_ct_sessions' ) ) {
			return isset( $this->sessions[ $args[0] ] ) ? array( 'session_id' => $this->sessions[ $args[0] ], 'seen_at' => '2026-12-14 10:00:00' ) : null;
		}
		return null;
	}
	public function get_results( $q, $mode = null ) { // A contact's calls and forms.
		$args = $q[1];
		return array_values( array_filter( $this->log, static fn( $r ) => $r['blog_id'] === $args[0] && $r['contact_id'] === $args[1] && in_array( $r['status'], array( 'held', 'sent', 'not-counted', 'form-held' ), true ) ) );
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
require __DIR__ . '/../inc/ads.php';
require __DIR__ . '/../inc/webhook.php';
require __DIR__ . '/../inc/qualified.php';
require __DIR__ . '/../inc/forms.php';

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
		'contact'    => array( 'lastAttributionSource' => array( 'gaClientId' => "GA1.1.$cid", 'url' => 'https://example.com/chapter-7/?gclid=Gclick1', 'utmSource' => 'google', 'gclid' => 'Gclick1' ) ),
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
t( 'qualified: lead type call', 'call' === $ev['params']['lead_type'] && 'Gclick1' === $ev['params']['gclid'] && 'google' === $ev['params']['call_source'] );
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

// --- generate_lead beside each phone_call (1.6.0).
$names = static fn(): array => array_column( $GLOBALS['sent'][0]['events'], 'name' );
settings( array( 'count' => 'qualified', 'send_others' => '1', 'new_leads' => '1' ) );
$r = sebo_ct_process_call( call( 'n1', '555555555.1765700000' ) );
t( 'new lead: both events, one request', 'sent' === $r['status'] && 1 === count( $GLOBALS['sent'] ) && array( 'phone_call', 'generate_lead' ) === $names() );
$ev = $GLOBALS['sent'][0]['events'];
t( 'new lead: same visit, lead type', 'call' === $ev[1]['params']['lead_type'] && ( $ev[0]['params']['session_id'] ?? 0 ) === ( $ev[1]['params']['session_id'] ?? 0 ) );
$r = sebo_ct_process_qualified( array( 'contact_id' => 'n1' ), false, 1 );
t( 'new lead: not sent again when it qualifies', 1 === count( $GLOBALS['sent'][1]['events'] ) );
settings( array( 'count' => 'every', 'new_leads' => '1', 'call_value' => '50' ) );
sebo_ct_process_call( call( 'n2', '555555555.1765700000' ) );
$ev = $GLOBALS['sent'][0]['events'];
t( 'new lead: value only on phone_call', 50.0 === (float) $ev[0]['params']['value'] && ! isset( $ev[1]['params']['value'], $ev[1]['params']['currency'] ) );
settings( array( 'count' => 'every' ) );
sebo_ct_process_call( call( 'n3', '555555555.1765700000' ) );
t( 'new lead: off by default', array( 'phone_call' ) === $names() );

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

// --- Google Ads, sent directly (1.5.0).
t( 'ads: nothing sent without a key', array() === $GLOBALS['hub'] );
$key = 'sebo_ads_' . str_repeat( 'k', 43 );
$ads = static function ( array $s, array $payload, string $do = 'call', bool $validate = false ) use ( $key ): array {
	settings( $s + array( 'ads_key' => $key ) );
	$GLOBALS['hub'] = $GLOBALS['cron'] = array();
	$r = 'call' === $do ? sebo_ct_process_call( $payload, $validate ) : sebo_ct_process_qualified( $payload, $validate, 1 );
	return array( $r, $GLOBALS['hub'][0] ?? null, count( $GLOBALS['hub'] ) );
};
[ $r, $hub ] = $ads( array(), array( 'customData' => array( 'call_duration' => '86', 'call_status' => 'completed', 'call_start_time' => 'x1' ), 'email' => 'jane@example.com', 'phone' => '+18015551234' ) + call( 'A1', '811111111.1765700000' ) );
t( 'ads: a counted call goes to both', 'sent' === $r['status'] && 1 === count( $GLOBALS['sent'] ) && 'queued' === $r['ads']['status'] && "Bearer $key" === $hub['auth'] );
t( 'ads: only the click, time and value', array( 'id', 'kind', 'click_type', 'click_id', 'at', 'value_cents', 'currency' ) === array_keys( $hub['body'] ) && 25000 === $hub['body']['value_cents'] && 'phone' === $hub['body']['kind'] );
t( 'ads: dated to the start of the call', abs( strtotime( $hub['body']['at'] ) - ( time() - 86 ) ) < 3 );
t( 'ads: the ID gives nothing away', 1 === preg_match( '/^[a-f0-9]{64}$/', $hub['body']['id'] ) && ! str_contains( json_encode( $hub ), 'A1"' ) && ! str_contains( json_encode( $hub ), 'jane' ) );
$id1 = $hub['body']['id'];
[ , $hub ] = $ads( array(), array( 'customData' => array( 'call_start_time' => 'x1' ) ) + call( 'A1', '811111111.1765700000' ) );
t( 'ads: the same call again has the same ID', $id1 === $hub['body']['id'] );
[ , $hub ] = $ads( array(), array( 'customData' => array( 'call_start_time' => 'x2' ) ) + call( 'A1', '811111111.1765700000' ) );
t( 'ads: another call has its own', $id1 !== $hub['body']['id'] );
[ $r, $hub ] = $ads( array( 'count' => 'length' ), array( 'customData' => array( 'call_duration' => '5' ) ) + call( 'A2', '811111111.1765700000' ) );
t( 'ads: a short call goes to GA4 only', 1 === count( $GLOBALS['sent'] ) && null === $hub && ! isset( $r['ads'] ) );
$db->callers = array();
$ads( array( 'count' => 'first' ), call( 'A3', '811111111.1765700000' ) );
[ , $hub ] = $ads( array( 'count' => 'first' ), call( 'A3', '811111111.1765700000' ) );
t( 'ads: a repeat caller is not sent', null === $hub );

// Which click.
$visit = static fn( string $query, array $more = array() ) => array( 'url' => "https://example.com/?$query" ) + $more;
t( 'click: gclid field', array( 'type' => 'gclid', 'id' => 'G123' ) === sebo_ct_ad_click( $visit( '', array( 'gclid' => 'G123' ) ), array() ) );
t( 'click: from the address', array( 'type' => 'wbraid', 'id' => 'Cl_w-1' ) === sebo_ct_ad_click( $visit( 'a=1&wbraid=Cl_w-1' ), array() ) );
t( 'click: gclid wins over gbraid', 'gclid' === sebo_ct_ad_click( $visit( 'gbraid=0AAA&gclid=G123' ), array() )['type'] );
t( 'click: first visit when the latest had no ad', 'Gold1' === sebo_ct_ad_click( $visit( '' ), $visit( 'gclid=Gold1' ) )['id'] );
t( 'click: latest ad wins', 'Gnew1' === sebo_ct_ad_click( $visit( 'gclid=Gnew1' ), $visit( 'gclid=Gold1' ) )['id'] );
t( 'click: none, or not one', array() === sebo_ct_ad_click( array(), array() ) && array() === sebo_ct_ad_click( $visit( 'gclid=a%40b.com&gclid[]=x' ), array( 'gclid' => array( 'x' ) ) ) );
[ $r, $hub ] = $ads( array(), array( 'contact_id' => 'A4', 'contact' => array( 'lastAttributionSource' => array( 'gaClientId' => 'GA1.1.811111111.1765700000', 'url' => 'https://example.com/' ) ) ) );
t( 'ads: no ad click, GA4 only', 'sent' === $r['status'] && null === $hub );

// No Analytics visit, but an ad click.
$blocked = static fn( string $c ) => array( 'contact_id' => $c, 'contact' => array( 'lastAttributionSource' => array( 'url' => 'https://example.com/?gclid=Gblock1' ) ) );
[ $r, $hub ] = $ads( array(), $blocked( 'A5' ) );
t( 'ads: no visit, still sent to Google Ads', 'sent' === $r['status'] && array() === $GLOBALS['sent'] && 'Gblock1' === $hub['body']['click_id'] );
settings( array() );
t( 'no key: no visit is as before', 'no-visit' === sebo_ct_process_call( $blocked( 'A6' ) )['status'] );
[ $r, $hub ] = $ads( array( 'count' => 'qualified' ), $blocked( 'A7' ) );
t( 'ads: no visit, held until qualified', 'held' === $r['status'] && null === $hub );
[ $r, $hub ] = $ads( array( 'count' => 'qualified' ), array( 'contact_id' => 'A7' ), 'qualify' );
t( 'ads: then sent', 'qualified' === $r['status'] && array() === $GLOBALS['sent'] && 'Gblock1' === $hub['body']['click_id'] );
[ $r, $hub ] = $ads( array( 'own_only' => '1' ), array( 'contact' => array( 'lastAttributionSource' => array( 'url' => 'https://other.com/?gclid=Gother' ) ) ) + array( 'contact_id' => 'A8' ) );
settings( array( 'own_only' => '1', 'ads_key' => $key ) );
$GLOBALS['hub'] = array();
$r = sebo_ct_process_call( array( 'contact_id' => 'A8', 'contact' => array( 'lastAttributionSource' => array( 'url' => 'https://other.com/?gclid=Gother' ) ) ), false, 1 );
t( 'ads: another site\'s visitor is not sent', 'other-site' === $r['status'] && array() === $GLOBALS['hub'] );

// A lead qualified ten days later: GA4 gets it undated, Google Ads at the call's time.
$ads( array( 'count' => 'qualified', 'send_others' => '' ), call( 'A9', '811111112.1765700000' ) );
$i = array_key_last( $db->log );
$d = json_decode( $db->log[ $i ]['detail'], true );
$d['call']['time'] -= 10 * 86400;
$db->log[ $i ]['detail']     = json_encode( $d );
$db->log[ $i ]['created_at'] = gmdate( 'Y-m-d H:i:s', (int) $d['call']['time'] );
[ $r, $hub ] = $ads( array( 'count' => 'qualified' ), array( 'contact_id' => 'A9' ), 'qualify' );
t( 'ads: late lead keeps the call\'s time', true === $r['late'] && (int) $d['call']['time'] === strtotime( $hub['body']['at'] ) && 'phone' === $hub['body']['kind'] && 25000 === $hub['body']['value_cents'] );
[ $r, $hub ] = $ads( array( 'count' => 'qualified' ), call( 'A10', '811111113.1765700000' ), 'qualify' );
t( 'ads: a form lead', 'web' === $hub['body']['kind'] );
// Held by 1.4.1, with only a gclid.
$ads( array( 'count' => 'qualified', 'send_others' => '' ), call( 'A11', '811111114.1765700000' ) );
$i = array_key_last( $db->log );
$d = json_decode( $db->log[ $i ]['detail'], true );
unset( $d['call']['click'] );
$d['call']['gclid'] = 'Gheld1';
$db->log[ $i ]['detail'] = json_encode( $d );
[ , $hub ] = $ads( array( 'count' => 'qualified' ), array( 'contact_id' => 'A11' ), 'qualify' );
t( 'ads: a call held before the update', 'Gheld1' === $hub['body']['click_id'] );

// A test records nothing, and the Hub being down loses nothing.
$GLOBALS['hub_says'] = array( 'code' => 200, 'body' => '{"status":"valid"}' );
[ $r, $hub ] = $ads( array(), call( 'A12', '811111115.1765700000' ), 'call', true );
t( 'ads: a test is marked as one', true === $hub['body']['test'] && 'valid' === $r['ads']['status'] );
$GLOBALS['hub_says'] = array( 'code' => 502, 'body' => '' );
[ $r ] = $ads( array(), call( 'A13', '811111116.1765700000' ) );
t( 'ads: Hub down, GA4 still sent, retry booked', 'sent' === $r['status'] && 'retry' === $r['ads']['status'] && 1 === count( $GLOBALS['cron'] ) );
[ , $args ] = $GLOBALS['cron'][0];
sebo_ct_ads_retry( ...$args );
t( 'ads: still down, booked again, later', 2 === count( $GLOBALS['cron'] ) && 1 === $GLOBALS['cron'][1][1][2] );
$GLOBALS['hub_says'] = array( 'code' => 202, 'body' => '{"status":"queued"}' );
sebo_ct_ads_retry( ...$GLOBALS['cron'][1][1] );
$d = json_decode( $db->log[ $args[0] - 1 ]['detail'], true );
t( 'ads: back up, sent, same ID, logged', array( 'status' => 'queued' ) === $d['ads'] && 2 === count( $GLOBALS['cron'] ) && $GLOBALS['hub'][0]['body']['id'] === $GLOBALS['hub'][2]['body']['id'] );
$n_hub = count( $GLOBALS['hub'] );
sebo_ct_ads_retry( ...$args );
t( 'ads: a stray retry sends nothing', $n_hub === count( $GLOBALS['hub'] ) );
$GLOBALS['hub_says'] = array( 'code' => 400, 'body' => '{"status":"invalid","message":"at is in the future."}' );
[ $r ] = $ads( array(), call( 'A14', '811111117.1765700000' ) );
t( 'ads: an invalid report is not retried', 'error' === $r['ads']['status'] && array() === $GLOBALS['cron'] );


// --- Website forms (1.5.0).
$GLOBALS['hub_says'] = array( 'code' => 202, 'body' => '{"status":"queued"}' );
$entry_id = 0;
$form = static function ( string $contact, int $ago, array $more = array(), array $site = array() ) use ( &$entry_id, $key ): ?array {
	$n = count( $GLOBALS['wpdb']->log );
	settings( $site + array( 'count' => 'qualified', 'send_others' => '', 'ads_key' => $key ) );
	$entry_id++;
	if ( '' !== $contact ) {
		gform_update_meta( $entry_id, 'ghl_contact_id', $contact );
	}
	$entry = $more + array( 'id' => $entry_id, 'date_created' => gmdate( 'Y-m-d H:i:s', time() - $ago ), '1' => 'Jane', '3' => 'jane@example.com', '4' => '(801) 555-1234', 'source_url' => 'https://example.com/contact/?email=jane@example.com', 'sebo_landing_page' => 'https://example.com/chapter-7/?gclid=Gform01&x=1', 'sebo_ga_client_id' => '911111111.1765700000', 'sebo_utm_source' => 'google', 'sebo_utm_medium' => 'cpc', 'sebo_gclid' => 'Gform01' );
	sebo_ct_note_form( array(), $entry, array( 'id' => 1 ) );
	sebo_ct_note_form( array(), $entry, array( 'id' => 1 ) ); // A second feed.
	return count( $GLOBALS['wpdb']->log ) > $n ? end( $GLOBALS['wpdb']->log ) + array( 'new' => count( $GLOBALS['wpdb']->log ) - $n ) : null;
};
$age = static function ( int $ago ) use ( $db ): void { // The last row, that long ago.
	$i = array_key_last( $db->log );
	$d = json_decode( $db->log[ $i ]['detail'], true );
	$d['call']['time'] = (float) ( time() - $ago );
	$db->log[ $i ]['detail'] = json_encode( $d );
};
$held      = array( 'count' => 'qualified', 'send_others' => '' );
$qualify   = static fn( string $c ): array => $ads( $held, array( 'contact_id' => $c ), 'qualify' );
$db->sessions['911111111.1765700000'] = '1765700091';
$db->sessions['922222222.1765700000'] = '1765700092';

$row = $form( 'W1', 3600 );
t( 'form: held once, even with two feeds', 'form-held' === $row['status'] && 1 === $row['new'] && 'W1' === $row['contact_id'] );
t( 'form: nothing the person typed is kept', ! preg_match( '/jane|555|1234"|email=/i', json_encode( $row ) ) );
$db->sessions['911111111.1765700000'] = '1765799991'; // Back on the site later.
[ $r, $hub ] = $qualify( 'W1' );
$ev = $GLOBALS['sent'][0]['events'][0];
t( 'form: qualified, to GA4 in its own visit', 'qualified' === $r['status'] && 'form' === $ev['params']['lead_type'] && 1765700091 === $ev['params']['session_id'] && abs( $GLOBALS['sent'][0]['timestamp_micros'] / 1000000 - ( time() - 3600 ) ) < 3 );
t( 'form: and to Google Ads at its own time', 'web' === $hub['body']['kind'] && 'Gform01' === $hub['body']['click_id'] && 25000 === $hub['body']['value_cents'] && abs( strtotime( $hub['body']['at'] ) - ( time() - 3600 ) ) < 3 );
$GLOBALS['transients'] = array();
[ $r, $hub ] = $qualify( 'W1' );
t( 'form: once per person', 'qualified-repeat' === $r['status'] && null === $hub );

// Form first, then a call: one lead, credited to the form.
$form( 'W2', 7200 );
$ads( $held, call( 'W2', '922222222.1765700000' ) );
[ $r, $hub, $sends ] = $qualify( 'W2' );
t( 'form, then call: the form', 1 === count( $GLOBALS['sent'] ) && 1 === $sends && 'web' === $hub['body']['kind'] && 'Gform01' === $hub['body']['click_id'] && 'form' === $r['lead_type'] );
// A call first, then the form.
$ads( $held, call( 'W3', '922222222.1765700000' ) );
$age( 7200 );
$form( 'W3', 60 );
[ $r, $hub, $sends ] = $qualify( 'W3' );
t( 'call, then form: the call', 1 === count( $GLOBALS['sent'] ) && 1 === $sends && 'phone' === $hub['body']['kind'] && 'Gclick1' === $hub['body']['click_id'] && 'call' === $r['lead_type'] );
// Old form, recent call: Google Ads takes the first, GA4 can only date the second.
$form( 'W4', 10 * 86400 );
$ads( $held, call( 'W4', '922222222.1765700000' ) );
[ $r, $hub ] = $qualify( 'W4' );
t( 'old form, recent call', false === $r['late'] && 'call' === $r['lead_type'] && 'Gform01' === $hub['body']['click_id'] && 'web' === $hub['body']['kind'] );
// The first contact had no ad click.
$form( 'W5', 7200, array( 'sebo_gclid' => '', 'sebo_landing_page' => 'https://example.com/' ) );
$ads( $held, call( 'W5', '922222222.1765700000' ) );
[ $r, $hub ] = $qualify( 'W5' );
t( 'the first with an ad gets it', 'form' === $r['lead_type'] && 'phone' === $hub['body']['kind'] && 'Gclick1' === $hub['body']['click_id'] );
// iPhone click; no cookies at all; no contact; other choices.
$form( 'W6', 60, array( 'sebo_gclid' => '', 'sebo_gbraid' => '0AAAform', 'sebo_landing_page' => 'https://example.com/' ) );
t( 'form: gbraid', 'gbraid' === $qualify( 'W6' )[1]['body']['click_type'] );
$none = array_fill_keys( array( 'sebo_gclid', 'sebo_landing_page', 'sebo_ga_client_id', 'sebo_utm_source', 'sebo_utm_medium' ), '' );
$form( 'W7', 60, $none );
[ $r, $hub ] = $qualify( 'W7' );
t( 'form: nothing known of the visit', null === $hub && array() === $GLOBALS['sent'] && 'qualified' !== $r['status'] );
t( 'form: GHL did not take it', null === $form( '', 60 ) );
t( 'form: only where qualified leads count', null === $form( 'W8', 60, array(), array( 'count' => 'every' ) ) );

foreach ( array( '(801) 555-1234' => '+18015551234', '801.555.1234' => '+18015551234', '+1 801 555 1234' => '+18015551234', '18015551234' => '+18015551234', '+44 20 7946 0958' => '+44 20 7946 0958', '555-1234' => '555-1234', '801-555-1234 ext 5' => '801-555-1234 ext 5', '(101) 555-1234' => '(101) 555-1234' ) as $raw => $want ) {
	t( "phone: $raw", $want === sebo_ct_phone( (string) $raw ) );
}
$f = array( 'fields' => array( 4 => (object) array( 'type' => 'phone' ), 5 => (object) array( 'type' => 'text' ) ) );
t( 'phone: only phone fields', '+18015551234' === sebo_ct_form_phone( '8015551234', $f, array(), '4' ) && '8015551234' === sebo_ct_form_phone( '8015551234', $f, array(), '5' ) && 'x' === sebo_ct_form_phone( 'x', $f, array(), 'sebo_gclid' ) );

echo "ok: $n checks\n";
