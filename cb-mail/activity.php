<?php
/**
 * ACTIVITY page.
 *
 * GET /activity?before=<UTC datetime>&type=all|open|click|delivery|sent&auto=0|1&peek=0|1
 * One feed, newest first, from:
 *   - cbm_event: opens and clicks (Likely person + Uncertain; Automated only with auto=1), delivery events from the SMTP2GO webhook
 *     (deliveries of one email within the same minute are grouped into one line)
 *   - cbm_unsub: unsubscribes
 *   - cbm_batch: each email sent (one line per email, with how many were not sent)
 * "new" = newer than that email's seen_at (the same mark the tracking lists use). Loading the page (not peek) moves each shown
 * email's seen_at up to the newest activity shown for it, so it stops being bold in All tracked / Opened / Clicked too.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/activity', array( 'methods' => 'GET', 'callback' => 'cbm_act_r_list', 'permission_callback' => 'cbm_can' ) );
} );

/** New (unseen) real opens, clicks and unsubscribes in the last CBM_NEW_DAYS days — the Activity badge. */
function cbm_act_new_count() {
	global $wpdb;
	$t = cbm_t();
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['e']} e JOIN {$t['m']} m ON m.id = e.msg_id JOIN {$t['b']} b ON b.id = m.batch_id
		WHERE e.created_at > UTC_TIMESTAMP() - INTERVAL " . (int) CBM_NEW_DAYS . " DAY AND e.type IN ('open','click') AND e.verdict = 'human'
		AND e.created_at > IFNULL(b.seen_at, '1970-01-01')" )
		+ (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_unsub_table() . " u JOIN {$t['b']} b ON b.id = u.batch_id
		WHERE u.created_at > UTC_TIMESTAMP() - INTERVAL " . (int) CBM_NEW_DAYS . " DAY AND u.created_at > IFNULL(b.seen_at, '1970-01-01')" ); // unsubscribes count as new too
}

