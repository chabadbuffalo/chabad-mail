<?php
/**
 * Tracking accuracy:
 * - /m/o and /m/c answer first, then record (fastcgi_finish_request), with IP, country and reverse-DNS host.
 * - Your own views (signed in to WordPress as admin, or to yoursite/mail) are not recorded.
 * - Every event gets a verdict: human ("Likely person"), unsure ("Uncertain") or auto ("Automated"), with the reason.
 *   Only "human" counts as an open/click; uncertain ones are counted separately (msg.uopens / msg.uclicks).
 * - Outgoing mail: our old tracking links/pixels in quoted text are turned back into the real links / removed, Outlook
 *   Safe Links are unwrapped, links inside quoted or forwarded text and security-banner links are not tracked,
 *   and data: images are saved as files so they show in every mail app.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_track_hosts_rx() {
	$h = array( preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) ) );
	if ( function_exists( 'cbm_app_host' ) && cbm_app_host() ) array_unshift( $h, cbm_app_host() ); // the app's own address (apphost.php): tracking links of new emails use it
	foreach ( array_keys( (array) get_option( 'cbm_track_map', array() ) ) as $d ) $h[] = preg_replace( '/^www\./', '', strtolower( (string) $d ) );
	return implode( '|', array_map( function ( $x ) { return preg_quote( $x, '#' ); }, array_unique( array_filter( $h ) ) ) );
}

/* ---------- the request ---------- */
function cbm_req_ip() {
	$ip = (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
}
function cbm_req_country() { $c = strtoupper( (string) ( $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '' ) ); return preg_match( '/^[A-Z]{2}$/', $c ) && 'XX' !== $c ? $c : ''; }
function cbm_relay_key() {
	$f = CBM_FILES . '/relay.key';
	if ( ! is_file( $f ) ) { if ( ! is_dir( CBM_FILES ) ) wp_mkdir_p( CBM_FILES ); file_put_contents( $f, wp_generate_password( 48, false ) ); @chmod( $f, 0640 ); }
	return trim( (string) file_get_contents( $f ) );
}
/** Signed in to Chabad Mail or WordPress as an admin: this is the sender looking at their own email, not the reader. */
function cbm_own_view() {
	if ( ! empty( $_SERVER['HTTP_X_CBM_RELAY'] ) ) return false; // other sites never carry our cookies
	if ( function_exists( 'cbm_session' ) && cbm_session() ) return true;
	if ( function_exists( 'wp_validate_auth_cookie' ) ) {
		$uid = wp_validate_auth_cookie( '', 'logged_in' );
		if ( $uid && user_can( $uid, 'manage_options' ) ) return true;
	}
	return false;
}

/* ---------- links ---------- */
/** Links people almost never click on purpose: security banners and help pages added by mail systems. Never tracked. */
function cbm_skip_url( $url ) {
	$h = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $h ) return true;
	if ( preg_match( '/(^|\.)(aka\.ms|safelinks\.protection\.outlook\.com|protection\.outlook\.com|urldefense\.com|urldefense\.proofpoint\.com|mimecast\.com|mimecastprotect\.com|barracudanetworks\.com|linkprotect\.cudasvc\.com|emailsecurity\.|messagelabs\.com)$/', $h ) ) return true;
	if ( preg_match( '#^(go\.microsoft\.com/fwlink|support\.microsoft\.com|support\.google\.com/mail)#', $h . (string) parse_url( $url, PHP_URL_PATH ) ) ) return true;
	return false;
}
/** Our own tracking link → [token, n] or null. */
function cbm_our_link( $url ) {
	return preg_match( '#^https?://(?:www\.)?(?:' . cbm_track_hosts_rx() . ')/m/c/([A-Za-z0-9]{20})/(\d{1,4})/?(?:[?\#].*)?$#i', trim( $url ), $m ) ? array( $m[1], (int) $m[2] ) : null;
}
/** Where one of our tracking links really goes (following old ones that pointed at older ones), or null. */
function cbm_dest_of( $url, $depth = 0 ) {
	global $wpdb;
	$o = cbm_our_link( $url );
	if ( ! $o || $depth > 4 ) return null;
	$t     = cbm_t();
	$links = (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT b.links FROM {$t['m']} m JOIN {$t['b']} b ON b.id = m.batch_id WHERE m.token = %s", $o[0] ) ), true );
	if ( ! isset( $links[ $o[1] ] ) ) return null;
	$d = cbm_unsafe( $links[ $o[1] ] );
	$n = cbm_dest_of( $d, $depth + 1 );
	return $n ? $n : $d;
}
/** Outlook Safe Links → the real address. */
function cbm_unsafe( $url ) {
	if ( preg_match( '#^https?://[a-z0-9.-]*safelinks\.protection\.outlook\.com/?\?(.*)$#i', $url, $m ) ) {
		parse_str( html_entity_decode( $m[1] ), $q );
		if ( ! empty( $q['url'] ) && preg_match( '#^https?://#i', $q['url'] ) ) return $q['url'];
	}
	return $url;
}
/** Clean HTML coming back into our hands (thread view, quoted replies): no live pixels of ours, real links instead of ours. */
function cbm_clean_ours( $html ) {
	$html = preg_replace( '#<img\b[^>]*\bsrc\s*=\s*["\']?https?://(?:www\.)?(?:' . cbm_track_hosts_rx() . ')/m/o/[A-Za-z0-9]{20}[^>]*>#i', '', (string) $html );
	$html = preg_replace_callback( '#(\bhref\s*=\s*)(["\'])(.*?)\2#is', function ( $m ) {
		$u = html_entity_decode( trim( $m[3] ), ENT_QUOTES, 'UTF-8' );
		$v = cbm_unsafe( $u );
		$d = cbm_dest_of( $v );
		if ( $d ) $v = $d;
		return $v === $u ? $m[0] : $m[1] . $m[2] . esc_attr( $v ) . $m[2];
	}, $html );
	// plain-text replies show our tracking addresses as text ("Event information: <https://…/m/c/TOKEN/0>") — show the real address
	// instead, and drop pixel addresses written out as text.
	$H    = '(?:https?://)?(?:www\.)?(?:' . cbm_track_hosts_rx() . ')';
	$html = preg_replace( '#\[?&lt;' . $H . '/m/o/[A-Za-z0-9]{20}/?&gt;\]?|\[' . $H . '/m/o/[A-Za-z0-9]{20}/?\]|' . $H . '/m/o/[A-Za-z0-9]{20}/?#i', '', $html );
	return preg_replace_callback( '#(?<![/\w])' . $H . '/m/c/[A-Za-z0-9]{20}/\d{1,4}/?#i', function ( $m ) {
		$u = preg_match( '#^https?://#i', $m[0] ) ? $m[0] : 'https://' . $m[0];
		$d = cbm_dest_of( $u );
		return $d ? esc_html( $d ) : $m[0];
	}, $html );
}

/** quoted text in replies looks like a normal Gmail reply in every mail app (grey bar on the left, and Gmail
 *  folds it behind "•••"): Gmail's own classes + inline styles, since mail apps don't see our editor's CSS. */
function cbm_quote_style( $html ) {
	$html = preg_replace( '#<div class="cbm-quote">#', '<div class="cbm-quote gmail_quote">', (string) $html );
	$qpos = strpos( $html, '<div class="cbm-quote' ); // only real quotes get Gmail's class (Gmail folds those away)
	return preg_replace_callback( '#<blockquote\b([^>]*)>#i', function ( $m ) use ( $qpos ) {
		$a = $m[1][0];
		if ( preg_match( '/\bstyle\s*=/i', $a ) ) return $m[0][0]; // quoted mail that styled its own quotes: leave it
		if ( false !== $qpos && $m[0][1] > $qpos && ! preg_match( '/\bclass\s*=/i', $a ) ) $a = ' class="gmail_quote"' . $a;
		return '<blockquote' . $a . ' style="margin:0px 0px 0px 0.8ex;border-left:1px solid rgb(204,204,204);padding-left:1ex">';
	}, $html, -1, $cnt, PREG_OFFSET_CAPTURE );
}
/** Where quoted or forwarded text starts (links after this point are not tracked). */
function cbm_quote_pos( $html ) {
	$pos = strlen( $html );
	foreach ( array( '<div class="cbm-quote"', 'class="gmail_quote', '<blockquote', 'id="divRplyFwdMsg"', 'id="appendonsend"', 'id="mail-editor-reference-message-container"', 'class="yahoo_quoted"', '-----Original Message-----', '---------- Forwarded message' ) as $mk ) {
		$p = stripos( $html, $mk );
		if ( false !== $p && $p < $pos ) $pos = $p;
	}
	return $pos;
}
/** data: pictures (e.g. a logo in a quoted reply) → files on the site, so every mail app shows them and the email stays small. */
function cbm_host_images( $html ) {
	return preg_replace_callback( '#(\bsrc\s*=\s*)(["\'])data:image/(png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]+)\2#i', function ( $m ) {
		$bin = base64_decode( preg_replace( '/\s+/', '', $m[4] ), true );
		if ( false === $bin || strlen( $bin ) < 20 || strlen( $bin ) > 8 * 1048576 ) return $m[0];
		$up  = wp_upload_dir();
		$dir = $up['basedir'] . '/cbm-img';
		if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); file_put_contents( $dir . '/index.html', '' ); }
		$ext = 'jpeg' === strtolower( $m[3] ) ? 'jpg' : strtolower( $m[3] );
		$fn  = sha1( $bin ) . '.' . $ext;
		if ( ! is_file( $dir . '/' . $fn ) ) file_put_contents( $dir . '/' . $fn, $bin );
		return $m[1] . $m[2] . esc_url( $up['baseurl'] . '/cbm-img/' . $fn ) . $m[2];
	}, $html );
}
/** Allowed HTML for mail bodies: like posts, plus data: pictures (kept only on <img src>). */
function cbm_kses( $html ) {
	$html = wp_kses( (string) $html, 'post', array_merge( wp_allowed_protocols(), array( 'data' ) ) );
	return preg_replace( '#(\s(?:href|action|formaction|background|xlink:href)\s*=\s*["\']?)\s*data:[^"\'\s>]*#i', '$1#', $html );
}

