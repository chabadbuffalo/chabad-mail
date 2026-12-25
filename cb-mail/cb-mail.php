<?php
/**
 * Plugin Name: Chabad Mail
 * Description: A Gmail-style email client for your Chabad house at yoursite/mail (or its own address, like mail.yourdomain.org): all your Gmail inboxes in one place, personal sends to up to 300 people, open and click tracking with the reader's location, a full history of every person from CiviCRM or Chabad Mail's own Contacts, and a phone app. Works with or without CiviCRM. Settings → Chabad Mail to set it up.
 * Version: 2.4.4
 * Author: ChabadBuffalo.com
 * Requires PHP: 8.0
 * License: GPLv2 or later
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_VER', '2.4.4' );
define( 'CBM_NEW_DAYS', 3 ); // a new open/click stops counting as new after this many days
// attachments and keys: outside the web root when the host allows it, else a locked folder in wp-content
define( 'CBM_FILES', ( is_writable( dirname( ABSPATH ) ) || is_dir( dirname( ABSPATH ) . '/cb-mail-files' ) ) ? dirname( ABSPATH ) . '/cb-mail-files' : WP_CONTENT_DIR . '/cb-mail-files' );
define( 'CBM_MAX_TO', 50 );
define( 'CBM_MAX_SEP', 300 ); // "send separately" goes one by one, so a bigger list is fine
define( 'CBM_MAX_BYTES', 20 * 1024 * 1024 );

function cbm_t() {
	global $wpdb;
	return array( 'b' => $wpdb->prefix . 'cbm_batch', 'm' => $wpdb->prefix . 'cbm_msg', 'e' => $wpdb->prefix . 'cbm_event', 'h' => $wpdb->prefix . 'cbm_hook' );
}

/* ---------- install ---------- */
function cbm_install() {
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t = cbm_t();
	$c = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$t['b']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sent_by bigint(20) unsigned NOT NULL DEFAULT 0,
  from_header varchar(255) NOT NULL DEFAULT '',
  subject text NOT NULL,
  body_html longtext NOT NULL,
  links longtext NOT NULL,
  attachments longtext NOT NULL,
  via varchar(10) NOT NULL DEFAULT 'smtp2go',
  gmail_thread varchar(40) NOT NULL DEFAULT '',
  seen_at datetime NULL,
  separate tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;" );
	dbDelta( "CREATE TABLE {$t['m']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL,
  token char(20) NOT NULL,
  contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(255) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  kind varchar(3) NOT NULL DEFAULT 'to',
  status varchar(10) NOT NULL DEFAULT 'sent',
  error text NULL,
  delivery varchar(10) NOT NULL DEFAULT '',
  delivery_at datetime NULL,
  delivery_note text NULL,
  activity_id bigint(20) unsigned NOT NULL DEFAULT 0,
  opens int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  uopens int(10) unsigned NOT NULL DEFAULT 0,
  uclicks int(10) unsigned NOT NULL DEFAULT 0,
  first_open datetime NULL,
  last_open datetime NULL,
  last_click datetime NULL,
  sent_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY batch_id (batch_id)
) $c;" );
	dbDelta( "CREATE TABLE {$t['e']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  msg_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL,
  link_index int(11) NULL,
  url text NULL,
  client varchar(40) NOT NULL DEFAULT '',
  ua varchar(255) NOT NULL DEFAULT '',
  auto tinyint(1) NOT NULL DEFAULT 0,
  ip varchar(45) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  host varchar(255) NOT NULL DEFAULT '',
  city varchar(80) NOT NULL DEFAULT '',
  region varchar(80) NOT NULL DEFAULT '',
  postal varchar(16) NOT NULL DEFAULT '',
  tz varchar(40) NOT NULL DEFAULT '',
  lat decimal(7,4) NULL,
  lon decimal(7,4) NULL,
  asn int(10) unsigned NOT NULL DEFAULT 0,
  isp varchar(120) NOT NULL DEFAULT '',
  lang varchar(60) NOT NULL DEFAULT '',
  ref varchar(255) NOT NULL DEFAULT '',
  verdict varchar(6) NOT NULL DEFAULT '',
  reason varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY msg_id (msg_id),
  KEY created_at (created_at)
) $c;" );
	dbDelta( "CREATE TABLE {$t['h']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  hook_id varchar(64) NOT NULL DEFAULT '',
  event varchar(20) NOT NULL,
  rcpt varchar(255) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  message_id varchar(255) NOT NULL DEFAULT '',
  bounce varchar(10) NOT NULL DEFAULT '',
  note text NULL,
  msg_id bigint(20) unsigned NOT NULL DEFAULT 0,
  civi varchar(40) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY hook_id (hook_id),
  KEY rcpt (rcpt(100))
) $c;" );
	if ( function_exists( 'cbm_sched_install' ) ) cbm_sched_install();
	if ( function_exists( 'cbm_draft_install' ) ) cbm_draft_install();
	if ( ! get_option( 'cbm_hook_key' ) ) update_option( 'cbm_hook_key', wp_generate_password( 32, false ), false );
	if ( ! is_dir( CBM_FILES ) ) wp_mkdir_p( CBM_FILES );
	update_option( 'cbm_db', CBM_VER, false );
}
register_activation_hook( __FILE__, 'cbm_install' );
add_action( 'admin_init', function () { if ( get_option( 'cbm_db' ) !== CBM_VER ) cbm_install(); } );

/* ---------- tracking: /m/o/<token> (pixel) and /m/c/<token>/<n> (link) — see track.php ---------- */

/** Tracking links (/m/…) live on this site, or on the app's own address once that is switched on (older links keep working).
 *  Advanced: option cbm_track_map {"otherdomain.org":"https://www.otherdomain.org/m/"} sends a second website's emails
 *  through that site's own /m/ (it then needs a relay; see SETUP.md). */
function cbm_track_base( $from ) {
	$dom = substr( (string) strrchr( cbm_email_of( $from ), '@' ), 1 );
	$map = (array) get_option( 'cbm_track_map', array() );
	return $map[ $dom ] ?? ( function_exists( 'cbm_app_live' ) && cbm_app_live() ? 'https://' . cbm_app_host() . '/m/' : home_url( '/m/' ) );
}

function cbm_client( $ua ) {
	if ( stripos( $ua, 'GoogleImageProxy' ) !== false ) return 'Gmail';
	if ( stripos( $ua, 'YahooMailProxy' ) !== false ) return 'Yahoo Mail';
	if ( preg_match( '/Outlook|Microsoft Office/i', $ua ) ) return 'Outlook';
	if ( preg_match( '/iPhone|iPad/', $ua ) ) return 'iPhone/iPad';
	if ( stripos( $ua, 'Android' ) !== false ) return 'Android';
	if ( stripos( $ua, 'Macintosh' ) !== false ) return 'Mac';
	if ( stripos( $ua, 'Windows' ) !== false ) return 'Windows';
	return '';
}

/* ---------- admin page ---------- */
add_action( 'admin_menu', function () {
	$h = add_menu_page( 'Mail', 'Mail', 'manage_options', 'cb-mail', function () {
		echo '<div id="cbm-app" class="cbm"><div class="cbm-loading">Loading mail…</div></div>';
	}, 'dashicons-email-alt', 3 );
	global $menu;
	foreach ( (array) $menu as $i => $item ) if ( isset( $item[2] ) && 'cb-mail' === $item[2] ) $menu[ $i ][2] = home_url( '/mail' );
	add_action( "load-$h", function () {
		// wp-admin loads ~150 files (block editor, GiveWP, Jetpack…) around Mail; the same app at /mail loads 4 and admins are already signed
		// in there. ?classic=1 keeps the old in-admin page.
		if ( empty( $_GET['classic'] ) ) {
			$url = home_url( '/mail' );
			if ( isset( $_GET['cbm_g'] ) ) $url = add_query_arg( 'cbm_g', rawurlencode( wp_unslash( $_GET['cbm_g'] ) ), $url ); // Gmail connect result message
			wp_safe_redirect( $url ); exit;
		}
		remove_all_actions( 'admin_notices' ); remove_all_actions( 'all_admin_notices' );
	} );
} );
add_filter( 'admin_body_class', function ( $c ) {
	return ( isset( $_GET['page'] ) && 'cb-mail' === $_GET['page'] ) ? $c . ' folded cbm-body ' : $c;
} );
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'toplevel_page_cb-mail' !== $hook ) return;
	$u = plugin_dir_url( __FILE__ );
	$d = plugin_dir_path( __FILE__ );
	wp_enqueue_style( 'cbm', $u . 'app.css', array(), filemtime( $d . 'app.css' ) );
	wp_enqueue_script( 'cbm', $u . 'app.js', array(), filemtime( $d . 'app.js' ), true );
	wp_localize_script( 'cbm', 'CBM', array( 'root' => esc_url_raw( rest_url( 'cbmail/v1/' ) ), 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
} );

