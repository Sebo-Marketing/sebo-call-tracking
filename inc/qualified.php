<?php
/**
 * POST /wp-json/sebo-call-tracking/v1/qualified?key=…
 *
 * For sites where qualified leads are what counts.
 * A GHL workflow fires when a contact is marked qualified (for example when
 * the tag "qualified-lead" is added, by a person or by the lead labeler) and
 * posts the contact here. The plugin then sends a qualified_lead event:
 *
 * - For someone who called or filled out a form (inc/forms.php), whichever
 *   came first: dated back to it and attached to the visit recorded then, so
 *   GA4 and Google Ads credit the click that led to it. GA4 accepts events up to 72 hours old; a lead marked later is sent
 *   with the current time, and may then go uncredited.
 *   Google Ads, when sent directly (inc/ads.php), takes its own time
 *   for as long as it credits the click, 90 days.
 * - For a contact with neither on record: from the contact's
 *   latest website visit, with the current time.
 *
 * Each contact is sent once per site, however often they call or write: only a
 * lead's first qualification counts.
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
 * What a qualified lead is credited to, from the calls and forms on record for
 * the contact: whichever came first.
 *
 * GA4: the first one recent enough to date back to, else the first of all; one
 * with an Analytics visit over one without. Google Ads: the first that came
 * from an ad, however long ago (the log keeps 90 days, as long as Google Ads
 * credits a click). They differ only when someone got in touch more than once.
 *
 * @param array[] $rows Log rows with their decoded detail.
 * @return array{ga: array|null, ads: array|null}
 */
function sebo_ct_credit( array $rows, float $now ): array {
	$rows = array_values( array_filter( $rows, static fn( $r ) => is_array( $r['detail']['call'] ?? null ) ) );
	foreach ( $rows as &$row ) {
		$call = $row['detail']['call'];
		if ( ! isset( $call['click'] ) ) {
			// Recorded before 1.5.0: only the gclid was kept.
			$row['detail']['call']['click'] = sebo_ct_ad_click( array( 'gclid' => $call['gclid'] ?? '' ), array() );
		}
	}
	unset( $row );
	usort( $rows, static fn( $a, $b ) => (float) $a['detail']['call']['time'] <=> (float) $b['detail']['call']['time'] );

	$ga   = null;
	$best = -1;
	foreach ( $rows as $row ) {
		$call  = $row['detail']['call'];
		$score = ( '' !== (string) ( $call['client_id'] ?? '' ) ? 2 : 0 ) + ( $now - (float) $call['time'] <= SEBO_CT_BACKDATE_LIMIT ? 1 : 0 );
		if ( $score > $best ) {
			$ga   = $row;
			$best = $score;
		}
	}
	$from_ad = array_values( array_filter( $rows, static fn( $r ) => ! empty( $r['detail']['call']['click']['id'] ) ) );
	return array( 'ga' => $ga, 'ads' => $from_ad[0] ?? null );
}

/** The calls (held, or already sent as a phone_call) and forms on record for a contact. */
function sebo_ct_contact_rows( int $blog_id, string $contact_id ): array {
	if ( '' === $contact_id ) {
		return array();
	}
	global $wpdb;
	$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			'SELECT * FROM ' . sebo_ct_log_table() . " WHERE blog_id = %d AND contact_id = %s AND status IN ('held','sent','not-counted','form-held') ORDER BY id ASC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blog_id,
			mb_substr( $contact_id, 0, 64 )
		),
		ARRAY_A
	);
	foreach ( $rows as &$row ) {
		$row['detail'] = json_decode( (string) $row['detail'], true ) ?: array();
	}
	return $rows;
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
		sebo_ct_ads_schedule( (int) $wpdb->insert_id, $blog_id, $detail );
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
	$credit     = sebo_ct_credit( sebo_ct_contact_rows( $blog_id, $contact['contact_id'] ), microtime( true ) );
	$sessions   = null;
	$for_ads    = null;

	if ( $credit['ga'] ) {
		// On record: send what was recorded when they called or filled out the form.
		$detail   = $credit['ga']['detail'];
		$call     = array_merge( $contact, $detail['call'] );
		$for_ads  = $credit['ads']['detail']['call'] ?? array( 'click' => array() );
		$sessions = is_array( $detail['sessions'] ?? null ) ? $detail['sessions'] : null;
		$timing   = sebo_ct_qualified_time( (float) $call['time'], microtime( true ) );
		if ( $timing['late'] ) {
			// Too old to date back: the visit can't be joined any more either.
			$sessions = null;
		}
	} else {
		// Nothing on record (a form that didn't come through the GHL Connector,
		// or a call from before this mode): the contact's latest visit, now.
		$call   = $contact;
		$timing = sebo_ct_qualified_time( null, microtime( true ) );
		$for_ads = array( 'time' => $timing['time'] ) + $call;
		if ( '' === $call['client_id'] && ! sebo_ct_ads_ready( $site, $call ) ) {
			return $log( 'no-visit', array( 'host' => $call['host'] ) );
		}
		if ( null !== $pinned && '1' === (string) $site['own_only'] && ! sebo_ct_host_is_own( $call['host'], sebo_ct_site_domains( $blog_id ) ) ) {
			return $log( 'other-site', array( 'host' => '' !== $call['host'] ? $call['host'] : '(unknown)' ) );
		}
	}
	$call['time'] = $timing['time'];

	$ads          = sebo_ct_ads_ready( $site, $for_ads );
	$destinations = '' === $call['client_id'] ? array() : sebo_ct_destinations_for( $blog_id );
	if ( ! $destinations && ! $ads ) {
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

	$is_call   = static fn( ?array $row ): bool => null !== $row && 'form' !== ( $row['detail']['call']['kind'] ?? '' );
	$lead_type = sebo_ct_lead_type( $is_call( $credit['ga'] ), (string) ( $custom['lead_type'] ?? '' ) );

	if ( ! $validate ) {
		set_site_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
	}
	$sent = sebo_ct_send_all( $call, $destinations, $event_name, $sessions, array( 'lead_type' => $lead_type ), $validate );
	$to_ads = array();
	if ( $ads ) {
		$what   = implode( '|', array( 'lead', $blog_id, $contact['contact_id'] ) );
		$worth  = array( 'value' => $call['value'], 'currency' => $call['currency'] );
		$to_ads = array( 'ads' => sebo_ct_ads_send( (string) $site['ads_key'], sebo_ct_ads_body( $worth + $for_ads, $is_call( $credit['ads'] ) ? 'phone' : 'web', $what, (float) $for_ads['time'] ), $validate ) );
	}

	return $log(
		$sent['ok'] ? 'qualified' : 'error',
		$to_ads + array(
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
