<?php
/**
 * Reports
 * GET /reports?days=30|90|365 → totals, per-email open/click rates, and opens/clicks per day.
 * Only "Likely person" activity counts (cbm_msg.opens / clicks are already human-only after cbm_recount).
 * Emails sent as ONE shared email to several people (kind 'all') can't be counted per person, so they are left out of the rates.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/reports', array( 'methods' => 'GET', 'callback' => 'cbm_r_reports', 'permission_callback' => 'cbm_can' ) );
} );

function cbm_r_reports( WP_REST_Request $req ) {
	global $wpdb;
	$t    = cbm_t();
	$days = in_array( (int) $req['days'], array( 1, 7, 30, 90, 365 ), true ) ? (int) $req['days'] : 30; // 1 = last 24 hours (by hour)
	$from = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.id, b.subject, b.created_at,
			SUM(m.kind <> 'all') n, SUM(m.kind = 'all') grp,
			SUM(m.kind <> 'all' AND (m.status = 'failed' OR m.delivery IN ('bounced','rejected'))) failed,
			SUM(m.kind <> 'all' AND m.opens > 0) opened, SUM(m.kind <> 'all' AND m.clicks > 0) clicked
		FROM {$t['b']} b JOIN {$t['m']} m ON m.batch_id = b.id
		WHERE b.created_at >= %s GROUP BY b.id ORDER BY b.id DESC", $from ), ARRAY_A );

	$emails = array(); $tot = array( 'emails' => 0, 'people' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'failed' => 0, 'shared' => 0 );
	foreach ( $rows as $r ) {
		if ( (int) $r['grp'] > 0 ) { $tot['shared']++; continue; }
		$n = (int) $r['n']; $f = (int) $r['failed']; $d = max( 0, $n - $f );
		$tot['emails']++; $tot['people'] += $n; $tot['delivered'] += $d; $tot['opened'] += (int) $r['opened']; $tot['clicked'] += (int) $r['clicked']; $tot['failed'] += $f;
		$emails[] = array( 'id' => (int) $r['id'], 'subject' => (string) $r['subject'], 'date' => $r['created_at'] . 'Z', 'n' => $n, 'delivered' => $d,
			'opened' => (int) $r['opened'], 'clicked' => (int) $r['clicked'], 'failed' => $f );
	}
	$tot['unsub'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbm_unsub WHERE created_at >= %s", $from ) );

	// opens and clicks per day (site time), human only
	$off  = (int) round( (float) get_option( 'gmt_offset' ) * 3600 );
	$ev   = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(e.created_at + INTERVAL %d SECOND) d, e.type, COUNT(*) c
		FROM {$t['e']} e WHERE e.created_at >= %s AND e.verdict = 'human' AND e.type IN ('open','click') GROUP BY d, e.type", $off, $from ), ARRAY_A );
	$map  = array();
	foreach ( $ev as $e ) $map[ $e['d'] ][ $e['type'] ] = (int) $e['c'];
	$series = array();
	if ( 1 === $days ) { // last 24 hours, one point per hour (site time)
		$hr = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(e.created_at + INTERVAL %d SECOND, '%%Y-%%m-%%d %%H') h, e.type, COUNT(*) c
			FROM {$t['e']} e WHERE e.created_at >= %s AND e.verdict = 'human' AND e.type IN ('open','click') GROUP BY h, e.type", $off, $from ), ARRAY_A );
		$hm = array(); foreach ( $hr as $e ) $hm[ $e['h'] ][ $e['type'] ] = (int) $e['c'];
		for ( $i = 23; $i >= 0; $i-- ) { $k = gmdate( 'Y-m-d H', time() + $off - $i * HOUR_IN_SECONDS ); $series[] = array( 'd' => $k, 'opens' => (int) ( $hm[ $k ]['open'] ?? 0 ), 'clicks' => (int) ( $hm[ $k ]['click'] ?? 0 ) ); }
		return array( 'days' => $days, 'hourly' => true, 'totals' => $tot, 'emails' => array_slice( $emails, 0, 40 ), 'daily' => $series );
	}
	$span   = min( $days, 90 ); // a daily chart longer than 90 days is unreadable; the totals still cover the whole range
	for ( $i = $span - 1; $i >= 0; $i-- ) {
		$day = gmdate( 'Y-m-d', time() + $off - $i * DAY_IN_SECONDS );
		$series[] = array( 'd' => $day, 'opens' => (int) ( $map[ $day ]['open'] ?? 0 ), 'clicks' => (int) ( $map[ $day ]['click'] ?? 0 ) );
	}
	return array( 'days' => $days, 'totals' => $tot, 'emails' => array_slice( $emails, 0, 40 ), 'daily' => $series );
}