require_once __DIR__ . '/apphost.php'; // the app's own address, like mail.yourdomain.org (optional; Settings → Chabad Mail)
require_once __DIR__ . '/front.php';
require_once __DIR__ . '/track.php';
require_once __DIR__ . '/crm.php'; // 2.4.0: Contacts — CiviCRM when the site has it, otherwise Chabad Mail's own contact book
require_once __DIR__ . '/mailer.php'; // 2.4.0: sending without CiviCRM (website email, SMTP2GO, Amazon SES or any mail server)
require_once __DIR__ . '/where.php'; // city, provider, device for each open/click
require_once __DIR__ . '/webhook.php';
require_once __DIR__ . '/ses.php'; // Amazon SES delivery status (SNS) + name of the outgoing mail service
require_once __DIR__ . '/gmail.php';
require_once __DIR__ . '/schedule.php';
require_once __DIR__ . '/drafts.php';
require_once __DIR__ . '/unsub.php';
require_once __DIR__ . '/test-send.php';
require_once __DIR__ . '/prefill.php';
require_once __DIR__ . '/setup.php'; // Settings → Chabad Mail (Google key, sign-in, alerts)
require_once __DIR__ . '/lists.php';
require_once __DIR__ . '/tags.php'; // compose "Save" row (CiviCRM / Chabad Mail only / don't save) + group tags
require_once __DIR__ . '/reports.php'; // Reports page
require_once __DIR__ . '/pwa.php'; // installable app (Android)
require_once __DIR__ . '/push.php'; // phone notifications
require_once __DIR__ . '/snooze.php'; // snooze // kept lists outside CiviCRM (community outreach)
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/extras.php'; // templates, person panel, resend, follow-ups, best time, this week, quiet hours, signatures per address // Settings (default From, undo time, start folder…)
require_once __DIR__ . '/person.php'; require_once __DIR__ . '/people.php'; // People folder, notes, nudge, chip scores // person popup (everything about one person + engagement)
require_once __DIR__ . '/sendjson.php'; // attachments in small pieces, send as JSON when the normal upload fails + browser error log
require_once __DIR__ . '/actlog.php'; // every action in Chabad Mail is logged and shown on Activity
require_once __DIR__ . '/gpt.php'; // ChatGPT plugin (MCP) at /m/a/<secret>: send tracked emails by asking ChatGPT
require_once __DIR__ . '/activity.php'; // Activity page (every open/click/delivery/unsubscribe/send, newest first)
require_once __DIR__ . '/prefill-forms.php'; // Gravity Forms on this site fill themselves in when someone comes from a Chabad Mail link

/* ---------- CiviCRM helpers ---------- */
/** True when CiviCRM is installed AND is the contact system (crm.php). Every CiviCRM step checks this. */
function cbm_civi() {
	static $ok = null;
	if ( null === $ok ) $ok = 'civi' === cbm_crm_mode();
	return $ok;
}
function cbm_from_list() {
	$out = cbm_civi() ? cbm_from_list_civi() : cbm_from_list_own();
	$have = array_map( 'cbm_email_of', $out );
	$names = (array) get_option( 'cbm_from_names', array() ); // display names for connected Gmail accounts that aren't CiviCRM Site Email Addresses
	if ( function_exists( 'cbm_g_accounts' ) ) foreach ( cbm_g_accounts() as $e => $a ) if ( empty( $a['error'] ) && ! in_array( $e, $have, true ) ) $out[] = ! empty( $names[ $e ] ) ? '"' . str_replace( '"', '', $names[ $e ] ) . '" <' . $e . '>' : $e;
	return $out;
}
function cbm_email_of( $hdr ) { return preg_match( '/<([^>]+)>/', (string) $hdr, $m ) ? strtolower( trim( $m[1] ) ) : strtolower( trim( (string) $hdr ) ); }
function cbm_from_list_civi() {
	$out = array();
	if ( ! cbm_civi() ) return $out;
	try { // CiviCRM 6.x keeps From addresses in SiteEmailAddress (Administer › Communications › Site Email Addresses)
		$rows = \Civi\Api4\SiteEmailAddress::get( false )->addSelect( 'display_name', 'email' )->addWhere( 'is_active', '=', true )
			->addWhere( 'domain_id', '=', 'current_domain' )->addOrderBy( 'is_default', 'DESC' )->addOrderBy( 'id' )->execute();
		foreach ( $rows as $v ) {
			if ( ! is_email( $v['email'] ) || in_array( strtolower( $v['email'] ), (array) get_option( 'cbm_hidden_from', array() ), true ) ) continue; // hidden from Chabad Mail only (still in CiviCRM)
			$n     = trim( str_replace( '"', '', (string) $v['display_name'] ) );
			$out[] = $n ? '"' . $n . '" <' . $v['email'] . '>' : $v['email'];
		}
	} catch ( Throwable $e ) { // CiviCRM 5.x: no SiteEmailAddress yet, From addresses are an option group
		try {
			$r = civicrm_api3( 'OptionValue', 'get', array( 'option_group_id' => 'from_email_address', 'is_active' => 1, 'options' => array( 'limit' => 0 ) ) );
			foreach ( $r['values'] as $v ) if ( ! empty( $v['label'] ) ) $out[] = html_entity_decode( $v['label'], ENT_QUOTES, 'UTF-8' );
		} catch ( Throwable $e2 ) {}
	}
	return $out;
}
/** From addresses when Chabad Mail keeps its own contacts: Settings → Chabad Mail → From addresses (one per line), else the site's name and admin email. */
function cbm_from_list_own() {
	$out = array();
	foreach ( (array) get_option( 'cbm_from_own', array() ) as $f ) { list( $n, $e ) = cbm_hdr_split( $f ); if ( is_email( $e ) ) $out[] = $n ? '"' . str_replace( '"', '', $n ) . '" <' . $e . '>' : $e; }
	$gm = function_exists( 'cbm_g_accounts' ) ? array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) : array();
	if ( ! $out && ! $gm ) { $e = (string) get_option( 'admin_email' ); if ( is_email( $e ) ) $out[] = '"' . str_replace( '"', '', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '" <' . $e . '>'; }
	return $out;
}
function cbm_sender_contact() {
	if ( ! cbm_civi() ) return 0;
	try {
		$r = civicrm_api3( 'UFMatch', 'get', array( 'uf_id' => get_current_user_id(), 'sequential' => 1 ) );
		if ( ! empty( $r['values'][0]['contact_id'] ) ) return (int) $r['values'][0]['contact_id'];
		$d = civicrm_api3( 'Domain', 'get', array( 'current_domain' => 1, 'sequential' => 1 ) );
		return (int) ( $d['values'][0]['contact_id'] ?? 0 );
	} catch ( Exception $e ) { return 0; }
}
/** Find the CiviCRM contact for an email. Returns [contact_id, first_name, display_name, last_name, title].
 *  A new address (not in CiviCRM) is handled by the compose "Save" choice:
 *  civi = create a CiviCRM contact (source "CB Mail"); mail = keep in Chabad Mail only ("mail-contacts"); none = don't save. */