/* ---------- /m/o and /m/c ---------- */
add_action( 'plugins_loaded', 'cbm_track', 1 );
function cbm_track() {
	$p = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! $p || strncmp( $p, '/m/', 3 ) !== 0 ) return;
	if ( preg_match( '#^/m/h/([A-Za-z0-9]{32})/?$#', $p, $hm ) ) { // SMTP2GO webhook: wait until WordPress and CiviCRM are fully loaded
		add_action( 'wp_loaded', function () use ( $hm ) { cbm_webhook( $hm[1] ); exit; }, 1 );
		return;
	}
	if ( preg_match( '#^/m/p/([A-Za-z0-9]{20})/?$#', $p, $pm ) ) { // RSVP prefill (prefill.php): needs CiviCRM, so wait until everything is loaded
		add_action( 'wp_loaded', function () use ( $pm ) { cbm_prefill( $pm[1] ); }, 1 );
		return;
	}
	if ( preg_match( '#^/m/u/([A-Za-z0-9]{20})/?$#', $p, $um ) ) { cbm_unsub_page( $um[1] ); exit; } // unsubscribe page / one-click (unsub.php)
	if ( ! preg_match( '#^/m/(o|c)/([A-Za-z0-9]{20})(?:/(\d{1,4}))?/?$#', $p, $m ) ) return;
	global $wpdb;
	$t     = cbm_t();
	$msg   = $wpdb->get_row( $wpdb->prepare( "SELECT m.id, m.batch_id, m.sent_at, m.last_open, b.links FROM {$t['m']} m JOIN {$t['b']} b ON b.id = m.batch_id WHERE m.token = %s", $m[2] ) );
	$ua    = substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 255 );
	$relay = ! empty( $_SERVER['HTTP_X_CBM_RELAY'] ); // came through another site's relay (cbm_track_map)
	if ( $relay && 'CBM-relay' === $ua ) $ua = '';
	$ip = cbm_req_ip(); $cc = cbm_req_country(); $rl = null;
	if ( $relay ) { // the relay tells us the reader's IP and country, signed with the shared key
		$rip = (string) ( $_SERVER['HTTP_X_CBM_IP'] ?? '' ); $rcc = (string) ( $_SERVER['HTTP_X_CBM_COUNTRY'] ?? '' );
		$ok  = hash_equals( hash_hmac( 'sha256', $rip . '|' . $rcc . '|' . $m[2], cbm_relay_key() ), (string) ( $_SERVER['HTTP_X_CBM_SIG'] ?? '' ) );
		$ip  = $ok && filter_var( $rip, FILTER_VALIDATE_IP ) ? $rip : '';
		$cc  = $ok && preg_match( '/^[A-Z]{2}$/', $rcc ) && 'XX' !== $rcc ? $rcc : '';
		$cl  = function ( $k, $n ) { return substr( trim( preg_replace( '/[\x00-\x1f<>]/', '', wp_check_invalid_utf8( (string) ( $_SERVER[ $k ] ?? '' ) ) ) ), 0, $n ); };
		$rl  = array( $ip, $cl( 'HTTP_X_CBM_LANG', 60 ), $cl( 'HTTP_X_CBM_REF', 255 ) ); // the reader's language and where the click came from (where.php)
	}
	$own = cbm_own_view();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'Pragma: no-cache' );
	header( 'Expires: Thu, 01 Jan 1970 00:00:00 GMT' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	$type = 'o' === $m[1] ? 'open' : 'click';
	$i = null; $url = null;
	if ( 'open' === $type ) {
		header( 'Content-Type: image/gif' );
		echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' );
	} else {
		$links = $msg ? (array) json_decode( $msg->links, true ) : array();
		$i     = isset( $m[3] ) ? (int) $m[3] : -1;
		if ( $msg && isset( $links[ $i ] ) ) {
			$url = $links[ $i ];
			$to  = cbm_dest_of( $url ) ?: cbm_unsafe( $url ); // an old link quoted from an earlier email: go straight to the page, without recording a click on that earlier email
			if ( function_exists( 'cbm_rsvp_url' ) && ! cbm_dest_of( $url ) ) $to = cbm_rsvp_url( $to, $m[2] ); // RSVP links carry the person's token so the form fills itself in
		} else {
			if ( $relay ) { status_header( 404 ); exit; } // the relay then sends the reader to its own site's home page
			$to = home_url( '/' ); $msg = null;
		}
		header( 'Location: ' . $to, true, 302 );
	}
	if ( ! $msg || $own ) exit;
	if ( function_exists( 'fastcgi_finish_request' ) ) { fastcgi_finish_request(); $host = cbm_rdns( $ip ); } else $host = '';
	cbm_log( $msg, $type, $i, $url, $ua, $ip, $cc, $host, function_exists( 'cbm_where_now' ) ? cbm_where_now( $ip, $cc, $rl ) : array() );
	exit;
}
function cbm_rdns( $ip ) {
	if ( '' === $ip ) return '';
	$c = wp_cache_get( 'rdns:' . $ip, 'cbm_g' );
	if ( false !== $c ) return $c;
	$h = (string) @gethostbyaddr( $ip );
	$h = ( $h === $ip ) ? '' : substr( strtolower( $h ), 0, 255 );
	wp_cache_set( 'rdns:' . $ip, $h, 'cbm_g', DAY_IN_SECONDS );
	return $h;
}

