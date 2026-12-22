<?php
/**
 * ACTION LOG.
 * Every change made in Chabad Mail is written to cbm_log and shown on the Activity page next to opens, clicks and sends:
 * send attempts that fail (and why), scheduling, tests, drafts started/deleted, resend drafts, archive/trash/star/unread
 * in the Gmail inbox, snoozes, follow-up reminders, templates, signatures, settings, names and notes saved, people hidden,
 * unsubscribes removed, accounts removed. Successful sends are not logged here: they are already the "You sent …" lines.
 * Not logged (they happen by themselves, not by a person): autosaves of a draft, marking a conversation read when it is
 * opened, address lookups while typing, "seen" marks, phone notification sign-up.
 * Scheduled emails that fail when their time comes are shown from cbm_sched (status 'failed').
 * To undo: remove the require line in cb-mail.php and the 'action' bits in activity.php / app.js.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_log_table() { global $wpdb; return $wpdb->prefix . 'cbm_log'; }

add_action( 'init', function () {
	if ( get_option( 'cbm_log_db' ) === '1' ) return;
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_log_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(20) NOT NULL DEFAULT '',
  ok tinyint(1) NOT NULL DEFAULT 1,
  subject text NULL,
  who text NULL,
  detail text NULL,
  error text NULL,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  acct varchar(190) NOT NULL DEFAULT '',
  thread varchar(40) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY created (created_at)
) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'cbm_log_db', '1', true );
} );

function cbm_log_add( $row ) {
	global $wpdb;
	$row = array_merge( array( 'created_at' => current_time( 'mysql', true ), 'user_id' => get_current_user_id(), 'kind' => '', 'ok' => 1, 'subject' => '', 'who' => '', 'detail' => '', 'error' => null, 'batch_id' => 0, 'acct' => '', 'thread' => '' ), $row );
	foreach ( array( 'subject', 'who', 'detail', 'error' ) as $k ) if ( null !== $row[ $k ] ) $row[ $k ] = mb_substr( (string) $row[ $k ], 0, 1000 );
	$wpdb->insert( cbm_log_table(), $row );
}

/** "Sara Sullivan, Jillian …" from a To/Cc JSON list ([{email,name}]) or a plain address list. */
function cbm_log_people( $v, $max = 3 ) {
	$list = is_array( $v ) ? $v : json_decode( (string) $v, true );
	if ( ! is_array( $list ) ) $list = preg_split( '/[,;]\s*/', (string) $v, -1, PREG_SPLIT_NO_EMPTY );
	$names = array();
	foreach ( $list as $x ) {
		$x = is_array( $x ) ? $x : array( 'email' => (string) $x );
		$n = trim( (string) ( $x['name'] ?? '' ) );
		$names[] = '' !== $n ? $n : trim( (string) ( $x['email'] ?? '' ) );
	}
	$names = array_values( array_filter( $names ) );
	if ( count( $names ) > $max ) return implode( ', ', array_slice( $names, 0, $max ) ) . ' +' . ( count( $names ) - $max ) . ' more';
	return implode( ', ', $names );
}

