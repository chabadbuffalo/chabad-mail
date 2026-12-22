<?php
/**
 * Settings → Chabad Mail: everything a Chabad house sets once.
 *  - a checklist of what the site needs (permalinks, files folder, cron) and what it can use (CiviCRM, Google key, Gmail accounts)
 *  - Contacts (2.4.0): CiviCRM when the site has it, or Chabad Mail's own contact book; the From addresses when there is no CiviCRM
 *  - the Google sign-in key (Client ID + secret; the secret is stored encrypted) and the return address to give Google
 *  - the optional shared team sign-in for /mail (WordPress admins can always sign in with their own WordPress login)
 *  - where unsubscribe alerts go
 *  - outgoing mail: with CiviCRM, SMTP2GO or Amazon SES (fills in CiviCRM's Outbound Email); without it (2.4.0, mailer.php) the
 *    website's own email, SMTP2GO, Amazon SES or any mail server, with a test button; and the delivery-status address for each
   (SMTP2GO webhook /m/h/<key>, Amazon SES via SNS /m/s/<key> — ses.php)
 *  - the ChatGPT plugin address (gpt.php): make one (shown once) or turn it off
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
	add_options_page( 'Chabad Mail', 'Chabad Mail', 'manage_options', 'cbm-setup', 'cbm_setup_page' );
	add_submenu_page( '', 'Chabad Mail', 'Chabad Mail', 'manage_options', 'cbm-google', function () { // Google's return address lands here (handled in gmail.php)
		echo '<div class="wrap"><p>Connecting… If nothing happens, <a href="' . esc_url( home_url( '/mail#accounts' ) ) . '">open Chabad Mail</a>.</p></div>';
	} );
} );

add_action( 'admin_post_cbm_setup_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_setup' );
	$in = wp_unslash( $_POST );
	$g  = (array) get_option( 'cbm_google', array() );
	$id = trim( sanitize_text_field( $in['g_id'] ?? '' ) );
	$se = trim( (string) ( $in['g_secret'] ?? '' ) );
	if ( '' === $id ) $g = array();
	else { $g['id'] = $id; if ( '' !== $se ) $g['secret'] = cbm_g_enc( $se ); }
	update_option( 'cbm_google', $g, false );

	$u = trim( sanitize_text_field( $in['team_user'] ?? '' ) );
	update_option( 'cbm_user', $u, false );
	if ( ! empty( $in['team_off'] ) || '' === $u ) { delete_option( 'cbm_pass_hash' ); update_option( 'cbm_sessions', array(), false ); }
	elseif ( '' !== (string) ( $in['team_pw'] ?? '' ) ) {
		if ( strlen( (string) $in['team_pw'] ) < 10 ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=short' ) ); exit; }
		update_option( 'cbm_pass_hash', wp_hash_password( (string) $in['team_pw'] ), false );
		update_option( 'cbm_sessions', array(), false ); // a new password signs everyone out
	}
	$to = trim( (string) ( $in['unsub_to'] ?? '' ) );
	update_option( 'cbm_unsub_notify_to', '' === $to ? '' : ( is_email( $to ) ? sanitize_email( $to ) : get_option( 'admin_email' ) ), false );
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=saved' ) );
	exit;
} );

// Outgoing mail service for addresses that are not connected to Gmail: SMTP2GO or Amazon SES (writes CiviCRM's Outbound Email)
function cbm_out_presets() {
	return array(
		'smtp2go' => array( 'name' => 'SMTP2GO', 'port' => 2525, 'server' => function ( $in ) { return 'mail.smtp2go.com'; } ),
		'ses'     => array( 'name' => 'Amazon SES', 'port' => 587, 'server' => function ( $in ) { return 'email-smtp.' . $in['ses_region'] . '.amazonaws.com'; } ),
	);
}
function cbm_out_backend() { try { return cbm_civi() ? (array) \Civi::settings()->get( 'mailing_backend' ) : array(); } catch ( Throwable $e ) { return array(); } }

add_action( 'admin_post_cbm_out_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_out' );
	$in   = wp_unslash( $_POST );
	$mode = sanitize_key( $in['out_mode'] ?? 'keep' );
	$back = function ( $m ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . '#outgoing' ) ); exit; };
	delete_transient( 'cbm_out_name' );
	$P = cbm_out_presets();
	if ( ! isset( $P[ $mode ] ) ) { update_option( 'cbm_out', 'keep', false ); $back( 'outkeep' ); }
	if ( ! cbm_civi() ) $back( 'outnociv' );
	$in['ses_region'] = strtolower( trim( (string) ( $in['ses_region'] ?? '' ) ) );
	if ( 'ses' === $mode && ! preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', $in['ses_region'] ) ) $back( 'outregion' );
	$user = trim( (string) ( $in[ $mode . '_user' ] ?? '' ) );
	$pass = (string) ( $in[ $mode . '_pass' ] ?? '' );
	$mb     = cbm_out_backend();
	$server = $P[ $mode ]['server']( $in );
	$same   = ( $mb['smtpServer'] ?? '' ) === $server && ( $mb['smtpUsername'] ?? '' ) === $user && ! empty( $mb['smtpPassword'] );
	if ( '' === $user || ( '' === $pass && ! $same ) ) $back( 'outmissing' );
	$mb = array_merge( $mb, array( 'outBound_option' => 0, 'smtpServer' => $server, 'smtpPort' => $P[ $mode ]['port'], 'smtpAuth' => 1, 'smtpUsername' => $user ) );
	if ( '' !== $pass ) {
		try { $mb['smtpPassword'] = \Civi::container()->has( 'crypto.token' ) ? \Civi::service( 'crypto.token' )->encrypt( $pass, 'CRED' ) : CRM_Utils_Crypt::encrypt( $pass ); }
		catch ( Throwable $e ) { $back( 'outcrypt' ); }
	}
	\Civi::settings()->set( 'mailing_backend', $mb );
	update_option( 'cbm_out', $mode, false );
	$back( 'outsaved' );
} );

// 2.4.0: Contacts (CiviCRM or Chabad Mail's own) and the From addresses used without CiviCRM
add_action( 'admin_post_cbm_crm_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_crm' );
	$in = wp_unslash( $_POST );
	if ( cbm_civi_installed() && isset( $in['crm'] ) ) update_option( 'cbm_crm', 'own' === $in['crm'] ? 'own' : 'civi', false );
	if ( isset( $in['from_own'] ) ) {
		$keep = array();
		foreach ( preg_split( '/\r\n|\n|\r/', (string) $in['from_own'] ) as $l ) {
			list( $n, $e ) = cbm_hdr_split( trim( (string) $l ) ); // split first: cleaning the whole line would take <address> for an HTML tag
			$n = sanitize_text_field( str_replace( '"', '', $n ) ); $e = sanitize_email( $e );
			if ( is_email( $e ) ) $keep[] = $n ? '"' . $n . '" <' . $e . '>' : $e;
		}
		update_option( 'cbm_from_own', $keep, false );
	}
	if ( 'own' === cbm_crm_mode() ) cbm_book_migrate();
	delete_transient( 'cbm_out_name' );
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=crmsaved#contacts' ) );
	exit;
} );

// 2.4.0: outgoing mail without CiviCRM (mailer.php): the website's own email, SMTP2GO, Amazon SES or any mail server
add_action( 'admin_post_cbm_send_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_send' );
	$in   = wp_unslash( $_POST );
	$mode = sanitize_key( $in['send_mode'] ?? 'wp' );
	$back = function ( $m ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . '#outgoing' ) ); exit; };
	if ( ! in_array( $mode, array( 'wp', 'smtp2go', 'ses', 'smtp' ), true ) ) $mode = 'wp';
	$c = (array) get_option( 'cbm_smtp', array() );
	if ( 'wp' !== $mode ) {
		$user = trim( (string) ( $in[ $mode . '_user' ] ?? '' ) );
		$pass = (string) ( $in[ $mode . '_pass' ] ?? '' );
		if ( 'ses' === $mode ) {
			$rg = strtolower( trim( (string) ( $in['ses_region'] ?? '' ) ) );
			if ( ! preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', $rg ) ) $back( 'outregion' );
			$c['region'] = $rg;
		}
		if ( 'smtp' === $mode ) {
			$host = strtolower( trim( preg_replace( '#^[a-z]+://#i', '', (string) ( $in['smtp_host'] ?? '' ) ) ) );
			if ( ! preg_match( '/^([a-z0-9.-]+\.[a-z]{2,}|localhost|\d{1,3}(\.\d{1,3}){3})$/', $host ) ) $back( 'smtphost' ); // a name, localhost (a relay on this server) or an IP address
			$c['host'] = $host; $c['port'] = max( 1, min( 65535, (int) ( $in['smtp_port'] ?? 587 ) ) );
			$c['secure'] = in_array( $in['smtp_secure'] ?? 'tls', array( 'tls', 'ssl', 'none' ), true ) ? $in['smtp_secure'] : 'tls';
		}
		$same = ( $c['mode'] ?? '' ) === $mode && ( $c['user'] ?? '' ) === $user && ! empty( $c['pass'] );
		if ( 'smtp' !== $mode && '' === $user ) $back( 'outmissing' );
		if ( '' !== $user && '' === $pass && ! $same ) $back( 'outmissing' );
		$c['user'] = $user; $c['mode'] = $mode;
		if ( '' === $user ) unset( $c['pass'] ); elseif ( '' !== $pass ) $c['pass'] = cbm_g_enc( $pass );
	}
	update_option( 'cbm_smtp', $c, false );
	update_option( 'cbm_send', $mode, false );
	delete_transient( 'cbm_out_name' );
	$back( 'sendsaved' );
} );
// Send yourself one test email through the outgoing mail for addresses that are not on Gmail
add_action( 'admin_post_cbm_send_test', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_send_test' );
	$u = wp_get_current_user(); $to = $u->user_email;
	$froms = cbm_from_list(); $from = '';
	foreach ( $froms as $f ) if ( ! ( function_exists( 'cbm_g_has' ) && cbm_g_has( cbm_email_of( $f ) ) ) ) { $from = $f; break; }
	if ( '' === $from ) $from = (string) ( $froms[0] ?? get_option( 'admin_email' ) );
	$host   = preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) );
	$params = array( 'from' => $from, 'subject' => 'Chabad Mail test', 'attachments' => array(), 'cbm_mid' => '<cbm-test-' . wp_generate_password( 12, false ) . '@' . $host . '>',
		'html' => '<p>This is a test from Chabad Mail on ' . esc_html( $host ) . '.</p><p>It went out through ' . esc_html( cbm_out_name() ) . ' from ' . esc_html( $from ) . '. If you are reading it, outgoing mail works.</p>',
		'text' => "This is a test from Chabad Mail on $host.\n\nIf you are reading it, outgoing mail works." );
	$err = null;
	$ok  = cbm_mail_one( $to, cbm_addr( $u->display_name, $to ), '', $params, $err );
	set_transient( 'cbm_sendtest_' . $u->ID, array( $ok, (string) $err, $to, $from ), 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=senttest#outgoing' ) );
	exit;
} );

// ChatGPT plugin address (gpt.php): make a new secret address, or turn it off
add_action( 'admin_post_cbm_gpt', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_gpt' );
	if ( 'off' === ( $_POST['do'] ?? '' ) ) { delete_option( 'cbm_gpt_key' ); $m = 'gptoff'; }
	else {
		$k = cbm_gpt_new_key();
		update_option( 'cbm_gpt_user', get_current_user_id(), false ); // ChatGPT emails use this person's signature
		set_transient( 'cbm_gpt_show_' . get_current_user_id(), home_url( '/m/a/' . $k ), 10 * MINUTE_IN_SECONDS ); // shown once
		$m = 'gptnew';
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . '#chatgpt' ) );
	exit;
} );

// Own address for the app (apphost.php) and the location lookup (where.php)
add_action( 'admin_post_cbm_apphost', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_apphost' );
	$in   = wp_unslash( $_POST );
	$do   = (string) ( $in['do'] ?? '' );
	$back = function ( $m ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . ( 0 === strpos( $m, 'geo' ) ? '#location' : '#own-address' ) ) ); exit; };
	if ( 'off' === $do ) { update_option( 'cbm_app_live', '', false ); $back( 'hostoff' ); }
	if ( 'geo' === $do ) { cbm_geo_set( ! empty( $in['geo_on'] ) ); if ( ! empty( $in['geo_on'] ) ) wp_schedule_single_event( time() + 5, 'cbm_geo_first' ); $back( 'geosaved' ); }
	if ( defined( 'CBM_APP_HOST_FIXED' ) ) $host = cbm_app_host();
	else {
		$typed = trim( (string) ( $in['app_host'] ?? '' ) );
		$host  = cbm_host_clean( $typed );
		if ( '' !== $typed && '' === $host ) $back( 'hostbad' );
		if ( $host !== (string) get_option( 'cbm_app_host', '' ) ) { update_option( 'cbm_app_host', $host, false ); update_option( 'cbm_app_live', '', false ); } // a new address must be checked again
		if ( 'on' !== $do || '' === $host ) $back( '' === $host ? 'hostcleared' : 'hostsaved' );
	}
	if ( '' === $host ) $back( 'hostbad' );
	// switching on: the browser's signed answer from the address, or the server's own check
	$t  = (int) ( $in['chk_t'] ?? 0 );
	$ok = $t && abs( time() - $t ) < 15 * MINUTE_IN_SECONDS && hash_equals( cbm_hostcheck_sig( $host, $t ), (string) ( $in['chk_sig'] ?? '' ) );
	if ( ! $ok ) { $r = cbm_hostcheck_server( $host ); $ok = true === $r; if ( ! $ok ) set_transient( 'cbm_hostfail_' . get_current_user_id(), (string) $r, 10 * MINUTE_IN_SECONDS ); }
	if ( ! $ok ) $back( 'hostfail' );
	update_option( 'cbm_app_live', '1', false );
	$back( 'hoston' );
} );

/** Settings → Chabad Mail: Own address + Location sections. */
function cbm_setup_apphost_section() {
	$host  = cbm_app_host();
	$live  = cbm_app_live();
	$fixed = defined( 'CBM_APP_HOST_FIXED' );
	$home  = preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) );
	$old   = preg_replace( '#^https?://#', '', home_url( '/mail' ) );
	$msg   = sanitize_key( $_GET['msg'] ?? '' );
	$fail  = get_transient( 'cbm_hostfail_' . get_current_user_id() );
	$notes = array( 'hostbad' => array( 'error', 'That isn’t an address Chabad Mail can use. Type something like mail.' . $home . ' (not the website’s own address).' ),
		'hostsaved' => array( 'success', 'Address saved. Now press Check, and then Use this address.' ), 'hostcleared' => array( 'success', 'The own address is removed. Chabad Mail is at ' . $old . '.' ),
		'hoston' => array( 'success', 'Chabad Mail now opens at https://' . $host . '. ' . $old . ' and wp-admin → Mail send everyone there, still signed in.' ),
		'hostoff' => array( 'success', 'Chabad Mail is back at ' . $old . '.' ),
		'hostfail' => array( 'error', 'Not switched on: https://' . $host . ' did not answer as this site' . ( $fail ? ' (' . $fail . ')' : '' ) . '. Check the steps above, then press Check again.' ) );
	if ( 'hostfail' === $msg ) delete_transient( 'cbm_hostfail_' . get_current_user_id() );
	?>
	<?php if ( ! defined( 'CBM_STANDALONE' ) ) : // standalone: the whole install is Chabad Mail's own address already ?>
	<h2 id="own-address">Own address for the app (recommended)</h2>
	<?php if ( isset( $notes[ $msg ] ) ) echo '<div class="notice notice-' . $notes[ $msg ][0] . ' inline"><p>' . esc_html( $notes[ $msg ][1] ) . '</p></div>'; ?>
	<p>Chabad Mail can have its own address, like <strong>mail.<?php echo esc_html( $home ); ?></strong>, instead of <?php echo esc_html( $old ); ?>. The phone app, notifications and the tracking links of new emails then use it. Links in emails you already sent keep working.</p>
	<?php if ( $live ) : ?>
		<p><strong style="color:#1e7a3c">✓ On.</strong> Chabad Mail is at <a href="<?php echo esc_url( 'https://' . $host . '/' ); ?>" target="_blank" rel="noopener">https://<?php echo esc_html( $host ); ?></a>. <?php echo esc_html( $old ); ?> sends people there, still signed in. If the phone app was installed from the old address, install it again from the new one.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost"><input type="hidden" name="do" value="off">
		<?php submit_button( 'Switch back to ' . $old, 'secondary', 'submit', false ); ?></form>
	<?php else : ?>
		<ol>
			<li><strong>Make the address in your hosting panel</strong> and point it to the <strong>same folder</strong> as this website:<br><code><?php echo esc_html( untrailingslashit( ABSPATH ) ); ?></code><br>
				<span style="color:#6b5f62">Plesk: Websites &amp; Domains → Add Subdomain → Document root = that folder. cPanel: Domains → Create A New Domain → Document root = that folder. Other hosts: ask support to “add mail.<?php echo esc_html( $home ); ?> as an alias of the WordPress site”.</span></li>
			<li><strong>Turn on HTTPS</strong> for it (a free Let’s Encrypt certificate, usually one click in the panel). If your domain’s DNS is managed elsewhere (Cloudflare, your registrar), add a record for <code>mail</code> there too, the same as your website’s.</li>
			<li><strong>Type the address below, press Check</strong>, then <strong>Use this address</strong>. A new address can take up to an hour to start working.</li>
		</ol>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cbm-host-form"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost">
		<input type="hidden" name="chk_t" value=""><input type="hidden" name="chk_sig" value="">
		<p><label for="app_host"><strong>Address</strong></label><br>
		<input type="text" id="app_host" name="app_host" class="regular-text code" value="<?php echo esc_attr( $host ); ?>" placeholder="mail.<?php echo esc_attr( $home ); ?>" autocomplete="off" spellcheck="false"<?php echo $fixed ? ' readonly' : ''; ?>>
		<button type="button" class="button" id="cbm-host-check">Check</button> <span id="cbm-host-res" style="margin-left:6px"></span></p>
		<p><button type="submit" class="button button-primary" name="do" value="on" id="cbm-host-on" disabled>Use this address</button> <?php if ( ! $fixed ) : ?><button type="submit" class="button" name="do" value="save">Save without switching on</button><?php endif; ?></p>
		</form>
		<script>(function () {
			var f = document.getElementById('cbm-host-form'), inp = f.app_host, res = document.getElementById('cbm-host-res'), on = document.getElementById('cbm-host-on');
			var clean = function (v) { return String(v || '').trim().toLowerCase().replace(/^[a-z]+:\/\//, '').replace(/[\/?#].*$/, '').replace(/:\d+$/, ''); };
			var say = function (c, t) { res.style.color = c; res.textContent = t; };
			inp.addEventListener('input', function () { on.disabled = true; f.chk_t.value = f.chk_sig.value = ''; res.textContent = ''; });
			document.getElementById('cbm-host-check').addEventListener('click', function () {
				var h = clean(inp.value); if (!h) { say('#b3261e', 'Type the address first.'); return; }
				inp.value = h; say('#6b5f62', 'Checking https://' + h + ' …');
				fetch('https://' + h + '/wp-json/cbmail/v1/hostcheck?_=' + Date.now(), { credentials: 'omit', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
					if (!d || d.app !== 'chabad-mail' || !d.sig) throw new Error('it answered, but not as Chabad Mail');
					if (d.host !== h) throw new Error('it answered as ' + d.host);
					f.chk_t.value = d.t; f.chk_sig.value = d.sig; on.disabled = false;
					say('#1e7a3c', '✓ Works: https://' + h + ' reaches this site. Press “Use this address”.');
				}).catch(function (e) {
					on.disabled = false; // the server tries once more when the button is pressed
					say('#b3261e', '✗ https://' + h + ' could not be reached from this browser (' + e.message + '). Check the steps above; a new address can take up to an hour. You can still press “Use this address”: the server checks once more.');
				});
			});
		})();</script>
	<?php endif; ?>
	<?php endif; // ! CBM_STANDALONE ?>

	<h2 id="location">Location of opens and clicks</h2>
	<?php if ( 'geosaved' === $msg ) echo '<div class="notice notice-success inline"><p>Saved.</p></div>'; ?>
	<p>Each open and click shows the city, internet provider and device it came from when the address belongs to the reader. A click always does. Opens in Gmail, Yahoo and Apple Mail show only the mail company’s server, so for those the person’s last known place is shown instead. The lookup runs on your own server with two free databases from <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a> (about 135 MB, refreshed monthly). Nothing about your readers is sent anywhere.</p>
	<?php if ( cbm_geo_on() ) echo '<p>' . ( is_file( cbm_geo_file() ) ? '<strong style="color:#1e7a3c">✓ Ready.</strong> City database from ' . esc_html( wp_date( 'F Y', filemtime( cbm_geo_file() ) ) ) . ( cbm_asn_source() ? ', provider lookup ready.' : ', provider database not downloaded yet.' ) : '<strong>Downloading…</strong> The databases download in the background within a few minutes (' . ( defined( 'CBM_STANDALONE' ) ? 'a background job' : 'this needs WP-Cron' ) . '). Until then only the country is shown.' ) . '</p>'; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost"><input type="hidden" name="do" value="geo">
	<p><label><input type="checkbox" name="geo_on" value="1"<?php checked( cbm_geo_on() ); ?>> Show the location of opens and clicks</label> &nbsp; <?php submit_button( 'Save', 'secondary', 'submit', false ); ?></p></form>
	<?php
}

/** 2.4.0: Contacts — which contact system, and the From addresses when there is no CiviCRM. */
function cbm_setup_contacts_section() {
	global $wpdb;
	$own = cbm_crm_own();
	$n   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_book_t() );
	?>
	<h2 id="contacts">Contacts</h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'cbm_crm' ); ?><input type="hidden" name="action" value="cbm_crm_save">
	<?php if ( cbm_civi_installed() ) : ?>
		<p>CiviCRM is on this site. Chabad Mail can use it for names, giving, events and history, or keep its own simple Contacts instead.</p>
		<fieldset style="display:grid;gap:8px;margin:6px 0 4px">
			<label><input type="radio" name="crm" value="civi" <?php checked( ! $own ); ?>> <strong>Use CiviCRM</strong>: look people up in CiviCRM, add new people there, record each email as a CiviCRM activity</label>
			<label><input type="radio" name="crm" value="own" <?php checked( $own ); ?>> <strong>Use Chabad Mail’s own Contacts</strong>: CiviCRM is left alone<?php echo $n ? ' (' . number_format_i18n( $n ) . ' people in Contacts now)' : ''; ?></label>
		</fieldset>
	<?php else : ?>
		<p>Chabad Mail keeps its own Contacts: name, title, organization, phone, address, birthday, Hebrew name, notes and groups, plus every email, open and click. People you email are added for you. <strong><?php echo number_format_i18n( $n ); ?></strong> <?php echo 1 === $n ? 'person' : 'people'; ?> so far.
		<br><a href="<?php echo esc_url( cbm_app_url() . '?box=contacts' ); ?>">Open Contacts</a> to add people or import them from a spreadsheet<?php $src = array_filter( cbm_book_sources(), function ( $x ) { return 'wp_users' !== $x['key'] && $x['n'] > 0; } ); echo $src ? ', or from ' . esc_html( implode( ', ', array_map( function ( $x ) { return $x['label'] . ' (' . number_format_i18n( $x['n'] ) . ')'; }, $src ) ) ) . ' on this site' : ''; ?>.
		<?php if ( ! defined( 'CBM_STANDALONE' ) ) : ?><span style="color:#6b5f62">Already use CiviCRM elsewhere? Install CiviCRM on this WordPress site and Chabad Mail will offer to use it.</span><?php endif; ?></p>
	<?php endif; ?>
	<?php if ( $own ) : $fo = (array) get_option( 'cbm_from_own', array() ); ?>
		<h3>From addresses</h3>
		<p>The addresses you send from, one per line, like <code>Rabbi Levi Cohen &lt;rabbi@yourchabad.org&gt;</code>. Gmail accounts you connect are added by themselves.<?php if ( ! $fo ) echo ' Empty now, so Chabad Mail uses <code>' . esc_html( get_bloginfo( 'name' ) . ' <' . get_option( 'admin_email' ) . '>' ) . '</code>.'; ?></p>
		<textarea name="from_own" rows="4" class="large-text code" placeholder="Chabad of Yourtown &lt;info@yourchabad.org&gt;"><?php echo esc_textarea( implode( "\n", $fo ) ); ?></textarea>
		<p class="description">Send only from addresses on your own domain, and set up that domain in your mail service (SPF/DKIM), or your emails may land in spam.</p>
	<?php endif; ?>
	<?php submit_button( 'Save contacts settings', 'secondary' ); ?>
	</form>
	<?php
}