/* ---------- judging ---------- */
function cbm_bot_ua( $ua ) {
	return '' === $ua || preg_match( '/bot\b|bot\/|crawl|spider|scanner|barracuda|mimecast|proofpoint|safelinks|python|curl|wget|java\/|go-http|headless|facebookexternalhit|slack|whatsapp|preview|phantom|okhttp|axios|node-fetch|libwww|httpclient/i', $ua );
}
/** 'scan' = an email-security service, 'cloud' = a data center (not a home or office line), '' = nothing known. */
function cbm_host_kind( $host ) {
	if ( '' === $host ) return '';
	if ( preg_match( '/protection\.outlook\.com|outbound\.protection|mimecast|pphosted|proofpoint|barracuda|messagelabs|ironport|iphmx|fireeye|trendmicro|sophos|forcepoint|mailcontrol|spamtitan|appriver|zixcorp/', $host ) ) return 'scan';
	if ( preg_match( '/amazonaws\.com|googleusercontent\.com|cloudapp\.(azure|net)|azure|msedge\.net|linode|akamaitechnologies|digitalocean|ovh\.|hetzner|vultr|leaseweb|contabo|choopa|oraclecloud|scaleway|upcloud/', $host ) ) return 'cloud';
	return '';
}
function cbm_secs( $n ) { return $n <= 1 ? 'a second' : (int) $n . ' seconds'; }
function cbm_ago( $s ) { $s = max( 0, (int) $s ); return $s < 120 ? $s . ' seconds' : ( $s < 7200 ? round( $s / 60 ) . ' minutes' : ( $s < 172800 ? round( $s / 3600 ) . ' hours' : round( $s / 86400 ) . ' days' ) ); }

