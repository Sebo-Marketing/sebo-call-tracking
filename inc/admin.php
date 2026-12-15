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
	$mode                     = sanitize_key( wp_unslash( $_POST['sebo_ct_mode'] ?? 'every' ) );
	$settings['mode']         = in_array( $mode, array( 'every', 'qualified', 'both' ), true ) ? $mode : 'every';
	$settings['event_name']   = sebo_ct_event_name( sanitize_text_field( wp_unslash( $_POST['sebo_ct_event'] ?? '' ) ), 'phone_call' );
	$settings['qualified_event'] = sebo_ct_event_name( sanitize_text_field( wp_unslash( $_POST['sebo_ct_qualified_event'] ?? '' ) ), 'qualified_lead' );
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
		'qualified'      => 'Qualified lead sent to GA4',
		'qualified-off'  => 'Qualified lead received, but this site sends every call (not sent)',
		'qualified-repeat' => 'Qualified lead already sent for this contact (ignored)',
		'no-contact'     => 'Qualified lead with no GHL contact ID (not sent)',
		'no-site'        => 'Qualified lead matched no site (not sent)',
	);

	echo '<table class="widefat striped"><thead><tr><th>When</th>' . ( null === $blog_id ? '<th>Site</th>' : '' ) . '<th>Result</th><th>Source</th><th>Session matched</th><th>GHL contact</th></tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$detail  = json_decode( (string) $row['detail'], true ) ?: array();
		$status  = (string) $row['status'];
		$test    = 0 === strpos( $status, 'test-' );
		$base    = $test ? substr( $status, 5 ) : $status;
		$label   = ( $labels[ $base ] ?? $base ) . ( $test ? ' — test, not recorded' : '' );
		if ( 'qualified' === $base ) {
			$label .= ' (' . ( $detail['lead_type'] ?? '' ) . ( empty( $detail['late'] ) ? '' : ', over 72 hours after the call: sent undated' ) . ')';
		}
		$matched = array();
		foreach ( (array) ( $detail['results'] ?? array() ) as $r ) {
			$matched[] = $r['measurement_id'] . ': ' . ( $r['session'] ? 'yes' : 'no' ) . ( empty( $r['messages'] ) ? '' : ' (' . implode( '; ', $r['messages'] ) . ')' );
		}
		printf(
			'<tr><td>%s</td>%s<td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td></tr>',
			esc_html( get_date_from_gmt( $row['created_at'], 'M j, g:i a' ) ),
			null === $blog_id ? '<td>' . esc_html( sebo_ct_site_label( (int) $row['blog_id'] ) ) . '</td>' : '',
			esc_html( $label ),
			esc_html( (string) ( $detail['source'] ?? '' ) ),
			esc_html( implode( ', ', $matched ) ),
			esc_html( (string) $row['contact_id'] )
		);
	}
	echo '</tbody></table>';
}

