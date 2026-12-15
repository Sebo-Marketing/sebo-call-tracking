<?php
/**
 * Settings screens: Settings > Call Tracking on each site, and Network Admin >
 * Settings > Call Tracking on a multisite.
 *
 * @package SeboCallTracking
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SEBO_CT_PAGE = 'sebo-call-tracking';

/** Stands in for a saved API secret so the field shows dots; never the real value. */
const SEBO_CT_MASK = '__sebo_ct_saved__';

function sebo_ct_admin_menu(): void {
	add_options_page( 'Call Tracking', 'Call Tracking', 'manage_options', SEBO_CT_PAGE, 'sebo_ct_render_site_page' );
}
add_action( 'admin_menu', 'sebo_ct_admin_menu' );

function sebo_ct_network_menu(): void {
	add_submenu_page( 'settings.php', 'Call Tracking', 'Call Tracking', 'manage_network_options', SEBO_CT_PAGE, 'sebo_ct_render_network_page' );
}
add_action( 'network_admin_menu', 'sebo_ct_network_menu' );

add_action( 'admin_post_sebo_ct_save', 'sebo_ct_save_site' );
add_action( 'network_admin_edit_sebo_ct_save', 'sebo_ct_save_network' );

/**
 * Destination rows from the form, keeping a saved secret when its field still
 * shows the mask.
 */