function cbm_contact_for( $email, $typed_name, $save = 'civi' ) {
	$lp = function_exists( 'cbm_list_person' ) ? cbm_list_person( $email ) : null;
	if ( $lp && empty( $lp['soft'] ) ) return cbm_list_contact( $lp, $email ); // kept list: never touch CiviCRM
	if ( ! cbm_civi() ) return cbm_book_contact_for( $email, $typed_name, $save ); // 2.4.0: Chabad Mail's own Contacts
	try {
		$r = \Civi\Api4\Email::get( false )
			->addSelect( 'contact_id', 'contact_id.first_name', 'contact_id.last_name', 'contact_id.job_title', 'contact_id.display_name' )
			->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )
			->addOrderBy( 'is_primary', 'DESC' )->setLimit( 10 )->execute()->getArrayCopy();
		$d = function ( $v ) { return html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ); };
		// several contacts can share an address (a couple, a person and their organization): use the one whose name matches the name on the chip
		$want = strtolower( trim( preg_replace( '/^(rabbi|rebbetzin|dr\.?|mr\.?|mrs\.?|ms\.?)\s+/i', '', trim( (string) $typed_name ) ) ) );
		$pick = $r ? $r[0] : null;
		if ( '' !== $want ) foreach ( $r as $x ) if ( strtolower( trim( $d( $x['contact_id.first_name'] ) . ' ' . $d( $x['contact_id.last_name'] ) ) ) === $want ) { $pick = $x; break; }
		$r = $pick;
		if ( $r ) return array( (int) $r['contact_id'], $d( $r['contact_id.first_name'] ), $d( $r['contact_id.display_name'] ), $d( $r['contact_id.last_name'] ), $d( $r['contact_id.job_title'] ) );
	} catch ( Throwable $e ) {}
	if ( $lp && 'civi' !== $save ) return cbm_list_contact( $lp, $email ); // kept in Chabad Mail earlier and still not in CiviCRM
	if ( $lp && '' === trim( (string) $typed_name ) ) $typed_name = trim( ( ! empty( $lp['title'] ) ? $lp['title'] . ' ' : '' ) . ( $lp['name'] ?? '' ) );
	$title = preg_match( '/^(rabbi|rebbetzin)\s+/i', trim( (string) $typed_name ), $tm ) ? ucfirst( strtolower( $tm[1] ) ) : ''; // "Rabbi Dovid Cohen" → first Dovid, title Rabbi
	$parts = '' === trim( (string) $typed_name ) ? array() : preg_split( '/\s+/', trim( $title ? substr( trim( $typed_name ), strlen( $tm[0] ) ) : $typed_name ), 2 );
	if ( 'civi' === $save && cbm_civi() ) {
		try {
			$c = civicrm_api3( 'Contact', 'create', array( 'contact_type' => 'Individual', 'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '', 'job_title' => $title, 'email' => $email, 'source' => 'CB Mail' ) );
			return array( (int) $c['id'], (string) ( $parts[0] ?? '' ), $typed_name ? $typed_name : $email, (string) ( $parts[1] ?? '' ), $title );
		} catch ( Throwable $e ) {}
	}
	if ( 'mail' === $save && function_exists( 'cbm_list_remember' ) ) cbm_list_remember( $email, (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ), $title );
	return array( 0, (string) ( $parts[0] ?? '' ), $typed_name ? $typed_name : $email, (string) ( $parts[1] ?? '' ), $title );
}

/** Fill-ins in the subject and body, per person: {first_name} {last_name} {full_name} {title}. */
function cbm_fill( $s, $r, $esc ) {
	if ( function_exists( 'cbm_list_greeting' ) ) $s = cbm_list_greeting( $s, $r ); // organizations on a kept list: "Hello,"
	$first = (string) ( $r['first'] ?? '' );
	$full  = trim( (string) ( $r['name'] ?? '' ) );
	// A rabbi is always "Rabbi" + first name ("Hi Rabbi Levi,"), never the bare first name
	if ( preg_match( '/^rabbi\b/i', trim( (string) ( $r['title'] ?? '' ) ) ) ) {
		if ( '' !== $first && ! preg_match( '/^rabbi\b/i', $first ) ) $first = 'Rabbi ' . $first;
		if ( '' !== $full && ! preg_match( '/^rabbi\b/i', $full ) ) $full = 'Rabbi ' . $full;
		$s = preg_replace( '/\{title\}\s*(\{first_name\}|\{full_name\})/', '$1', (string) $s ); // "{title} {first_name}" would say "Rabbi Rabbi"
	}
	$map = array(
		'{first_name}' => '' !== $first ? $first : cbm_fallback_name(),
		'{last_name}'  => (string) ( $r['last'] ?? '' ),
		'{full_name}'  => '' !== $full ? $full : ( '' !== $first ? $first : cbm_fallback_name() ),
		'{title}'      => (string) ( $r['title'] ?? '' ),
	);
	if ( $esc ) $map = array_map( 'esc_html', $map );
	$out = strtr( (string) $s, $map );
	return preg_replace( '/  +/', ' ', $out ); // an empty {title} leaves no double space ("Dear  Ryan")
}

function cbm_text( $html ) {
	$h = preg_replace( '#<a\b[^>]*href=(["\'])(https?://[^"\']+)\1[^>]*>(.*?)</a>#is', '$3 ($2)', $html );
	$h = preg_replace( '#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', "\n", $h );
	$h = preg_replace( '#<li\b[^>]*>#i', '- ', $h );
	$h = preg_replace( array( '#<blockquote\b[^>]*>#i', '#</blockquote\s*>#i' ), array( "\n\x01\n", "\n\x02\n" ), $h ); // quoted text → "> " lines
	$h = html_entity_decode( wp_strip_all_tags( $h, false ), ENT_QUOTES, 'UTF-8' );
	if ( false !== strpos( $h, "\x01" ) ) {
		$out = array(); $depth = 0;
		foreach ( explode( "\n", $h ) as $line ) {
			if ( "\x01" === trim( $line ) ) { $depth++; continue; }
			if ( "\x02" === trim( $line ) ) { $depth = max( 0, $depth - 1 ); continue; }
			$tl    = trim( preg_replace( '/[\x{00A0}\x{200B}\s]+/u', ' ', $line ) );
			$out[] = $depth ? str_repeat( '>', $depth ) . ( '' === $tl ? '' : ' ' . $tl ) : $line;
		}
		$h = implode( "\n", $out );
		$h = preg_replace( "/(\n>+)(?:\\1)+(?=\n)/", '$1', $h ); // no runs of empty "> " lines
	}
	return trim( preg_replace( "/\n{3,}/", "\n\n", $h ) );
}

/* ---------- REST API (admins only) ---------- */
add_action( 'rest_api_init', function () {
	$perm = 'cbm_can';
	$r    = function ( $route, $method, $cb ) use ( $perm ) {
		register_rest_route( 'cbmail/v1', $route, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ) );
	};
	$r( '/boot', 'GET', 'cbm_r_boot' );
	$r( '/contacts', 'GET', 'cbm_r_contacts' );
	$r( '/messages', 'GET', 'cbm_r_messages' );
	$r( '/messages/(?P<id>\d+)', 'GET', 'cbm_r_message' );
	$r( '/send', 'POST', 'cbm_r_send_draft' );
	$r( '/signature', 'POST', 'cbm_r_signature' );
	$r( '/lookup', 'POST', 'cbm_r_lookup' );
	$r( '/person', 'POST', 'cbm_r_person' );
	$r( '/seen-all', 'POST', function () { global $wpdb; $t = cbm_t(); $wpdb->query( "UPDATE {$t['b']} SET seen_at = UTC_TIMESTAMP()" ); cbm_pref( 'cbm_failed_seen', current_time( 'mysql', true ) ); cbm_pref( 'cbm_unsub_seen', current_time( 'mysql', true ) ); return array( 'counts' => cbm_counts() ); } );
	$r( '/failed-seen', 'POST', function () { cbm_pref( 'cbm_failed_seen', current_time( 'mysql', true ) ); return array( 'counts' => cbm_counts() ); } ); // opened the Failed folder
} );