/** Setup steps, shown on whichever page holds the webhook URL. */
function sebo_ct_render_setup( string $scope ): void {
	?>
	<h2>Setup</h2>
	<ol>
		<?php if ( '' !== $scope ) : ?>
		<li><strong>GoHighLevel:</strong> Automation &gt; Workflows &gt; new workflow. Trigger <em>Call Details</em>, Call Direction is Incoming (add a filter for the number pool if this location has others). Action <em>Webhook</em>, method POST, URL:
			<p><input type="text" readonly value="<?php echo esc_attr( sebo_ct_webhook_url( $scope ) ); ?>" class="large-text code" onclick="this.select()"></p>
			<?php if ( 'network' === $scope ) : ?>
			One workflow for several sites of the same business: each call goes to the site whose domain the caller last visited. If the workflow is for one site's number pool, add a Custom Data item <code>site</code> with that site's path (for example <code>six-lakes</code>), or use the site's own URL from its Settings &gt; Call Tracking instead.
			<?php else : ?>
			Calls posted to this URL always belong to this site.
			<?php endif; ?>
			Optional Custom Data item <code>tracking_number</code> (for example the pool's name) is passed to GA4. The URL contains a key; keep it out of screenshots.</li>
			<?php if ( 'site' === $scope && 'every' !== sebo_ct_mode() ) : ?>
			<li><strong>GoHighLevel, qualified leads:</strong> a second workflow. Trigger <em>Contact Tag</em>, Tag Added is <code>qualified-lead</code> (the tag your team, or the lead labeler, adds to a lead that qualifies). Action <em>Webhook</em>, method POST, URL:
				<p><input type="text" readonly value="<?php echo esc_attr( sebo_ct_webhook_url( 'site', 'qualified' ) ); ?>" class="large-text code" onclick="this.select()"></p>
				A caller is sent dated back to the call, in the visit the call came from, as long as the tag is added within 3 days of the call (GA4 accepts nothing older). A contact with no call on record, such as a form lead, is sent from their latest visit as <code>lead_type</code> <code>form</code>. Each contact is sent once. Optional Custom Data items: <code>value</code>, <code>currency</code>, <code>lead_type</code>.</li>
			<?php endif; ?>
		<?php endif; ?>
		<li><strong>GA4</strong>, in each property that receives calls (about 5 minutes):
			<ul style="list-style:disc;margin:8px 0 0 20px">
				<li>Admin &gt; Key events &gt; New key event: <code>phone_call</code>, and <code>qualified_lead</code> for a site that sends qualified leads. They can be created before the first one arrives.</li>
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
					<tr><td>Lead type</td><td><code>lead_type</code></td></tr>
				</tbody>
			</table>
		</li>
		<li><strong>Google Ads:</strong> Goals &gt; Conversions &gt; New conversion action &gt; Import &gt; Google Analytics 4 properties &gt; Web &gt; <code>phone_call</code> (or <code>qualified_lead</code>). The GA4 property must be linked to the Ads account. When a site sends both, make <code>qualified_lead</code> the primary action and <code>phone_call</code> secondary, so bidding optimizes for leads that qualify.</li>
	</ol>
	<?php
}

function sebo_ct_render_site_page(): void {
	$settings = sebo_ct_site_settings();
	$network  = sebo_ct_uses_network_destinations() ? sebo_ct_network_settings()['destinations'] : array();
	?>
	<div class="wrap">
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

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Send to GA4</th>
					<td><fieldset>
						<?php
						$modes = array(
							'every'     => '<strong>Every call</strong>, as it comes in',
							'qualified' => '<strong>Only qualified leads</strong>: each call is held, and sent when GoHighLevel marks the contact as qualified',
							'both'      => '<strong>Both</strong>: every call as it comes in, and qualified leads when they are marked',
						);
						foreach ( $modes as $key => $text ) :
							?>
							<label style="display:block;margin:0 0 6px"><input type="radio" name="sebo_ct_mode" value="<?php echo esc_attr( $key ); ?>" <?php checked( sebo_ct_mode(), $key ); ?>> <?php echo wp_kses( $text, array( 'strong' => array() ) ); ?></label>
						<?php endforeach; ?>
						<p class="description">For clients billed per qualified lead, so GA4 and Google Ads count the leads that are billed. Qualified leads need a second GoHighLevel workflow (Setup, below).</p>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><label for="sebo_ct_event">Event names</label></th>
					<td><input type="text" id="sebo_ct_event" name="sebo_ct_event" value="<?php echo esc_attr( $settings['event_name'] ); ?>" class="regular-text" aria-label="Event for every call"> every call<br>
						<input type="text" id="sebo_ct_qualified_event" name="sebo_ct_qualified_event" value="<?php echo esc_attr( $settings['qualified_event'] ); ?>" class="regular-text" aria-label="Event for a qualified lead"> qualified lead</td>
				</tr>
				<tr>
					<th scope="row"><label for="sebo_ct_value">Call value</label></th>
					<td><input type="text" id="sebo_ct_value" name="sebo_ct_value" value="<?php echo esc_attr( $settings['call_value'] ); ?>" class="small-text" placeholder="0">
						<input type="text" id="sebo_ct_currency" name="sebo_ct_currency" value="<?php echo esc_attr( $settings['currency'] ); ?>" class="small-text" maxlength="3" aria-label="Currency">
						<p class="description">Sent with the event that counts (every call, or with qualified leads on, only qualified leads) as GA4's <code>value</code> and <code>currency</code>, so the key event (and a Google Ads import set to use the value from Google Analytics) carries it. Leave blank for no value. A GHL workflow can override it per lead with Custom Data items <code>value</code> and <code>currency</code>.</p></td>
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
					<td><label><input type="checkbox" name="sebo_ct_new_key" value="1"> Generate a new key for this site (its GHL workflow's URL must then be updated)</label></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<?php
		sebo_ct_render_setup( 'site' );
		if ( is_multisite() && current_user_can( 'manage_network_options' ) ) {
			echo '<p>Several sites of one business can share one workflow instead: <a href="' . esc_url( network_admin_url( 'settings.php?page=' . SEBO_CT_PAGE ) ) . '">Network Admin &gt; Settings &gt; Call Tracking</a>.</p>';
		}
		sebo_ct_render_log( get_current_blog_id() );
		?>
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
