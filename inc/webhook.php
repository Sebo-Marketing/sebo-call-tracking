<?php
/**
 * POST /wp-json/sebo-call-tracking/v1/call?key=…
 *
 * GoHighLevel's standard Webhook action, fired by a workflow on an incoming
 * call to a number pool, posts the contact here. The contact carries the
 * caller's last website visit (GHL's "lastAttributionSource"), including the
 * GA client ID from the _ga cookie.
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sebo_ct_register_call_route(): void {
	register_rest_route(
		SEBO_CT_NS,
		'/call',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'sebo_ct_check_key',
			'callback'            => 'sebo_ct_rest_call',
		)
	);
}
add_action( 'rest_api_init', 'sebo_ct_register_call_route' );

/**
 * The key can come as ?key=, an X-Sebo-Key header, or a "key" custom data
 * item in the GHL webhook, whichever is easiest to set up.
 */
function sebo_ct_check_key( WP_REST_Request $request ): bool {
	return null !== sebo_ct_key_scope( $request );
}

/**
 * Which key the request carries: 'site' (this site's own key: the call is for
 * this site) or 'network' (the network key, accepted on the main site only:
 * the call is routed by domain). Null when neither matches.
 */
function sebo_ct_key_scope( WP_REST_Request $request ): ?string {
	$given = (string) ( $request->get_param( 'key' ) ?? '' );
	if ( '' === $given ) {
		$given = (string) $request->get_header( 'x-sebo-key' );
	}
	if ( '' === $given ) {
		$custom = $request->get_param( 'customData' );
		$given  = is_array( $custom ) ? (string) ( $custom['key'] ?? '' ) : '';
	}
	if ( '' === $given ) {
		return null;
	}
	if ( hash_equals( sebo_ct_webhook_secret( 'site' ), $given ) ) {
		return 'site';
	}
	if ( is_multisite() && is_main_site() && hash_equals( sebo_ct_webhook_secret( 'network' ), $given ) ) {
		return 'network';
	}
	return null;
}

/** "GA1.1.123.456" (or already "123.456") -> "123.456"; '' if not a client ID. */
function sebo_ct_parse_client_id( string $value ): string {
	$value = trim( $value );
	if ( preg_match( '/^GA\d\.\d+\.(\d+\.\d+)$/', $value, $m ) ) {
		$value = $m[1];
	}
	return sebo_ct_valid_client_id( $value ) ? $value : '';
}

/**
 * Call length in seconds from GHL's "Phone Call Duration" ("86"), or from
 * "1:26" or "0:01:26". Null when it is missing: GHL sends a blank for a
 * workflow test run, which has no call behind it.
 */
function sebo_ct_parse_seconds( $raw ): ?int {
	$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
	if ( preg_match( '/^(\d{1,6})(?:\.\d+)?\s*(?:s|secs?|seconds?)?$/i', $raw, $m ) ) {
		return (int) $m[1];
	}
	if ( preg_match( '/^(?:(\d{1,2}):)?(\d{1,3}):([0-5]\d)$/', $raw, $m ) ) {
		return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
	}
	return null;
}

/**
 * GHL's "Phone Call Status" in plain terms: answered, missed or voicemail.
 * One we don't know is passed on as it is ("in_progress"); '' when missing.
 */
function sebo_ct_parse_call_status( $raw ): string {
	$raw = is_scalar( $raw ) ? strtolower( trim( (string) $raw ) ) : '';
	if ( ! preg_match( '/^[a-z][a-z _-]{0,39}$/', $raw ) ) {
		return '';
	}
	$status = str_replace( array( ' ', '-' ), '_', $raw );
	$known  = array(
		'completed'    => 'answered',
		'answered'     => 'answered',
		'no_answer'    => 'missed',
		'not_answered' => 'missed',
		'unanswered'   => 'missed',
		'missed'       => 'missed',
		'busy'         => 'missed',
		'canceled'     => 'missed',
		'cancelled'    => 'missed',
		'failed'       => 'missed',
		'voicemail'    => 'voicemail',
	);
	return $known[ $status ] ?? $status;
}