function cbm_r_boot() {
	$u = wp_get_current_user();
	return array(
		'from'      => cbm_from_list(),
		'last_from' => (string) cbm_pref( 'cbm_from' ),
		'default_from' => cbm_default_from(),
		'settings'  => cbm_settings(),
		'sigs'      => function_exists( 'cbm_sigs' ) ? cbm_sigs() : array(),
		'thisweek'  => function_exists( 'cbm_thisweek_count' ) ? cbm_thisweek_count() : 0,
		'best'      => function_exists( 'cbm_best_times' ) ? cbm_best_times()['best_hour'] : null,
		'signature' => (string) cbm_pref( 'cbm_signature' ),
		'name'      => $u->ID ? $u->display_name : 'Chabad Mail',
		'counts'    => cbm_counts(),
		'scheduled' => function_exists( 'cbm_sched_count' ) ? cbm_sched_count() : 0,
		'drafts'    => function_exists( 'cbm_draft_count' ) ? cbm_draft_count() : 0,
		'gmail'     => array_keys( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) ),
		'gunread'   => array_sum( cbm_g_unread( array_keys( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) ) ) ),
		'admin'     => current_user_can( 'manage_options' ),
		'outname'   => function_exists( 'cbm_out_name' ) ? cbm_out_name() : 'SMTP2GO',
		'tags'      => function_exists( 'cbm_tag_names' ) ? cbm_tag_names() : array(),
		'crm'       => cbm_crm_mode(), // 2.4.0: 'civi' or 'own' (Contacts)
		'sa'        => defined( 'CBM_STANDALONE' ), // 2.4.0: running without WordPress
	);
}

function cbm_counts() {
	global $wpdb;
	$t = cbm_t();
	$d = (int) CBM_NEW_DAYS;
	$r = $wpdb->get_row( "SELECT COUNT(*) sent, SUM(o > 0) opened, SUM(o = 0 AND f < n) unopened, SUM(c > 0) clicked, SUM(f > 0) failed,
		SUM(lo > IFNULL(seen, '1970-01-01') AND lo > UTC_TIMESTAMP() - INTERVAL $d DAY) new_opened,
		SUM(lc > IFNULL(seen, '1970-01-01') AND lc > UTC_TIMESTAMP() - INTERVAL $d DAY) new_clicked
		FROM (SELECT b.id, b.seen_at seen, COUNT(*) n, SUM(m.opens > 0) o, SUM(m.clicks) c, SUM(m.status = 'failed' OR m.delivery IN ('bounced', 'rejected')) f, MAX(m.last_open) lo, MAX(m.last_click) lc
			FROM {$t['b']} b JOIN {$t['m']} m ON m.batch_id = b.id GROUP BY b.id) x", ARRAY_A );
	$r = array_map( 'intval', (array) $r );
	// the Failed number = emails with a failure (not sent / bounced / rejected) newer than when you last opened Failed (pref
	// cbm_failed_seen, UTC).
	$fs = (string) cbm_pref( 'cbm_failed_seen' );
	$r['new_failed'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT batch_id) FROM {$t['m']}
		WHERE (status = 'failed' AND sent_at > %s) OR (delivery IN ('bounced', 'rejected') AND IFNULL(delivery_at, sent_at) > %s)", '' !== $fs ? $fs : '1970-01-01', '' !== $fs ? $fs : '1970-01-01' ) );
	$r['unsub']     = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cbm_unsub' ); // Unsubscribed folder
	$r['new_unsub'] = function_exists( 'cbm_unsub_new_count' ) ? cbm_unsub_new_count() : 0;
	$r['new_activity'] = function_exists( 'cbm_act_new_count' ) ? cbm_act_new_count() : 0; // Activity page badge
	return $r;
}

function cbm_r_signature( WP_REST_Request $req ) {
	$for = cbm_email_of( (string) $req['for'] ); // a signature for one From address ('' = the default for all)
	if ( '' !== $for && is_email( $for ) ) {
		$s = cbm_sigs(); $v = wp_kses_post( (string) $req['signature'] );
		if ( '' === trim( wp_strip_all_tags( $v ) ) && false === strpos( $v, '<img' ) && empty( $req['blank'] ) ) unset( $s[ $for ] ); else $s[ $for ] = $v;
		cbm_pref( 'cbm_sigs', $s );
		return array( 'ok' => true, 'sigs' => $s );
	}
	cbm_pref( 'cbm_signature', wp_kses_post( (string) $req['signature'] ) );
	return array( 'ok' => true );
}

function cbm_r_contacts( WP_REST_Request $req ) {
	$q = trim( (string) $req['q'] );
	if ( mb_strlen( $q ) < 2 ) return array();
	if ( ! cbm_civi() ) return array_merge( function_exists( 'cbm_group_matches' ) ? cbm_group_matches( $q ) : array(), cbm_book_suggest( $q ) );
	$like = '%' . $q . '%';
	try {
		$rows = \Civi\Api4\Email::get( false )
			->addSelect( 'email', 'on_hold', 'contact_id', 'contact_id.display_name', 'contact_id.first_name' )
			->addWhere( 'contact_id.is_deleted', '=', false )->addWhere( 'contact_id.is_deceased', '=', false )
			->addClause( 'OR', array( 'email', 'LIKE', $like ), array( 'contact_id.display_name', 'LIKE', $like ), array( 'contact_id.sort_name', 'LIKE', $like ) )
			->addOrderBy( 'contact_id.display_name' )->setLimit( 25 )->execute();
	} catch ( Exception $e ) { return array(); }
	$out = array();
	foreach ( $rows as $x ) {
		$k = strtolower( $x['email'] );
		if ( isset( $out[ $k ] ) ) continue; // same address on duplicate contacts: show once
		$out[ $k ] = array( 'email' => $x['email'], 'name' => html_entity_decode( (string) $x['contact_id.display_name'], ENT_QUOTES, 'UTF-8' ), 'contact_id' => (int) $x['contact_id'], 'on_hold' => (bool) $x['on_hold'] );
	}
	return array_merge( function_exists( 'cbm_group_matches' ) ? cbm_group_matches( $q ) : array(), array_slice( array_values( $out ), 0, 10 ) ); // groups (tags.php) first
}

function cbm_r_messages( WP_REST_Request $req ) {
	global $wpdb;
	$t     = cbm_t();
	$box   = (string) $req['box'];
	$q     = trim( (string) $req['q'] );
	$page  = max( 1, (int) $req['page'] );
	$where = '1=1';
	if ( '' !== $q ) {
		$l     = '%' . $wpdb->esc_like( $q ) . '%';
		$where = $wpdb->prepare( '(b.subject LIKE %s OR b.body_html LIKE %s OR m.email LIKE %s OR m.name LIKE %s)', $l, $l, $l, $l );
	}
	// All tracked, Opened, Not opened yet, Clicked a link and Failed show the last 7 days; a "7 days / All" toggle (older=1) shows
	// everything. A search always looks at everything.
	$having = array( 'opened' => 'opens > 0', 'unopened' => 'opens = 0 AND failed < n', 'clicked' => 'clicks > 0', 'failed' => 'failed > 0' );
	$hv     = isset( $having[ $box ] ) ? 'HAVING ' . $having[ $box ] : '';
	$recent = ( 'sent' === $box || isset( $having[ $box ] ) ) && '' === $q && empty( $req['older'] );
	$older  = 0;
	if ( $recent ) {
		$cut    = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$older  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT b.id, SUM(m.kind <> 'all') n, SUM(m.opens) opens, SUM(m.clicks) clicks,
			SUM(m.status = 'failed' OR m.delivery IN ('bounced', 'rejected')) failed FROM {$t['b']} b JOIN {$t['m']} m ON m.batch_id = b.id
			WHERE b.created_at < %s GROUP BY b.id $hv) x", $cut ) );
		$where .= $wpdb->prepare( ' AND b.created_at >= %s', $cut );
	}
	$off    = ( $page - 1 ) * 25;
	$rows   = $wpdb->get_results( "SELECT b.id, b.subject, b.created_at, b.attachments, LEFT(b.body_html, 1500) body,
		SUM(m.kind <> 'all') n, SUM(m.opens > 0 AND m.kind <> 'all') opened, SUM(m.kind = 'all') grp, b.via, SUM(m.opens) opens, SUM(m.clicks) clicks, SUM(m.uclicks) uclicks, SUM(m.uopens) uopens, SUM(m.status = 'failed' OR m.delivery IN ('bounced', 'rejected')) failed, SUM(m.delivery = 'delivered') delivered,
		GROUP_CONCAT(IF(m.kind = 'all', NULL, IF(m.name = '', m.email, m.name)) ORDER BY m.id SEPARATOR ', ') names, MIN(IF(m.kind = 'all', NULL, m.email)) pe,
		GREATEST(IFNULL(MAX(m.last_open), '1970-01-01'), IFNULL(MAX(m.last_click), '1970-01-01')) last_act,
		(MAX(m.last_open) > IFNULL(b.seen_at, '1970-01-01') AND MAX(m.last_open) > UTC_TIMESTAMP() - INTERVAL " . (int) CBM_NEW_DAYS . " DAY) new_open,
		(MAX(m.last_click) > IFNULL(b.seen_at, '1970-01-01') AND MAX(m.last_click) > UTC_TIMESTAMP() - INTERVAL " . (int) CBM_NEW_DAYS . " DAY) new_click
		FROM {$t['b']} b JOIN {$t['m']} m ON m.batch_id = b.id WHERE $where GROUP BY b.id $hv ORDER BY b.id DESC LIMIT 26 OFFSET $off", ARRAY_A );
	$more = count( $rows ) > 25;
	$out  = array();
	foreach ( array_slice( $rows, 0, 25 ) as $r ) {
		$out[] = array(
			'id'       => (int) $r['id'],
			'subject'  => $r['subject'],
			'snippet'  => mb_substr( trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( array( '<br', '</div>', '</p>' ), array( ' <br', ' </div>', ' </p>' ), $r['body'] ) ), ENT_QUOTES, 'UTF-8' ) ) ), 0, 160 ),
			'date'     => $r['created_at'] . 'Z',
			'names'    => $r['names'],
			'pe'       => 1 === (int) $r['n'] ? strtolower( (string) $r['pe'] ) : '', // one person → their name opens the person popup
			'n'        => (int) $r['n'],
			'opened'   => (int) $r['opened'],
			'opens'    => (int) $r['opens'],
			'clicks'   => (int) $r['clicks'],
			'uclicks'  => (int) $r['uclicks'],
			'uopens'   => (int) $r['uopens'],
			'failed'   => (int) $r['failed'],
			'delivered' => (int) $r['delivered'],
			'group'    => (int) $r['grp'] > 0,
			'via'      => $r['via'],
			'attach'   => count( (array) json_decode( $r['attachments'], true ) ),
			'last_act' => '1970-01-01 00:00:00' === $r['last_act'] ? null : $r['last_act'] . 'Z',
			'new_open' => (bool) $r['new_open'],
			'new_click' => (bool) $r['new_click'],
		);
	}
	return array( 'items' => $out, 'more' => $more, 'counts' => cbm_counts(), 'older' => $older );
}