/** 2.4.0: outgoing mail when Chabad Mail keeps its own contacts. */
function cbm_setup_send_section( $msg ) {
	$mode = cbm_send_mode();
	$c    = (array) get_option( 'cbm_smtp', array() );
	$site = cbm_site_mailer_name();
	$uval = function ( $m ) use ( $mode, $c ) { return $m === $mode ? (string) ( $c['user'] ?? '' ) : ''; };
	$pset = function ( $m ) use ( $mode, $c ) { return $m === $mode && ! empty( $c['pass'] ) ? 'Saved (leave empty to keep it)' : ''; };
	$res  = get_transient( 'cbm_sendtest_' . get_current_user_id() );
	if ( 'senttest' === $msg && is_array( $res ) ) {
		delete_transient( 'cbm_sendtest_' . get_current_user_id() );
		echo $res[0] ? '<div class="notice notice-success inline"><p>Test email sent to <strong>' . esc_html( $res[2] ) . '</strong> from ' . esc_html( $res[3] ) . '. Check that inbox (and its spam folder).</p></div>'
			: '<div class="notice notice-error inline"><p>The test email was not sent: ' . esc_html( $res[1] ? $res[1] : 'no reason given' ) . '</p></div>';
	}
	?>
	<p>How email goes out from addresses that are <strong>not</strong> connected to Gmail. <span style="color:#6b5f62">Now: <?php echo esc_html( cbm_out_name() ); ?>.</span></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<?php wp_nonce_field( 'cbm_send' ); ?><input type="hidden" name="action" value="cbm_send_save">
	<fieldset style="display:grid;gap:8px;margin:6px 0 4px">
		<label><input type="radio" name="send_mode" value="wp" <?php checked( 'wp', $mode ); ?>> <?php if ( defined( 'CBM_STANDALONE' ) ) : ?><strong>This server’s own mail</strong> (PHP mail). Fine for a test; for real sending pick one of the others, or many emails land in spam<?php else : ?><strong>The website’s own email</strong><?php echo $site ? ' — sent through ' . esc_html( $site ) . ', which is on this site' : ' — whatever this WordPress site already uses (an SMTP plugin if you have one)'; ?><?php endif; ?>. Each person sees only their own address on the To line.</label>
		<label><input type="radio" name="send_mode" value="smtp2go" <?php checked( 'smtp2go', $mode ); ?>> <strong>SMTP2GO</strong></label>
		<label><input type="radio" name="send_mode" value="ses" <?php checked( 'ses', $mode ); ?>> <strong>Amazon SES</strong></label>
		<label><input type="radio" name="send_mode" value="smtp" <?php checked( 'smtp', $mode ); ?>> <strong>Another mail server</strong> (your email provider’s SMTP settings)</label>
	</fieldset>
	<div class="cbm-out" data-for="smtp2go"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="smtp2go_user">SMTP username</label></th><td><input type="text" id="smtp2go_user" name="smtp2go_user" class="regular-text" value="<?php echo esc_attr( $uval( 'smtp2go' ) ); ?>" autocomplete="off"><p class="description">SMTP2GO → Sending → SMTP Users. Server mail.smtp2go.com, port 2525 are filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="smtp2go_pass">SMTP password</label></th><td><input type="password" id="smtp2go_pass" name="smtp2go_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'smtp2go' ) ); ?>" autocomplete="new-password"><p class="description">Stored encrypted.</p></td></tr>
	</table></div>
	<div class="cbm-out" data-for="ses"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="ses_region">Region</label></th><td><input type="text" id="ses_region" name="ses_region" class="regular-text code" value="<?php echo esc_attr( $c['region'] ?? 'us-east-1' ); ?>"><p class="description">Where your SES is set up, e.g. <code>us-east-1</code>.</p></td></tr>
		<tr><th scope="row"><label for="ses_user">SMTP username</label></th><td><input type="text" id="ses_user" name="ses_user" class="regular-text code" value="<?php echo esc_attr( $uval( 'ses' ) ); ?>" autocomplete="off"><p class="description">Amazon SES → SMTP settings → <em>Create SMTP credentials</em> (not your AWS access keys). Port 587 is filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="ses_pass">SMTP password</label></th><td><input type="password" id="ses_pass" name="ses_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'ses' ) ); ?>" autocomplete="new-password"><p class="description">Your sending domain must be verified in SES and the account out of the SES sandbox.</p></td></tr>
	</table></div>
	<div class="cbm-out" data-for="smtp"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="smtp_host">Server</label></th><td><input type="text" id="smtp_host" name="smtp_host" class="regular-text code" value="<?php echo esc_attr( 'smtp' === $mode ? ( $c['host'] ?? '' ) : '' ); ?>" placeholder="smtp.example.org"></td></tr>
		<tr><th scope="row"><label for="smtp_port">Port</label></th><td><input type="number" id="smtp_port" name="smtp_port" class="small-text" value="<?php echo esc_attr( 'smtp' === $mode ? ( $c['port'] ?? 587 ) : 587 ); ?>">
			<select name="smtp_secure"><?php foreach ( array( 'tls' => 'STARTTLS (usually port 587)', 'ssl' => 'SSL (usually port 465)', 'none' => 'None' ) as $k => $l ) echo '<option value="' . $k . '"' . selected( $c['secure'] ?? 'tls', $k, false ) . '>' . esc_html( $l ) . '</option>'; ?></select></td></tr>
		<tr><th scope="row"><label for="smtp_user">Username</label></th><td><input type="text" id="smtp_user" name="smtp_user" class="regular-text" value="<?php echo esc_attr( $uval( 'smtp' ) ); ?>" autocomplete="off"></td></tr>
		<tr><th scope="row"><label for="smtp_pass">Password</label></th><td><input type="password" id="smtp_pass" name="smtp_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'smtp' ) ); ?>" autocomplete="new-password"><p class="description">Stored encrypted. For Microsoft 365 and Gmail this needs an app password.</p></td></tr>
	</table></div>
	<?php submit_button( 'Save outgoing mail', 'primary', 'submit', false ); ?>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px"><?php wp_nonce_field( 'cbm_send_test' ); ?><input type="hidden" name="action" value="cbm_send_test">
	<?php submit_button( 'Send me a test email', 'secondary', 'submit', false ); ?> <span class="description">to <?php echo esc_html( wp_get_current_user()->user_email ); ?>, through what is saved above</span></form>
	<script>(function () { var r = document.querySelectorAll('input[name=send_mode]'), b = document.querySelectorAll('.cbm-out');
		function sh() { var v = (document.querySelector('input[name=send_mode]:checked') || {}).value; b.forEach(function (d) { d.style.display = d.dataset.for === v ? '' : 'none'; }); }
		r.forEach(function (x) { x.addEventListener('change', sh); }); sh(); })();</script>
	<?php
}

