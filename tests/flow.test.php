<?php
// php tests/flow.test.php — a call, then its qualification, through the real
// handlers with WordPress stubbed: what is held, what is sent, and when.
declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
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
		$rows   = array_filter( $this->log, static fn( $r ) => $r['blog_id'] === $args[0] && $r['contact_id'] === $args[1] && in_array( $r['status'], array( 'held', 'sent' ), true ) );
		$recent = array_filter( $rows, static fn( $r ) => $r['created_at'] >= $args[2] );
		return array_values( $recent ?: $rows )[0] ?? null;
	}
	public function get_var( $q ) {
		[ , $args ] = $q;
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

echo "ok: $n checks\n";