function cbm_act_r_list( WP_REST_Request $req ) {
	global $wpdb;
	$t      = cbm_t();
	$lim    = 120;
	$before = preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $req['before'] ) ? (string) $req['before'] : gmdate( 'Y-m-d H:i:s', time() + 60 );
	$type   = in_array( (string) $req['type'], array( 'open', 'click', 'delivery', 'sent', 'you' ), true ) ? (string) $req['type'] : 'all';
	$auto   = ! empty( $req['auto'] );
	$items  = array();
	$who    = function ( $r ) { return 'all' === $r['kind'] ? 'Someone' : ( '' !== trim( (string) $r['name'] ) ? $r['name'] : $r['email'] ); };

	// opens + clicks, one line each
	if ( in_array( $type, array( 'all', 'open', 'click' ), true ) ) {
		$types = 'all' === $type ? "'open','click'" : "'" . $type . "'";
		$verd  = $auto ? "'human','unsure','auto'" : "'human','unsure'";
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.type, e.url, e.client, e.verdict, e.reason, e.created_at, e.ua, e.ip, e.host, e.country, e.city, e.region, e.postal, e.asn, m.id mid, m.name, m.email, m.kind, b.id bid, b.subject, b.seen_at
			FROM {$t['e']} e JOIN {$t['m']} m ON m.id = e.msg_id JOIN {$t['b']} b ON b.id = m.batch_id
			WHERE e.created_at <= %s AND e.type IN ($types) AND e.verdict IN ($verd) ORDER BY e.created_at DESC, e.id DESC LIMIT %d", $before, $lim ), ARRAY_A );
		foreach ( $rows as $r ) {
			$items[] = array(
				'key' => 'e' . $r['id'], 'type' => $r['type'], 'at' => $r['created_at'], 'batch' => (int) $r['bid'], 'msg' => (int) $r['mid'],
				'who' => $who( $r ), 'email' => 'all' === $r['kind'] ? '' : $r['email'], 'subject' => (string) $r['subject'],
				'url' => 'click' === $r['type'] ? (string) $r['url'] : '', 'client' => (string) $r['client'], 'verdict' => (string) $r['verdict'], 'reason' => (string) $r['reason'], 'place' => function_exists( 'cbm_place_short' ) ? cbm_place_short( $r ) : '',
				'new' => 'human' === $r['verdict'] && $r['created_at'] > (string) $r['seen_at'], 'seen_at' => (string) $r['seen_at'],
			);
		}
	}
	if ( function_exists( 'cbm_last_place' ) ) { // no place of their own for this one (Gmail, Yahoo, Apple…) → the person's last known place
		$need = array();
		foreach ( $items as $it ) if ( in_array( $it['type'], array( 'open', 'click' ), true ) && '' === ( $it['place'] ?? '' ) && '' !== $it['email'] && 'auto' !== $it['verdict'] ) $need[ strtolower( $it['email'] ) ] = 1;
		$last = $need ? cbm_last_place( array_keys( $need ) ) : array();
		foreach ( $items as $k => $it ) if ( in_array( $it['type'], array( 'open', 'click' ), true ) && '' === ( $it['place'] ?? '' ) && 'auto' !== $it['verdict'] && isset( $last[ strtolower( $it['email'] ) ] ) ) $items[ $k ]['place'] = cbm_last_text( $last[ strtolower( $it['email'] ) ] );
	}
	// delivery events (SMTP2GO): delivered grouped per email per minute; problems one line each
	if ( in_array( $type, array( 'all', 'delivery' ), true ) ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT e.type, b.id bid, b.subject, b.seen_at, MAX(e.created_at) at, MIN(e.id) id, COUNT(*) n,
				SUBSTRING_INDEX(GROUP_CONCAT(IF(m.name = '', m.email, m.name) ORDER BY e.id SEPARATOR '\n'), '\n', 4) names, MAX(m.id) mid, MAX(e.url) note, MAX(m.email) email
			FROM {$t['e']} e JOIN {$t['m']} m ON m.id = e.msg_id JOIN {$t['b']} b ON b.id = m.batch_id
			WHERE e.created_at <= %s AND e.type IN ('delivered','bounce','delayed','reject','spam','unsubscribe','resubscribe')
			GROUP BY e.type, b.id, IF(e.type = 'delivered', DATE_FORMAT(e.created_at, '%%Y-%%m-%%d %%H:%%i'), e.id)
			ORDER BY at DESC LIMIT %d", $before, $lim ), ARRAY_A );
		foreach ( $rows as $r ) {
			$items[] = array(
				'key' => 'd' . $r['id'], 'type' => $r['type'], 'at' => $r['at'], 'batch' => (int) $r['bid'], 'msg' => (int) $r['mid'], 'n' => (int) $r['n'],
				'who' => str_replace( "\n", ', ', (string) $r['names'] ), 'email' => 1 === (int) $r['n'] ? (string) $r['email'] : '', 'subject' => (string) $r['subject'], 'note' => (string) $r['note'],
				'new' => 'delivered' !== $r['type'] && $r['at'] > (string) $r['seen_at'], 'seen_at' => (string) $r['seen_at'],
			);
		}
		// unsubscribes from the unsubscribe page / one-click header
		$U = cbm_unsub_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT u.id, u.email, u.created_at, u.batch_id, u.msg_id, b.subject, b.seen_at, m.name
			FROM $U u LEFT JOIN {$t['b']} b ON b.id = u.batch_id LEFT JOIN {$t['m']} m ON m.id = u.msg_id
			WHERE u.created_at <= %s ORDER BY u.created_at DESC LIMIT 40", $before ), ARRAY_A );
		foreach ( $rows as $r ) {
			$items[] = array(
				'key' => 'u' . $r['id'], 'type' => 'unsubscribe', 'at' => $r['created_at'], 'batch' => (int) $r['batch_id'], 'msg' => (int) $r['msg_id'],
				'who' => '' !== trim( (string) $r['name'] ) ? $r['name'] : $r['email'], 'email' => (string) $r['email'], 'subject' => (string) $r['subject'],
				'new' => $r['batch_id'] && $r['created_at'] > (string) $r['seen_at'], 'seen_at' => (string) $r['seen_at'],
			);
		}
	}
	// each email sent (one line per email)
	if ( in_array( $type, array( 'all', 'sent' ), true ) ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.id, b.subject, b.created_at, b.via, b.separate,
				SUM(m.kind <> 'all') n, SUM(m.status = 'failed') failed,
				SUBSTRING_INDEX(GROUP_CONCAT(IF(m.kind = 'all', NULL, IF(m.name = '', m.email, m.name)) ORDER BY m.id SEPARATOR '\n'), '\n', 3) names
			FROM {$t['b']} b JOIN {$t['m']} m ON m.batch_id = b.id WHERE b.created_at <= %s GROUP BY b.id ORDER BY b.created_at DESC LIMIT 40", $before ), ARRAY_A );
		foreach ( $rows as $r ) {
			$items[] = array(
				'key' => 's' . $r['id'], 'type' => 'sent', 'at' => $r['created_at'], 'batch' => (int) $r['id'], 'msg' => 0, 'n' => (int) $r['n'], 'failed' => (int) $r['failed'],
				'who' => str_replace( "\n", ', ', (string) $r['names'] ), 'subject' => (string) $r['subject'], 'via' => (string) $r['via'], 'new' => false,
			);
		}
	}

	// your actions, failed send attempts (actlog.php)
	if ( in_array( $type, array( 'all', 'sent', 'you' ), true ) && function_exists( 'cbm_log_items' ) ) $items = array_merge( $items, cbm_log_items( $before, $lim, 'sent' === $type ) );

	usort( $items, function ( $a, $b ) { return strcmp( $b['at'], $a['at'] ) ?: strcmp( $b['key'], $a['key'] ); } );
	$more  = count( $items ) > $lim;
	$items = array_slice( $items, 0, $lim );
	$next  = $more && $items ? $items[ count( $items ) - 1 ]['at'] : null; // inclusive: the app drops lines it already has (same key)

	// seen: each email shown gets seen_at = newest activity shown for it (newer activity that arrives later stays new)
	if ( empty( $req['peek'] ) ) {
		$upto = array();
		foreach ( $items as $it ) if ( $it['batch'] && ! in_array( $it['type'], array( 'sent', 'action' ), true ) && ( ! isset( $upto[ $it['batch'] ] ) || $it['at'] > $upto[ $it['batch'] ] ) ) $upto[ $it['batch'] ] = $it['at'];
		foreach ( $upto as $bid => $at ) $wpdb->query( $wpdb->prepare( "UPDATE {$t['b']} SET seen_at = %s WHERE id = %d AND (seen_at IS NULL OR seen_at < %s)", $at, $bid, $at ) );
	}
	// activity on a REPLY you sent (Gmail, "Re: …") opens that person's conversation — their copy of the original email, their reply and
	// yours — scrolled to your reply with the rest folded. th = [account, thread, sent time].
	$bids = array_values( array_unique( array_filter( array_column( $items, 'batch' ) ) ) );
	$th   = array();
	if ( $bids && function_exists( 'cbm_g_has' ) ) {
		foreach ( $wpdb->get_results( "SELECT id, from_header, gmail_thread, created_at FROM {$t['b']} WHERE via = 'gmail' AND gmail_thread <> '' AND subject LIKE 'Re:%' AND id IN (" . implode( ',', array_map( 'intval', $bids ) ) . ')', ARRAY_A ) as $b ) {
			$acct = cbm_email_of( $b['from_header'] );
			if ( cbm_g_has( $acct ) ) $th[ (int) $b['id'] ] = array( $acct, $b['gmail_thread'], $b['created_at'] . 'Z' );
		}
	}
	foreach ( $items as &$it ) { $it['at'] .= 'Z'; unset( $it['seen_at'] ); if ( isset( $th[ $it['batch'] ] ) ) $it['th'] = $th[ $it['batch'] ]; }
	unset( $it );
	return array( 'items' => $items, 'more' => $more, 'next' => $next, 'counts' => cbm_counts() );
}