function cbm_setup_checks() {
	$c = array();
	$c[] = array( true, cbm_civi() ? 'Contacts: CiviCRM (found on this site)' : ( cbm_civi_installed() ? 'Contacts: Chabad Mail’s own Contacts (CiviCRM is on this site but not used)' : 'Contacts: Chabad Mail’s own Contacts (no CiviCRM needed)' ), '' );
	$c[] = array( true, 'Outgoing mail: ' . cbm_out_name(), '' );
	if ( ! defined( 'CBM_STANDALONE' ) ) $c[] = array( '' !== (string) get_option( 'permalink_structure' ), 'Pretty permalinks are on', 'Settings → Permalinks: choose anything except “Plain”, so yoursite/mail and the tracking links work.' );
	else $c[] = array( is_ssl() || 0 === strpos( home_url(), 'https:' ), 'The address is on https', 'Turn on HTTPS for ' . preg_replace( '#^https?://#', '', home_url() ) . ' in your hosting panel (a free Let’s Encrypt certificate), then change CBM_SA_URL in config.php to https://…' );
	$c[] = array( function_exists( 'openssl_encrypt' ), 'PHP has OpenSSL', 'Needed to keep the Gmail keys encrypted. Ask your host to enable the PHP openssl extension.' );
	$c[] = array( is_dir( CBM_FILES ) && is_writable( CBM_FILES ), 'The private files folder is ready (' . esc_html( CBM_FILES ) . ')', 'Deactivate and activate the plugin, or create this folder and let the web server write to it.' );
	$cron = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	if ( defined( 'CBM_STANDALONE' ) ) {
		$last = (int) get_option( 'cbm_sa_cron_last', 0 );
		$c[] = array( $last > time() - 2 * HOUR_IN_SECONDS ? true : 'opt', 'Background jobs (scheduled emails, snooze, reminders, Gmail checks)' . ( $last ? ': last ran ' . human_time_diff_cbm( $last ) . ' ago' : ': not run yet' ), 'They run after visits. For exact timing, have the server run it every minute or five (Plesk: Scheduled Tasks; cPanel: Cron Jobs): php ' . ABSPATH . 'cron.php — or open ' . home_url( '/cron.php?key=' . cbm_sa_cron_key() ) . ' from an online cron service.' );
	} else $c[] = array( (bool) wp_next_scheduled( 'cbm_sched_tick' ), 'The 5-minute timer runs (scheduled emails, snooze, reminders)' . ( $cron ? ' — WP-Cron is turned off here, so make sure a server cron job runs it' : '' ), 'Deactivate and activate the plugin. For reliable timing, have a server cron job run WordPress cron every 5 minutes.' );
	list( $cid ) = cbm_g_client();
	$c[] = array( '' !== $cid ? true : 'opt', '' !== $cid ? 'A Google sign-in key is set' : 'Google sign-in key (optional)', 'Only if your email is on Gmail / Google Workspace: fill in the key below (SETUP.md shows how to make one). Without it Chabad Mail sends through your outgoing mail and has no Inbox.' );
	$n = count( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) );
	if ( '' !== $cid ) $c[] = array( $n > 0, $n ? $n . ' Gmail account' . ( $n > 1 ? 's' : '' ) . ' connected' : 'Gmail accounts connected', 'Open Chabad Mail → Accounts → Connect Gmail, once for each address (rabbi@, info@ …).' );
	return $c;
}
function human_time_diff_cbm( $t ) { $d = max( 0, time() - (int) $t ); return $d < 90 ? 'a minute' : ( $d < 5400 ? round( $d / 60 ) . ' minutes' : ( $d < 129600 ? round( $d / 3600 ) . ' hours' : round( $d / 86400 ) . ' days' ) ); }
function is_plugin_active_safe( $p ) { return in_array( $p, (array) get_option( 'active_plugins', array() ), true ); }

