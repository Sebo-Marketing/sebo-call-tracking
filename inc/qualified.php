<?php
/**
 * POST /wp-json/sebo-call-tracking/v1/qualified?key=…
 *
 * For sites where qualified leads are what counts.
 * A GHL workflow fires when a contact is marked qualified (for example when
 * the tag "qualified-lead" is added, by a person or by the lead labeler) and
 * posts the contact here. The plugin then sends a qualified_lead event:
 *
 * - For a caller: dated back to the call and attached to the visit recorded
 *   when the call came in, so GA4 and Google Ads credit the click that led to
 *   it. GA4 accepts events up to 72 hours old; a lead marked later is sent
 *   with the current time, and may then go uncredited.
 * - For a contact with no call on record (a form lead): from the contact's
 *   latest website visit, with the current time.
 *
 * Each contact is sent once per site: only a lead's first qualification counts.
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** GA4 accepts Measurement Protocol events up to 72 hours old; keep a margin. */
const SEBO_CT_BACKDATE_LIMIT = 71 * 3600;

function sebo_ct_register_qualified_route(): void {
	register_rest_route(
		SEBO_CT_NS,
		'/qualified',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'sebo_ct_check_key',
			'callback'            => 'sebo_ct_rest_qualified',
		)
	);
}
add_action( 'rest_api_init', 'sebo_ct_register_qualified_route' );

/**
 * When the qualified event is dated: the call's own time while GA4 still
 * accepts it, otherwise now.
 *
 * @param float|null $call_time When the call came in (Unix time), or null for no call on record.
 * @return array{time: float, late: bool}
 */
function sebo_ct_qualified_time( ?float $call_time, float $now ): array {
	if ( null !== $call_time && $call_time <= $now && $now - $call_time <= SEBO_CT_BACKDATE_LIMIT ) {
		return array( 'time' => $call_time, 'late' => false );
	}
	return array( 'time' => $now, 'late' => null !== $call_time );
}

/** "call" or "form" (or whatever the workflow's lead_type item says, if valid). */
function sebo_ct_lead_type( bool $has_call, string $given ): string {
	$given = strtolower( trim( $given ) );
	if ( preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $given ) ) {
		return $given;
	}
	return $has_call ? 'call' : 'form';
}

/**
 * The call a qualified lead is credited to (held, or already sent as a
 * phone_call): the contact's first call recent enough to date back to, else
 * their first on record (the log keeps 90 days).
 *
 * @return array|null The log row, with its decoded detail.
 */
function sebo_ct_first_call( int $blog_id, string $contact_id ): ?array {
	if ( '' === $contact_id ) {
		return null;
	}
	global $wpdb;
	$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			'SELECT * FROM ' . sebo_ct_log_table() . " WHERE blog_id = %d AND contact_id = %s AND status IN ('held','sent','not-counted') ORDER BY (created_at >= %s) DESC, id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blog_id,
			mb_substr( $contact_id, 0, 64 ),
			gmdate( 'Y-m-d H:i:s', time() - SEBO_CT_BACKDATE_LIMIT )
		),
		ARRAY_A
	);
	if ( ! $row ) {
		return null;
	}
	$row['detail'] = json_decode( (string) $row['detail'], true ) ?: array();
	return $row;
}

/** Whether a qualified lead was already sent for this contact on this site. */
function sebo_ct_already_qualified( int $blog_id, string $contact_id ): bool {
	global $wpdb;
	return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			'SELECT 1 FROM ' . sebo_ct_log_table() . " WHERE blog_id = %d AND contact_id = %s AND status = 'qualified' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blog_id,
			mb_substr( $contact_id, 0, 64 )
		)
	);
}

/**
 * Handle one qualified contact. Shared by the REST route and WP-CLI.
 *
 * @param bool $validate Check against GA4's debug endpoint instead of recording.
 */