function sebo_ct_posted_destinations( array $previous ): array {
	$old = array();
	foreach ( $previous as $row ) {
		$old[ (string) ( $row['measurement_id'] ?? '' ) ] = (string) ( $row['api_secret'] ?? '' );
	}

	$ids     = (array) wp_unslash( $_POST['sebo_ct_mid'] ?? array() ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
	$secrets = (array) wp_unslash( $_POST['sebo_ct_secret'] ?? array() ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
	$out     = array();
	foreach ( $ids as $i => $mid ) {
		$mid = sebo_ct_clean_measurement_id( sanitize_text_field( (string) $mid ) );
		if ( '' === $mid ) {
			continue;
		}
		$secret = trim( sanitize_text_field( (string) ( $secrets[ $i ] ?? '' ) ) );
		if ( SEBO_CT_MASK === $secret || '' === $secret ) {
			$secret = $old[ $mid ] ?? '';
		}
		$out[] = array(
			'measurement_id' => $mid,
			'api_secret'     => $secret,
		);
	}
	return $out;
}

function sebo_ct_save_site(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'sebo_ct_save' );

	$settings                 = sebo_ct_site_settings();
	$settings['destinations'] = sebo_ct_posted_destinations( $settings['destinations'] );
	$settings['hostnames']    = sanitize_textarea_field( wp_unslash( $_POST['sebo_ct_hostnames'] ?? '' ) );
	$settings['own_only']     = empty( $_POST['sebo_ct_own_only'] ) ? '' : '1';
	$settings['count']        = sebo_ct_count( array( 'count' => sanitize_key( wp_unslash( $_POST['sebo_ct_count'] ?? '' ) ) ) );
	$settings['send_others']  = empty( $_POST['sebo_ct_send_others'] ) ? '' : '1';
	unset( $settings['mode'] ); // Before 1.4.1.
	$settings['event_name']   = sebo_ct_event_name( sanitize_text_field( wp_unslash( $_POST['sebo_ct_event'] ?? '' ) ), 'phone_call' );
	$settings['qualified_event'] = sebo_ct_event_name( sanitize_text_field( wp_unslash( $_POST['sebo_ct_qualified_event'] ?? '' ) ), 'qualified_lead' );
	$min                      = sebo_ct_min_seconds( array( 'count' => 'length' === $settings['count'] ? 'length' : 'first', 'min_seconds' => sanitize_text_field( wp_unslash( $_POST['sebo_ct_min_seconds'] ?? '' ) ) ) );
	$settings['min_seconds']  = $min ? (string) $min : '';
	$value                    = sebo_ct_parse_value( wp_unslash( $_POST['sebo_ct_value'] ?? '' ) );
	$settings['call_value']   = null === $value ? '' : (string) $value;
	$settings['currency']     = sebo_ct_parse_currency( wp_unslash( $_POST['sebo_ct_currency'] ?? '' ) ) ?: 'USD';
	if ( ! empty( $_POST['sebo_ct_new_key'] ) ) {
		$settings['secret'] = '';
	}
	update_option( SEBO_CT_OPTION, $settings );

	wp_safe_redirect( add_query_arg( array( 'page' => SEBO_CT_PAGE, 'updated' => 1 ), admin_url( 'options-general.php' ) ) );
	exit;
}

function sebo_ct_save_network(): void {
	if ( ! current_user_can( 'manage_network_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'sebo_ct_save' );

	$settings                 = sebo_ct_network_settings();
	$settings['destinations'] = sebo_ct_posted_destinations( $settings['destinations'] );
	// Checkboxes list the sites that USE the network properties; the rest are stored as skipped.
	$use_ids = array_map( 'intval', (array) wp_unslash( $_POST['sebo_ct_use_network'] ?? array() ) );
	$skip    = array();
	foreach ( get_sites( array( 'number' => 500, 'fields' => 'ids' ) ) as $id ) {
		if ( ! in_array( (int) $id, $use_ids, true ) ) {
			$skip[] = (int) $id;
		}
	}
	$settings['skip_network'] = $skip;
	if ( ! empty( $_POST['sebo_ct_new_key'] ) ) {
		$settings['secret'] = '';
	}
	update_site_option( SEBO_CT_OPTION, $settings );

	wp_safe_redirect( add_query_arg( array( 'page' => SEBO_CT_PAGE, 'updated' => 1 ), network_admin_url( 'settings.php' ) ) );
	exit;
}

/**
 * The GA4 property rows: each saved one, then one empty row (or just the empty
 * row when nothing is saved). "Add another property" adds rows as needed.
 */
function sebo_ct_render_destinations( array $rows, string $empty_hint ): void {
	$rows[] = array();
	echo '<table class="widefat striped sebo-ct-dests" style="max-width:760px"><thead><tr><th>Measurement ID</th><th>Measurement Protocol API secret</th></tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$mid   = (string) ( $row['measurement_id'] ?? '' );
		$saved = '' !== (string) ( $row['api_secret'] ?? '' );
		printf(
			'<tr><td><input type="text" name="sebo_ct_mid[]" value="%s" placeholder="G-XXXXXXXXXX" class="regular-text" style="width:100%%"></td>
			<td><input type="password" name="sebo_ct_secret[]" value="%s" autocomplete="new-password" class="regular-text" style="width:100%%"></td></tr>',
			esc_attr( $mid ),
			$saved ? esc_attr( SEBO_CT_MASK ) : ''
		);
	}
	echo '</tbody></table>';
	echo '<p><button type="button" class="button sebo-ct-add">Add another property</button></p>';
	echo '<p class="description">' . esc_html( $empty_hint ) . ' API secret: GA4 Admin &gt; Data streams &gt; your web stream &gt; Measurement Protocol API secrets &gt; Create. A saved secret shows as dots; leave it to keep it. Clear the Measurement ID to remove a row.</p>';
	?>
	<script>
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.classList.contains( 'sebo-ct-add' ) ) { return; }
		var body = e.target.closest( 'form' ).querySelector( '.sebo-ct-dests tbody' );
		var row = body.lastElementChild.cloneNode( true );
		row.querySelectorAll( 'input' ).forEach( function ( input ) { input.value = ''; } );
		body.appendChild( row );
		row.querySelector( 'input' ).focus();
	} );
	</script>
	<?php
}

function sebo_ct_site_label( int $blog_id ): string {
	if ( ! $blog_id ) {
		return '(no site matched)';
	}
	$details = get_blog_details( $blog_id );
	return $details ? (string) $details->blogname : (string) $blog_id;
}