/** Call length as a range, which GA4 can report on as a dimension. */
function sebo_ct_length_range( ?int $seconds ): string {
	if ( null === $seconds ) {
		return '';
	}
	foreach ( array( 30 => 'Under 30 sec', 60 => '30-59 sec', 120 => '1-2 min', 300 => '2-5 min', 600 => '5-10 min' ) as $below => $label ) {
		if ( $seconds < $below ) {
			return $label;
		}
	}
	return 'Over 10 min';
}

/**
 * Whether a call was missed, went to voicemail, or was shorter than the
 * minimum. With no length and no status to go on, it wasn't.
 */
function sebo_ct_is_short( array $call, int $min_seconds ): bool {
	return in_array( $call['call_status'], array( 'missed', 'voicemail' ), true )
		|| ( null !== $call['seconds'] && $call['seconds'] < $min_seconds );
}

/**
 * Whether this is the person's first call to the site, and note that they have
 * now called. Someone who was already a contact in GHL before any calls were
 * recorded here may well have called before, so they are not a first-time
 * caller. A call with no contact ID counts as a first.
 *
 * @param bool $record False for a test: look, but note nothing.
 */
function sebo_ct_first_time( int $blog_id, array $call, bool $record ): bool {
	if ( '' === $call['contact_id'] ) {
		return true;
	}
	global $wpdb;
	$id = mb_substr( $call['contact_id'], 0, 64 );
	if ( $record ) {
		// One statement, so two deliveries at once can't both be first.
		// (0 rows: already there. A failed query counts as a first.)
		$new = 0 !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . sebo_ct_callers_table() . ' (blog_id, contact_id, first_at) VALUES (%d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$blog_id,
				$id,
				gmdate( 'Y-m-d H:i:s', (int) $call['time'] )
			)
		);
	} else {
		$new = null === $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT 1 FROM ' . sebo_ct_callers_table() . ' WHERE blog_id = %d AND contact_id = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$blog_id,
				$id
			)
		);
	}
	$since = (int) get_site_option( 'sebo_ct_callers_since', 0 );
	return $new && ! ( $call['contact_since'] && $since && $call['contact_since'] < $since );
}

/**
 * Pull what we need out of GHL's payload into one flat shape.
 *
 * GHL puts the visit on contact.lastAttributionSource (latest) and
 * contact.attributionSource (first). Everything is taken from the latest
 * visit, so the source, landing page, click ID and GA session agree.
 */
function sebo_ct_normalize_call( array $payload ): array {
	$contact = is_array( $payload['contact'] ?? null ) ? $payload['contact'] : array();
	$last    = $contact['lastAttributionSource'] ?? ( $contact['attributionSource'] ?? ( $payload['attributionSource'] ?? array() ) );
	$first   = $contact['attributionSource'] ?? array();
	$custom  = is_array( $payload['customData'] ?? null ) ? $payload['customData'] : array();
	$last    = is_array( $last ) ? $last : array();
	$first   = is_array( $first ) ? $first : array();

	$str = static function ( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	};

	$url  = esc_url_raw( $str( $last['url'] ?? '' ) );
	$host = $url ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
	// The landing page without its query string: it carries click IDs and,
	// on some sites, personal details from forms.
	$landing = $url ? strtok( $url, '?#' ) : '';
	$seconds = sebo_ct_parse_seconds( $custom['call_duration'] ?? '' );

	return array(
		'contact_id'      => $str( $payload['contact_id'] ?? ( $contact['id'] ?? '' ) ),
		'client_id'       => sebo_ct_parse_client_id( $str( $last['gaClientId'] ?? '' ) ),
		'host'            => preg_replace( '/^www\./', '', $host ),
		'landing_page'    => $landing,
		'source'          => $str( ( $last['utmSource'] ?? '' ) ?: ( $last['sessionSource'] ?? '' ) ),
		'medium'          => $str( $last['utmMedium'] ?? '' ),
		'campaign'        => $str( ( $last['utmCampaign'] ?? '' ) ?: ( $custom['campaign'] ?? '' ) ),
		'gclid'           => $str( ( $last['gclid'] ?? '' ) ?: ( $first['gclid'] ?? '' ) ),
		'click'           => sebo_ct_ad_click( $last, $first ),
		'tracking_number' => $str( ( $custom['tracking_number'] ?? '' ) ?: ( ( $custom['call_to_tracking_number'] ?? '' ) ?: ( $payload['contact_source'] ?? '' ) ) ),
		'site'            => $str( $custom['site'] ?? '' ),
		'value'           => sebo_ct_parse_value( $custom['value'] ?? '' ),
		'currency'        => sebo_ct_parse_currency( $custom['currency'] ?? '' ),
		'seconds'         => $seconds,
		'call_status'     => sebo_ct_parse_call_status( $custom['call_status'] ?? '' ),
		'started'         => $str( $custom['call_start_time'] ?? '' ),
		'contact_since'   => (int) strtotime( $str( $payload['date_created'] ?? '' ) ),
		// The webhook fires when the call ends, so it began its length ago.
		'time'            => microtime( true ) - (int) $seconds,
	);
}

