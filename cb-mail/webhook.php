<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_webhook( $key ) {
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	$want = (string) get_option( 'cbm_hook_key', '' );
	if ( '' === $want || ! hash_equals( $want, $key ) ) { status_header( 404 ); echo 'Not found'; return; }
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { echo 'CB Mail webhook is ready.'; return; }

	$raw  = (string) file_get_contents( 'php://input' );
	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) ) $data = wp_unslash( $_POST );
	if ( ! is_array( $data ) || ! $data ) { echo 'ok'; return; }
	$list = isset( $data['event'] ) ? array( $data ) : array_values( array_filter( $data, 'is_array' ) );
	foreach ( array_slice( $list, 0, 200 ) as $e ) {
		try { cbm_hook_event( $e ); } catch ( Throwable $x ) { error_log( 'CB Mail webhook: ' . $x->getMessage() ); }
	}
	echo 'ok';
}

function cbm_hook_email( $s ) {
	return preg_match( '/[^\s<>"]+@[^\s<>"]+/', (string) $s, $m ) ? strtolower( $m[0] ) : '';
}

function cbm_hook_event( array $e ) {
	global $wpdb;
	$t   = cbm_t();
	$ev  = strtolower( trim( (string) ( $e['event'] ?? '' ) ) );
	if ( ! in_array( $ev, array( 'processed', 'delivered', 'bounce', 'spam', 'reject', 'unsubscribe', 'resubscribe' ), true ) ) return;
	$rcpt   = cbm_hook_email( $e['rcpt'] ?? ( is_array( $e['recipients'] ?? null ) ? reset( $e['recipients'] ) : ( $e['recipients'] ?? '' ) ) );
	$mid    = trim( (string) ( $e['message-id'] ?? ( $e['message_id'] ?? '' ) ) );
	$hid    = substr( (string) ( $e['id'] ?? '' ), 0, 64 );
	$bounce = strtolower( (string) ( $e['bounce'] ?? '' ) );
	$note   = trim( implode( ' — ', array_filter( array( (string) ( $e['message'] ?? '' ), (string) ( $e['context'] ?? '' ), isset( $e['host'] ) ? 'server: ' . $e['host'] : '' ) ) ) );
	$note   = mb_substr( wp_strip_all_tags( $note ), 0, 500 );

	// SMTP2GO retries until it gets an answer, so the same event can arrive twice.
	if ( '' !== $hid && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['h']} WHERE hook_id = %s AND event = %s LIMIT 1", $hid, $ev ) ) ) return;

	// Which CB Mail copy is this?
	$msg = null;
	if ( preg_match( '/cbm-([A-Za-z0-9]{20})@/', $mid, $m ) ) {
		$msg = $wpdb->get_row( $wpdb->prepare( "SELECT id, delivery FROM {$t['m']} WHERE token = %s", $m[1] ) );
	} elseif ( $rcpt ) {
		$st  = strtotime( (string) ( $e['sendtime'] ?? '' ) );
		$msg = $st
			? $wpdb->get_row( $wpdb->prepare( "SELECT id, delivery FROM {$t['m']} WHERE email = %s AND sent_at BETWEEN %s AND %s ORDER BY id DESC LIMIT 1", $rcpt, gmdate( 'Y-m-d H:i:s', $st - 900 ), gmdate( 'Y-m-d H:i:s', $st + 900 ) ) )
			: null;
	}

	$state = array( 'processed' => 'processed', 'delivered' => 'delivered', 'reject' => 'rejected', 'spam' => 'spam', 'bounce' => ( 'soft' === $bounce ? 'delayed' : 'bounced' ) );
	$rank  = array( '' => 0, 'processed' => 1, 'delayed' => 2, 'delivered' => 3, 'rejected' => 4, 'bounced' => 5, 'spam' => 6 );
	$now   = current_time( 'mysql', true );
	if ( $msg ) {
		if ( isset( $state[ $ev ] ) && $rank[ $state[ $ev ] ] >= ( $rank[ $msg->delivery ] ?? 0 ) ) {
			$wpdb->update( $t['m'], array( 'delivery' => $state[ $ev ], 'delivery_at' => $now, 'delivery_note' => $note ? $note : null ), array( 'id' => $msg->id ) );
		}
		if ( 'processed' !== $ev ) {
			$type = 'bounce' === $ev ? ( 'soft' === $bounce ? 'delayed' : 'bounce' ) : $ev;
			$wpdb->insert( $t['e'], array( 'msg_id' => $msg->id, 'type' => $type, 'url' => $note, 'client' => '', 'ua' => '', 'auto' => 0, 'created_at' => $now ) );
		}
	}

	$civi = $rcpt ? cbm_hook_civi( $ev, $bounce, $rcpt ) : '';
	if ( $rcpt && 'unsubscribe' === $ev && function_exists( 'cbm_unsub_notify' ) ) cbm_unsub_notify( $rcpt, 'SMTP2GO', $msg ? (int) $msg->id : 0, 'smtp2go', (string) ( $e['subject'] ?? '' ) ); // email the rabbi
	$wpdb->insert( $t['h'], array(
		'hook_id' => $hid, 'event' => $ev, 'rcpt' => $rcpt, 'subject' => mb_substr( (string) ( $e['subject'] ?? '' ), 0, 255 ),
		'message_id' => mb_substr( $mid, 0, 255 ), 'bounce' => $bounce, 'note' => $note, 'msg_id' => $msg ? $msg->id : 0, 'civi' => $civi, 'created_at' => $now,
	) );
}

/** Keep CiviCRM (or Contacts) clean: hard bounces go on hold, spam complaints and unsubscribes are opted out. Returns what was done. */
function cbm_hook_civi( $ev, $bounce, $rcpt ) {
	if ( ! in_array( $ev, array( 'bounce', 'spam', 'unsubscribe' ), true ) || ( 'bounce' === $ev && 'soft' === $bounce ) ) return '';
	if ( ! cbm_civi() ) return function_exists( 'cbm_book_status' ) ? cbm_book_status( $rcpt, 'bounce' === $ev ? 'hold' : 'optout' ) : ''; // 2.4.0: Contacts
	try {
		$emails = \Civi\Api4\Email::get( false )->addSelect( 'id', 'contact_id', 'on_hold' )
			->addWhere( 'email', '=', $rcpt )->addWhere( 'contact_id.is_deleted', '=', false )->execute();
		if ( ! count( $emails ) ) return 'no contact';
		if ( 'bounce' === $ev ) {
			$ids = array();
			foreach ( $emails as $r ) if ( ! $r['on_hold'] ) $ids[] = $r['id'];
			if ( $ids ) \Civi\Api4\Email::update( false )->addWhere( 'id', 'IN', $ids )->addValue( 'on_hold', 1 )->execute();
			return $ids ? 'on hold' : 'already on hold';
		}
		$cids = array_values( array_unique( array_map( 'intval', array_column( (array) $emails->getArrayCopy(), 'contact_id' ) ) ) );
		\Civi\Api4\Contact::update( false )->addWhere( 'id', 'IN', $cids )->addValue( 'is_opt_out', true )->execute();
		return 'opted out';
	} catch ( Throwable $x ) {
		return 'error: ' . mb_substr( $x->getMessage(), 0, 30 );
	}
}
