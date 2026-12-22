<?php
/**
 * "Send later" for CB Mail.
 * The compose window posts to /send with send_at (ISO time). cbm_r_send() saves the message here instead of sending
 * (attachments are already stored under CBM_FILES). WP-Cron (run every 5 minutes by the server's crontab:
 * `wp cron event run --due-now`) sends anything due through the normal cbm_r_send() path, as the person who scheduled it.
 * No sending on Shabbat: times from Friday 3:00 PM to Saturday 11:59 PM (site time) are refused.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_sched_table() { global $wpdb; return $wpdb->prefix . 'cbm_sched'; }
function cbm_sched_install() {
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_sched_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  send_at datetime NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'scheduled',
  payload longtext NOT NULL,
  atts longtext NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  error text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_send (status, send_at)
) " . $wpdb->get_charset_collate() . ';' );
}

/** Is this moment (unix ts) on Shabbat by our simple rule? Friday 15:00 – Saturday 23:59 site time. */
function cbm_is_shabbat_time( $ts ) {
	$d = new DateTime( '@' . $ts ); $d->setTimezone( wp_timezone() );
	$w = (int) $d->format( 'w' ); $h = (int) $d->format( 'G' );
	return 6 === $w || ( 5 === $w && $h >= 15 );
}

/** Called from cbm_r_send() after attachments are saved. Returns a REST response array or WP_Error. */
function cbm_sched_store( WP_REST_Request $req, $atts ) {
	global $wpdb;
	$ts = strtotime( (string) $req['send_at'] );
	if ( ! $ts ) return new WP_Error( 'cbm', 'That send time wasn’t understood. Please pick it again.', array( 'status' => 400 ) );
	if ( $ts < time() + 60 ) return new WP_Error( 'cbm', 'Please pick a time at least a couple of minutes from now.', array( 'status' => 400 ) );
	if ( $ts > time() + 366 * DAY_IN_SECONDS ) return new WP_Error( 'cbm', 'Please pick a time within the next year.', array( 'status' => 400 ) );
	if ( cbm_is_shabbat_time( $ts ) ) return new WP_Error( 'cbm', 'That time is on Shabbat (Friday afternoon to Saturday night). Please pick another time.', array( 'status' => 400 ) );
	$payload = array();
	foreach ( array( 'from', 'to', 'cc', 'bcc', 'subject', 'html', 'separate', 'reply', 'save', 'tag' ) as $k ) $payload[ $k ] = (string) $req[ $k ];
	$wpdb->insert( cbm_sched_table(), array(
		'send_at' => gmdate( 'Y-m-d H:i:s', $ts ), 'status' => 'scheduled', 'payload' => wp_json_encode( $payload ), 'atts' => wp_json_encode( $atts ),
		'user_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ),
	) );
	cbm_sched_ensure_cron();
	return array( 'scheduled' => (int) $wpdb->insert_id, 'send_at' => gmdate( 'c', $ts ) );
}

// ---------- cron ----------
add_filter( 'cron_schedules', function ( $s ) { $s['cbm_5min'] = array( 'interval' => 300, 'display' => 'Every 5 minutes (CB Mail)' ); return $s; } );
function cbm_sched_ensure_cron() { if ( ! wp_next_scheduled( 'cbm_sched_tick' ) ) wp_schedule_event( time() + 60, 'cbm_5min', 'cbm_sched_tick' ); }
add_action( 'init', function () { if ( get_option( 'cbm_db' ) && ! wp_next_scheduled( 'cbm_sched_tick' ) ) cbm_sched_ensure_cron(); } );
add_action( 'cbm_sched_tick', 'cbm_sched_run' );