/**
 * Which site a call belongs to. Single site: this one. Multisite: an explicit
 * "site" custom data item (ID, path slug or domain), else the domain of the
 * page the caller last visited, matched against each site's address and the
 * extra domains in its settings. 0 means no site matched; the call then goes
 * to the network's destinations only.
 */
function sebo_ct_route( array $call ): int {
	if ( ! is_multisite() ) {
		return get_current_blog_id();
	}

	// Every address each site answers to: "domain" or "domain/path".
	$addresses = array();
	foreach ( get_sites( array( 'number' => 500, 'deleted' => 0, 'archived' => 0 ) ) as $site ) {
		$id   = (int) $site->blog_id;
		$path = trim( $site->path, '/' );
		$addresses[ preg_replace( '/^www\./', '', strtolower( $site->domain ) ) . ( '' !== $path ? '/' . $path : '' ) ] = $id;
		foreach ( preg_split( '/[\s,]+/', (string) sebo_ct_site_settings( $id )['hostnames'], -1, PREG_SPLIT_NO_EMPTY ) as $extra ) {
			$addresses[ preg_replace( '/^www\./', '', strtolower( trim( $extra, '/' ) ) ) ] = $id;
		}
		if ( '' !== $call['site'] && ( (string) $id === $call['site'] || ( '' !== $path && strtolower( trim( $call['site'], '/' ) ) === $path ) ) ) {
			return $id;
		}
	}

	if ( '' !== $call['site'] ) {
		$want = preg_replace( '/^www\./', '', strtolower( trim( $call['site'], '/' ) ) );
		return $addresses[ $want ] ?? 0;
	}
	if ( '' === $call['host'] ) {
		return 0;
	}

	// The most specific address wins: domain/first-path-segment (a
	// subdirectory site), then the bare domain.
	$segment = strtok( trim( (string) wp_parse_url( $call['landing_page'], PHP_URL_PATH ), '/' ), '/' );
	if ( $segment && isset( $addresses[ $call['host'] . '/' . strtolower( $segment ) ] ) ) {
		return $addresses[ $call['host'] . '/' . strtolower( $segment ) ];
	}
	return $addresses[ $call['host'] ] ?? 0;
}

/** Destinations for a routed call; network-only when no site matched. */
function sebo_ct_destinations_for( int $blog_id ): array {
	if ( is_multisite() && 0 === $blog_id ) {
		return array_values(
			array_filter(
				sebo_ct_destinations( get_main_site_id() ),
				static fn( $d ) => 'network' === $d['scope']
			)
		);
	}
	return sebo_ct_destinations( $blog_id );
}

/**
 * Handle one call. Shared by the REST route and `wp sebo-call-tracking test`.
 *
 * @param bool $validate Check against GA4's debug endpoint instead of recording.
 */