function cbm_setup_page() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	$g    = (array) get_option( 'cbm_google', array() );
	$hook = home_url( '/m/h/' . get_option( 'cbm_hook_key', '' ) );
	$msg  = sanitize_key( $_GET['msg'] ?? '' );
	?>
	<div class="wrap" style="max-width:860px">
	<h1>Chabad Mail</h1>
	<?php if ( 'saved' === $msg ) echo '<div class="notice notice-success"><p>Saved.</p></div>'; ?>
	<?php if ( 'short' === $msg ) echo '<div class="notice notice-error"><p>The team password needs at least 10 characters. Nothing was changed.</p></div>'; ?>
	<?php $outmsg = array( 'outsaved' => array( 'success', 'Outgoing mail saved in CiviCRM. Send yourself a test from Chabad Mail (Compose → Send test).' ), 'outkeep' => array( 'success', 'Chabad Mail keeps using CiviCRM’s own Outbound Email settings.' ),
		'outmissing' => array( 'error', 'Enter the username and password. Nothing was changed.' ), 'outregion' => array( 'error', 'Enter the Amazon SES region, for example us-east-1. Nothing was changed.' ),
		'outnociv' => array( 'error', 'CiviCRM is not available, so nothing was changed.' ), 'outcrypt' => array( 'error', 'CiviCRM could not encrypt the password. Nothing was changed.' ),
		'crmsaved' => array( 'success', 'Saved.' ), 'sendsaved' => array( 'success', 'Outgoing mail saved. Use “Send me a test email” below to check it.' ),
		'smtphost' => array( 'error', 'Enter the mail server’s address, for example smtp.example.org. Nothing was changed.' ) );
	if ( isset( $outmsg[ $msg ] ) ) echo '<div class="notice notice-' . $outmsg[ $msg ][0] . '"><p>' . esc_html( $outmsg[ $msg ][1] ) . '</p></div>'; ?>
	<p><a class="button button-primary" href="<?php echo esc_url( home_url( '/mail' ) ); ?>">Open Chabad Mail</a><?php if ( cbm_app_live() ) echo ' <span style="color:#6b5f62">(at ' . esc_html( cbm_app_host() ) . ')</span>'; ?> &nbsp; <a class="button" href="<?php echo esc_url( home_url( '/mail#accounts' ) ); ?>">Connect Gmail accounts</a></p>

	<h2>Checklist</h2>
	<table class="widefat striped" style="max-width:860px"><tbody>
	<?php foreach ( cbm_setup_checks() as $x ) : ?>
		<tr><td style="width:28px;font-size:18px"><?php echo 'opt' === $x[0] ? '<span style="color:#8a8f98">–</span>' : ( $x[0] ? '<span style="color:#1e7a3c">✓</span>' : '<span style="color:#b3261e">✗</span>' ); ?></td>
		<td><strong><?php echo esc_html( $x[1] ); ?></strong><?php if ( true !== $x[0] ) echo '<br><span style="color:#6b5f62">' . esc_html( $x[2] ) . '</span>'; ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>

	<?php cbm_setup_contacts_section(); ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<?php wp_nonce_field( 'cbm_setup' ); ?><input type="hidden" name="action" value="cbm_setup_save">

	<h2>Google sign-in key</h2>
	<p>Only if your email is on Gmail / Google Workspace. Lets Chabad Mail open your Gmail inboxes and send from them. You make it once in Google Cloud for your own Google Workspace (SETUP.md, step 4). Not on Gmail? Leave it empty: Chabad Mail sends through your outgoing mail below.</p>
	<table class="form-table" role="presentation">
	<tr><th scope="row">Return address</th><td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( admin_url( 'admin.php?page=cbm-google' ) ); ?>" onclick="this.select()"><p class="description">Paste this into Google Cloud → Credentials → your OAuth client → <em>Authorized redirect URIs</em>.</p></td></tr>
	<tr><th scope="row"><label for="g_id">Client ID</label></th><td><input type="text" id="g_id" name="g_id" class="large-text code" value="<?php echo esc_attr( $g['id'] ?? '' ); ?>" placeholder="1234567890-abc.apps.googleusercontent.com"></td></tr>
	<tr><th scope="row"><label for="g_secret">Client secret</label></th><td><input type="password" id="g_secret" name="g_secret" class="regular-text code" value="" placeholder="<?php echo ! empty( $g['secret'] ) ? 'Saved (leave empty to keep it)' : 'GOCSPX-…'; ?>" autocomplete="off"><p class="description">Stored encrypted.</p></td></tr>
	</table>

	<h2 id="team">Signing in at <?php echo esc_html( preg_replace( '#^https?://|/$#', '', cbm_app_url() ) ); ?></h2>
	<?php if ( defined( 'CBM_STANDALONE' ) ) : ?>
	<p>Each person signs in with their own email and password: add them under <a href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"><strong>Who can sign in</strong></a>.</p>
	<p>Optional: one shared team login instead, for staff who shouldn’t change these settings. They can read and send from every connected inbox.</p>
	<?php else : ?>
	<p>Anyone who is an administrator on this WordPress site signs in with their <strong>normal WordPress username and password</strong>. You don’t need anything else.</p>
	<p>Optional: a shared team login for staff who don’t have a WordPress account. They can read and send from every connected inbox.</p>
	<?php endif; ?>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="team_user">Team username</label></th><td><input type="text" id="team_user" name="team_user" class="regular-text" value="<?php echo esc_attr( get_option( 'cbm_user', '' ) ); ?>" autocomplete="off"></td></tr>
	<tr><th scope="row"><label for="team_pw">Team password</label></th><td><input type="password" id="team_pw" name="team_pw" class="regular-text" value="" placeholder="<?php echo get_option( 'cbm_pass_hash' ) ? 'Set (leave empty to keep it)' : 'At least 10 characters'; ?>" autocomplete="new-password">
		<?php if ( get_option( 'cbm_pass_hash' ) ) : ?><p><label><input type="checkbox" name="team_off" value="1"> Turn off the team login (signs out everyone using it)</label></p><?php endif; ?></td></tr>
	</table>

	<h2>Alerts</h2>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="unsub_to">When someone unsubscribes, email</label></th><td><input type="email" id="unsub_to" name="unsub_to" class="regular-text" value="<?php echo esc_attr( get_option( 'cbm_unsub_notify_to', get_option( 'admin_email' ) ) ); ?>"><p class="description">Leave empty for no alert.</p></td></tr>
	</table>
	<?php submit_button( 'Save' ); ?>
	</form>

	<?php cbm_setup_apphost_section(); ?>

	<h2 id="outgoing">Outgoing mail</h2>
	<?php if ( ! cbm_civi() ) : $mode = cbm_send_mode(); cbm_setup_send_section( $msg ); else : ?>
	<?php
	$mb   = cbm_out_backend();
	$mode = (string) get_option( 'cbm_out', 'keep' );
	$host = (string) ( $mb['smtpServer'] ?? '' );
	if ( 'keep' === $mode ) $mode = false !== strpos( $host, 'amazonaws.com' ) ? 'ses' : ( false !== strpos( $host, 'smtp2go' ) ? 'smtp2go' : 'keep' ); // show what CiviCRM already uses
	$region = preg_match( '/email-smtp\.([a-z0-9-]+)\.amazonaws\.com/', $host, $rm ) ? $rm[1] : 'us-east-1';
	$uval = function ( $m ) use ( $mode, $mb ) { return $m === $mode ? (string) ( $mb['smtpUsername'] ?? '' ) : ''; };
	$pset = function ( $m ) use ( $mode, $mb ) { return $m === $mode && ! empty( $mb['smtpPassword'] ) ? 'Saved (leave empty to keep it)' : ''; };
	?>
	<p>Email from addresses that are <strong>not</strong> connected to Gmail goes out through CiviCRM’s outgoing mail. Choose <strong>SMTP2GO</strong> or <strong>Amazon SES</strong> and Chabad Mail fills in CiviCRM’s Outbound Email for you. CiviCRM mass mailings use it too.
	<br><span style="color:#6b5f62">Now: <?php echo esc_html( cbm_out_name() ); ?><?php echo $host ? ' (' . esc_html( $host ) . ')' : ''; ?>.</span></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<?php wp_nonce_field( 'cbm_out' ); ?><input type="hidden" name="action" value="cbm_out_save">
	<fieldset style="display:grid;gap:8px;margin:6px 0 4px">
		<label><input type="radio" name="out_mode" value="keep" <?php checked( 'keep', $mode ); ?>> Keep CiviCRM’s own setting (Administer → System Settings → Outbound Email)</label>
		<label><input type="radio" name="out_mode" value="smtp2go" <?php checked( 'smtp2go', $mode ); ?>> <strong>SMTP2GO</strong></label>
		<label><input type="radio" name="out_mode" value="ses" <?php checked( 'ses', $mode ); ?>> <strong>Amazon SES</strong></label>
	</fieldset>
	<div class="cbm-out" data-for="smtp2go"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="smtp2go_user">SMTP username</label></th><td><input type="text" id="smtp2go_user" name="smtp2go_user" class="regular-text" value="<?php echo esc_attr( $uval( 'smtp2go' ) ); ?>" autocomplete="off"><p class="description">SMTP2GO → Sending → SMTP Users. Server mail.smtp2go.com, port 2525 are filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="smtp2go_pass">SMTP password</label></th><td><input type="password" id="smtp2go_pass" name="smtp2go_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'smtp2go' ) ); ?>" autocomplete="new-password"></td></tr>
	</table></div>
	<div class="cbm-out" data-for="ses"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="ses_region">Region</label></th><td><input type="text" id="ses_region" name="ses_region" class="regular-text code" value="<?php echo esc_attr( $region ); ?>"><p class="description">Where your SES is set up, e.g. <code>us-east-1</code> (shown at the top right of the AWS console).</p></td></tr>
		<tr><th scope="row"><label for="ses_user">SMTP username</label></th><td><input type="text" id="ses_user" name="ses_user" class="regular-text code" value="<?php echo esc_attr( $uval( 'ses' ) ); ?>" autocomplete="off"><p class="description">Amazon SES → SMTP settings → <em>Create SMTP credentials</em>. These are SMTP credentials, not your AWS access keys. Port 587 is filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="ses_pass">SMTP password</label></th><td><input type="password" id="ses_pass" name="ses_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'ses' ) ); ?>" autocomplete="new-password"><p class="description">Your sending domain must be a verified identity in SES, and the account must be out of the SES sandbox.</p></td></tr>
	</table></div>
	<?php submit_button( 'Save outgoing mail' ); ?>
	</form>
	<script>(function () { var r = document.querySelectorAll('input[name=out_mode]'), b = document.querySelectorAll('.cbm-out');
		function sh() { var v = (document.querySelector('input[name=out_mode]:checked') || {}).value; b.forEach(function (d) { d.style.display = d.dataset.for === v ? '' : 'none'; }); }
		r.forEach(function (x) { x.addEventListener('change', sh); }); sh(); })();</script>
	<?php endif; ?>

	<h2>Delivered and bounced status (optional)</h2>
	<p>So Chabad Mail can show <em>delivered</em>, <em>bounced</em> and <em>marked as spam</em> for every email, and put bounced addresses on hold in <?php echo cbm_civi() ? 'CiviCRM' : 'Contacts'; ?>. Use the one for your service.</p>
	<?php if ( 'ses' !== $mode ) : ?>
	<h3>SMTP2GO</h3>
	<p>SMTP2GO → Settings → Webhooks → add this address (JSON; events: delivered, bounce, spam, reject, unsubscribe).</p>
	<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $hook ); ?>" onclick="this.select()"></p>
	<?php endif; if ( 'smtp2go' !== $mode ) : ?>
	<h3>Amazon SES</h3>
	<ol>
		<li>AWS console → <strong>Simple Notification Service → Topics → Create topic</strong> (Standard, name <code>chabad-mail</code>).</li>
		<li>In the topic: <strong>Create subscription</strong> → Protocol <strong>HTTPS</strong> → Endpoint = the address below. Chabad Mail confirms it by itself within a few seconds.</li>
		<li><strong>Amazon SES → Identities →</strong> your domain → <strong>Notifications → Edit</strong>: choose that topic for <strong>Bounce</strong>, <strong>Complaint</strong> and <strong>Delivery</strong>, and tick <strong>Include original email headers</strong>.</li>
	</ol>
	<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( home_url( '/m/s/' . get_option( 'cbm_hook_key', '' ) ) ); ?>" onclick="this.select()"></p>
	<?php $tp = (array) get_option( 'cbm_ses_topics', array() ); $last = (string) get_option( 'cbm_ses_last', '' );
	echo '<p style="color:#6b5f62">' . ( $tp ? 'Connected topic: <code>' . esc_html( implode( ', ', $tp ) ) . '</code>' . ( $last ? '. Last event: ' . esc_html( get_date_from_gmt( $last, 'M j, g:i A' ) ) . '.' : '. No events yet.' ) : 'No SNS topic connected yet.' ) . '</p>';
	endif; ?>

	<h2 id="chatgpt">ChatGPT (optional)</h2>
	<p>Lets you write and send tracked emails by asking ChatGPT, for example “email the volunteers a reminder about Sunday”. ChatGPT looks people up in <?php echo cbm_civi() ? 'CiviCRM' : 'your Contacts'; ?>, shows you the email, and sends it through Chabad Mail only after you approve. Tracking, <?php echo cbm_civi() ? 'CiviCRM' : 'Contacts'; ?> and unsubscribe work like any other Chabad Mail email.</p>
	<?php
	$show = get_transient( 'cbm_gpt_show_' . get_current_user_id() );
	if ( $show ) delete_transient( 'cbm_gpt_show_' . get_current_user_id() );
	if ( 'gptoff' === $msg ) echo '<div class="notice notice-success inline"><p>The ChatGPT address is turned off.</p></div>';
	if ( $show ) : ?>
		<div class="notice notice-warning inline" style="padding:12px 14px"><p><strong>Your ChatGPT address. Copy it now: it is shown only once.</strong> Anyone who has it can send email as you, so keep it private.</p>
		<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $show ); ?>" onclick="this.select()"></p></div>
	<?php elseif ( get_option( 'cbm_gpt_key' ) ) : ?>
		<p><strong>On.</strong> Emails sent from ChatGPT use <?php $gu = get_userdata( cbm_gpt_uid() ); echo esc_html( $gu ? $gu->display_name : 'an administrator' ); ?>’s signature. Lost the address? Make a new one (the old one stops working).</p>
	<?php endif; ?>
	<ol>
		<li>Click <strong><?php echo get_option( 'cbm_gpt_key' ) ? 'Make a new ChatGPT address' : 'Make my ChatGPT address'; ?></strong> below and copy the address.</li>
		<li>On chatgpt.com go to <strong>Plugins</strong> (chatgpt.com/plugins) → <strong>+</strong> → <strong>Add custom MCP server</strong>.</li>
		<li>Name: <code>Chabad Mail</code>. Server URL: the address. Authentication: <strong>No authentication</strong> (the secret is in the address). Tick <em>I understand</em> → <strong>Create as a plugin</strong>, then install it.</li>
		<li>In any chat type <code>@</code>, pick Chabad Mail, and ask. ChatGPT asks you before every send.</li>
	</ol>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
		<?php wp_nonce_field( 'cbm_gpt' ); ?><input type="hidden" name="action" value="cbm_gpt"><input type="hidden" name="do" value="new">
		<?php submit_button( get_option( 'cbm_gpt_key' ) ? 'Make a new ChatGPT address' : 'Make my ChatGPT address', get_option( 'cbm_gpt_key' ) ? 'secondary' : 'primary', 'submit', false, get_option( 'cbm_gpt_key' ) ? array( 'onclick' => "return confirm('The old ChatGPT address will stop working. Continue?')" ) : null ); ?>
	</form>
	<?php if ( get_option( 'cbm_gpt_key' ) ) : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:8px">
		<?php wp_nonce_field( 'cbm_gpt' ); ?><input type="hidden" name="action" value="cbm_gpt"><input type="hidden" name="do" value="off">
		<?php submit_button( 'Turn off', 'delete', 'submit', false ); ?>
	</form>
	<?php endif; ?>
	</div>
	<?php
}

// a link to the settings from the Plugins list
add_filter( 'plugin_action_links_' . plugin_basename( __DIR__ . '/cb-mail.php' ), function ( $l ) {
	array_unshift( $l, '<a href="' . esc_url( admin_url( 'options-general.php?page=cbm-setup' ) ) . '">Settings</a>' );
	return $l;
} );