function cbm_r_message( WP_REST_Request $req ) {
	global $wpdb;
	$t = cbm_t();
	$b = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['b']} WHERE id = %d", (int) $req['id'] ), ARRAY_A );
	if ( ! $b ) return new WP_Error( 'cbm', 'Not found', array( 'status' => 404 ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$t['b']} SET seen_at = UTC_TIMESTAMP() WHERE id = %d", $b['id'] ) );
	$ms   = $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, contact_id, email, name, status, error, delivery, delivery_at, delivery_note, activity_id, opens, clicks, uopens, uclicks, first_open, last_open, last_click, sent_at FROM {$t['m']} WHERE batch_id = %d ORDER BY id", $b['id'] ), ARRAY_A );
	$ids  = array_map( 'intval', wp_list_pluck( $ms, 'id' ) );
	$evs  = $ids ? $wpdb->get_results( "SELECT msg_id, type, link_index, url, client, ua, ip, country, host, city, region, postal, tz, lat, lon, asn, isp, lang, ref, verdict, reason, auto, created_at FROM {$t['e']} WHERE msg_id IN (" . implode( ',', $ids ) . ') ORDER BY id DESC LIMIT 300', ARRAY_A ) : array();
	$z    = function ( $d ) { return $d ? $d . 'Z' : null; };
	$recips = array();
	$group  = null;
	foreach ( $ms as $m ) {
		if ( 'all' === $m['kind'] ) { $group = array( 'id' => (int) $m['id'], 'opens' => (int) $m['opens'], 'clicks' => (int) $m['clicks'], 'uopens' => (int) $m['uopens'], 'uclicks' => (int) $m['uclicks'], 'last_open' => $z( $m['last_open'] ), 'last_click' => $z( $m['last_click'] ) ); continue; }
		$recips[] = array(
			'id' => (int) $m['id'], 'kind' => $m['kind'], 'email' => $m['email'], 'name' => $m['name'], 'status' => $m['status'], 'error' => $m['error'],
			'delivery' => $m['delivery'], 'delivery_at' => $z( $m['delivery_at'] ), 'delivery_note' => $m['delivery_note'],
			'opens' => (int) $m['opens'], 'clicks' => (int) $m['clicks'], 'uopens' => (int) $m['uopens'], 'uclicks' => (int) $m['uclicks'], 'first_open' => $z( $m['first_open'] ), 'last_open' => $z( $m['last_open'] ),
			'last_click' => $z( $m['last_click'] ), 'sent_at' => $z( $m['sent_at'] ),
			'civi' => $m['contact_id'] && cbm_civi() ? admin_url( 'admin.php?page=CiviCRM&q=civicrm/contact/view&reset=1&cid=' . (int) $m['contact_id'] ) : null,
		);
	}
	$events = array();
	foreach ( $evs as $e ) {
		$fin = $e['url'] ? cbm_dest_of( $e['url'] ) : null; // an old tracking link quoted from an earlier email → where it really goes
		$events[] = array( 'msg_id' => (int) $e['msg_id'], 'type' => $e['type'], 'url' => $fin ? $fin : ( $e['url'] ? cbm_unsafe( $e['url'] ) : $e['url'] ), 'via_old' => (bool) $fin, 'link' => null === $e['link_index'] ? null : (int) $e['link_index'],
			'client' => $e['client'], 'ua' => $e['ua'], 'ip' => $e['ip'], 'country' => $e['country'], 'host' => $e['host'], 'verdict' => $e['verdict'] ? $e['verdict'] : ( $e['auto'] ? 'auto' : '' ), 'reason' => $e['reason'],
			'where' => in_array( $e['type'], array( 'open', 'click' ), true ) ? cbm_where( $e ) : null,
			'auto' => (bool) $e['auto'], 'at' => $e['created_at'] . 'Z', 'sec' => max( 0, strtotime( $e['created_at'] . ' UTC' ) - strtotime( $b['created_at'] . ' UTC' ) ) );
	}
	if ( function_exists( 'cbm_last_place' ) ) { // opens whose address is not the reader's (Gmail, Yahoo, Apple, data centers) also show the person's last known place
		$em = array(); $need = array();
		foreach ( $ms as $m ) if ( 'all' !== $m['kind'] ) $em[ (int) $m['id'] ] = strtolower( (string) $m['email'] );
		$hid = function ( $ev ) use ( $em ) { return ! empty( $ev['where'] ) && 'auto' !== $ev['verdict'] && ! in_array( $ev['where']['kind'], array( 'real', 'mobile', '' ), true ) && isset( $em[ $ev['msg_id'] ] ); };
		foreach ( $events as $ev ) if ( $hid( $ev ) ) $need[ $em[ $ev['msg_id'] ] ] = 1;
		$last = $need ? cbm_last_place( array_keys( $need ) ) : array();
		foreach ( $events as $k => $ev ) if ( $hid( $ev ) && isset( $last[ $em[ $ev['msg_id'] ] ] ) ) $events[ $k ]['where']['last'] = $last[ $em[ $ev['msg_id'] ] ];
	}
	$user = get_userdata( (int) $b['sent_by'] );
	return array(
		'id' => (int) $b['id'], 'subject' => $b['subject'], 'from' => $b['from_header'], 'html' => $b['body_html'], 'date' => $b['created_at'] . 'Z',
		'sent_by' => $user ? $user->display_name : preg_replace( '#^https://|/$#', '', cbm_app_url() ), 'attachments' => array_values( array_map( function ( $a ) { return array( 'name' => $a['name'], 'size' => $a['size'] ); }, (array) json_decode( $b['attachments'], true ) ) ),
		'recipients' => $recips, 'events' => $events, 'group' => $group, 'via' => $b['via'], 'separate' => ! empty( $b['separate'] ), 'gthread' => (string) ( $b['gmail_thread'] ?? '' ),
	);
}