function sebo_ct_process_call( array $payload, bool $validate = false, ?int $blog_id = null ): array {
	$call = sebo_ct_normalize_call( $payload );
	// A site's own key pins the call to that site; the network key routes it.
	$site_key_blog = $blog_id;
	$blog_id       = $blog_id ?? sebo_ct_route( $call );

	$log = static function ( string $status, array $detail ) use ( $call, $blog_id, $validate ): array {
		global $wpdb;
		$detail = array_merge( array( 'test' => $validate, 'seconds' => $call['seconds'], 'call_status' => $call['call_status'] ), $detail );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			sebo_ct_log_table(),
			array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'blog_id'    => $blog_id,
				'contact_id' => mb_substr( $call['contact_id'], 0, 64 ),
				'client_id'  => $call['client_id'],
				'status'     => $validate ? 'test-' . $status : $status,
				'detail'     => (string) wp_json_encode( $detail ),
			)
		);
		sebo_ct_ads_schedule( (int) $wpdb->insert_id, $blog_id, $detail );
		return array_merge( array( 'status' => $status, 'site' => $blog_id ), $detail );
	};

	$site  = $blog_id ? sebo_ct_site_settings( $blog_id ) : sebo_ct_defaults();
	$count = sebo_ct_count( $site );
	$short = sebo_ct_is_short( $call, sebo_ct_min_seconds( $site ) );
	$ads   = sebo_ct_ads_ready( $site, $call );

	if ( '' === $call['client_id'] && ! $ads ) {
		// Not sent, but they have called: their next call isn't their first.
		if ( ! $validate && ! $short && '1' !== (string) $site['own_only'] ) {
			sebo_ct_first_time( $blog_id, $call, true );
		}
		// The caller has no recorded website visit (they found the number
		// somewhere else, or blocked analytics). GA4 needs a client ID, and a
		// made-up one would invent a visitor, so the call is only logged.
		// (With an ad click on record, Google Ads can still be told.)
		return $log( 'no-visit', array( 'host' => $call['host'] ) );
	}

	// A number pool shared by several websites: every site's webhook gets
	// every call, and each keeps only callers who last visited one of its own
	// domains, so a call is counted once, by the right site. Applies to calls
	// posted to a site's own URL (network calls are already routed by domain).
	if ( null !== $site_key_blog && '1' === (string) sebo_ct_site_settings( $site_key_blog )['own_only']
		&& ! sebo_ct_host_is_own( $call['host'], sebo_ct_site_domains( $site_key_blog ) ) ) {
		return $log( 'other-site', array( 'host' => '' !== $call['host'] ? $call['host'] : '(unknown)' ) );
	}

	// GHL can deliver the same webhook twice; ignore a repeat within 2 minutes.
	// With the call's start time, a caller who rings straight back still counts.
	$dedupe = 'sebo_ct_' . md5( $call['contact_id'] . '|' . $call['client_id'] . ( '' !== $call['started'] ? '|' . $call['started'] : '' ) );
	if ( ! $validate && get_site_transient( $dedupe ) ) {
		return $log( 'duplicate', array() );
	}

	$destinations = '' === $call['client_id'] ? array() : sebo_ct_destinations_for( $blog_id );
	if ( ! $destinations && ! $ads ) {
		return $log( 'no-destination', array( 'host' => $call['host'] ) );
	}

	$event_name = sebo_ct_event_name( $site['event_name'], 'phone_call' );

	// Why this call doesn't count, if it doesn't. A missed or short call isn't
	// noted as the person's first, so their next good one still can be.
	$first = $short || sebo_ct_first_time( $blog_id, $call, ! $validate );
	$why   = '';
	if ( $short && in_array( $count, array( 'length', 'first' ), true ) ) {
		$why = 'short';
	} elseif ( ! $first && 'first' === $count ) {
		$why = 'repeat';
	}

	// The visit each property will credit, recorded now: a qualified lead is
	// sent later, and must land in the visit the call came from, even if the
	// caller has come back to the site since.
	$sessions = array();
	foreach ( $destinations as $dest ) {
		$sessions[ $dest['measurement_id'] ] = sebo_ct_find_session( $call['client_id'], $dest['measurement_id'] );
	}
	$held = array(
		'event'        => $event_name,
		'source'       => $call['source'],
		'landing_page' => $call['landing_page'],
		'call'         => $call,
		'sessions'     => $sessions,
	);

	if ( ! $validate ) {
		set_site_transient( $dedupe, 1, 2 * MINUTE_IN_SECONDS );
	}

	// Only qualified leads count: keep the call until GHL says it qualified.
	$others = '1' === (string) $site['send_others'];
	if ( 'qualified' === $count && ( ! $others || ! $destinations ) ) {
		$held['event'] = sebo_ct_event_name( $site['qualified_event'], 'qualified_lead' );
		return $log( 'held', $held );
	}

	// Missed, too short, or a repeat caller: sent under a name that nothing
	// counts, or only logged.
	if ( '' !== $why ) {
		$event_name    = sebo_ct_other_event_name( $event_name, $why );
		$held['event'] = $event_name;
		$held['why']   = $why;
		if ( ! $others || ! $destinations ) {
			return $log( 'not-counted', $held );
		}
	}

	// The value goes with the event that counts.
	if ( 'qualified' !== $count && '' === $why ) {
		if ( null === $call['value'] ) {
			$call['value'] = sebo_ct_parse_value( $site['call_value'] );
		}
		if ( null !== $call['value'] && '' === $call['currency'] ) {
			$call['currency'] = sebo_ct_parse_currency( $site['currency'] ) ?: 'USD';
		}
	} else {
		$call['value'] = null;
	}

	// GA4's lead reports count only Google's own event names. Google's "create
	// event" rules don't run on events from a server, so it's sent from here.
	$new_lead = '1' === (string) $site['new_leads'] && '' === $why;
	if ( $new_lead ) {
		$held['also'] = 'generate_lead';
	}

	$sent = sebo_ct_send_all( $call, $destinations, $event_name, $sessions, array(), $validate, $new_lead );

	// Google Ads gets only what counts.
	$to_ads = array();
	if ( $ads && 'qualified' !== $count && '' === $why ) {
		$caller = '' !== $call['contact_id'] ? $call['contact_id'] : $call['click']['id'];
		$what   = implode( '|', array( 'call', $blog_id, $caller, '' !== $call['started'] ? $call['started'] : (int) $call['time'] ) );
		$to_ads = array( 'ads' => sebo_ct_ads_send( (string) $site['ads_key'], sebo_ct_ads_body( $call, 'phone', $what, (float) $call['time'] ), $validate ) );
	}

	return $log(
		$sent['ok'] ? 'sent' : 'error',
		array_merge(
			$held,
			$to_ads,
			array(
				'value'   => null === $call['value'] ? null : $call['value'] . ' ' . $call['currency'],
				'results' => $sent['results'],
			)
		)
	);
}

