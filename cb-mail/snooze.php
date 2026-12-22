<?php
/**
 * Snooze. Gmail's API has no snooze, so Chabad Mail does it:
 * snoozing archives the conversation (takes it out of Inbox) and remembers when to bring it back; the 5-minute job
 * puts it back in Inbox as unread at that time and sends a phone notification. Table {prefix}cbm_snooze.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_snooze_table() { global $wpdb; return $wpdb->prefix . 'cbm_snooze'; }
add_action( 'init', function () {
	if ( '1' === get_option( 'cbm_snooze_db' ) ) return;
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_snooze_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  acct varchar(190) NOT NULL,
  thread varchar(40) NOT NULL,
  until_at datetime NOT NULL,
  subject varchar(255) NOT NULL DEFAULT '',
  sender varchar(255) NOT NULL DEFAULT '',
  snippet varchar(255) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'snoozed',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_until (status, until_at),
  KEY thread (thread)
) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'cbm_snooze_db', '1', false );
}, 5 );

add_action( 'rest_api_init', function () {
	foreach ( array( array( '/g/snooze', 'POST', 'cbm_snooze_r_add' ), array( '/g/unsnooze', 'POST', 'cbm_snooze_r_del' ), array( '/g/snoozed', 'GET', 'cbm_snooze_r_list' ) ) as $r )
		register_rest_route( 'cbmail/v1', $r[0], array( 'methods' => $r[1], 'callback' => $r[2], 'permission_callback' => 'cbm_can' ) );
} );

function cbm_snooze_r_add( WP_REST_Request $req ) {
	global $wpdb;
	$e  = strtolower( (string) $req['acct'] );
	$id = preg_replace( '/[^0-9a-f]/i', '', (string) $req['id'] );
	$ts = strtotime( (string) $req['until'] );
	if ( ! cbm_g_has( $e ) || ! $id ) return new WP_Error( 'cbm', 'That conversation was not found.', array( 'status' => 404 ) );
	if ( ! $ts || $ts < time() + 60 ) return new WP_Error( 'cbm', 'Please pick a time in the future.', array( 'status' => 400 ) );
	$r = cbm_g_call( $e, 'POST', 'threads/' . $id . '/modify', array(), array( 'removeLabelIds' => array( 'INBOX' ) ) );
	if ( is_wp_error( $r ) ) return $r;
	$wpdb->update( cbm_snooze_table(), array( 'status' => 'replaced' ), array( 'acct' => $e, 'thread' => $id, 'status' => 'snoozed' ) );
	$wpdb->insert( cbm_snooze_table(), array( 'acct' => $e, 'thread' => $id, 'until_at' => gmdate( 'Y-m-d H:i:s', $ts ),
		'subject' => mb_substr( sanitize_text_field( (string) $req['subject'] ), 0, 250 ), 'sender' => mb_substr( sanitize_text_field( (string) $req['from'] ), 0, 250 ),
		'snippet' => mb_substr( sanitize_text_field( (string) $req['snippet'] ), 0, 250 ), 'status' => 'snoozed', 'created_at' => current_time( 'mysql', true ) ) );
	delete_transient( 'cbm_gunread' );
	return array( 'ok' => true, 'sid' => (int) $wpdb->insert_id, 'until' => gmdate( 'c', $ts ), 'count' => cbm_snooze_count() );
}
function cbm_snooze_r_del( WP_REST_Request $req ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbm_snooze_table() . " WHERE id = %d AND status = 'snoozed'", (int) $req['sid'] ), ARRAY_A );
	if ( ! $row ) return new WP_Error( 'cbm', 'It is not snoozed any more.', array( 'status' => 404 ) );
	$r = cbm_g_call( $row['acct'], 'POST', 'threads/' . $row['thread'] . '/modify', array(), array( 'addLabelIds' => array( 'INBOX' ) ) );
	if ( is_wp_error( $r ) ) return $r;
	$wpdb->update( cbm_snooze_table(), array( 'status' => 'cancelled' ), array( 'id' => (int) $row['id'] ) );
	delete_transient( 'cbm_gunread' );
	return array( 'ok' => true, 'count' => cbm_snooze_count() );
}
function cbm_snooze_count() { global $wpdb; return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_snooze_table() . " WHERE status = 'snoozed'" ); }
function cbm_snooze_r_list() {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT * FROM ' . cbm_snooze_table() . " WHERE status = 'snoozed' ORDER BY until_at LIMIT 200", ARRAY_A );
	return array( 'count' => count( $rows ), 'items' => array_map( function ( $r ) {
		return array( 'sid' => (int) $r['id'], 'acct' => $r['acct'], 'id' => $r['thread'], 'until' => $r['until_at'] . 'Z', 'subject' => $r['subject'], 'from' => $r['sender'], 'snippet' => $r['snippet'] );
	}, $rows ) );
}

/** Bring back what is due (5-minute job). */
add_action( 'cbm_sched_tick', function () {
	global $wpdb;
	$due = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cbm_snooze_table() . " WHERE status = 'snoozed' AND until_at <= %s ORDER BY until_at LIMIT 20", current_time( 'mysql', true ) ), ARRAY_A );
	foreach ( $due as $r ) {
		$res = cbm_g_call( $r['acct'], 'POST', 'threads/' . $r['thread'] . '/modify', array(), array( 'addLabelIds' => array( 'INBOX', 'UNREAD' ) ) );
		if ( is_wp_error( $res ) ) continue; // try again next time
		$wpdb->update( cbm_snooze_table(), array( 'status' => 'back' ), array( 'id' => (int) $r['id'] ) );
		if ( function_exists( 'cbm_push_notify' ) ) cbm_push_notify( 'mail', 'Back from snooze' . ( $r['sender'] ? ': ' . $r['sender'] : '' ), $r['subject'] ? $r['subject'] : '(no subject)', cbm_app_rel( '#t/' ) . rawurlencode( $r['acct'] ) . '/' . $r['thread'], 's' . $r['thread'] );
	}
	if ( $due ) delete_transient( 'cbm_gunread' );
}, 25 );