/** Decide one event, using only what happened before it. May also re-mark earlier events (a scanner burst). Returns [verdict, reason]. */
function cbm_judge( $ev ) {
	global $wpdb;
	$t   = cbm_t();
	$at  = strtotime( $ev['created_at'] . ' UTC' );
	$age = $at - strtotime( $ev['sent_at'] . ' UTC' );
	$ua  = (string) $ev['ua']; $ip = (string) $ev['ip'];
	$kind = cbm_host_kind( (string) $ev['host'] );
	// earlier events from the same computer (same IP, or the same browser string when the IP is unknown), last 5 minutes, any email
	$src  = '' !== $ip ? $wpdb->prepare( 'e.ip = %s', $ip ) : $wpdb->prepare( "e.ip = '' AND e.ua = %s AND e.ua <> ''", $ua );
	$near = ( '' === $ua && '' === $ip ) ? array() : $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.msg_id, e.type, e.link_index, e.url, e.verdict, e.created_at FROM {$t['e']} e WHERE e.id < %d AND e.created_at >= %s AND e.created_at <= %s AND $src ORDER BY e.id", $ev['id'], gmdate( 'Y-m-d H:i:s', $at - 300 ), $ev['created_at'] ), ARRAY_A );
	$within = function ( $r, $s ) use ( $at ) { return $at - strtotime( $r['created_at'] . ' UTC' ) <= $s; };
	$remark = function ( $rows, $reason ) use ( $wpdb, $t ) {
		$ids = array(); foreach ( $rows as $r ) if ( 'auto' !== $r['verdict'] ) $ids[] = (int) $r['id'];
		if ( ! $ids ) return array();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['e']} SET verdict = 'auto', auto = 1, reason = %s WHERE id IN (" . implode( ',', $ids ) . ')', $reason ) );
		return array_unique( wp_list_pluck( $rows, 'msg_id' ) );
	};
	$touched = array();

	if ( 'click' === $ev['type'] ) {
		if ( cbm_bot_ua( $ua ) ) return array( 'auto', '' === $ua ? 'No browser name at all: an automatic program' : 'The browser name says it is an automatic program or link checker' );
		if ( $ev['url'] && cbm_skip_url( $ev['url'] ) ) {
			$touched = $remark( array_filter( $near, function ( $r ) use ( $within ) { return 'click' === $r['type'] && $within( $r, 15 ); } ), 'Clicked together with a security-banner link, so it was the scanner' );
			$GLOBALS['cbm_touched'] = $touched;
			return array( 'auto', 'A security-banner link (like Microsoft’s “Learn why this is important”). People almost never click these; scanners click every link' );
		}
		if ( 'scan' === $kind ) return array( 'auto', 'Came from an email-security service (' . $ev['host'] . ')' );
		if ( $age < 20 ) return array( 'auto', 'Clicked ' . cbm_ago( $age ) . ' after sending, faster than a person can open and read an email' );
		$same  = array_filter( $near, function ( $r ) use ( $ev, $within ) { return 'click' === $r['type'] && (int) $r['msg_id'] === (int) $ev['msg_id'] && $within( $r, 10 ); } );
		$other = array_filter( $near, function ( $r ) use ( $ev, $within ) { return 'click' === $r['type'] && (int) $r['msg_id'] !== (int) $ev['msg_id'] && $within( $r, 15 ); } );
		if ( $same ) {
			$why = ( count( $same ) + 1 ) . ' links clicked within ' . cbm_secs( $at - min( array_map( function ( $r ) { return strtotime( $r['created_at'] . ' UTC' ); }, $same ) ) ) . ' by the same computer, the way a security scanner tests every link';
			$GLOBALS['cbm_touched'] = $remark( $same, $why );
			return array( 'auto', $why );
		}
		if ( $other ) {
			$n   = count( array_unique( wp_list_pluck( $other, 'msg_id' ) ) ) + 1;
			$why = 'The same computer clicked links in ' . $n . ' different emails within seconds (a scanner following a link quoted from an earlier email)';
			$GLOBALS['cbm_touched'] = $remark( $other, $why );
			return array( 'auto', $why );
		}
		if ( array_filter( $near, function ( $r ) use ( $ev ) { return 'auto' === $r['verdict'] && 'click' === $r['type'] && (int) $r['msg_id'] === (int) $ev['msg_id']; } ) )
			return array( 'auto', 'Same computer that ran the automatic link check a few minutes earlier' );
		if ( 'cloud' === $kind ) return array( 'unsure', 'From a data-center computer (' . $ev['host'] . '), not a home or office connection; may be a scanner' );
		$opened = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['e']} WHERE msg_id = %d AND id < %d AND type = 'open' AND verdict = 'human'", $ev['msg_id'], $ev['id'] ) );
		if ( $age < 120 && ! $opened ) return array( 'unsure', 'Clicked ' . cbm_ago( $age ) . ' after sending, before any real open. Could be a person, or a security scanner checking the link' );
		return array( 'human', 'A normal browser, ' . cbm_ago( $age ) . ' after sending' . ( $opened ? ', after the email was opened' : '' ) . ', with no signs of an automatic check' );
	}

	if ( 'open' === $ev['type'] ) {
		$proxy = preg_match( '/GoogleImageProxy|YahooMailProxy/i', $ua );
		if ( ! $proxy && cbm_bot_ua( $ua ) ) return array( 'auto', '' === $ua ? 'No browser name at all: an automatic program' : 'The browser name says it is an automatic program' );
		if ( $age < 5 ) return array( 'auto', 'Pictures loaded ' . cbm_ago( $age ) . ' after sending, before a person could open it' );
		if ( 'scan' === $kind ) return array( 'auto', 'Came from an email-security service (' . $ev['host'] . ')' );
		if ( array_filter( $near, function ( $r ) use ( $ev, $within ) { return 'auto' === $r['verdict'] && 'click' === $r['type'] && (int) $r['msg_id'] === (int) $ev['msg_id'] && $within( $r, 120 ); } ) )
			return array( 'auto', 'Same computer that ran the automatic link check moments before' );
		if ( $proxy ) return array( 'human', ( stripos( $ua, 'Yahoo' ) !== false ? 'Yahoo Mail' : 'Gmail' ) . ' loaded the pictures when the email was opened' );
		if ( 'Mozilla/5.0' === trim( $ua ) ) return array( 'unsure', 'Probably Apple Mail Privacy Protection, which can load pictures without the person reading the email' );
		if ( 'cloud' === $kind ) return array( 'unsure', 'From a data-center computer (' . $ev['host'] . '); may be a scanner' );
		$c = cbm_client( $ua );
		return array( 'human', 'Pictures loaded' . ( $c ? ' in ' . $c : '' ) . ' ' . cbm_ago( $age ) . ' after sending' );
	}
	return array( '', '' );
}