/** What a request was about, read before it runs (things that are gone afterwards, like a deleted draft). */
add_filter( 'rest_request_before_callbacks', function ( $resp, $handler, $req ) {
	$route = (string) $req->get_route();
	if ( 0 !== strpos( $route, '/cbmail/v1/' ) || 'POST' !== $req->get_method() ) return $resp;
	global $wpdb, $cbm_log_pre;
	$cbm_log_pre = array();
	if ( preg_match( '#^/cbmail/v1/drafts/(\d+)$#', $route, $m ) && function_exists( 'cbm_draft_row' ) && ( $d = cbm_draft_row( (int) $m[1] ) ) ) {
		$p = (array) json_decode( $d['payload'], true );
		$cbm_log_pre = array( 'subject' => (string) ( $p['subject'] ?? '' ), 'who' => cbm_log_people( $p['to'] ?? '' ) );
	} elseif ( preg_match( '#^/cbmail/v1/scheduled/(\d+)$#', $route, $m ) && function_exists( 'cbm_sched_table' ) ) {
		$s = $wpdb->get_row( $wpdb->prepare( 'SELECT payload, send_at FROM ' . cbm_sched_table() . ' WHERE id=%d', (int) $m[1] ), ARRAY_A );
		if ( $s ) { $p = (array) json_decode( $s['payload'], true ); $cbm_log_pre = array( 'subject' => (string) ( $p['subject'] ?? '' ), 'who' => cbm_log_people( $p['to'] ?? '' ), 'send_at' => $s['send_at'] ); }
	} elseif ( '/cbmail/v1/resend' === $route ) {
		$t = cbm_t();
		$cbm_log_pre = array( 'subject' => (string) $wpdb->get_var( $wpdb->prepare( "SELECT subject FROM {$t['b']} WHERE id=%d", (int) $req['id'] ) ) );
	} elseif ( '/cbmail/v1/g/unsnooze' === $route && function_exists( 'cbm_snooze_table' ) ) {
		$cbm_log_pre = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT subject FROM ' . cbm_snooze_table() . ' WHERE id=%d', (int) $req['sid'] ), ARRAY_A );
	} elseif ( '/cbmail/v1/unsubscribed/remove' === $route && function_exists( 'cbm_unsub_table' ) ) {
		$cbm_log_pre = array( 'who' => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT email FROM ' . cbm_unsub_table() . ' WHERE id=%d', (int) $req['id'] ) ) );
	} elseif ( preg_match( '#^/cbmail/v1/templates/([a-z0-9]+)/delete$#', $route, $m ) ) {
		$tp = (array) get_option( 'cbm_templates', array() );
		$cbm_log_pre = array( 'subject' => (string) ( $tp[ $m[1] ]['name'] ?? '' ) );
	}
	return $resp;
}, 10, 3 );

/** Write the line after the request ran, with the result (and the error, when it failed). */
add_filter( 'rest_request_after_callbacks', function ( $resp, $handler, $req ) {
	$route = (string) $req->get_route();
	if ( 0 !== strpos( $route, '/cbmail/v1/' ) || 'POST' !== $req->get_method() ) return $resp;
	if ( ! function_exists( 'cbm_can' ) || ! cbm_can() ) return $resp; // only people signed in to Chabad Mail
	if ( is_wp_error( $resp ) && in_array( $resp->get_error_code(), array( 'rest_forbidden', 'rest_cookie_invalid_nonce', 'rest_not_logged_in' ), true ) ) return $resp;
	try { cbm_log_request( $route, $req, $resp ); } catch ( Throwable $e ) {} // the log must never break the app
	return $resp;
}, 10, 3 );

function cbm_log_request( $route, $req, $resp ) {
	global $cbm_log_pre;
	$pre  = (array) $cbm_log_pre;
	$err  = is_wp_error( $resp ) ? $resp->get_error_message() : null;
	$data = is_wp_error( $resp ) ? array() : (array) ( $resp instanceof WP_REST_Response ? $resp->get_data() : $resp );
	if ( ! $err && $resp instanceof WP_REST_Response && $resp->get_status() >= 400 ) $err = (string) ( $data['message'] ?? 'Error ' . $resp->get_status() );
	$ok   = null === $err ? 1 : 0;
	$subj = sanitize_text_field( (string) $req['subject'] );
	$row  = null;
	$r    = substr( $route, strlen( '/cbmail/v1' ) );

	if ( '/send' === $r ) {
		$who = cbm_log_people( $req['to'] );
		$cc  = cbm_log_people( $req['cc'] ); $bcc = cbm_log_people( $req['bcc'] );
		if ( $cc ) $who .= ( $who ? '; ' : '' ) . 'cc ' . $cc;
		if ( $bcc ) $who .= ( $who ? '; ' : '' ) . 'bcc ' . $bcc;
		if ( ! $ok ) $row = array( 'kind' => 'send', 'subject' => $subj, 'who' => $who, 'detail' => cbm_email_of( (string) $req['from'] ) );
		elseif ( ! empty( $data['scheduled'] ) ) $row = array( 'kind' => 'schedule', 'subject' => $subj, 'who' => $who, 'detail' => (string) ( $data['send_at'] ?? '' ) );
		// a send that worked is already the "You sent …" line (cbm_batch)
	} elseif ( '/test' === $r ) {
		$row = array( 'kind' => 'test', 'subject' => $subj, 'who' => $ok ? (string) ( $data['to'] ?? '' ) : cbm_email_of( (string) $req['from'] ) );
	} elseif ( '/drafts' === $r ) {
		if ( (int) $req['id'] && $ok ) return; // autosave of a draft that already exists
		$row = array( 'kind' => (int) $req['id'] ? 'draft_save' : 'draft', 'subject' => $subj, 'who' => cbm_log_people( $req['to'] ) );
	} elseif ( preg_match( '#^/drafts/\d+$#', $r ) ) {
		$row = array( 'kind' => 'draft_del', 'subject' => $pre['subject'] ?? '', 'who' => $pre['who'] ?? '' );
	} elseif ( preg_match( '#^/scheduled/\d+$#', $r ) ) {
		$a = (string) $req['action'];
		$row = array( 'kind' => 'sched_' . ( in_array( $a, array( 'cancel', 'now', 'edit' ), true ) ? $a : 'other' ), 'subject' => $pre['subject'] ?? '', 'who' => $pre['who'] ?? '', 'detail' => $pre['send_at'] ?? '' );
	} elseif ( '/resend' === $r ) {
		if ( $req['dry'] ) return;
		$row = array( 'kind' => 'regulars' === (string) $req['mode'] ? 'nudge' : 'resend', 'subject' => $pre['subject'] ?? '', 'detail' => (string) ( $data['n'] ?? '' ), 'batch_id' => (int) $req['id'] );
	} elseif ( '/g/modify' === $r ) {
		$a = (string) $req['action'];
		if ( 'read' === $a ) return; // happens by itself when a conversation is opened
		$row = array( 'kind' => 'g_' . preg_replace( '/[^a-z]/', '', $a ), 'acct' => strtolower( (string) $req['acct'] ), 'thread' => substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) $req['id'] ), 0, 40 ) );
	} elseif ( '/g/snooze' === $r ) {
		$row = array( 'kind' => 'snooze', 'subject' => $subj, 'who' => sanitize_text_field( (string) $req['from'] ), 'detail' => (string) $req['until'], 'acct' => strtolower( (string) $req['acct'] ), 'thread' => substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) $req['id'] ), 0, 40 ) );
	} elseif ( '/g/unsnooze' === $r ) {
		$row = array( 'kind' => 'unsnooze', 'subject' => (string) ( $pre['subject'] ?? '' ) );
	} elseif ( '/followup' === $r ) {
		$row = array( 'kind' => 'followup', 'subject' => $subj, 'who' => cbm_log_people( $req['to'] ), 'detail' => (string) ( $req['days'] ?: $req['due'] ) );
	} elseif ( '/followup/cancel' === $r ) {
		$row = array( 'kind' => 'followup_cancel', 'subject' => $subj );
	} elseif ( '/templates' === $r ) {
		$row = array( 'kind' => 'template', 'subject' => sanitize_text_field( (string) $req['name'] ) );
	} elseif ( preg_match( '#^/templates/[a-z0-9]+/delete$#', $r ) ) {
		$row = array( 'kind' => 'template_del', 'subject' => $pre['subject'] ?? '' );
	} elseif ( '/signature' === $r ) {
		$row = array( 'kind' => 'signature', 'who' => cbm_email_of( (string) $req['from'] ) );
	} elseif ( '/settings' === $r ) {
		$row = array( 'kind' => 'settings' );
	} elseif ( '/person' === $r ) {
		$row = array( 'kind' => 'person', 'who' => trim( sanitize_text_field( $req['first'] . ' ' . $req['last'] ) ), 'detail' => sanitize_email( (string) $req['email'] ) );
	} elseif ( '/person-note' === $r ) {
		$row = array( 'kind' => '' === trim( (string) $req['note'] ) ? 'note_del' : 'note', 'who' => sanitize_email( (string) $req['email'] ) );
	} elseif ( '/people-hide' === $r ) {
		$row = array( 'kind' => $req['undo'] ? 'people_unhide' : 'people_hide', 'who' => sanitize_email( (string) $req['email'] ) );
	} elseif ( '/unsubscribed/remove' === $r ) {
		$row = array( 'kind' => 'unsub_remove', 'who' => (string) ( $pre['who'] ?? '' ) );
	} elseif ( '/g/accounts/remove' === $r ) {
		$row = array( 'kind' => 'acct_remove', 'who' => sanitize_email( (string) $req['email'] ) );
	} elseif ( '/push/prefs' === $r ) {
		$row = array( 'kind' => 'push_prefs' );
	}
	// not logged: /lookup (typing an address), /seen-all, /failed-seen, /push/subscribe, /rsvp-civi (a guest's RSVP, not Chabad Mail use)
	if ( ! $row ) return;
	$row['ok'] = $ok; $row['error'] = $err;
	cbm_log_add( $row );
}