/** Recent calls, newest first. */
function sebo_ct_render_log( ?int $blog_id ): void {
	global $wpdb;
	$table = sebo_ct_log_table();
	$rows  = null === $blog_id
		? $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC LIMIT 30", ARRAY_A ) // phpcs:ignore WordPress.DB
		: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE blog_id = %d ORDER BY id DESC LIMIT 30", $blog_id ), ARRAY_A ); // phpcs:ignore WordPress.DB

	echo '<h2>Recent calls and qualified leads</h2>';
	if ( ! $rows ) {
		echo '<p>Nothing received yet.</p>';
		return;
	}

	$labels = array(
		'sent'           => 'Sent to GA4',
		'error'          => 'GA4 error',
		'no-visit'       => 'No website visit on record (not sent)',
		'no-destination' => 'No GA4 property set up for this site',
		'duplicate'      => 'Duplicate delivery (ignored)',
		'other-site'     => 'Visitor of another site (not sent)',
		'held'           => 'Call held until it qualifies',
		'not-counted'    => 'Not counted, not sent',
		'qualified'      => 'Qualified lead sent to GA4',
		'qualified-off'  => 'Qualified lead received, but this site doesn\'t count qualified leads (not sent)',
		'qualified-repeat' => 'Qualified lead already sent for this contact (ignored)',
		'no-contact'     => 'Qualified lead with no GHL contact ID (not sent)',
		'no-site'        => 'Qualified lead matched no site (not sent)',
	);

	echo '<table class="widefat striped"><thead><tr><th>When</th>' . ( null === $blog_id ? '<th>Site</th>' : '' ) . '<th>Result</th><th>Call</th><th>Source</th><th>Session matched</th><th>GHL contact</th></tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$detail  = json_decode( (string) $row['detail'], true ) ?: array();
		$status  = (string) $row['status'];
		$test    = 0 === strpos( $status, 'test-' );
		$base    = $test ? substr( $status, 5 ) : $status;
		$label   = $labels[ $base ] ?? $base;
		if ( ! empty( $detail['why'] ) ) {
			$label .= ( 'not-counted' === $base ? '' : ' as ' . ( $detail['event'] ?? '' ) ) . ( 'repeat' === $detail['why'] ? ' (has called before, or was already a contact)' : ' (missed or too short)' );
		}
		$label .= $test ? ' — test, not recorded' : '';
		if ( 'qualified' === $base ) {
			$label .= ' (' . ( $detail['lead_type'] ?? '' ) . ( empty( $detail['late'] ) ? '' : ', over 72 hours after the call: sent undated' ) . ')';
		}
		$length = isset( $detail['seconds'] ) ? sprintf( '%d:%02d', intdiv( (int) $detail['seconds'], 60 ), (int) $detail['seconds'] % 60 ) : '';
		$about  = trim( $length . ' ' . str_replace( '_', ' ', (string) ( $detail['call_status'] ?? '' ) ) );
		$matched = array();
		foreach ( (array) ( $detail['results'] ?? array() ) as $r ) {
			$matched[] = $r['measurement_id'] . ': ' . ( $r['session'] ? 'yes' : 'no' ) . ( empty( $r['messages'] ) ? '' : ' (' . implode( '; ', $r['messages'] ) . ')' );
		}
		printf(
			'<tr><td>%s</td>%s<td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td></tr>',
			esc_html( get_date_from_gmt( $row['created_at'], 'M j, g:i a' ) ),
			null === $blog_id ? '<td>' . esc_html( sebo_ct_site_label( (int) $row['blog_id'] ) ) . '</td>' : '',
			esc_html( $label ),
			esc_html( $about ),
			esc_html( (string) ( $detail['source'] ?? '' ) ),
			esc_html( implode( ', ', $matched ) ),
			esc_html( (string) $row['contact_id'] )
		);
	}
	echo '</tbody></table>';
}

/**
 * Setup steps, shown on whichever page holds the webhook URL. On a site's page
 * the steps follow the choice of what counts (data-ct-for; see the script in
 * sebo_ct_render_site_page()).
 */
