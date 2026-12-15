<?php
/**
 * Google Ads, sent directly (1.5.0).
 *
 * A call or qualified lead that counts is also reported to the Sebo Client
 * Hub, which adds it to one Google Ads conversion. The Hub holds the Google
 * sign-in, so no site does; this site holds only a key that can add to that
 * one conversion (Settings > Call Tracking > Google Ads).
 *
 * What is sent: the ad click's ID, the time, the value, and an ID of our own
 * that says nothing about the person. Never a name, number, email or GHL
 * contact ID, hashed or not: Google doesn't allow that for people in sensitive
 * situations, such as a bankruptcy firm's callers.
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Waits before each new try when the Hub can't be reached, in seconds: about two days in all. */
const SEBO_CT_ADS_RETRIES = array( 300, 1800, 7200, 21600, 43200, 86400 );

function sebo_ct_hub_url(): string {
	return defined( 'SEBO_CT_HUB_URL' ) ? rtrim( (string) SEBO_CT_HUB_URL, '/' ) : 'https://hub.sebomarketing.com';
}

/** A Hub key, or '' if it is not one. */
function sebo_ct_clean_ads_key( string $value ): string {
	$value = trim( $value );
	return preg_match( '/^sebo_ads_[A-Za-z0-9_-]{43}$/', $value ) ? $value : '';
}

/**
 * The ad click on a GHL contact: from the latest visit, else the first (Google
 * Ads credits a click for up to 90 days, whatever visits came after). gclid,
 * or gbraid/wbraid, which Google uses for some iPhone clicks. GHL has a gclid
 * field; the others are read from the landing page's address as well.
 *
 * @return array{type: string, id: string}|array{} Empty when no ad was clicked.
 */
function sebo_ct_ad_click( array $last, array $first ): array {
	foreach ( array( $last, $first ) as $visit ) {
		$query = array();
		if ( is_string( $visit['url'] ?? null ) ) {
			parse_str( (string) wp_parse_url( $visit['url'], PHP_URL_QUERY ), $query );
		}
		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $type ) {
			foreach ( array( $visit[ $type ] ?? '', $query[ $type ] ?? '' ) as $id ) {
				if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{4,512}$/', trim( $id ) ) ) {
					return array( 'type' => $type, 'id' => trim( $id ) );
				}
			}
		}
	}
	return array();
}

/** Whether this call or lead can go to Google Ads: the site has a key and an ad was clicked. */
function sebo_ct_ads_ready( array $site, array $call ): bool {
	return '' !== sebo_ct_clean_ads_key( (string) $site['ads_key'] ) && ! empty( $call['click']['id'] );
}

/**
 * The report for one conversion.
 *
 * @param string $kind 'phone' or 'web'.
 * @param string $what What makes it one conversion: the same text gives the same
 *                     ID, so a repeat delivery is never counted twice.
 */
function sebo_ct_ads_body( array $call, string $kind, string $what, float $time ): array {
	$body  = array(
		'id'         => hash_hmac( 'sha256', $what, wp_salt( 'auth' ) ),
		'kind'       => $kind,
		'click_type' => $call['click']['type'],
		'click_id'   => $call['click']['id'],
		'at'         => gmdate( 'Y-m-d\TH:i:s\Z', (int) $time ),
	);
	$value = $call['value'] ?? null;
	if ( null !== $value && $value >= 0 ) {
		$body['value_cents'] = (int) round( $value * 100 );
		$body['currency']    = $call['currency'] ?: 'USD';
	}
	return $body;
}

/**
 * Ask the Hub something with the site's key.
 *
 * @return array{http: int, body: array} http is 0 when it can't be reached.
 */
function sebo_ct_hub_request( string $key, ?array $body ): array {
	$args = array(
		'headers' => array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ),
		'timeout' => 10,
	);
	$url      = sebo_ct_hub_url() . '/api/ads-conversions';
	$response = null === $body ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args + array( 'body' => wp_json_encode( $body ) ) );
	if ( is_wp_error( $response ) ) {
		return array( 'http' => 0, 'body' => array( 'message' => $response->get_error_message() ) );
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	return array( 'http' => (int) wp_remote_retrieve_response_code( $response ), 'body' => is_array( $decoded ) ? $decoded : array() );
}

/**
 * Report one conversion.
 *
 * @param bool $validate The Hub checks it with Google and records nothing.
 * @return array{status: string, message?: string, report?: array} 'queued',
 *         'duplicate', 'valid', 'retry' (with the report, to try again) or 'error'.
 */
function sebo_ct_ads_send( string $key, array $body, bool $validate = false ): array {
	$answer  = sebo_ct_hub_request( $key, $validate ? $body + array( 'test' => true ) : $body );
	$status  = (string) ( $answer['body']['status'] ?? '' );
	$message = mb_substr( (string) ( $answer['body']['message'] ?? '' ), 0, 300 );
	if ( $answer['http'] >= 200 && $answer['http'] < 300 && in_array( $status, array( 'queued', 'duplicate', 'valid' ), true ) ) {
		return array( 'status' => $status );
	}
	$message = '' !== $message ? $message : 'HTTP ' . $answer['http'];
	// A key turned off is tried again too: it may be turned back on. Only a
	// report the Hub calls invalid never will be.
	if ( ! $validate && 400 !== $answer['http'] ) {
		return array( 'status' => 'retry', 'message' => $message, 'report' => $body );
	}
	return array( 'status' => 'error', 'message' => $message );
}

/** After a log row is written: try its report again later if the Hub couldn't take it. */
function sebo_ct_ads_schedule( int $row_id, int $blog_id, array $detail, int $attempt = 0 ): void {
	if ( 'retry' === ( $detail['ads']['status'] ?? '' ) && isset( SEBO_CT_ADS_RETRIES[ $attempt ] ) ) {
		wp_schedule_single_event( time() + SEBO_CT_ADS_RETRIES[ $attempt ], 'sebo_ct_ads_retry', array( $row_id, $blog_id, $attempt ) );
	}
}

/** One new try, from the report kept in the log row, whose result it updates. */
function sebo_ct_ads_retry( int $row_id, int $blog_id, int $attempt ): void {
	global $wpdb;
	$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . sebo_ct_log_table() . ' WHERE id = %d', $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$detail = $row ? json_decode( (string) $row['detail'], true ) : null;
	if ( ! is_array( $detail ) || 'retry' !== ( $detail['ads']['status'] ?? '' ) || empty( $detail['ads']['report'] ) ) {
		return;
	}
	$key           = sebo_ct_clean_ads_key( (string) sebo_ct_site_settings( $blog_id )['ads_key'] );
	$detail['ads'] = '' === $key
		? array( 'status' => 'error', 'message' => 'The Google Ads key was removed' )
		: sebo_ct_ads_send( $key, $detail['ads']['report'] );
	if ( 'retry' === $detail['ads']['status'] && ! isset( SEBO_CT_ADS_RETRIES[ $attempt + 1 ] ) ) {
		$detail['ads'] = array( 'status' => 'error', 'message' => $detail['ads']['message'] );
	}
	$wpdb->update( sebo_ct_log_table(), array( 'detail' => (string) wp_json_encode( $detail ) ), array( 'id' => $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	sebo_ct_ads_schedule( $row_id, $blog_id, $detail, $attempt + 1 );
}
add_action( 'sebo_ct_ads_retry', 'sebo_ct_ads_retry', 10, 3 );
