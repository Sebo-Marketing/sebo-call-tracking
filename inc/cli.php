<?php
/**
 * WP-CLI: wp sebo-call-tracking status | test
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sebo_CT_CLI {

	/**
	 * Show where this site's calls go and how many sessions are on record.
	 *
	 * ## EXAMPLES
	 *     wp sebo-call-tracking status
	 */
	public function status(): void {
		global $wpdb;
		$dests = sebo_ct_destinations();
		WP_CLI::log( 'Destinations: ' . ( $dests ? implode( ', ', array_map( static fn( $d ) => $d['measurement_id'] . ' (' . $d['scope'] . ')', $dests ) ) : 'none' ) );
		$site  = sebo_ct_site_settings();
		$count = sebo_ct_count( $site );
		$min   = sebo_ct_min_seconds( $site );
		WP_CLI::log( 'What counts: ' . array( 'every' => 'all calls', 'length' => 'calls over a certain length', 'first' => 'first-time callers', 'qualified' => 'qualified leads' )[ $count ] );
		if ( 'every' !== $count ) {
			WP_CLI::log( 'Other calls: ' . ( '1' === (string) $site['send_others'] ? 'sent for reporting' : 'only logged' ) );
		}
		WP_CLI::log( 'Minimum call length: ' . ( $min ? $min . ' seconds' : 'none' ) );
		$own = '1' === (string) sebo_ct_site_settings()['own_only'];
		WP_CLI::log( 'Only this site\'s visitors: ' . ( $own ? 'on (' . implode( ', ', sebo_ct_site_domains() ) . ')' : 'off' ) );
		WP_CLI::log( 'Google Ads: ' . ( '' === sebo_ct_clean_ads_key( (string) $site['ads_key'] ) ? 'not sent directly' : 'sent to ' . ( $site['ads_target'] ?: 'the conversion its key is for' ) ) );
		WP_CLI::log( 'Sessions on record: ' . (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . sebo_ct_sessions_table() ) ); // phpcs:ignore WordPress.DB
		WP_CLI::log( 'Calls logged: ' . (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . sebo_ct_log_table() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run a made-up call through the whole pipeline.
	 *
	 * By default it is checked against GA4's debug endpoint, which records
	 * nothing; with a Google Ads key, the Hub checks it with Google the same way. --send records a real event.
	 *
	 * ## OPTIONS
	 *
	 * [--landing=<url>]
	 * : Page the caller "last visited". Defaults to this site's home page.
	 *
	 * [--client-id=<id>]
	 * : GA client ID, as in the _ga cookie. Defaults to a made-up one.
	 *
	 * [--duration=<seconds>]
	 * : Call length, as GHL's call_duration item sends it.
	 *
	 * [--call-status=<status>]
	 * : Call status, as GHL's call_status item sends it (completed, no-answer…).
	 *
	 * [--send]
	 * : Record a real event in GA4 instead of only validating.
	 *
	 * ## EXAMPLES
	 *     wp sebo-call-tracking test
	 *     wp sebo-call-tracking test --duration=12 --call-status=completed
	 *     wp sebo-call-tracking test --landing=https://sixlakesutah.com/lodges/
	 */
	public function test( array $args, array $assoc ): void {
		$landing = (string) ( $assoc['landing'] ?? home_url( '/' ) );
		$cid     = (string) ( $assoc['client-id'] ?? 'GA1.1.' . wp_rand( 100000000, 999999999 ) . '.' . time() );
		$payload = array(
			'contact_id' => 'test-' . wp_generate_password( 8, false ),
			'contact'    => array(
				'lastAttributionSource' => array(
					'gaClientId'    => $cid,
					'url'           => $landing . ( false === strpos( $landing, '?' ) ? '?gclid=TEST' : '' ),
					'sessionSource' => 'Paid Search',
					'gclid'         => 'TEST',
				),
			),
			'customData' => array(
				'tracking_number' => 'Test Number Pool',
				'call_duration'   => (string) ( $assoc['duration'] ?? '' ),
				'call_status'     => (string) ( $assoc['call-status'] ?? '' ),
			),
		);

		// With "Only count calls from visitors to this site's domains" on, test
		// it the way the site's own webhook URL handles calls.
		$own_only = '1' === (string) sebo_ct_site_settings()['own_only'];
		$result   = sebo_ct_process_call( $payload, empty( $assoc['send'] ), $own_only ? get_current_blog_id() : null );
		WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		if ( in_array( $result['status'], array( 'sent' ), true ) ) {
			WP_CLI::success( empty( $assoc['send'] ) ? 'Valid: GA4 accepted the event (nothing recorded).' : 'Sent.' );
		} else {
			WP_CLI::warning( 'Status: ' . $result['status'] );
		}
	}

	/**
	 * Mark a contact as a qualified lead, as the GHL workflow would.
	 *
	 * Without --contact, a made-up form lead (no call on record) is used. By
	 * default it is checked against GA4's debug endpoint, which records
	 * nothing. --send records a real event.
	 *
	 * ## OPTIONS
	 *
	 * [--contact=<id>]
	 * : GHL contact ID of a call this site has logged.
	 *
	 * [--landing=<url>]
	 * : For a made-up lead: the page they "last visited".
	 *
	 * [--send]
	 * : Record a real event in GA4 instead of only validating.
	 *
	 * ## EXAMPLES
	 *     wp sebo-call-tracking qualify
	 *     wp sebo-call-tracking qualify --contact=AbC123xyz --send
	 */
	public function qualify( array $args, array $assoc ): void {
		$landing = (string) ( $assoc['landing'] ?? home_url( '/' ) );
		$payload = isset( $assoc['contact'] )
			? array( 'contact_id' => (string) $assoc['contact'] )
			: array(
				'contact_id' => 'test-' . wp_generate_password( 8, false ),
				'contact'    => array(
					'lastAttributionSource' => array(
						'gaClientId'    => 'GA1.1.' . wp_rand( 100000000, 999999999 ) . '.' . time(),
						'url'           => $landing,
						'sessionSource' => 'Paid Search',
					),
				),
			);
		$result = sebo_ct_process_qualified( $payload, empty( $assoc['send'] ), get_current_blog_id() );
		WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		if ( 'qualified' === $result['status'] ) {
			WP_CLI::success( empty( $assoc['send'] ) ? 'Valid: GA4 accepted the event (nothing recorded).' : 'Sent.' );
		} else {
			WP_CLI::warning( 'Status: ' . $result['status'] );
		}
	}
}
WP_CLI::add_command( 'sebo-call-tracking', 'Sebo_CT_CLI' );
