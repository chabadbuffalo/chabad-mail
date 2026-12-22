<?php
/**
 * People features:
 *  - cbm_eng_all()        email score for EVERY address (Chabad Mail + CiviCRM mass emails), cached 30 min
 *  - GET  /people?view=top|cooling   Most engaged (top 50) · Cooling off (used to open, missed their last ones)
 *  - POST /person-note    private note on a person: a CiviCRM Note on their contact (kept-list people: stored here)
 *  - /resend mode=regulars (extras.php) uses cbm_eng_all() to pick regular openers who missed an email
 *  - lookup (compose chips) and person-full (family) get each person's email score from here
 * The "email score" (0–100) only uses email: open rate 55, clicks 20, how recently 25. The popup's overall score
 * (person.php) also counts replies, events and gifts.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/people', array( 'methods' => 'GET', 'callback' => 'cbm_r_people', 'permission_callback' => 'cbm_can' ) );
	register_rest_route( 'cbmail/v1', '/people-hide', array( 'methods' => 'POST', 'permission_callback' => 'cbm_can', 'callback' => function ( WP_REST_Request $req ) {
		$e = strtolower( sanitize_email( (string) $req['email'] ) );
		if ( ! is_email( $e ) ) return new WP_Error( 'cbm', 'No address.', array( 'status' => 400 ) );
		$h = array_values( array_diff( (array) get_option( 'cbm_people_hide', array() ), array( $e ) ) );
		if ( ! $req['undo'] ) $h[] = $e;
		update_option( 'cbm_people_hide', $h, false );
		return array( 'ok' => true );
	} ) );
	register_rest_route( 'cbmail/v1', '/person-note', array( 'methods' => 'POST', 'callback' => 'cbm_r_person_note', 'permission_callback' => 'cbm_can' ) );
} );

/** our own addresses: never listed as "people" */
function cbm_own_emails() {
	$o = function_exists( 'cbm_g_accounts' ) ? array_keys( cbm_g_accounts() ) : array();
	if ( function_exists( 'cbm_from_list' ) ) foreach ( cbm_from_list() as $f ) $o[] = cbm_email_of( $f );
	foreach ( get_users( array( 'role' => 'administrator', 'fields' => array( 'user_email' ) ) ) as $u ) $o[] = $u->user_email; // the team's own addresses
	foreach ( (array) get_option( 'cbm_people_hide', array() ) as $h ) $o[] = $h; // hidden with the row's Hide button
	return array_values( array_unique( array_map( 'strtolower', array_filter( $o ) ) ) );
}