/** Activity lines from the log (+ scheduled emails that failed when their time came). */
function cbm_log_items( $before, $lim, $sent_only ) {
	global $wpdb;
	$T     = cbm_log_table();
	$where = $sent_only ? " AND kind IN ('send','schedule','test','sched_cancel','sched_now','sched_edit','resend','nudge')" : '';
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $T WHERE created_at <= %s$where ORDER BY created_at DESC, id DESC LIMIT %d", $before, $lim ), ARRAY_A );
	// subjects of Gmail conversations that were archived/starred/etc. are looked up once, then kept
	$need = array();
	foreach ( $rows as $i => $r ) if ( '' === (string) $r['subject'] && '' !== $r['thread'] && '' !== $r['acct'] && count( $need ) < 15 ) $need[ $i ] = $r;
	if ( $need && function_exists( 'cbm_g_call' ) && function_exists( 'cbm_g_hdr' ) ) {
		foreach ( $need as $i => $r ) {
			$th = cbm_g_call( $r['acct'], 'GET', 'threads/' . rawurlencode( $r['thread'] ), array( 'format' => 'metadata', 'metadataHeaders' => array( 'Subject', 'From' ), 'fields' => 'messages(payload/headers)' ) );
			$m  = is_array( $th ) && ! empty( $th['messages'][0] ) ? $th['messages'][0] : null;
			$s  = $m ? cbm_g_hdr( $m, 'Subject' ) : '';
			$f  = $m ? preg_replace( '/\s*<[^>]+>\s*$/', '', str_replace( '"', '', cbm_g_hdr( $m, 'From' ) ) ) : '';
			$s  = '' !== $s ? $s : '(no subject)';
			$wpdb->update( $T, array( 'subject' => $s, 'who' => $f ), array( 'id' => $r['id'] ) );
			$rows[ $i ]['subject'] = $s; $rows[ $i ]['who'] = $f;
		}
	}
	$me    = get_current_user_id();
	$items = array();
	foreach ( $rows as $r ) {
		$u = (int) $r['user_id'];
		$items[] = array(
			'key' => 'l' . $r['id'], 'type' => 'action', 'kind' => $r['kind'], 'at' => $r['created_at'], 'batch' => (int) $r['batch_id'], 'msg' => 0,
			'ok' => (bool) $r['ok'], 'error' => (string) $r['error'], 'subject' => (string) $r['subject'], 'who' => (string) $r['who'], 'detail' => (string) $r['detail'],
			'acct' => (string) $r['acct'], 'thread' => (string) $r['thread'],
			'by' => $u && $u !== $me ? ( ( $ud = get_userdata( $u ) ) ? $ud->display_name : 'Someone' ) : '', 'new' => false,
		);
	}
	if ( function_exists( 'cbm_sched_table' ) ) {
		$S = cbm_sched_table();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, send_at, payload, error, user_id FROM $S WHERE status = 'failed' AND send_at <= %s ORDER BY send_at DESC LIMIT 40", $before ), ARRAY_A ) as $s ) {
			$p = (array) json_decode( $s['payload'], true );
			$items[] = array(
				'key' => 'f' . $s['id'], 'type' => 'action', 'kind' => 'sched_fail', 'at' => $s['send_at'], 'batch' => 0, 'msg' => 0, 'ok' => false,
				'error' => (string) $s['error'], 'subject' => (string) ( $p['subject'] ?? '' ), 'who' => cbm_log_people( $p['to'] ?? '' ), 'detail' => '', 'acct' => '', 'thread' => '', 'by' => '', 'new' => false,
			);
		}
	}
	return $items;
}
