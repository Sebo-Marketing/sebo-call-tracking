<?php
/**
 * Website form leads (1.5.0), on sites where qualified leads are what counts.
 *
 * Two other plugins do most of it: Sebo Attribution saves the ad click and GA
 * client ID with every Gravity Forms entry, and the GHL Connector sends the
 * entry to GoHighLevel and saves the contact's ID on it. Here the form is then
 * noted in the log, like a call waiting to qualify. When GHL reports that
 * contact as qualified (inc/qualified.php), the lead is credited to the visit
 * the form came from, or to a call, whichever came first.
 *
 * Nothing the person typed is kept here: only the GHL contact ID, the visit
 * and the time.
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Entry meta: this form lead is in the log already. */
const SEBO_CT_FORM_NOTED = 'sebo_ct_noted';

/**
 * A form entry in the shape of a GHL contact, so it is read the same way as a
 * call's webhook.
 */
function sebo_ct_form_payload( array $entry, string $contact_id ): array {
	$get   = static fn( string $key ): string => is_scalar( $entry[ 'sebo_' . $key ] ?? null ) ? (string) $entry[ 'sebo_' . $key ] : '';
	$visit = array(
		'url'         => '' !== $get( 'landing_page' ) ? $get( 'landing_page' ) : (string) ( $entry['source_url'] ?? '' ),
		'gaClientId'  => $get( 'ga_client_id' ),
		'utmSource'   => $get( 'utm_source' ),
		'utmMedium'   => $get( 'utm_medium' ),
		'utmCampaign' => $get( 'utm_campaign' ),
		'gclid'       => $get( 'gclid' ),
		'gbraid'      => $get( 'gbraid' ),
		'wbraid'      => $get( 'wbraid' ),
	);
	return array( 'contact_id' => $contact_id, 'contact' => array( 'lastAttributionSource' => $visit ) );
}

/**
 * Note a form lead once the GHL Connector has sent it. Runs while the visitor
 * waits for the form, so it only writes one log row.
 */
function sebo_ct_note_form( $feed, $entry, $form ): void {
	$blog_id = get_current_blog_id();
	$entry   = (array) $entry;
	$id      = (int) ( $entry['id'] ?? 0 );
	if ( ! $id || 'qualified' !== sebo_ct_count( sebo_ct_site_settings( $blog_id ) ) ) {
		return;
	}
	$contact_id = (string) gform_get_meta( $id, 'ghl_contact_id' );
	// No contact: GHL didn't take it (the connector says why on the entry).
	// Already noted: the form has two GHL feeds, or one was run again.
	if ( '' === $contact_id || gform_get_meta( $id, SEBO_CT_FORM_NOTED ) ) {
		return;
	}

	$lead         = sebo_ct_normalize_call( sebo_ct_form_payload( $entry, $contact_id ) );
	$lead['kind'] = 'form';
	$sent_at      = strtotime( (string) ( $entry['date_created'] ?? '' ) . ' UTC' );
	$lead['time'] = $sent_at ? (float) $sent_at : microtime( true );

	// The visit each property will credit, recorded now, as for a call.
	$sessions = array();
	if ( '' !== $lead['client_id'] ) {
		foreach ( sebo_ct_destinations_for( $blog_id ) as $dest ) {
			$sessions[ $dest['measurement_id'] ] = sebo_ct_find_session( $lead['client_id'], $dest['measurement_id'] );
		}
	}

	global $wpdb;
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		sebo_ct_log_table(),
		array(
			'created_at' => gmdate( 'Y-m-d H:i:s', (int) $lead['time'] ),
			'blog_id'    => $blog_id,
			'contact_id' => mb_substr( $contact_id, 0, 64 ),
			'client_id'  => $lead['client_id'],
			'status'     => 'form-held',
			'detail'     => (string) wp_json_encode(
				array(
					'source'       => $lead['source'],
					'landing_page' => $lead['landing_page'],
					'call'         => $lead,
					'sessions'     => $sessions,
				)
			),
		)
	);
	gform_update_meta( $id, SEBO_CT_FORM_NOTED, 1 );
}
add_action( 'gform_ghl-connector_post_process_feed', 'sebo_ct_note_form', 10, 3 );

/**
 * A US number as GHL stores a caller's, +18015551234, so someone who calls and
 * fills out the form is one contact, and counts once. Others are left alone.
 */
function sebo_ct_phone( string $value ): string {
	$digits = (string) preg_replace( '/\D+/', '', $value );
	return preg_match( '/^1?([2-9]\d{2}[2-9]\d{6})$/', $digits, $m ) && ! preg_match( '/[a-z]/i', $value ) ? '+1' . $m[1] : $value;
}

/** Phone fields, on their way to GHL. */
function sebo_ct_form_phone( $value, $form, $entry, $field_id ) {
	if ( ! is_string( $value ) || '' === $value || ! is_numeric( $field_id ) ) {
		return $value;
	}
	$field = GFAPI::get_field( $form, $field_id );
	return $field && 'phone' === $field->type ? sebo_ct_phone( $value ) : $value;
}
add_filter( 'gform_ghl-connector_field_value', 'sebo_ct_form_phone', 10, 4 );
