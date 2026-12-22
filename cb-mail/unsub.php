<?php
/**
 * Unsubscribe.
 *
 * - Put {unsubscribe} in an email: as a link address (href="{unsubscribe}") or as plain text (becomes an "Unsubscribe" link).
 * - Each person's copy gets its own link: <tracking base>u/<token>.
 *   The link opens a page with an Unsubscribe button (a click is needed, so mail scanners that open links can't unsubscribe anyone).
 * - The email also gets List-Unsubscribe + List-Unsubscribe-Post headers (Gmail/Apple "Unsubscribe" button, one-click POST).
 * - Lists are per sending domain: unsubscribing from your youth address's emails doesn't stop the main Chabad emails.
 * - When an email with {unsubscribe} is sent, people unsubscribed from that domain are skipped (and listed in the result).
 *   Personal emails (no {unsubscribe}) are never blocked.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_unsub_table() { global $wpdb; return $wpdb->prefix . 'cbm_unsub'; }

add_action( 'init', function () {
	if ( '1' === get_option( 'cbm_unsub_db' ) ) return;
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_unsub_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(190) NOT NULL,
  list varchar(100) NOT NULL,
  msg_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  how varchar(10) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email_list (email,list)
) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'cbm_unsub_db', '1', true );
}, 5 );

/** The list = the sending domain. */
function cbm_unsub_list( $from ) {
	$e = cbm_email_of( $from );
	return strtolower( (string) substr( (string) strrchr( $e, '@' ), 1 ) );
}
function cbm_unsub_has( $html ) { return false !== strpos( (string) $html, '{unsubscribe}' ); }

/** Remove unsubscribed people from $to (email => person). Returns the skipped addresses. */
function cbm_unsub_filter( array &$to, $from ) {
	global $wpdb;
	if ( ! $to ) return array();
	$keys = array_map( 'strtolower', array_keys( $to ) );
	$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
	$gone = $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM ' . cbm_unsub_table() . " WHERE list = %s AND email IN ($in)", array_merge( array( cbm_unsub_list( $from ) ), $keys ) ) );
	$skipped = array();
	foreach ( (array) $gone as $e ) {
		$k = strtolower( $e );
		if ( isset( $to[ $k ] ) ) { $skipped[] = $to[ $k ]['email']; unset( $to[ $k ] ); }
	}
	return $skipped;
}

function cbm_unsub_url( $base, $token ) { return $base . 'u/' . $token; }

/** {unsubscribe} → this copy's link (href) or an "Unsubscribe" link (text). */
function cbm_unsub_apply( $html, $base, $token ) {
	$url  = esc_url( cbm_unsub_url( $base, $token ) );
	$html = preg_replace( '/(\bhref\s*=\s*["\'])\s*\{unsubscribe\}\s*(["\'])/i', '${1}' . $url . '${2}', (string) $html );
	return str_replace( '{unsubscribe}', '<a href="' . $url . '" style="color:inherit">Unsubscribe</a>', $html );
}