function sebo_ct_render_setup( string $scope ): void {
	$site = 'site' === $scope;
	?>
	<h2>Setup</h2>
	<ol>
		<li><strong>GoHighLevel, calls:</strong> Automation &gt; Workflows &gt; new workflow. Trigger <em>Call Details</em>, Call Direction is Incoming (add a filter for the number pool if this location has others). Action <em>Webhook</em>, method POST, URL:
			<p><input type="text" readonly value="<?php echo esc_attr( sebo_ct_webhook_url( $scope ) ); ?>" class="large-text code" onclick="this.select()" aria-label="Webhook URL for calls"></p>
			<?php if ( ! $site ) : ?>
			One workflow for several sites of the same business: each call goes to the site whose domain the caller last visited. If the workflow is for one site's number pool, add a Custom Data item <code>site</code> with that site's path (for example <code>six-lakes</code>), or use the site's own URL from its Settings &gt; Call Tracking instead.
			<?php else : ?>
			Calls posted to this URL always belong to this site.
			<?php endif; ?>
			The URL contains a key; keep it out of screenshots.
			<p>In the same Webhook action, under <em>Custom Data</em>, add these. Pick each value from the merge-field menu's <em>Phone Call</em> group:</p>
			<table class="widefat striped" style="max-width:640px;margin:8px 0">
				<thead><tr><th>Key</th><th>Value</th><th>Used for</th></tr></thead>
				<tbody>
					<tr><td><code>call_duration</code></td><td>Phone Call Duration</td><td>Call length<?php echo $site ? '<span data-ct-for="length first">, and the minimum length (<strong>required</strong> for it to work)</span>' : ', and a site\'s minimum length'; ?></td></tr>
					<tr><td><code>call_status</code></td><td>Phone Call Status</td><td>Answered, missed or voicemail</td></tr>
					<tr><td><code>call_start_time</code></td><td>Phone Call Start Time</td><td>Telling a quick call back from a duplicate delivery</td></tr>
					<tr><td><code>tracking_number</code></td><td>The pool's name, or Phone Call To</td><td>Tracking number in GA4</td></tr>
				</tbody>
			</table>
			<p>A workflow <em>test run</em> sends the call fields blank; only a real call fills them in. Leave the caller's own number out: the plugin doesn't use it, and Google doesn't allow personal details in GA4.</p></li>
		<?php if ( $site ) : ?>
		<li data-ct-for="qualified"><strong>GoHighLevel, qualified leads:</strong> a second workflow. Trigger <em>Contact Tag</em>, Tag Added is <code>qualified-lead</code> (the tag your team, or the lead labeler, adds to a lead that qualifies). Action <em>Webhook</em>, method POST, URL:
			<p><input type="text" readonly value="<?php echo esc_attr( sebo_ct_webhook_url( 'site', 'qualified' ) ); ?>" class="large-text code" onclick="this.select()" aria-label="Webhook URL for qualified leads"></p>
			Add the tag within 3 days of the call, so the lead is credited to the visit the call came from (GA4 accepts nothing older). A contact with no call on record, such as a form lead, is sent from their latest visit as <code>lead_type</code> <code>form</code>. Each contact is sent once. Optional Custom Data items: <code>value</code>, <code>currency</code>, <code>lead_type</code>.</li>
		<?php endif; ?>
		<li><strong>GA4</strong>, in each property that receives calls. Make these changes yourself (about 5 minutes), or ask Claude to make them for you with the Sebo Google MCP (the &ldquo;Sebo Google Ads, GA4 and Tag Manager&rdquo; connector):
			<ul style="list-style:disc;margin:8px 0 0 20px">
				<?php if ( $site ) : ?>
				<li data-ct-for="every length first">Admin &gt; Key events &gt; New key event: <code>phone_call</code>. It can be created before the first call arrives.</li>
				<li data-ct-for="qualified">Admin &gt; Key events &gt; New key event: <code>qualified_lead</code>. It can be created before the first lead arrives.</li>
				<?php else : ?>
				<li>Admin &gt; Key events &gt; New key event: <code>phone_call</code>, and <code>qualified_lead</code> if any site counts qualified leads. They can be created before the first one arrives.</li>
				<?php endif; ?>
				<li>Admin &gt; Custom definitions &gt; Create custom dimension, scope <strong>Event</strong>, one for each row:</li>
			</ul>
			<table class="widefat striped" style="max-width:480px;margin:8px 0 0 20px">
				<thead><tr><th>Dimension name</th><th>Event parameter</th></tr></thead>
				<tbody>
					<tr><td>Call source</td><td><code>call_source</code></td></tr>
					<tr><td>Call medium</td><td><code>call_medium</code></td></tr>
					<tr><td>Call campaign</td><td><code>call_campaign</code></td></tr>
					<tr><td>Call landing page</td><td><code>call_landing_page</code></td></tr>
					<tr><td>Tracking number</td><td><code>tracking_number</code></td></tr>
					<tr><td>Call length</td><td><code>call_length</code></td></tr>
					<tr><td>Call status</td><td><code>call_status</code></td></tr>
					<tr<?php echo $site ? ' data-ct-for="qualified"' : ''; ?>><td>Lead type</td><td><code>lead_type</code></td></tr>
				</tbody>
			</table>
		</li>
		<li><strong>Google Ads:</strong> Goals &gt; Conversions &gt; New conversion action &gt; Import &gt; Google Analytics 4 properties &gt; Web &gt;
			<?php if ( $site ) : ?>
			<span data-ct-for="every length first"><code>phone_call</code>.</span><span data-ct-for="qualified"><code>qualified_lead</code>, as a primary action. If <code>phone_call</code> is imported too, make it secondary, so bidding optimizes for leads that qualify.</span>
			<?php else : ?>
			<code>phone_call</code>, or <code>qualified_lead</code> for a site that counts qualified leads.
			<?php endif; ?>
			The GA4 property must be linked to the Ads account.</li>
	</ol>
	<?php
}