function cbm_r_send( WP_REST_Request $req ) {
	global $wpdb;
	ignore_user_abort( true ); // keep sending even if the browser or Cloudflare (100 s limit) stops waiting
	$t    = cbm_t();
	$from = (string) $req['from'];
	foreach ( cbm_from_list() as $f ) if ( cbm_email_of( $f ) === cbm_email_of( $from ) ) { $ok_from = $f; break; } // match by address, so drafts/schedules saved before a name change still send with the current name
	if ( empty( $ok_from ) ) return new WP_Error( 'cbm', 'Choose a From address.', array( 'status' => 400 ) );
	$from = $ok_from;
	$to = array(); // email (lowercase) => person; the same address in To and Cc/Bcc is sent once (To wins, then Cc)
	foreach ( array( 'to', 'cc', 'bcc' ) as $kind ) {
		foreach ( (array) json_decode( (string) $req[ $kind ], true ) as $r ) {
			$e = sanitize_email( $r['email'] ?? '' );
			if ( $e && is_email( $e ) && ! isset( $to[ strtolower( $e ) ] ) ) $to[ strtolower( $e ) ] = array( 'email' => $e, 'name' => sanitize_text_field( $r['name'] ?? '' ), 'kind' => $kind );
		}
	}
	if ( ! $to ) return new WP_Error( 'cbm', 'Add at least one recipient.', array( 'status' => 400 ) );
	$cbm_max = ! empty( $req['separate'] ) ? CBM_MAX_SEP : CBM_MAX_TO;
	if ( count( $to ) > $cbm_max ) return new WP_Error( 'cbm', 'Up to ' . $cbm_max . ' recipients at a time' . ( $cbm_max === CBM_MAX_TO ? ' (up to ' . CBM_MAX_SEP . ' with “Send separately”)' : '' ) . '.' . ( cbm_civi() ? ' For more, use a CiviMail mailing.' : '' ), array( 'status' => 400 ) );
	$subject = trim( sanitize_text_field( (string) $req['subject'] ) );
	$html    = trim( cbm_kses( (string) $req['html'] ) );
	if ( '' === wp_strip_all_tags( $html ) && '' === $subject ) return new WP_Error( 'cbm', 'The message is empty.', array( 'status' => 400 ) );

	// attachments
	$files = $req->get_file_params();
	$atts  = array();
	$total = 0;
	if ( isset( $GLOBALS['cbm_cron_atts'] ) ) {   // a scheduled send: attachments were saved when it was scheduled (set only by cbm_sched_run, never by a request)
		$atts = array_values( array_filter( (array) $GLOBALS['cbm_cron_atts'], function ( $a ) { return ! empty( $a['path'] ) && 0 === strpos( realpath( $a['path'] ), realpath( CBM_FILES ) ) && is_file( $a['path'] ); } ) );
	} else {
	if ( (int) $req['draft_id'] && function_exists( 'cbm_draft_atts' ) ) {   // attachments already saved with the draft (kept ones only)
		$atts  = cbm_draft_atts( (int) $req['draft_id'], (array) json_decode( (string) $req['keep_atts'], true ) );
		$total = array_sum( array_column( $atts, 'size' ) );
	}
	if ( ! empty( $files['files']['name'] ) ) {
		$dir = CBM_FILES . '/' . gmdate( 'Y/m' ) . '/' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		foreach ( (array) $files['files']['name'] as $k => $name ) {
			if ( UPLOAD_ERR_OK !== $files['files']['error'][ $k ] ) return new WP_Error( 'cbm', 'An attachment did not upload. Try again.', array( 'status' => 400 ) );
			$total += (int) $files['files']['size'][ $k ];
			if ( $total > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
			$clean = sanitize_file_name( $name );
			$path  = $dir . '/' . $clean;
			$tmpf  = $files['files']['tmp_name'][ $k ];
			$moved = ! empty( $GLOBALS['cbm_json_tmp'][ $tmpf ] ) ? rename( $tmpf, $path ) : move_uploaded_file( $tmpf, $path ); // JSON sends (sendjson.php)
			if ( ! $moved ) return new WP_Error( 'cbm', 'Could not save an attachment.', array( 'status' => 500 ) );
			$type   = wp_check_filetype( $clean );
			$atts[] = array( 'path' => $path, 'name' => $clean, 'size' => (int) $files['files']['size'][ $k ], 'mime' => $type['type'] ? $type['type'] : 'application/octet-stream' );
		}
	}
	}

	// "Send later": save it for the scheduler instead of sending now
	if ( '' !== (string) $req['send_at'] && ! isset( $GLOBALS['cbm_cron_atts'] ) ) return cbm_sched_store( $req, $atts );
	$save = function_exists( 'cbm_save_mode' ) ? cbm_save_mode( $req['save'] ) : 'civi'; // compose "Save" row (tags.php)
	$tag  = trim( sanitize_text_field( (string) $req['tag'] ) );

	// tracked links: every http(s) link becomes /m/c/<token>/<n>
	$base = cbm_track_base( $from );
	list( $html, $tpl, $links ) = cbm_wrap_links( $html, $base );
	// list emails (with an {unsubscribe} link) skip people who unsubscribed from this sending domain
	$unsub   = cbm_unsub_has( $html );
	$skipped = $unsub ? cbm_unsub_filter( $to, $from ) : array();
	if ( $unsub && ! $to ) return new WP_Error( 'cbm', 'Not sent: everyone on this email unsubscribed from ' . cbm_unsub_list( $from ) . ' emails.', array( 'status' => 400 ) );

	$now = current_time( 'mysql', true );
	$wpdb->insert( $t['b'], array(
		'sent_by' => get_current_user_id(), 'from_header' => $from, 'subject' => $subject, 'body_html' => $html,
		'links' => wp_json_encode( $links ), 'attachments' => wp_json_encode( $atts ), 'created_at' => $now,
	) );
	$batch = (int) $wpdb->insert_id;
	cbm_pref( 'cbm_from', $from );
	$sender = cbm_sender_contact();
	$mail_atts = array_map( function ( $a ) { return array( 'fullPath' => $a['path'], 'mime_type' => $a['mime'], 'cleanName' => $a['name'] ); }, $atts );
	if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );

	// Like Gmail: everyone sees the To and Cc lines, Bcc stays hidden. Each person still gets a separate copy
	// (same headers, own envelope recipient) so opens and clicks can be tracked per person.
	foreach ( $to as $k => $r ) {
		list( $cid, $first, $display, $last, $title ) = cbm_contact_for( $r['email'], $r['name'], $save );
		$to[ $k ]['last']  = $last;
		$to[ $k ]['title'] = $title;
		$to[ $k ]['cid']   = $cid;
		$to[ $k ]['first'] = $first ? $first : cbm_fallback_name();
		$to[ $k ]['name']  = $r['name'] ? $r['name'] : ( $display !== $r['email'] ? $display : '' );
	}
	if ( '' !== $tag && function_exists( 'cbm_tag_apply' ) ) cbm_tag_apply( $tag, $to ); // save this group under the tag (CiviCRM tag + Chabad Mail list)
	$hdr = array( 'to' => array(), 'cc' => array() );
	foreach ( $to as $r ) if ( 'bcc' !== $r['kind'] ) $hdr[ $r['kind'] ][] = cbm_addr( $r['name'], $r['email'] );
	$to_hdr = implode( ', ', $hdr['to'] );
	$cc_hdr = implode( ', ', $hdr['cc'] );

	$from_email = cbm_email_of( $from );
	// "Send separately": every person gets their own email with only their own address on it.
	$separate = ! empty( $req['separate'] ) && count( $to ) > 1;
	if ( $separate ) $wpdb->update( $t['b'], array( 'separate' => 1 ), array( 'id' => $batch ) );
	if ( function_exists( 'cbm_g_has' ) && cbm_g_has( $from_email ) ) {
		if ( ! $separate ) { $one = cbm_send_gmail( compact( 'from', 'from_email', 'to', 'to_hdr', 'cc_hdr', 'subject', 'html', 'tpl', 'base', 'mail_atts', 'atts', 'batch', 'now', 'sender' ), $req ); if ( is_array( $one ) ) $one['skipped'] = $skipped; return $one; }
		$sent = 0; $failed = array(); $plain = new WP_REST_Request( 'POST' ); // no reply threading when sending one by one
		$n = 0;
		foreach ( $to as $r ) {
			if ( $n++ ) usleep( 700000 ); // pace to ~85 a minute: Gmail's per-minute quota stops a send after about 99
			if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
			$r['kind'] = 'to';
			$one = cbm_send_gmail( array( 'from' => $from, 'from_email' => $from_email, 'to' => array( $r ), 'to_hdr' => cbm_addr( $r['name'], $r['email'] ), 'cc_hdr' => '',
				'subject' => $subject, 'html' => $html, 'tpl' => $tpl, 'base' => $base, 'mail_atts' => $mail_atts, 'atts' => $atts, 'batch' => $batch, 'now' => $now, 'sender' => $sender ), $plain );
			if ( is_wp_error( $one ) ) $failed[] = $r['email']; else $sent++;
		}
		if ( ! $sent ) return new WP_Error( 'cbm', 'Gmail did not send the messages.', array( 'status' => 502 ) );
		return array( 'id' => $batch, 'sent' => $sent, 'failed' => $failed, 'via' => 'gmail', 'separate' => true, 'skipped' => $skipped );
	}
	$wpdb->update( $t['b'], array( 'via' => 'smtp2go' ), array( 'id' => $batch ) );

	$sent = 0;
	$failed = array();
	foreach ( $to as $r ) {
		$cid     = $r['cid'];
		$first   = $r['first'];
		$name    = $r['name'];
		$token   = wp_generate_password( 20, false );
		$subj    = cbm_fill( $subject, $r, false );
		$clean   = cbm_fill( $html, $r, true );
		$body    = str_replace( '%%CBM_TOKEN%%', $token, cbm_fill( $tpl, $r, true ) );
		if ( $unsub ) { $body = cbm_unsub_apply( $body, $base, $token ); $clean = cbm_unsub_apply( $clean, $base, $token ); }
		$doc     = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0">'
			. '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222222">' . $body . '</div>'
			. '<img src="' . esc_url( $base . 'o/' . $token ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0"></body></html>';
		$params  = array( 'from' => $from, 'subject' => $subj, 'html' => $doc, 'text' => cbm_text( $clean ), 'attachments' => $mail_atts, 'cbm_mid' => '<cbm-' . $token . '@' . preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) ) . '>' );
		if ( $unsub ) cbm_unsub_headers( $params, $base, $token );
		$err     = null;
		$ok      = $separate ? cbm_mail_one( $r['email'], cbm_addr( $name, $r['email'] ), '', $params, $err ) : cbm_mail_one( $r['email'], $to_hdr, $cc_hdr, $params, $err );
		$act     = 0;
		if ( $ok && $cid && cbm_civi() ) {
			try {
				$a   = civicrm_api3( 'Activity', 'create', array( 'activity_type_id' => 'Email', 'status_id' => 'Completed', 'subject' => $subj, 'details' => $clean, 'source_contact_id' => $sender ? $sender : $cid, 'target_contact_id' => $cid, 'activity_date_time' => current_time( 'YmdHis' ) ) );
				$act = (int) $a['id'];
			} catch ( Exception $e ) {}
		}
		$wpdb->insert( $t['m'], array(
			'batch_id' => $batch, 'kind' => $separate ? 'to' : $r['kind'], 'token' => $token, 'contact_id' => $cid, 'email' => $r['email'], 'name' => $name,
			'status' => $ok ? 'sent' : 'failed', 'error' => $ok ? null : ( $err ? $err : 'The mail server did not accept the message.' ), 'activity_id' => $act, 'sent_at' => $now,
		) );
		if ( $ok ) $sent++; else $failed[] = $r['email'];
	}
	return array( 'id' => $batch, 'sent' => $sent, 'failed' => $failed, 'separate' => $separate, 'skipped' => $skipped );
}