/** Record one open/click, judge it, and update the numbers. */
function cbm_log( $msg, $type, $i, $url, $ua, $ip = '', $cc = '', $host = '', $w = array() ) {
	global $wpdb;
	$t   = cbm_t();
	$now = current_time( 'mysql', true );
	// Mail apps often load the picture several times in a row: one open per minute from the same place is enough.
	if ( 'open' === $type && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['e']} WHERE msg_id = %d AND type = 'open' AND ua = %s AND ip = %s AND created_at > %s", $msg->id, $ua, $ip, gmdate( 'Y-m-d H:i:s', time() - 60 ) ) ) ) return;
	$row = array( 'msg_id' => $msg->id, 'type' => $type, 'link_index' => $i, 'url' => $url, 'client' => cbm_client( $ua ), 'ua' => $ua, 'ip' => $ip, 'country' => $cc, 'host' => $host, 'auto' => 0, 'verdict' => '', 'created_at' => $now );
	if ( $w ) { // city, zip, time zone, provider, language (where.php)
		foreach ( array( 'city', 'region', 'postal', 'tz', 'isp', 'lang', 'ref' ) as $k ) $row[ $k ] = (string) ( $w[ $k ] ?? '' );
		$row['asn'] = (int) ( $w['asn'] ?? 0 );
		if ( isset( $w['lat'], $w['lon'] ) ) { $row['lat'] = $w['lat']; $row['lon'] = $w['lon']; }
		if ( '' === $row['country'] && ! empty( $w['country'] ) ) $row['country'] = $w['country'];
	}
	$wpdb->insert( $t['e'], $row );
	$id = (int) $wpdb->insert_id;
	cbm_judge_one( $id );
	// phone notifications — only for live activity judged to be a real person (never when old events are re-judged)
	$ev = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['e']} WHERE id = %d", $id ), ARRAY_A );
	if ( $ev && 'human' === $ev['verdict'] ) do_action( 'cbm_human_event', $ev );
}
function cbm_judge_one( $id ) {
	global $wpdb;
	$t  = cbm_t();
	$ev = $wpdb->get_row( $wpdb->prepare( "SELECT e.*, m.sent_at FROM {$t['e']} e JOIN {$t['m']} m ON m.id = e.msg_id WHERE e.id = %d", $id ), ARRAY_A );
	if ( ! $ev || ! in_array( $ev['type'], array( 'open', 'click' ), true ) ) return;
	$GLOBALS['cbm_touched'] = array();
	list( $v, $why ) = cbm_judge( $ev );
	$wpdb->update( $t['e'], array( 'verdict' => $v, 'reason' => substr( $why, 0, 255 ), 'auto' => 'auto' === $v ? 1 : 0 ), array( 'id' => $id ) );
	foreach ( array_unique( array_merge( array( (int) $ev['msg_id'] ), array_map( 'intval', (array) $GLOBALS['cbm_touched'] ) ) ) as $mid ) cbm_recount( $mid );
}
/** Numbers for one recipient, from its events: only "Likely person" counts; a real click also means it was opened. */
function cbm_recount( $mid ) {
	global $wpdb;
	$t = cbm_t();
	$r = $wpdb->get_row( $wpdb->prepare( "SELECT
		SUM(type = 'open' AND verdict = 'human') o, SUM(type = 'click' AND verdict = 'human') c,
		SUM(type = 'open' AND verdict = 'unsure') uo, SUM(type = 'click' AND verdict = 'unsure') uc,
		MIN(IF(verdict = 'human' AND type IN ('open', 'click'), created_at, NULL)) fo,
		MAX(IF(verdict = 'human' AND type = 'open', created_at, NULL)) lo,
		MIN(IF(verdict = 'human' AND type = 'click', created_at, NULL)) fc,
		MAX(IF(verdict = 'human' AND type = 'click', created_at, NULL)) lc
		FROM {$t['e']} WHERE msg_id = %d", $mid ), ARRAY_A );
	$o = (int) $r['o']; $c = (int) $r['c'];
	$wpdb->update( $t['m'], array(
		'opens' => max( $o, $c ? 1 : 0 ), 'clicks' => $c, 'uopens' => (int) $r['uo'], 'uclicks' => (int) $r['uc'],
		'first_open' => $r['fo'], 'last_open' => $r['lo'] ? $r['lo'] : ( $c ? $r['fc'] : null ), 'last_click' => $r['lc'],
	), array( 'id' => (int) $mid ) );
}
/** Judge every event again with today's rules (raw events are kept), then recount everyone. */
function cbm_rejudge_all() {
	global $wpdb;
	$t = cbm_t();
	$wpdb->query( "UPDATE {$t['e']} SET verdict = '', reason = '' WHERE type IN ('open', 'click')" );
	foreach ( $wpdb->get_col( "SELECT id FROM {$t['e']} WHERE type IN ('open', 'click') ORDER BY id" ) as $id ) cbm_judge_one( (int) $id );
	foreach ( $wpdb->get_col( "SELECT id FROM {$t['m']}" ) as $mid ) cbm_recount( (int) $mid );
}

/** Outgoing body → [clean html, html with tracked links (%%CBM_TOKEN%%), tracked link list]. */
function cbm_wrap_links( $html, $base ) {
	// our old pixels/links in quoted text are removed / turned back into the real links; data: pictures saved as files
	$html  = cbm_quote_style( cbm_host_images( cbm_clean_ours( $html ) ) );
	$html  = str_replace( array( 'href="http://www.', '>http://www.' ), array( 'href="https://www.', '>www.' ), make_clickable( $html ) ); // bare "www.x.org" text → https link, text unchanged
	$links = array();
	$qpos  = cbm_quote_pos( $html ); // links in quoted or forwarded text are left alone
	$tpl   = preg_replace_callback( '#(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2#is', function ( $m ) use ( &$links, $base, $qpos ) {
		if ( $m[0][1] >= $qpos ) return $m[0][0];
		$url = html_entity_decode( trim( $m[3][0] ), ENT_QUOTES, 'UTF-8' );
		if ( ! preg_match( '#^https?://#i', $url ) || cbm_skip_url( $url ) ) return $m[0][0];
		$i = array_search( $url, $links, true );
		if ( false === $i ) { $i = count( $links ); $links[] = $url; }
		return $m[1][0] . $m[2][0] . $base . 'c/%%CBM_TOKEN%%/' . $i . $m[2][0];
	}, $html, -1, $cnt, PREG_OFFSET_CAPTURE );
	return array( $html, $tpl, $links );
}
