<?php
// php tests/qualified.test.php — when a qualified lead is dated, and its type.
declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ );
function add_action( ...$args ): void {}
require __DIR__ . '/../inc/settings.php';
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

$now = 1_800_000_000.0;
$h   = 3600;

// Dated back to the call while GA4 accepts it (72 hours, less a margin).
$r = sebo_ct_qualified_time( $now - 5 * 60, $now );
t( 'minutes later: call time', $now - 5 * 60 === $r['time'] && ! $r['late'] );
$r = sebo_ct_qualified_time( $now - 2 * 24 * $h, $now );
t( '2 days later: call time', $now - 2 * 24 * $h === $r['time'] && ! $r['late'] );
$r = sebo_ct_qualified_time( $now - 71 * $h, $now );
t( 'exactly 71 hours: call time', $now - 71 * $h === $r['time'] && ! $r['late'] );
$r = sebo_ct_qualified_time( $now - 71 * $h - 1, $now );
t( 'past 71 hours: now, late', $now === $r['time'] && $r['late'] );
$r = sebo_ct_qualified_time( $now - 10 * 24 * $h, $now );
t( '10 days: now, late', $now === $r['time'] && $r['late'] );
// No call on record (a form lead): now, and not "late".
$r = sebo_ct_qualified_time( null, $now );
t( 'no call: now', $now === $r['time'] && ! $r['late'] );
// A call time in the future (clock skew) is never sent.
$r = sebo_ct_qualified_time( $now + 60, $now );
t( 'future: now', $now === $r['time'] );

// Lead type: from the record, unless the workflow says otherwise.
t( 'call', 'call' === sebo_ct_lead_type( true, '' ) );
t( 'form', 'form' === sebo_ct_lead_type( false, '' ) );
t( 'given', 'chat' === sebo_ct_lead_type( false, ' Chat ' ) );
t( 'invalid given ignored', 'form' === sebo_ct_lead_type( false, 'not valid!' ) );

// Event names and modes.
t( 'event ok', 'qualified_lead' === sebo_ct_event_name( 'qualified_lead', 'x' ) );
t( 'event bad', 'qualified_lead' === sebo_ct_event_name( '1bad name', 'qualified_lead' ) );
t( 'event empty', 'phone_call' === sebo_ct_event_name( '', 'phone_call' ) );

echo "ok: $n checks\n";