function cbm_addr( $name, $email ) {
	$n = trim( str_replace( array( '"', '\\', '<', '>', "\r", "\n" ), '', (string) $name ) );
	return $n ? '"' . $n . '" <' . $email . '>' : '<' . $email . '>';
}

/** Send one copy: headers show the shared To/Cc lists, but SMTP delivers it only to $envelope. */
function cbm_mail_one( $envelope, $to_hdr, $cc_hdr, $params, &$err ) {
	if ( ! cbm_civi() ) return cbm_mail_one_own( $envelope, $to_hdr, $cc_hdr, $params, $err ); // 2.4.0: mailer.php
	$params['toName']  = '';
	$params['toEmail'] = $to_hdr ? $to_hdr : '<' . $envelope . '>';
	if ( $cc_hdr ) $params['cc'] = $cc_hdr;
	try {
		list( $headers, $message ) = CRM_Utils_Mail::setEmailHeaders( $params );
	} catch ( Throwable $e ) {
		$err = $e->getMessage();
		return false;
	}
	if ( ! $to_hdr ) $headers['To'] = 'undisclosed-recipients:;';
	if ( ! empty( $params['cbm_mid'] ) ) $headers['Message-ID'] = $params['cbm_mid']; // lets SMTP2GO webhook events find this copy
	if ( ! empty( $params['cbm_extra'] ) ) foreach ( (array) $params['cbm_extra'] as $hk => $hv ) $headers[ $hk ] = $hv; // List-Unsubscribe etc.
	unset( $headers['Bcc'] );
	for ( $try = 1; $try <= 2; $try++ ) { // one retry on a fresh connection
		$mailer = \Civi::service( 'pear_mail' );
		try {
			$res = $mailer->send( array( $envelope ), $headers, $message );
			if ( ! is_a( $res, 'PEAR_Error' ) ) return true;
			$err = $res->getMessage();
		} catch ( Throwable $e ) {
			$err = $e->getMessage();
		}
		if ( is_callable( array( $mailer, 'disconnect' ) ) ) { try { $mailer->disconnect(); } catch ( Throwable $e ) {} }
	}
	\Civi::log()->error( 'CB Mail: could not send to ' . $envelope . ': ' . $err );
	return false;
}

/**
 * Gmail sending: like Gmail itself, one email goes to everyone (To, Cc, Bcc), so it lands once in that account's Sent
 * folder and replies thread normally. With one recipient it is tracked for that person; with several, opens and clicks
 * are counted for the email as a whole (a row with kind 'all').
 */