/**
 * Send one event to each destination, with $new_lead a generate_lead beside it
 * (no value: the event that counts carries it).
 *
 * @return array{ok: bool, results: array}
 */
function sebo_ct_send_all( array $call, array $destinations, string $event_name, ?array $sessions, array $more, bool $validate, bool $new_lead = false ): array {
	$results = array();
	$all_ok  = true;
	foreach ( $destinations as $dest ) {
		$built  = sebo_ct_ga4_body( $call, $dest, $event_name, $sessions, $more );
		if ( $new_lead ) {
			$also           = $built['body']['events'][0];
			$also['name']   = 'generate_lead';
			$also['params'] = array( 'lead_type' => 'call' ) + array_diff_key( $also['params'], array( 'value' => 0, 'currency' => 0 ) );

			$built['body']['events'][] = $also;
		}
		$sent   = sebo_ct_ga4_send( $dest, $built['body'], $validate );
		$all_ok = $all_ok && $sent['ok'];

		$results[] = array(
			'measurement_id' => $dest['measurement_id'],
			'session'        => $built['session'] ? $built['session']['session_id'] : null,
			'session_seen'   => $built['session'] ? $built['session']['seen_at'] : null,
			'http'           => $sent['status'],
			'ok'             => $sent['ok'],
			'messages'       => $sent['messages'],
		);
	}
	return array(
		'ok'      => $all_ok,
		'results' => $results,
	);
}

function sebo_ct_rest_call( WP_REST_Request $request ): WP_REST_Response {
	$payload = $request->get_json_params();
	if ( ! is_array( $payload ) || ! $payload ) {
		$payload = $request->get_body_params();
	}
	if ( ! is_array( $payload ) || ! $payload ) {
		return new WP_REST_Response( array( 'status' => 'empty' ), 400 );
	}

	$validate = (bool) $request->get_param( 'validate' );
	$blog_id  = 'site' === sebo_ct_key_scope( $request ) ? get_current_blog_id() : null;
	$result   = sebo_ct_process_call( $payload, $validate, $blog_id );
	// GHL only needs the outcome, not the visit kept for a qualified lead.
	unset( $result['call'], $result['sessions'], $result['ads']['report'] );
	return new WP_REST_Response( $result, 200 );
}