function cbm_sched_run( $only_id = 0 ) {
	global $wpdb;
	$T   = cbm_sched_table();
	$due = $only_id
		? $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $T WHERE id=%d AND status='scheduled'", $only_id ) )
		: $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $T WHERE status='scheduled' AND send_at <= %s ORDER BY send_at LIMIT 10", current_time( 'mysql', true ) ) );
	$prev_user = get_current_user_id();
	foreach ( $due as $id ) {
		if ( ! $wpdb->update( $T, array( 'status' => 'sending' ), array( 'id' => $id, 'status' => 'scheduled' ) ) ) continue; // someone else took it
		$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $T WHERE id=%d", $id ), ARRAY_A );
		$p   = (array) json_decode( $job['payload'], true );
		unset( $p['send_at'] );
		wp_set_current_user( (int) $job['user_id'] );
		$req = new WP_REST_Request( 'POST', '/cbmail/v1/send' );
		$req->set_body_params( $p );
		$GLOBALS['cbm_cron_atts'] = (array) json_decode( $job['atts'], true );
		$res = cbm_r_send( $req );
		unset( $GLOBALS['cbm_cron_atts'] );
		if ( is_wp_error( $res ) ) {
			$wpdb->update( $T, array( 'status' => 'failed', 'error' => $res->get_error_message() ), array( 'id' => $id ) );
			wp_mail( get_option( 'admin_email' ), 'Chabad Mail: a scheduled email was not sent', 'The email "' . ( $p['subject'] ?? '' ) . '" scheduled for ' . get_date_from_gmt( $job['send_at'], 'D, M j, g:i A' ) . " could not be sent:\n\n" . $res->get_error_message() . "\n\nOpen Chabad Mail → Scheduled to try again." );
		} else {
			$wpdb->update( $T, array( 'status' => 'sent', 'batch_id' => (int) ( $res['id'] ?? 0 ), 'error' => ! empty( $res['failed'] ) ? 'Not sent to: ' . implode( ', ', $res['failed'] ) : null ), array( 'id' => $id ) );
		}
	}
	wp_set_current_user( $prev_user );
	return count( $due );
}

// ---------- REST ----------
add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/scheduled', array( 'methods' => 'GET', 'callback' => 'cbm_sched_r_list', 'permission_callback' => 'cbm_can' ) );
	register_rest_route( 'cbmail/v1', '/scheduled/(?P<id>\d+)', array(
		array( 'methods' => 'GET', 'callback' => 'cbm_sched_r_get', 'permission_callback' => 'cbm_can' ),
		array( 'methods' => 'POST', 'callback' => 'cbm_sched_r_act', 'permission_callback' => 'cbm_can' ),
	) );
} );
function cbm_sched_count() { global $wpdb; return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_sched_table() . " WHERE status IN ('scheduled','sending')" ); }
function cbm_sched_r_list() {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT * FROM ' . cbm_sched_table() . " WHERE status IN ('scheduled','sending','failed') ORDER BY send_at LIMIT 100", ARRAY_A );
	$out  = array();
	foreach ( $rows as $r ) {
		$p = (array) json_decode( $r['payload'], true );
		$people = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $k ) foreach ( (array) json_decode( (string) ( $p[ $k ] ?? '' ), true ) as $x ) $people[] = ! empty( $x['name'] ) ? $x['name'] : ( $x['email'] ?? '' );
		$out[] = array( 'id' => (int) $r['id'], 'status' => $r['status'], 'send_at' => $r['send_at'] . 'Z', 'subject' => $p['subject'] ?? '', 'from' => $p['from'] ?? '',
			'people' => $people, 'separate' => ! empty( $p['separate'] ), 'snippet' => mb_substr( trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) ( $p['html'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) ) ), 0, 140 ),
			'attach' => count( (array) json_decode( $r['atts'], true ) ), 'error' => $r['error'] );
	}
	return array( 'items' => $out, 'count' => cbm_sched_count() );
}
function cbm_sched_r_act( WP_REST_Request $req ) {
	global $wpdb;
	$id = (int) $req['id']; $T = cbm_sched_table();
	$action = (string) $req['action'];
	if ( 'cancel' === $action ) {
		$n = $wpdb->query( $wpdb->prepare( "UPDATE $T SET status='cancelled' WHERE id=%d AND status IN ('scheduled','failed')", $id ) );
		return $n ? array( 'ok' => true, 'count' => cbm_sched_count() ) : new WP_Error( 'cbm', 'It is already being sent.', array( 'status' => 409 ) );
	}
	if ( 'edit' === $action ) { // take it off the schedule and back into Drafts, so it can be changed and scheduled again
		$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $T WHERE id=%d AND status IN ('scheduled','failed')", $id ), ARRAY_A );
		if ( ! $job || ! $wpdb->query( $wpdb->prepare( "UPDATE $T SET status='cancelled' WHERE id=%d AND status IN ('scheduled','failed')", $id ) ) )
			return new WP_Error( 'cbm', 'It is already being sent.', array( 'status' => 409 ) );
		$p = (array) json_decode( $job['payload'], true );
		$payload = array();
		foreach ( array( 'from', 'to', 'cc', 'bcc', 'subject', 'reply', 'html' ) as $k ) $payload[ $k ] = (string) ( $p[ $k ] ?? '' );
		$payload['separate'] = ! empty( $p['separate'] ) ? '1' : '';
		$now = current_time( 'mysql', true );
		$wpdb->insert( cbm_draft_table(), array( 'user_id' => get_current_user_id(), 'payload' => wp_json_encode( $payload ), 'atts' => $job['atts'] ? $job['atts'] : '[]', 'created_at' => $now, 'updated_at' => $now ) );
		return array( 'ok' => true, 'draft' => (int) $wpdb->insert_id, 'was' => $job['send_at'] . 'Z', 'count' => cbm_sched_count(), 'drafts' => cbm_draft_count() );
	}
	if ( 'now' === $action ) {
		$wpdb->query( $wpdb->prepare( "UPDATE $T SET status='scheduled', send_at=%s WHERE id=%d AND status IN ('scheduled','failed')", current_time( 'mysql', true ), $id ) );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
		cbm_sched_run( $id );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, batch_id, error FROM $T WHERE id=%d", $id ), ARRAY_A );
		if ( 'failed' === $row['status'] ) return new WP_Error( 'cbm', $row['error'] ? $row['error'] : 'Not sent.', array( 'status' => 502 ) );
		return array( 'ok' => true, 'id' => (int) $row['batch_id'], 'count' => cbm_sched_count() );
	}
	return new WP_Error( 'cbm', 'Unknown action.', array( 'status' => 400 ) );
}