function sebo_ct_render_site_page(): void {
	$settings = sebo_ct_site_settings();
	$network  = sebo_ct_uses_network_destinations() ? sebo_ct_network_settings()['destinations'] : array();
	?>
	<div class="wrap sebo-ct">
		<h1>Call Tracking</h1>
		<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
		<?php endif; ?>
		<p>Sends GoHighLevel number-pool calls to GA4 as a <code>phone_call</code> event, or only the leads that qualify as <code>qualified_lead</code>, attached to the caller's website session.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sebo_ct_save">
			<?php wp_nonce_field( 'sebo_ct_save' ); ?>

			<h2>GA4 properties for this site</h2>
			<?php sebo_ct_render_destinations( $settings['destinations'], 'Usually one: this site\'s own GA4 property.' ); ?>
			<?php if ( is_multisite() ) : ?>
				<?php
				$network_link = current_user_can( 'manage_network_options' )
					? ' <a href="' . esc_url( add_query_arg( 'page', SEBO_CT_PAGE, network_admin_url( 'settings.php' ) ) . '#sebo-ct-sites' ) . '">Change in Network Settings</a>'
					: ' Only a network administrator can change this.';
				?>
				<?php if ( ! sebo_ct_uses_network_destinations() ) : ?>
					<p><strong>This site's calls are not sent to the network's properties.</strong><?php echo $network_link; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above. ?></p>
				<?php elseif ( $network ) : ?>
					<p>Every call is also sent to the network's properties: <strong><?php echo esc_html( implode( ', ', wp_list_pluck( $network, 'measurement_id' ) ) ); ?></strong>.<?php echo $network_link; // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php
			$count    = sebo_ct_count( $settings );
			$event    = sebo_ct_event_name( $settings['event_name'], 'phone_call' );
			$choices  = array(
				'every'     => array( 'All calls', 'Every call counts as it comes in.' ),
				'length'    => array( 'Calls over a certain length', 'Answered calls that last at least the minimum.' ),
				'first'     => array( 'First-time callers', 'Each person counts once, on their first answered call.' ),
				'qualified' => array( 'Qualified leads', 'Leads tagged as qualified in GoHighLevel, from calls and forms.' ),
			);
			// Opened when something in it has been changed.
			$advanced = '' !== trim( (string) $settings['hostnames'] ) || '1' === (string) $settings['own_only']
				|| 'phone_call' !== $settings['event_name'] || 'qualified_lead' !== $settings['qualified_event'];
			?>
			<style>
				.sebo-ct [hidden] { display: none !important; }
				.sebo-ct-choices { max-width: 760px; margin: 0 0 8px; }
				.sebo-ct-choices label { display: grid; grid-template-columns: auto 1fr; column-gap: 8px; padding: 12px 14px; margin: 0 0 8px; background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; }
				.sebo-ct-choices label:has(:checked) { border-color: #2271b1; box-shadow: 0 0 0 1px #2271b1; }
				.sebo-ct-choices input { grid-row: span 2; margin-top: 2px; }
				.sebo-ct-choices .description { margin: 2px 0 0; }
				.sebo-ct-advanced > summary { cursor: pointer; font-weight: 600; padding: 8px 0; }
			</style>

			<h2 id="sebo-ct-count">Which calls should count as conversions?</h2>
			<fieldset class="sebo-ct-choices" aria-labelledby="sebo-ct-count">
				<?php foreach ( $choices as $key => $choice ) : ?>
					<label><input type="radio" name="sebo_ct_count" value="<?php echo esc_attr( $key ); ?>" <?php checked( $count, $key ); ?>>
						<strong><?php echo esc_html( $choice[0] ); ?></strong>
						<span class="description"><?php echo esc_html( $choice[1] ); ?></span></label>
				<?php endforeach; ?>
			</fieldset>

			<table class="form-table" role="presentation">
				<tr data-ct-for="length first">
					<th scope="row"><label for="sebo_ct_min_seconds">Minimum call length</label></th>
					<td><input type="number" id="sebo_ct_min_seconds" name="sebo_ct_min_seconds" value="<?php echo esc_attr( (string) $settings['min_seconds'] ); ?>" class="small-text" min="0" max="3600" step="1"> seconds
						<p class="description" data-ct-for="length">Left blank, it's <?php echo esc_html( (string) SEBO_CT_DEFAULT_MIN ); ?>. Missed calls and voicemails never count.</p>
						<p class="description" data-ct-for="first">Optional. Missed calls and voicemails never count, so if someone's first call is missed or too short, their next good one counts instead. Someone already in GoHighLevel before this site started recording calls isn't a first-time caller.</p>
						<p class="description">Needs the call length and status from GoHighLevel (Setup, below). A call that arrives without them counts.</p></td>
				</tr>
				<tr data-ct-for="length first qualified">
					<th scope="row">Other calls</th>
					<td><label><input type="checkbox" name="sebo_ct_send_others" value="1" <?php checked( '1', (string) $settings['send_others'] ); ?>> Also send the calls that don't count to GA4, for reporting</label>
						<p class="description" data-ct-for="length">Sent as <code><?php echo esc_html( sebo_ct_other_event_name( $event, 'short' ) ); ?></code>, with no value, so they don't count as conversions.</p>
						<p class="description" data-ct-for="first">Sent as <code><?php echo esc_html( sebo_ct_other_event_name( $event, 'repeat' ) ); ?></code> or <code><?php echo esc_html( sebo_ct_other_event_name( $event, 'short' ) ); ?></code>, with no value, so they don't count as conversions.</p>
						<p class="description" data-ct-for="qualified">Every call is sent as <code><?php echo esc_html( $event ); ?></code> as it comes in, with no value. If <code><?php echo esc_html( $event ); ?></code> is a key event in GA4 or imported into Google Ads, it still counts there: make it a secondary action in Google Ads. When this is off, each call is held until its lead qualifies.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sebo_ct_value">Conversion value</label></th>
					<td><input type="text" id="sebo_ct_value" name="sebo_ct_value" value="<?php echo esc_attr( $settings['call_value'] ); ?>" class="small-text" placeholder="0">
						<input type="text" id="sebo_ct_currency" name="sebo_ct_currency" value="<?php echo esc_attr( $settings['currency'] ); ?>" class="small-text" maxlength="3" aria-label="Currency">
						<p class="description">What each <span data-ct-for="every length first">call</span><span data-ct-for="qualified">qualified lead</span> that counts is worth. GA4 records it, and Google Ads can import it. Leave blank for no value. A GoHighLevel workflow can set it per lead with Custom Data items <code>value</code> and <code>currency</code>.</p></td>
				</tr>
			</table>

			<details class="sebo-ct-advanced"<?php echo $advanced ? ' open' : ''; ?>>
			<summary>Advanced: event names, shared number pools, other domains, webhook key</summary>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Event names</th>
					<td><p><input type="text" id="sebo_ct_event" name="sebo_ct_event" value="<?php echo esc_attr( $settings['event_name'] ); ?>" class="regular-text"> <label for="sebo_ct_event">a call</label></p>
						<p data-ct-for="qualified"><input type="text" id="sebo_ct_qualified_event" name="sebo_ct_qualified_event" value="<?php echo esc_attr( $settings['qualified_event'] ); ?>" class="regular-text"> <label for="sebo_ct_qualified_event">a qualified lead</label></p></td>
				</tr>
				<tr>
					<th scope="row">Shared number pool</th>
					<td><label><input type="checkbox" id="sebo_ct_own_only" name="sebo_ct_own_only" value="1" <?php checked( '1', (string) $settings['own_only'] ); ?>> Only count calls from visitors to this site's domains</label>
						<p class="description">Turn on when this site's number pool is shared with another website and the GoHighLevel workflow posts every call to both sites. Each site then keeps only callers whose last visited page was on one of its domains (below), so every call is counted once, by the right site. Others are logged as "Visitor of another site" and not sent. Leave off when the pool belongs to this site alone.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sebo_ct_hostnames">Other domains</label></th>
					<td><textarea id="sebo_ct_hostnames" name="sebo_ct_hostnames" rows="3" class="large-text code" placeholder="landing.example.com"><?php echo esc_textarea( $settings['hostnames'] ); ?></textarea>
						<p class="description">This site's own address (<code><?php echo esc_html( implode( ', ', sebo_ct_site_domains() ) ); ?></code>) is always included; <code>www.</code> is ignored. List any other domains whose visitors belong to this site, one per line: landing pages or funnels hosted elsewhere, or an old domain. Subdomains count only when listed.<?php echo is_multisite() ? ' On this network, calls sent to the network webhook are also routed by these domains.' : ''; ?></p></td>
				</tr>
				<tr>
					<th scope="row">Webhook key</th>
					<td><label><input type="checkbox" name="sebo_ct_new_key" value="1"> Generate a new key for this site (its GoHighLevel workflows' URLs must then be updated)</label></td>
				</tr>
			</table>
			</details>
			<?php submit_button(); ?>
		</form>

		<?php
		sebo_ct_render_setup( 'site' );
		if ( is_multisite() && current_user_can( 'manage_network_options' ) ) {
			echo '<p>Several sites of one business can share one workflow instead: <a href="' . esc_url( network_admin_url( 'settings.php?page=' . SEBO_CT_PAGE ) ) . '">Network Admin &gt; Settings &gt; Call Tracking</a>.</p>';
		}
		sebo_ct_render_log( get_current_blog_id() );
		?>
		<script>
		( function () {
			var page = document.querySelector( '.sebo-ct' );
			function show() {
				var picked = page.querySelector( 'input[name="sebo_ct_count"]:checked' );
				page.querySelectorAll( '[data-ct-for]' ).forEach( function ( el ) {
					el.hidden = picked ? el.dataset.ctFor.split( ' ' ).indexOf( picked.value ) < 0 : false;
				} );
			}
			page.addEventListener( 'change', function ( e ) {
				if ( 'sebo_ct_count' === e.target.name ) { show(); }
			} );
			show();
		}() );
		</script>
	</div>
	<?php
}

function sebo_ct_render_network_page(): void {
	$settings = sebo_ct_network_settings();
	?>
	<div class="wrap">
		<h1>Call Tracking</h1>
		<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p>Network settings saved.</p></div>
		<?php endif; ?>
		<p>Every site has its own webhook URL (on its <em>Settings &gt; Call Tracking</em>), which is the right choice when sites belong to different clients. The network URL below is for one GoHighLevel workflow covering several sites of the same business: each call goes to the site whose domain the caller last visited.</p>
		<p><strong>The properties below receive the calls of every site ticked under them</strong>, whichever URL the calls arrive at.</p>

		<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=sebo_ct_save' ) ); ?>">
			<?php wp_nonce_field( 'sebo_ct_save' ); ?>
			<h2>GA4 properties that receive every site's calls</h2>
			<?php sebo_ct_render_destinations( $settings['destinations'], 'For example a roll-up property. Each site\'s own property is set on that site.' ); ?>
			<h2 id="sebo-ct-sites">Sites that send calls to these properties</h2>
			<p>On by default for every site, including new ones. Untick a site that belongs to a different client, so its calls go only to its own properties.</p>
			<?php $skipped = sebo_ct_network_skipped_sites(); ?>
			<fieldset>
				<?php foreach ( get_sites( array( 'number' => 500 ) ) as $site ) : ?>
					<?php
					$sid      = (int) $site->blog_id;
					$by_code  = ! in_array( $sid, $skipped, true ) && ! sebo_ct_uses_network_destinations( $sid );
					$address  = $site->domain . untrailingslashit( $site->path );
					?>
					<label style="display:block;margin:0 0 6px">
						<input type="checkbox" name="sebo_ct_use_network[]" value="<?php echo esc_attr( (string) $sid ); ?>" <?php checked( ! in_array( $sid, $skipped, true ) ); ?>>
						<?php echo esc_html( sebo_ct_site_label( $sid ) ); ?> <span class="description">(<?php echo esc_html( $address ); ?>)</span>
						<?php if ( $by_code ) : ?><em>&mdash; switched off in code (<code>sebo_ct_use_network_destinations</code>)</em><?php endif; ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Webhook key</th>
					<td><label><input type="checkbox" name="sebo_ct_new_key" value="1"> Generate a new network key (workflows using the network URL must then be updated)</label></td>
				</tr>
			</table>
			<?php submit_button( 'Save network settings' ); ?>
		</form>

		<?php
		sebo_ct_render_setup( 'network' );
		sebo_ct_render_log( null );
		?>
	</div>
	<?php
}