function sebo_ct_process_qualified( array $payload, bool $validate = false, ?int $blog_id = null ): array {
	$contact = sebo_ct_normalize_call( $payload );
	$custom  = is_array( $payload['customData'] ?? null ) ? $payload['customData'] : array();
	$pinned  = $blog_id;
	$blog_id = $blog_id ?? sebo_ct_route( $contact );

	$log = static function ( string $status, array $detail, string $client_id = '' ) use ( $contact, $blog_id, $validate ): array {
		global $wpdb;
		$detail = array_merge( array( 'test' => $validate, 'qualified' => true ), $detail );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			sebo_ct_log_table(),
			array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'blog_id'    => $blog_id,
				'contact_id' => mb_substr( $contact['contact_id'], 0, 64 ),
				'client_id'  => '' !== $client_id ? $client_id : $contact['client_id'],
				'status'     => $validate ? 'test-' . $status : $status,
				'detail'     => (string) wp_json_encode( $detail ),
			)
		);
		return array_merge( array( 'status' => $status, 'site' => $blog_id ), $detail );
	};

	if ( ! $blog_id ) {
		return $log( 'no-site', array( 'host' => $contact['host'] ) );
	}
	if ( 'qualified' !== sebo_ct_count( sebo_ct_site_settings( $blog_id ) ) ) {
		// This site counts calls as they come in; nothing to add.
		return $log( 'qualified-off', array() );
	}
	if ( '' === $contact['contact_id'] ) {
		return $log( 'no-contact', array() );
	}

	// GHL can deliver twice, and a tag can be removed and added again: send
	// each contact once.
	$lock = 'sebo_ct_q_' . md5( $blog_id . '|' . $contact['contact_id'] );
	if ( ! $validate && ( get_site_transient( $lock ) || sebo_ct_already_qualified( $blog_id, $contact['contact_id'] ) ) ) {
		return $log( 'qualified-repeat', array() );
	}

	$site       = sebo_ct_site_settings( $blog_id );
	$event_name = sebo_ct_event_name( $site['qualified_event'], 'qualified_lead' );
	$first_call = sebo_ct_first_call( $blog_id, $contact['contact_id'] );
	$sessions   = null;

	if ( $first_call && is_array( $first_call['detail']['call'] ?? null ) ) {
		// A caller: send what was recorded when the call came in.
		$call     = array_merge( $contact, $first_call['detail']['call'] );
		$sessions = is_array( $first_call['detail']['sessions'] ?? null ) ? $first_call['detail']['sessions'] : null;
		$timing   = sebo_ct_qualified_time( (float) $call['time'], microtime( true ) );
		if ( $timing['late'] ) {
			// Too old to date back: the visit can't be joined any more either.
			$sessions = null;
		}
	} else {
		// No call on record (a form lead, or a call from before this mode):
		// the contact's latest visit, now.
		$call   = $contact;
		$timing = sebo_ct_qualified_time( null, microtime( true ) );
		if ( '' === $call['client_id'] ) {
			return $log( 'no-visit', array( 'host' => $call['host'] ) );
		}
		if ( null !== $pinned && '1' === (string) $site['own_only'] && ! sebo_ct_host_is_own( $call['host'], sebo_ct_site_domains( $blog_id ) ) ) {
			return $log( 'other-site', array( 'host' => '' !== $call['host'] ? $call['host'] : '(unknown)' ) );
		}
	}
	$call['time'] = $timing['time'];

	$destinations = sebo_ct_destinations_for( $blog_id );
	if ( ! $destinations ) {
		return $log( 'no-destination', array( 'host' => $call['host'] ), $call['client_id'] );
	}

	// The workflow's "value" item, else the site's setting.
	$call['value']    = sebo_ct_parse_value( $custom['value'] ?? '' );
	$call['currency'] = sebo_ct_parse_currency( $custom['currency'] ?? '' );
	if ( null === $call['value'] ) {
		$call['value'] = sebo_ct_parse_value( $site['call_value'] );
	}
	if ( null !== $call['value'] && '' === $call['currency'] ) {
		$call['currency'] = sebo_ct_parse_currency( $site['currency'] ) ?: 'USD';
	}

	$lead_type = sebo_ct_lead_type( null !== $first_call, (string) ( $custom['lead_type'] ?? '' ) );

	if ( ! $validate ) {
		set_site_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
	}
	$sent = sebo_ct_send_all( $call, $destinations, $event_name, $sessions, array( 'lead_type' => $lead_type ), $validate );

	return $log(
		$sent['ok'] ? 'qualified' : 'error',
		array(
			'event'        => $event_name,
			'lead_type'    => $lead_type,
			'dated'        => gmdate( 'Y-m-d H:i:s', (int) $call['time'] ),
			'late'         => $timing['late'],
			'value'        => null === $call['value'] ? null : $call['value'] . ' ' . $call['currency'],
			'source'       => $call['source'],
			'landing_page' => $call['landing_page'],
			'results'      => $sent['results'],
		),
		$call['client_id']
	);
}

function sebo_ct_rest_qualified( WP_REST_Request $request ): WP_REST_Response {
	$payload = $request->get_json_params();
	if ( ! is_array( $payload ) || ! $payload ) {
		$payload = $request->get_body_params();
	}
	if ( ! is_array( $payload ) || ! $payload ) {
		return new WP_REST_Response( array( 'status' => 'empty' ), 400 );
	}

	$validate = (bool) $request->get_param( 'validate' );
	$blog_id  = 'site' === sebo_ct_key_scope( $request ) ? get_current_blog_id() : null;
	$result   = sebo_ct_process_qualified( $payload, $validate, $blog_id );
	return new WP_REST_Response( array_intersect_key( $result, array_flip( array( 'status', 'site', 'event', 'lead_type', 'dated', 'late' ) ) ), 200 );
}