/** Preview of a scheduled email: filled in as the first person, unsubscribe link harmless. */
function cbm_sched_r_get( WP_REST_Request $req ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbm_sched_table() . ' WHERE id=%d', (int) $req['id'] ), ARRAY_A );
	if ( ! $row ) return new WP_Error( 'cbm', 'That scheduled email is gone.', array( 'status' => 404 ) );
	$p = (array) json_decode( $row['payload'], true );
	$people = array(); $first = null;
	foreach ( array( 'to', 'cc', 'bcc' ) as $k ) foreach ( (array) json_decode( (string) ( $p[ $k ] ?? '' ), true ) as $x ) {
		$e = sanitize_email( $x['email'] ?? '' ); if ( ! $e ) continue;
		$people[] = array( 'email' => $e, 'name' => sanitize_text_field( $x['name'] ?? '' ) );
		if ( ! $first ) $first = $x;
	}
	$who = $first && function_exists( 'cbm_test_person' ) ? cbm_test_person( sanitize_email( $first['email'] ), sanitize_text_field( $first['name'] ?? '' ) ) : array( 'first' => '', 'last' => '', 'title' => '', 'name' => '' );
	$html = cbm_fill( cbm_kses( (string) ( $p['html'] ?? '' ) ), $who, true );
	if ( function_exists( 'cbm_unsub_apply' ) && defined( 'CBM_TEST_TOKEN' ) ) $html = cbm_unsub_apply( $html, cbm_track_base( (string) $p['from'] ), CBM_TEST_TOKEN );
	return array( 'id' => (int) $row['id'], 'status' => $row['status'], 'send_at' => $row['send_at'] . 'Z', 'from' => (string) ( $p['from'] ?? '' ),
		'subject' => cbm_fill( (string) ( $p['subject'] ?? '' ), $who, false ), 'separate' => ! empty( $p['separate'] ), 'people' => $people,
		'as' => $who['name'] ? $who['name'] : ( $first['email'] ?? '' ), 'html' => $html, 'error' => $row['error'],
		'attach' => array_map( function ( $a ) { return array( 'name' => $a['name'] ?? '', 'size' => (int) ( $a['size'] ?? 0 ) ); }, (array) json_decode( $row['atts'], true ) ) );
}