function cbm_send_gmail( $v, WP_REST_Request $req ) {
	global $wpdb;
	$t      = cbm_t();
	$to     = array_values( $v['to'] );
	$single = 1 === count( $to );
	$token  = wp_generate_password( 20, false );
	$who    = $single ? $to[0] : array( 'first' => 'everyone', 'name' => 'everyone' ); // one shared email: no personal fill-ins
	$subj   = cbm_fill( $v['subject'], $who, false );
	$clean  = cbm_fill( $v['html'], $who, true );
	$body   = str_replace( '%%CBM_TOKEN%%', $token, cbm_fill( $v['tpl'], $who, true ) );
	$unsub  = cbm_unsub_has( $v['tpl'] );
	if ( $unsub ) { $body = cbm_unsub_apply( $body, $v['base'], $token ); $clean = cbm_unsub_apply( $clean, $v['base'], $token ); }
	$doc    = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0">'
		. '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222222">' . $body . '</div>'
		. '<img src="' . esc_url( $v['base'] . 'o/' . $token ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0"></body></html>';
	$bcc = array();
	foreach ( $to as $r ) if ( 'bcc' === $r['kind'] ) $bcc[] = cbm_addr( $r['name'], $r['email'] );
	$params = array(
		'from' => $v['from'], 'subject' => $subj, 'html' => $doc, 'text' => cbm_text( $clean ), 'attachments' => $v['mail_atts'],
		'toName' => '', 'toEmail' => $v['to_hdr'] ? $v['to_hdr'] : 'undisclosed-recipients:;', 'cbm_extra' => array(),
	);
	if ( $v['cc_hdr'] ) $params['cc'] = $v['cc_hdr'];
	if ( $bcc ) $params['bcc'] = implode( ', ', $bcc );
	if ( ! $v['to_hdr'] ) $params['cbm_extra']['To'] = 'undisclosed-recipients:;';
	if ( $unsub ) cbm_unsub_headers( $params, $v['base'], $token );
	$thread = '';
	$reply  = (array) json_decode( (string) $req['reply'], true );
	if ( ! empty( $reply['mid'] ) && preg_match( '/^<[^<>\s]+>$/', $reply['mid'] ) ) {
		$params['cbm_extra']['In-Reply-To'] = $reply['mid'];
		$params['cbm_extra']['References']  = trim( preg_replace( '/[^\x21-\x7e ]/', '', (string) ( $reply['refs'] ?? '' ) ) . ' ' . $reply['mid'] );
		if ( ( $reply['acct'] ?? '' ) === $v['from_email'] && preg_match( '/^[0-9a-f]{6,40}$/i', (string) ( $reply['thread'] ?? '' ) ) ) $thread = $reply['thread'];
	}
	$res = cbm_g_send( $v['from_email'], $params, $thread );
	$ok  = ! is_wp_error( $res );
	$err = $ok ? null : $res->get_error_message();
	$wpdb->update( $t['b'], array( 'via' => 'gmail', 'gmail_thread' => $ok ? (string) ( $res['threadId'] ?? '' ) : '' ), array( 'id' => $v['batch'] ) );
	if ( ! $single ) {
		$wpdb->insert( $t['m'], array( 'batch_id' => $v['batch'], 'kind' => 'all', 'token' => $token, 'contact_id' => 0, 'email' => '', 'name' => 'Everyone', 'status' => $ok ? 'sent' : 'failed', 'error' => $err, 'activity_id' => 0, 'sent_at' => $v['now'] ) );
	}
	$failed = array();
	foreach ( $to as $i => $r ) {
		$act = 0;
		if ( $ok && $r['cid'] && cbm_civi() ) {
			try {
				$a   = civicrm_api3( 'Activity', 'create', array( 'activity_type_id' => 'Email', 'status_id' => 'Completed', 'subject' => $subj, 'details' => $clean, 'source_contact_id' => $v['sender'] ? $v['sender'] : $r['cid'], 'target_contact_id' => $r['cid'], 'activity_date_time' => current_time( 'YmdHis' ) ) );
				$act = (int) $a['id'];
			} catch ( Exception $e ) {}
		}
		$wpdb->insert( $t['m'], array(
			'batch_id' => $v['batch'], 'kind' => $r['kind'], 'token' => $single ? $token : wp_generate_password( 20, false ), 'contact_id' => $r['cid'], 'email' => $r['email'], 'name' => $r['name'],
			'status' => $ok ? 'sent' : 'failed', 'error' => $err, 'activity_id' => $act, 'sent_at' => $v['now'],
		) );
		if ( ! $ok ) $failed[] = $r['email'];
	}
	if ( ! $ok ) return new WP_Error( 'cbm', $err, array( 'status' => 502 ) );
	return array( 'id' => $v['batch'], 'sent' => count( $to ), 'failed' => $failed, 'via' => 'gmail' );
}

/** The To field asks who each pasted address belongs to (CiviCRM). → { email: {name, first, last, title, cid} } */
function cbm_r_lookup( WP_REST_Request $req ) {
	$emails = array_slice( array_filter( array_map( 'sanitize_email', (array) $req['emails'] ), 'is_email' ), 0, 60 );
	if ( ! $emails ) return (object) array();
	$out = array();
	if ( ! cbm_civi() ) $out = cbm_book_lookup( $emails ); // 2.4.0: Contacts
	else try {
		$rows = \Civi\Api4\Email::get( false )->addSelect( 'email', 'contact_id', 'contact_id.display_name', 'contact_id.first_name', 'contact_id.last_name', 'contact_id.job_title', 'on_hold' )
			->addWhere( 'email', 'IN', $emails )->addWhere( 'contact_id.is_deleted', '=', false )->addOrderBy( 'is_primary', 'DESC' )->execute();
		foreach ( $rows as $x ) {
			$k = strtolower( $x['email'] );
			if ( isset( $out[ $k ] ) ) continue;
			$d = function ( $v ) { return html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ); };
			$name = trim( $d( $x['contact_id.first_name'] ) . ' ' . $d( $x['contact_id.last_name'] ) );
			$out[ $k ] = array( 'cid' => (int) $x['contact_id'], 'name' => $name !== '' ? $name : ( $d( $x['contact_id.display_name'] ) !== $x['email'] ? $d( $x['contact_id.display_name'] ) : '' ),
				'first' => $d( $x['contact_id.first_name'] ), 'last' => $d( $x['contact_id.last_name'] ), 'title' => $d( $x['contact_id.job_title'] ), 'on_hold' => (bool) $x['on_hold'] );
		}
	} catch ( Exception $e ) {}
	if ( function_exists( 'cbm_eng_all' ) ) { $ea = cbm_eng_all(); foreach ( $out as $k => $v ) if ( ! empty( $ea[ $k ]['got'] ) ) $out[ $k ]['eng'] = cbm_eng_brief( $ea[ $k ] ); } // score dot on compose chips
	if ( function_exists( 'cbm_list_person' ) ) foreach ( $emails as $e ) { $k = strtolower( $e ); if ( ! isset( $out[ $k ] ) && ( $lp = cbm_list_person( $k ) ) ) $out[ $k ] = array( 'cid' => 0, 'name' => '' !== (string) $lp['name'] ? $lp['name'] : (string) $lp['org'], 'first' => (string) $lp['first'], 'last' => (string) $lp['last'], 'title' => (string) ( $lp['title'] ?? '' ), 'on_hold' => false, 'list' => $lp['list'] ); }
	return (object) $out;
}

/** Save a name (and title) for an email address from the To field ("who is this?"). An existing CiviCRM contact is
 *  updated; a new address goes where the compose "Save" row says: CiviCRM, or Chabad Mail only (tags.php). */
function cbm_r_person( WP_REST_Request $req ) {
	$email = sanitize_email( (string) $req['email'] );
	if ( ! is_email( $email ) ) return new WP_Error( 'cbm', 'That email address is not valid.', array( 'status' => 400 ) );
	$first = sanitize_text_field( (string) $req['first'] ); $last = sanitize_text_field( (string) $req['last'] ); $title = sanitize_text_field( (string) $req['title'] );
	if ( '' === $first && '' === $last ) return new WP_Error( 'cbm', 'Please enter a name.', array( 'status' => 400 ) );
	if ( ! cbm_civi() ) { // 2.4.0: saved in Contacts
		$cid = cbm_book_save( $email, array( 'first' => $first, 'last' => $last, 'title' => $title, 'source' => 'Emailed from Chabad Mail' ) );
		return array( 'cid' => $cid, 'name' => trim( $first . ' ' . $last ), 'first' => $first, 'last' => $last, 'title' => $title );
	}
	try {
		$x = \Civi\Api4\Email::get( false )->addSelect( 'contact_id' )->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )->addOrderBy( 'is_primary', 'DESC' )->setLimit( 1 )->execute()->first();
		$vals = array( 'first_name' => $first, 'last_name' => $last, 'job_title' => $title );
		if ( $x ) { \Civi\Api4\Contact::update( false )->addWhere( 'id', '=', (int) $x['contact_id'] )->setValues( $vals )->execute(); $cid = (int) $x['contact_id']; }
		elseif ( 'civi' === cbm_save_mode( $req['save'] ) ) { $c = civicrm_api3( 'Contact', 'create', array_merge( $vals, array( 'contact_type' => 'Individual', 'email' => $email, 'source' => 'CB Mail' ) ) ); $cid = (int) $c['id']; }
		else { cbm_list_remember( $email, $first, $last, $title ); $cid = 0; }
	} catch ( Exception $e ) { return new WP_Error( 'cbm', 'CiviCRM did not save it: ' . $e->getMessage(), array( 'status' => 500 ) ); }
	return array( 'cid' => $cid, 'name' => trim( $first . ' ' . $last ), 'first' => $first, 'last' => $last, 'title' => $title );
}

/** /send: send (or schedule) and, if it came from a saved draft, remove the draft (its files stay for the message). */
function cbm_r_send_draft( WP_REST_Request $req ) {
	$res = cbm_r_send( $req );
	if ( ! is_wp_error( $res ) && (int) $req['draft_id'] && function_exists( 'cbm_draft_delete' ) ) cbm_draft_delete( (int) $req['draft_id'], false );
	return $res;
}