/** Gmail/Apple show their own Unsubscribe button for these (RFC 2369 / RFC 8058 one-click). */
function cbm_unsub_headers( array &$params, $base, $token ) {
	if ( ! isset( $params['cbm_extra'] ) || ! is_array( $params['cbm_extra'] ) ) $params['cbm_extra'] = array();
	$params['cbm_extra']['List-Unsubscribe']      = '<' . cbm_unsub_url( $base, $token ) . '>';
	$params['cbm_extra']['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
}

/** /m/u/<token> — page (GET), button / one-click (POST). */
function cbm_unsub_page( $token ) {
	global $wpdb;
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	if ( defined( 'CBM_TEST_TOKEN' ) && CBM_TEST_TOKEN === $token ) cbm_unsub_out( 'This is a test email', '<p>Nothing happened. In the real email, this link lets each person take themselves off the list.</p>' );
	$t   = cbm_t();
	$msg = $wpdb->get_row( $wpdb->prepare( "SELECT m.id, m.email, m.batch_id, b.from_header FROM {$t['m']} m JOIN {$t['b']} b ON b.id = m.batch_id WHERE m.token = %s", $token ) );
	if ( ! $msg ) cbm_unsub_out( 'Link not found', '<p>This unsubscribe link isn’t valid anymore. Reply to the email and we’ll take you off the list.</p>', '', 404 );

	$list = cbm_unsub_list( $msg->from_header );
	$org  = preg_match( '/^\s*"?([^"<]+?)"?\s*</', (string) $msg->from_header, $m ) ? trim( $m[1] ) : $list;
	$post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
	$one  = $post && ( isset( $_POST['List-Unsubscribe'] ) || false !== stripos( (string) file_get_contents( 'php://input' ), 'List-Unsubscribe=One-Click' ) );
	$email = (string) $msg->email;
	if ( '' === $email && $post && ! $one ) $email = sanitize_email( wp_unslash( (string) ( $_POST['email'] ?? '' ) ) ); // one shared email to several people: ask which address
	$email = strtolower( trim( $email ) );
	$T     = cbm_unsub_table();
	$ip    = (string) ( $_SERVER['HTTP_X_CBM_IP'] ?? ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
	$ip    = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	$done  = $email && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $T WHERE email = %s AND list = %s", $email, $list ) );
	$o     = esc_html( $org );

	if ( $post ) {
		$action = $one ? 'unsub' : sanitize_key( (string) ( $_POST['a'] ?? 'unsub' ) );
		if ( ! is_email( $email ) ) {
			if ( $one ) { status_header( 200 ); exit; }
			cbm_unsub_out( 'Unsubscribe', '<p>Please enter the email address you want to take off the list.</p>' . cbm_unsub_form( '', true ), $org );
		}
		if ( 'resub' === $action ) {
			if ( $wpdb->delete( $T, array( 'email' => $email, 'list' => $list ) ) ) cbm_unsub_notify( $email, $list, (int) $msg->id, 'resub' );
			cbm_unsub_out( 'You’re back on the list', '<p>Thanks! <b>' . esc_html( $email ) . '</b> will keep getting emails from ' . $o . '.</p>', $org );
		}
		if ( ! $done && $wpdb->insert( $T, array( 'email' => $email, 'list' => $list, 'msg_id' => (int) $msg->id, 'batch_id' => (int) $msg->batch_id, 'how' => $one ? 'oneclick' : 'page', 'ip' => $ip, 'created_at' => current_time( 'mysql', true ) ) ) )
			cbm_unsub_notify( $email, $list, (int) $msg->id, $one ? 'oneclick' : 'page' );
		if ( $one ) { status_header( 200 ); header( 'Content-Type: text/plain' ); echo 'Unsubscribed'; exit; }
		cbm_unsub_out( 'You’re unsubscribed', '<p><b>' . esc_html( $email ) . '</b> won’t get emails like this from ' . $o . ' anymore.</p>'
			. '<p class="s">Clicked by mistake?</p>' . cbm_unsub_form( 'resub', false, 'Keep me on the list' ), $org );
	}
	if ( $done ) cbm_unsub_out( 'You’re already unsubscribed', '<p><b>' . esc_html( $email ) . '</b> is already off the ' . $o . ' email list.</p>'
		. '<p class="s">Changed your mind?</p>' . cbm_unsub_form( 'resub', false, 'Put me back on the list' ), $org );
	$who = '' !== $email ? '<p>Stop sending emails like this to <b>' . esc_html( cbm_unsub_mask( $email ) ) . '</b>?</p>' : '<p>Enter your email address to stop getting emails like this.</p>';
	cbm_unsub_out( 'Unsubscribe from ' . $org, $who . cbm_unsub_form( 'unsub', '' === $email ), $org );
}

function cbm_unsub_mask( $e ) {
	list( $u, $d ) = array_pad( explode( '@', $e, 2 ), 2, '' );
	return ( strlen( $u ) > 2 ? substr( $u, 0, 2 ) . str_repeat( '•', min( 6, strlen( $u ) - 2 ) ) : $u ) . '@' . $d;
}

function cbm_unsub_form( $a, $ask_email, $label = 'Unsubscribe' ) {
	return '<form method="post">' . ( $ask_email ? '<input type="email" name="email" required placeholder="you@example.com" autocomplete="email">' : '' )
		. '<input type="hidden" name="a" value="' . esc_attr( $a ? $a : 'unsub' ) . '"><button type="submit"' . ( 'resub' === $a ? ' class="alt"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
}

function cbm_unsub_out( $title, $inner, $org = '', $code = 200 ) {
	status_header( $code );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>'
		. 'body{margin:0;background:#eef2f5;font:16px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;color:#1d2530}'
		. '.c{max-width:440px;margin:12vh auto 0;background:#fff;border-radius:16px;padding:34px 30px;box-shadow:0 6px 30px rgba(16,47,67,.08);text-align:center}'
		. '.o{font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#1f6f78;font-weight:700}h1{font-size:24px;margin:10px 0 12px;color:#102f43}p{margin:0 0 16px}.s{color:#6b7a88;font-size:14px;margin:22px 0 8px}'
		. 'input{display:block;width:100%;box-sizing:border-box;font:inherit;padding:12px 14px;border:1px solid #c9d3db;border-radius:10px;margin:0 0 12px}'
		. 'button{font:inherit;font-weight:700;background:#102f43;color:#fff;border:0;border-radius:999px;padding:12px 28px;cursor:pointer}button.alt{background:#fff;color:#102f43;border:2px solid #102f43;padding:10px 24px}'
		. '@media(max-width:480px){.c{margin:24px 16px 0;padding:28px 20px}}</style></head><body><div class="c">'
		. ( $org ? '<div class="o">' . esc_html( $org ) . '</div>' : '' ) . '<h1>' . esc_html( $title ) . '</h1>' . $inner . '</div></body></html>';
	exit;
}

/**
 * an email to the rabbi for every unsubscribe
 * (unsubscribe page, Gmail/Apple one-click button, SMTP2GO unsubscribe) and for "Keep me on the list".
 * Goes to option cbm_unsub_notify_to (default: the site's admin email; '' = off).
 * The /m/u/ page answers before the mail plugin (Post SMTP) is loaded, so it is queued (option cbm_unsub_notify_q)
 * and sent by the 5-minute Chabad Mail tick (cbm_sched_tick, a full WordPress load) — arrives within ~5 minutes.
 */
function cbm_unsub_notify( $email, $list, $msg_id = 0, $how = 'page', $subject_hint = '' ) {
	$to = get_option( 'cbm_unsub_notify_to', get_option( 'admin_email' ) );
	if ( ! $to || ! is_email( $to ) ) return;
	$q   = (array) get_option( 'cbm_unsub_notify_q', array() );
	$q[] = array( 'to' => $to, 'email' => (string) $email, 'list' => (string) $list, 'msg' => (int) $msg_id, 'how' => (string) $how, 'subj' => (string) $subject_hint, 'at' => time() );
	update_option( 'cbm_unsub_notify_q', array_slice( $q, -200 ), false );
}
add_action( 'cbm_sched_tick', 'cbm_unsub_notify_run', 30 );
function cbm_unsub_notify_run() {
	$q = (array) get_option( 'cbm_unsub_notify_q', array() );
	if ( ! $q ) return;
	update_option( 'cbm_unsub_notify_q', array(), false ); // take them off first: never send twice
	foreach ( $q as $n ) {
		try { cbm_unsub_notify_send( $n['to'], $n['email'], $n['list'], (int) $n['msg'], $n['how'], $n['subj'], (int) $n['at'] ); }
		catch ( Throwable $x ) { error_log( 'CB Mail unsubscribe email: ' . $x->getMessage() ); }
	}
}
function cbm_unsub_notify_send( $to, $email, $list, $msg_id, $how, $subject_hint, $at = 0 ) {
	global $wpdb;
	$t   = cbm_t();
	$row = $msg_id ? $wpdb->get_row( $wpdb->prepare( "SELECT m.name, m.contact_id, m.batch_id, m.sent_at, b.subject, b.from_header FROM {$t['m']} m JOIN {$t['b']} b ON b.id = m.batch_id WHERE m.id = %d", $msg_id ) ) : null;
	$name = $row && '' !== trim( (string) $row->name ) ? trim( $row->name ) : '';
	$cid  = $row ? (int) $row->contact_id : 0;
	if ( ! $cid && function_exists( 'cbm_civi' ) && cbm_civi() ) {
		try {
			$e = \Civi\Api4\Email::get( false )->addSelect( 'contact_id', 'contact_id.display_name' )->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )->setLimit( 1 )->execute()->first();
			if ( $e ) { $cid = (int) $e['contact_id']; if ( '' === $name ) $name = (string) $e['contact_id.display_name']; }
		} catch ( Throwable $x ) {}
	}
	if ( '' === $name && ! cbm_civi() && function_exists( 'cbm_book_get' ) && ( $b = cbm_book_get( $email ) ) ) $name = cbm_book_name( $b ); // 2.4.0: Contacts
	$who   = '' !== $name ? $name . ' (' . $email . ')' : $email;
	$resub = 'resub' === $how;
	$subj  = $resub ? 'Back on the list: ' . $who : 'Unsubscribed: ' . $who;
	$ways  = array( 'page' => 'the Unsubscribe link in the email', 'oneclick' => 'the Unsubscribe button in their mail app (Gmail / Apple Mail)', 'smtp2go' => 'an SMTP2GO unsubscribe (CiviCRM mailing)', 'resub' => '"Keep me on the list" after unsubscribing' );
	$when  = wp_date( 'D, M j, Y \a\t g:i A', $at ? $at : time() );
	$L     = array();
	$L[]   = array( 'Person', esc_html( $who ) );
	if ( 'smtp2go' === $how ) $L[] = array( 'List', 'SMTP2GO will not deliver bulk email to them any more, and ' . ( cbm_civi() ? 'their CiviCRM contact is set to "No bulk emails".' : 'they are marked "asked for no email" in Contacts.' ) );
	else $L[] = array( 'List', $resub ? esc_html( $list ) . ' emails (they will get them again)' : esc_html( $list ) . ' emails — Chabad Mail will skip them on emails with an Unsubscribe line. Personal emails still go through.' );
	if ( $row ) $L[] = array( 'From the email', '<a href="' . esc_url( home_url( '/mail#m' . (int) $row->batch_id ) ) . '">' . esc_html( $row->subject ) . '</a> <span style="color:#5f6368">(sent ' . esc_html( get_date_from_gmt( $row->sent_at, 'M j' ) ) . ' from ' . esc_html( cbm_email_of( $row->from_header ) ) . ')</span>' );
	elseif ( '' !== $subject_hint ) $L[] = array( 'From the email', esc_html( $subject_hint ) );
	$L[] = array( 'How', esc_html( $ways[ $how ] ?? $how ) );
	$L[] = array( 'When', esc_html( $when ) );
	if ( $cid && ! cbm_civi() ) $cid = 0; // 2.4.0: Contacts has no admin page to link to
	if ( $cid ) $L[] = array( 'CiviCRM', '<a href="' . esc_url( admin_url( 'admin.php?page=CiviCRM&q=civicrm/contact/view&reset=1&cid=' . $cid ) ) . '">Open contact #' . $cid . '</a>' );
	$rows = '';
	foreach ( $L as $l ) $rows .= '<tr><td style="padding:6px 14px 6px 0;color:#5f6368;vertical-align:top;white-space:nowrap">' . $l[0] . '</td><td style="padding:6px 0;vertical-align:top">' . $l[1] . '</td></tr>';
	$html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#202124">'
		. '<p style="margin:0 0 12px">' . ( $resub ? '<b>' . esc_html( $who ) . '</b> changed their mind and is back on the ' . esc_html( $list ) . ' list.' : '<b>' . esc_html( $who ) . '</b> unsubscribed' . ( 'smtp2go' === $how ? ' (SMTP2GO)' : ' from ' . esc_html( $list ) . ' emails' ) . '.' ) . '</p>'
		. '<table style="border-collapse:collapse;font-size:14px">' . $rows . '</table>'
		. '<p style="margin:16px 0 0"><a href="' . esc_url( home_url( '/mail?box=activity' ) ) . '">Open Chabad Mail → Activity</a></p></div>';
	wp_mail( $to, $subj, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/* ---------- "Unsubscribed" folder ---------- */
add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/unsubscribed', array( 'methods' => 'GET', 'callback' => 'cbm_unsub_r_list', 'permission_callback' => 'cbm_can' ) );
	register_rest_route( 'cbmail/v1', '/unsubscribed/remove', array( 'methods' => 'POST', 'callback' => 'cbm_unsub_r_remove', 'permission_callback' => 'cbm_can' ) );
} );
/** New unsubscribes since you last opened the folder (pref cbm_unsub_seen, UTC). */
function cbm_unsub_new_count() {
	global $wpdb;
	$s = (string) cbm_pref( 'cbm_unsub_seen' );
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbm_unsub_table() . ' WHERE created_at > %s', '' !== $s ? $s : '1970-01-01' ) );
}
function cbm_unsub_r_list( WP_REST_Request $req ) {
	global $wpdb;
	$t   = cbm_t();
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT u.id, u.email, u.list, u.how, u.created_at, u.batch_id, b.subject, m.name FROM ' . cbm_unsub_table() . " u
		LEFT JOIN {$t['b']} b ON b.id = u.batch_id LEFT JOIN {$t['m']} m ON m.id = u.msg_id ORDER BY u.created_at DESC LIMIT 500", ARRAY_A ) as $r ) {
		$out[] = array( 'id' => (int) $r['id'], 'email' => $r['email'], 'name' => (string) $r['name'], 'list' => $r['list'], 'how' => $r['how'], 'at' => $r['created_at'] . 'Z',
			'batch' => (int) $r['batch_id'], 'subject' => (string) $r['subject'], 'src' => 'cbm' );
	}
	// unsubscribes reported by SMTP2GO (CiviCRM mailings): the contact is set to "No bulk emails" in CiviCRM
	foreach ( $wpdb->get_results( "SELECT h.id, h.rcpt, h.subject, h.created_at, h.msg_id, m.batch_id, m.name FROM {$t['h']} h LEFT JOIN {$t['m']} m ON m.id = h.msg_id
		WHERE h.event = 'unsubscribe' ORDER BY h.created_at DESC LIMIT 200", ARRAY_A ) as $r ) {
		$out[] = array( 'id' => 0, 'email' => $r['rcpt'], 'name' => (string) $r['name'], 'list' => 'SMTP2GO', 'how' => 'smtp2go', 'at' => $r['created_at'] . 'Z',
			'batch' => (int) $r['batch_id'], 'subject' => (string) $r['subject'], 'src' => 'smtp2go' );
	}
	usort( $out, function ( $a, $b ) { return strcmp( $b['at'], $a['at'] ); } );
	if ( empty( $req['peek'] ) ) cbm_pref( 'cbm_unsub_seen', current_time( 'mysql', true ) ); // opened → the number clears
	return array( 'items' => $out, 'counts' => cbm_counts() );
}
/** "Put back on the list": the person gets emails with an Unsubscribe line from that domain again. */
function cbm_unsub_r_remove( WP_REST_Request $req ) {
	global $wpdb;
	$n = $wpdb->delete( cbm_unsub_table(), array( 'id' => (int) $req['id'] ) );
	return $n ? array( 'ok' => true, 'counts' => cbm_counts() ) : new WP_Error( 'cbm', 'That person is not on the unsubscribed list any more.', array( 'status' => 404 ) );
}