function cbm_eng_all( $force = false ) {
	$c = $force ? false : get_transient( 'cbm_eng_all' );
	if ( is_array( $c ) ) return $c;
	global $wpdb;
	$t = cbm_t();
	$P = array(); // email => ['n' => name, 'cid' => 0, 'x' => [[date, o, c, bad]], 'last' => last open]
	$rows = $wpdb->get_results( "SELECT LOWER(email) email, name, contact_id, sent_at, opens, clicks, status, delivery, last_open, last_click FROM {$t['m']} WHERE kind <> 'all' ORDER BY sent_at", ARRAY_A );
	foreach ( $rows as $r ) {
		$e = $r['email'];
		if ( ! isset( $P[ $e ] ) ) $P[ $e ] = array( 'n' => '', 'cid' => 0, 'x' => array(), 'last' => '' );
		if ( '' !== $r['name'] ) $P[ $e ]['n'] = $r['name'];
		if ( $r['contact_id'] ) $P[ $e ]['cid'] = (int) $r['contact_id'];
		$bad = 'failed' === $r['status'] || in_array( $r['delivery'], array( 'bounced', 'rejected', 'spam' ), true );
		$P[ $e ]['x'][] = array( $r['sent_at'], $r['opens'] > 0 ? 1 : 0, $r['clicks'] > 0 ? 1 : 0, $bad ? 1 : 0 );
		foreach ( array( $r['last_open'], $r['last_click'] ) as $l ) if ( $l && $l > $P[ $e ]['last'] ) $P[ $e ]['last'] = $l;
	}
	if ( cbm_civi() ) {
		try {
			$tz = wp_timezone(); $utc = new DateTimeZone( 'UTC' );
			$u = function ( $s ) use ( $tz, $utc ) { if ( ! $s ) return ''; try { $d = new DateTime( $s, $tz ); $d->setTimezone( $utc ); return $d->format( 'Y-m-d H:i:s' ); } catch ( Exception $e ) { return ''; } };
			$q = CRM_Core_DAO::executeQuery( "SELECT LOWER(em.email) email, q.contact_id, c.display_name, COALESCE(MIN(d.time_stamp), j.start_date, j.scheduled_date) sent,
				(SELECT MAX(o.time_stamp) FROM civicrm_mailing_event_opened o WHERE o.event_queue_id = q.id) opened,
				EXISTS(SELECT 1 FROM civicrm_mailing_event_trackable_url_open k WHERE k.event_queue_id = q.id) clicked,
				EXISTS(SELECT 1 FROM civicrm_mailing_event_bounce b WHERE b.event_queue_id = q.id) bounced
				FROM civicrm_mailing_event_queue q JOIN civicrm_mailing_job j ON j.id = q.job_id AND j.is_test = 0
				JOIN civicrm_email em ON em.id = q.email_id JOIN civicrm_contact c ON c.id = q.contact_id AND c.is_deleted = 0
				LEFT JOIN civicrm_mailing_event_delivered d ON d.event_queue_id = q.id GROUP BY q.id" );
			while ( $q->fetch() ) {
				$e = (string) $q->email;
				if ( '' === $e ) continue;
				if ( ! isset( $P[ $e ] ) ) $P[ $e ] = array( 'n' => '', 'cid' => 0, 'x' => array(), 'last' => '' );
				if ( '' === $P[ $e ]['n'] && $q->display_name !== $e ) $P[ $e ]['n'] = html_entity_decode( (string) $q->display_name, ENT_QUOTES, 'UTF-8' );
				if ( ! $P[ $e ]['cid'] ) $P[ $e ]['cid'] = (int) $q->contact_id;
				$P[ $e ]['x'][] = array( $u( $q->sent ), $q->opened ? 1 : 0, $q->clicked ? 1 : 0, $q->bounced ? 1 : 0 );
				$lo = $u( $q->opened );
				if ( $lo && $lo > $P[ $e ]['last'] ) $P[ $e ]['last'] = $lo;
			}
		} catch ( Throwable $ex ) {}
	}
	$avg = cbm_eng_avg();
	$out = array();
	foreach ( $P as $e => $p ) {
		usort( $p['x'], function ( $a, $b ) { return strcmp( $a[0], $b[0] ); } );
		$ok = array_values( array_filter( $p['x'], function ( $x ) { return ! $x[3]; } ) );
		$got = count( $ok ); $op = array_sum( array_column( $ok, 1 ) ); $cl = array_sum( array_column( $ok, 2 ) );
		$recent = array_slice( $ok, -3 ); $before = array_slice( $ok, 0, max( 0, $got - 3 ) );
		$days = $p['last'] ? ( time() - strtotime( $p['last'] . ' UTC' ) ) / DAY_IN_SECONDS : null;
		$rate = $got ? ( $op + 4 * $avg['open'] ) / ( $got + 4 ) : 0;
		$crate = $got ? ( $cl + 4 * $avg['click'] ) / ( $got + 4 ) : 0;
		$s = $got ? min( 1, $rate / max( 0.85, $avg['open'] * 2 ) ) * 55 + min( 1, $crate / max( 0.12, $avg['click'] * 3 ) ) * 20 : 0;
		$s += null === $days ? 0 : ( $days <= 14 ? 25 : ( $days <= 45 ? 18 : ( $days <= 120 ? 10 : ( $days <= 365 ? 4 : 0 ) ) ) );
		$s = (int) round( $s );
		$lv = ! $got ? 'new' : ( $s >= 70 ? 'hi' : ( $s >= 45 ? 'ok' : ( $s >= 25 ? 'mid' : ( $op ? 'lo' : 'no' ) ) ) );
		$out[ $e ] = array( 'n' => $p['n'], 'cid' => $p['cid'], 'got' => $got, 'op' => $op, 'cl' => $cl, 'score' => $s, 'lv' => $lv,
			'last' => $p['last'] ? str_replace( ' ', 'T', $p['last'] ) . 'Z' : null, 'last_sent' => $ok ? str_replace( ' ', 'T', end( $ok )[0] ) . 'Z' : null,
			'r_got' => count( $recent ), 'r_op' => array_sum( array_column( $recent, 1 ) ), 'b_got' => count( $before ), 'b_op' => array_sum( array_column( $before, 1 ) ) );
	}
	set_transient( 'cbm_eng_all', $out, 30 * MINUTE_IN_SECONDS );
	return $out;
}
function cbm_eng_brief( $e ) { return $e ? array( 'score' => $e['score'], 'level' => $e['lv'], 'got' => $e['got'], 'opened' => $e['op'], 'clicked' => $e['cl'], 'last' => $e['last'] ) : null; }

function cbm_r_people( WP_REST_Request $req ) {
	global $wpdb;
	$view = 'cooling' === $req['view'] ? 'cooling' : 'top';
	$all  = cbm_eng_all( (bool) $req['fresh'] );
	$own  = cbm_own_emails();
	$uns  = array_flip( (array) $wpdb->get_col( "SELECT DISTINCT email FROM {$wpdb->prefix}cbm_unsub" ) );
	$rows = array();
	foreach ( $all as $e => $p ) {
		if ( in_array( $e, $own, true ) ) continue;
		if ( 'top' === $view ) { if ( $p['got'] < 2 || ! $p['op'] ) continue; }
		else {
			// used to open (at least half of 2+ earlier emails), missed every one of their last 2–3, and still being emailed (last 120 days)
			if ( $p['b_got'] < 2 || $p['b_op'] / $p['b_got'] < 0.5 || $p['r_got'] < 2 || $p['r_op'] > 0 ) continue;
			if ( ! $p['last_sent'] || strtotime( $p['last_sent'] ) < time() - 120 * DAY_IN_SECONDS ) continue;
		}
		$rows[] = array( 'email' => $e, 'name' => $p['n'], 'cid' => $p['cid'], 'score' => $p['score'], 'level' => $p['lv'], 'got' => $p['got'], 'opened' => $p['op'], 'clicked' => $p['cl'],
			'last' => $p['last'], 'last_sent' => $p['last_sent'], 'b_got' => $p['b_got'], 'b_op' => $p['b_op'], 'r_got' => $p['r_got'], 'unsub' => isset( $uns[ $e ] ) );
	}
	if ( 'top' === $view ) usort( $rows, function ( $a, $b ) { return $b['score'] - $a['score'] ?: $b['opened'] - $a['opened']; } );
	else usort( $rows, function ( $a, $b ) { return ( $b['b_op'] / $b['b_got'] <=> $a['b_op'] / $a['b_got'] ) ?: $b['b_op'] - $a['b_op']; } );
	return array( 'view' => $view, 'items' => array_slice( $rows, 0, 'top' === $view ? 50 : 100 ), 'total' => count( $rows ), 'avg' => round( cbm_eng_avg()['open'], 3 ) );
}

/** Notes: CiviCRM Notes on the contact; people kept out of CiviCRM get theirs in option cbm_notes. */
function cbm_person_notes( $email, $cid ) {
	$out = array();
	if ( $cid && cbm_civi() ) {
		try {
			foreach ( \Civi\Api4\Note::get( false )->addSelect( 'id', 'note', 'subject', 'modified_date', 'contact_id.display_name' )->addWhere( 'entity_table', '=', 'civicrm_contact' )
				->addWhere( 'entity_id', '=', (int) $cid )->addOrderBy( 'modified_date', 'DESC' )->setLimit( 30 )->execute() as $n )
				$out[] = array( 'note' => html_entity_decode( (string) $n['note'], ENT_QUOTES, 'UTF-8' ), 'at' => $n['modified_date'] ? get_gmt_from_date( $n['modified_date'], 'Y-m-d\TH:i:s\Z' ) : null, 'by' => (string) ( $n['contact_id.display_name'] ?? '' ), 'where' => 'civi' );
		} catch ( Throwable $e ) {}
	}
	$o = get_option( 'cbm_notes', array() );
	foreach ( (array) ( $o[ $email ] ?? array() ) as $n ) $out[] = $n + array( 'where' => 'mail' );
	usort( $out, function ( $a, $b ) { return strcmp( (string) $b['at'], (string) $a['at'] ); } );
	return $out;
}
function cbm_r_person_note( WP_REST_Request $req ) {
	$email = strtolower( sanitize_email( (string) $req['email'] ) );
	$note  = trim( sanitize_textarea_field( (string) $req['note'] ) );
	if ( ! is_email( $email ) || '' === $note ) return new WP_Error( 'cbm', 'Write a note first.', array( 'status' => 400 ) );
	$note = mb_substr( $note, 0, 4000 );
	$lp   = function_exists( 'cbm_list_person' ) ? cbm_list_person( $email ) : null;
	$cid  = 0;
	if ( cbm_civi() && ! ( $lp && empty( $lp['soft'] ) ) ) {
		try {
			$e = \Civi\Api4\Email::get( false )->addSelect( 'contact_id' )->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )->addOrderBy( 'is_primary', 'DESC' )->setLimit( 1 )->execute()->first();
			$cid = $e ? (int) $e['contact_id'] : 0;
		} catch ( Throwable $x ) {}
	}
	$by = wp_get_current_user();
	$byname = $by && $by->ID ? $by->display_name : 'Chabad Mail';
	if ( $cid ) {
		$vals = array( 'entity_table' => 'civicrm_contact', 'entity_id' => $cid, 'note' => $note, 'subject' => 'Note from Chabad Mail', 'privacy' => 0 );
		$me = $by && $by->ID ? (int) CRM_Core_BAO_UFMatch::getContactId( $by->ID ) : 0;
		if ( $me ) $vals['contact_id'] = $me;
		try { \Civi\Api4\Note::create( false )->setValues( $vals )->execute(); }
		catch ( Throwable $x ) { return new WP_Error( 'cbm', 'CiviCRM did not save the note: ' . $x->getMessage(), array( 'status' => 500 ) ); }
	} else {
		$o = get_option( 'cbm_notes', array() );
		$o[ $email ][] = array( 'note' => $note, 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => $byname );
		update_option( 'cbm_notes', $o, false );
	}
	return array( 'ok' => true, 'saved_in' => $cid ? 'civi' : 'mail', 'notes' => cbm_person_notes( $email, $cid ) );
}
