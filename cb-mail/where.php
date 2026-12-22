<?php
/**
 * WHERE an open or click came from: city, state/region, zip, time zone, map position, internet provider, device, language,
 * and the page a click came from, next to the IP, country, network name and browser string.
 *  - City: from Cloudflare's visitor-location headers when your site is behind Cloudflare with "Add visitor location
 *    headers" on; otherwise from a city database on your own server: CBM_FILES/geo/city.mmdb = DB-IP City Lite
 *    (free, CC BY 4.0, db-ip.com, about 125 MB), downloaded and refreshed monthly by WP-Cron.
 *  - Provider: CBM_FILES/geo/asn.mmdb = DB-IP ASN Lite (free, CC BY 4.0, about 10 MB), refreshed the same way; or, when the
 *    Chabad Stats plugin is on the same site, its own provider table (cbv_asn), so the two always agree.
 *    Nothing about a reader is ever sent to an outside service: both lookups happen on your server.
 *  - cbm_where() says honestly whose address it is: Gmail and Yahoo load pictures through their own servers and Apple Mail
 *    hides the address, so an OPEN from those shows the mail company's place, not the reader's. Clicks show the reader's own.
 *    For those opens the person's last known place (from an earlier open or click of their own) is shown, labelled as such.
 * Switch off: Settings → Chabad Mail → Location of opens and clicks (option cbm_geo_off = 1; the files are then deleted).
 * Reader library: lib/MaxMind/Db (Apache 2.0).
 * Download now:  wp eval 'var_dump( cbm_geo_refresh( true ) );'     Fill in old events:  wp eval 'echo cbm_where_backfill();'
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_geo_file( $kind = 'city' ) { return CBM_FILES . '/geo/' . ( 'asn' === $kind ? 'asn' : 'city' ) . '.mmdb'; }
function cbm_geo_on() { return '1' !== (string) get_option( 'cbm_geo_off', '' ); }
function cbm_mmdb_load() {
	if ( ! class_exists( 'MaxMind\\Db\\Reader' ) ) foreach ( array( 'Reader/Decoder', 'Reader/InvalidDatabaseException', 'Reader/Metadata', 'Reader/Util', 'Reader' ) as $f ) require_once __DIR__ . '/lib/MaxMind/Db/' . $f . '.php';
}

/** City database on our server: [city, region, cc, lat, lon] or []. */
function cbm_geo_db( $ip ) {
	static $r = null;
	if ( '' === (string) $ip || false === $r ) return array();
	if ( null === $r ) {
		$r = false;
		if ( cbm_geo_on() && is_file( cbm_geo_file() ) ) {
			try {
				cbm_mmdb_load();
				$r = new \MaxMind\Db\Reader( cbm_geo_file() );
			} catch ( \Throwable $e ) { $r = false; }
		}
		if ( ! $r ) return array();
	}
	try { $x = $r->get( $ip ); } catch ( \Throwable $e ) { return array(); }
	if ( ! is_array( $x ) ) return array();
	return array(
		'city' => (string) ( $x['city']['names']['en'] ?? '' ), 'region' => (string) ( $x['subdivisions'][0]['names']['en'] ?? '' ), 'cc' => (string) ( $x['country']['iso_code'] ?? '' ),
		'lat' => isset( $x['location']['latitude'] ) ? (float) $x['location']['latitude'] : null, 'lon' => isset( $x['location']['longitude'] ) ? (float) $x['location']['longitude'] : null,
	);
}

/** Monthly refresh of the city and provider databases (this month's files, or last month's early in a month; a file is kept only if it opens and answers). */
function cbm_geo_refresh( $force = false ) {
	if ( ! cbm_geo_on() ) return 'off';
	$out = array();
	foreach ( array( 'city' => 20000000, 'asn' => 2000000 ) as $kind => $min ) {
		$f = cbm_geo_file( $kind );
		if ( ! $force && is_file( $f ) && gmdate( 'Y-m', filemtime( $f ) ) === gmdate( 'Y-m' ) ) { $out[ $kind ] = 'current'; continue; }
		if ( ! $force && is_file( $f ) && (int) gmdate( 'j' ) < 3 ) { $out[ $kind ] = 'wait'; continue; } // the new month's file appears on the 1st–2nd
		@set_time_limit( 600 );
		if ( ! is_dir( dirname( $f ) ) ) wp_mkdir_p( dirname( $f ) );
		$gz = $f . '.gz'; $new = $f . '.new'; $got = false;
		foreach ( array( gmdate( 'Y-m' ), gmdate( 'Y-m', strtotime( 'first day of last month' ) ) ) as $ym ) {
			$r = wp_remote_get( 'https://download.db-ip.com/free/dbip-' . $kind . '-lite-' . $ym . '.mmdb.gz', array( 'timeout' => 300, 'stream' => true, 'filename' => $gz ) );
			if ( ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r ) && @filesize( $gz ) >= $min ) { $got = true; break; }
			@unlink( $gz );
		}
		if ( ! $got ) { error_log( 'chabad-mail: ' . $kind . ' database download failed' ); $out[ $kind ] = 'failed'; continue; }
		$in = gzopen( $gz, 'rb' ); $o = fopen( $new, 'wb' );
		while ( $in && $o && ! gzeof( $in ) ) fwrite( $o, gzread( $in, 1048576 ) );
		if ( $in ) gzclose( $in );
		if ( $o ) fclose( $o );
		@unlink( $gz );
		$ok = false;
		try {
			cbm_mmdb_load();
			$t  = new \MaxMind\Db\Reader( $new );
			$g  = $t->get( '8.8.8.8' );
			$ok = is_array( $g ) && ( 'asn' === $kind ? ! empty( $g['autonomous_system_number'] ) : ! empty( $g['country']['iso_code'] ) );
			$t->close();
		} catch ( \Throwable $e ) { $ok = false; }
		if ( ! $ok ) { @unlink( $new ); error_log( 'chabad-mail: new ' . $kind . ' database did not pass the check, keeping the old one' ); $out[ $kind ] = 'bad file'; continue; }
		rename( $new, $f );
		$out[ $kind ] = 'updated';
	}
	return $out;
}
add_action( 'cbm_geo_weekly', 'cbm_geo_refresh' );
add_action( 'init', function () {
	if ( ! cbm_geo_on() ) return;
	if ( ! wp_next_scheduled( 'cbm_geo_weekly' ) ) wp_schedule_event( time() + 3600, 'weekly', 'cbm_geo_weekly' );
	if ( ! is_file( cbm_geo_file() ) && ! get_transient( 'cbm_geo_first' ) && ! wp_next_scheduled( 'cbm_geo_first' ) ) { set_transient( 'cbm_geo_first', 1, DAY_IN_SECONDS ); wp_schedule_single_event( time() + 60, 'cbm_geo_first' ); } // first download soon after installing (then once a day until it works)
} );
add_action( 'cbm_geo_first', 'cbm_geo_refresh' );
/** Settings → Chabad Mail: the switch, and the files go away when it is off. */
function cbm_geo_set( $on ) {
	update_option( 'cbm_geo_off', $on ? '' : '1', false );
	if ( ! $on ) { foreach ( array( 'city', 'asn' ) as $k ) @unlink( cbm_geo_file( $k ) ); wp_clear_scheduled_hook( 'cbm_geo_weekly' ); }
}

/** Where provider names come from: 'stats' = the Chabad Stats plugin's own table (if that plugin is on this site),
 *  'file' = the DB-IP ASN Lite file, '' = none yet. */
function cbm_asn_source() {
	static $src = null;
	if ( null !== $src ) return $src;
	global $wpdb;
	if ( get_option( 'cbv_asn_ok' ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'cbv_asn' ) ) ) return $src = 'stats';
	return $src = ( cbm_geo_on() && is_file( cbm_geo_file( 'asn' ) ) ) ? 'file' : '';
}
/** Internet provider of an IP: [asn, name]. */
function cbm_asn( $ip ) {
	static $r = null;
	if ( '' === (string) $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) return array( 0, '' );
	if ( 'stats' === cbm_asn_source() ) {
		global $wpdb;
		$b = @inet_pton( (string) $ip );
		if ( false === $b ) return array( 0, '' );
		if ( 4 === strlen( $b ) ) $b = str_repeat( "\0", 10 ) . "\xff\xff" . $b;
		$x = $wpdb->get_row( $wpdb->prepare( "SELECT asn, name, HEX(e) e FROM {$wpdb->prefix}cbv_asn WHERE s <= UNHEX(%s) ORDER BY s DESC LIMIT 1", bin2hex( $b ) ), ARRAY_A );
		if ( ! $x || strcmp( strtolower( $x['e'] ), bin2hex( $b ) ) < 0 ) return array( 0, '' );
		return array( (int) $x['asn'], cbm_isp_name( (int) $x['asn'], $x['name'] ) );
	}
	if ( false === $r ) return array( 0, '' );
	if ( null === $r ) {
		$r = false;
		if ( 'file' === cbm_asn_source() ) { try { cbm_mmdb_load(); $r = new \MaxMind\Db\Reader( cbm_geo_file( 'asn' ) ); } catch ( \Throwable $e ) { $r = false; } }
		if ( ! $r ) return array( 0, '' );
	}
	try { $x = $r->get( $ip ); } catch ( \Throwable $e ) { return array( 0, '' ); }
	if ( ! is_array( $x ) || empty( $x['autonomous_system_number'] ) ) return array( 0, '' );
	return array( (int) $x['autonomous_system_number'], cbm_isp_name( (int) $x['autonomous_system_number'], (string) ( $x['autonomous_system_organization'] ?? '' ) ) );
}
function cbm_isp_name( $asn, $raw ) {
	static $map = array( 20115 => 'Spectrum', 11351 => 'Spectrum', 12271 => 'Spectrum', 10796 => 'Spectrum', 11426 => 'Spectrum', 33363 => 'Spectrum', 7843 => 'Spectrum', 20001 => 'Spectrum',
		7922 => 'Comcast Xfinity', 701 => 'Verizon Fios', 6167 => 'Verizon Wireless', 22394 => 'Verizon Wireless', 7018 => 'AT&T', 20057 => 'AT&T Mobility',
		21928 => 'T-Mobile', 46690 => 'T-Mobile', 22773 => 'Cox', 5650 => 'Frontier', 209 => 'CenturyLink / Lumen', 30036 => 'Mediacom', 6128 => 'Optimum',
		812 => 'Rogers', 577 => 'Bell Canada', 852 => 'Telus', 6327 => 'Shaw', 14593 => 'Starlink (SpaceX)', 36183 => 'iCloud Private Relay (Akamai)',
		13335 => 'Cloudflare', 15169 => 'Google', 16509 => 'Amazon AWS', 14618 => 'Amazon AWS', 8075 => 'Microsoft', 32934 => 'Facebook', 714 => 'Apple', 6185 => 'Apple',
		8151 => 'Telmex', 1680 => 'Cellcom Israel', 8551 => 'Bezeq International', 12400 => 'Partner Israel', 9116 => 'Golden Lines (Partner)', 12849 => 'Hot Mobile',
		40021 => 'Contabo', 14061 => 'DigitalOcean', 63949 => 'Akamai Linode', 24940 => 'Hetzner', 16276 => 'OVH', 396982 => 'Google Cloud', 54113 => 'Fastly', 31898 => 'Oracle Cloud' );
	if ( isset( $map[ $asn ] ) ) return $map[ $asn ];
	$raw = trim( (string) $raw );
	if ( false !== strpos( $raw, ' - ' ) ) $raw = trim( substr( $raw, strpos( $raw, ' - ' ) + 3 ) );
	return substr( preg_replace( '/,?\s+(Inc|LLC|Ltd|L\.L\.C|Corp|Corporation|Co|GmbH|B\.V|S\.A|Limited)\.?$/i', '', $raw ), 0, 120 );
}

/** Everything known about where this request comes from, ready for the event row. $relay = [ip, lang, ref] from m.php. */
function cbm_where_now( $ip, $cc, $relay = null ) {
	$s = function ( $k, $n ) { $v = (string) ( $_SERVER[ $k ] ?? '' ); $v = wp_check_invalid_utf8( $v ); return substr( trim( preg_replace( '/[\x00-\x1f<>]/', '', $v ) ), 0, $n ); };
	$w = array( 'city' => '', 'region' => '', 'postal' => '', 'tz' => '', 'lat' => null, 'lon' => null, 'country' => (string) $cc,
		'lang' => $relay ? (string) $relay[1] : $s( 'HTTP_ACCEPT_LANGUAGE', 60 ), 'ref' => $relay ? (string) $relay[2] : $s( 'HTTP_REFERER', 255 ) );
	if ( ! $relay && '' !== $s( 'HTTP_CF_IPCITY', 80 ) ) { // Cloudflare knows the visitor's city
		$w['city'] = $s( 'HTTP_CF_IPCITY', 80 ); $w['region'] = $s( 'HTTP_CF_REGION', 80 ); $w['postal'] = $s( 'HTTP_CF_POSTAL_CODE', 16 ); $w['tz'] = $s( 'HTTP_CF_TIMEZONE', 40 );
		if ( is_numeric( $_SERVER['HTTP_CF_IPLATITUDE'] ?? '' ) && is_numeric( $_SERVER['HTTP_CF_IPLONGITUDE'] ?? '' ) ) { $w['lat'] = round( (float) $_SERVER['HTTP_CF_IPLATITUDE'], 4 ); $w['lon'] = round( (float) $_SERVER['HTTP_CF_IPLONGITUDE'], 4 ); }
	} else {
		if ( ! $relay ) { $w['postal'] = $s( 'HTTP_CF_POSTAL_CODE', 16 ); $w['tz'] = $s( 'HTTP_CF_TIMEZONE', 40 ); }
		$g = cbm_geo_db( $ip );
		if ( $g ) {
			$w['city'] = substr( $g['city'], 0, 80 ); $w['region'] = substr( $g['region'], 0, 80 ); $w['lat'] = $g['lat']; $w['lon'] = $g['lon'];
			if ( '' === $w['country'] && preg_match( '/^[A-Z]{2}$/', $g['cc'] ) ) $w['country'] = $g['cc'];
		}
	}
	list( $w['asn'], $w['isp'] ) = cbm_asn( $ip );
	return $w;
}

/** Fill in city and provider for events recorded before this existed (from our own databases; the IP is all we have for those). */
function cbm_where_backfill() {
	global $wpdb;
	$t = cbm_t(); $n = 0;
	foreach ( $wpdb->get_results( "SELECT id, ip, country, city, asn FROM {$t['e']} WHERE ip <> '' AND type IN ('open','click') AND (city = '' OR asn = 0)", ARRAY_A ) as $e ) {
		$u = array();
		if ( '' === $e['city'] && ( $g = cbm_geo_db( $e['ip'] ) ) ) {
			$u = array( 'city' => substr( $g['city'], 0, 80 ), 'region' => substr( $g['region'], 0, 80 ), 'lat' => $g['lat'], 'lon' => $g['lon'] );
			if ( '' === $e['country'] && preg_match( '/^[A-Z]{2}$/', $g['cc'] ) ) $u['country'] = $g['cc'];
		}
		if ( ! (int) $e['asn'] ) { list( $a, $isp ) = cbm_asn( $e['ip'] ); if ( $a ) { $u['asn'] = $a; $u['isp'] = $isp; } }
		if ( $u ) { $wpdb->update( $t['e'], $u, array( 'id' => (int) $e['id'] ) ); $n++; }
	}
	return $n;
}

/* ---------- reading it back ---------- */
function cbm_us_state( $name ) {
	static $m = array( 'Alabama' => 'AL', 'Alaska' => 'AK', 'Arizona' => 'AZ', 'Arkansas' => 'AR', 'California' => 'CA', 'Colorado' => 'CO', 'Connecticut' => 'CT', 'Delaware' => 'DE', 'District of Columbia' => 'DC', 'Florida' => 'FL', 'Georgia' => 'GA', 'Hawaii' => 'HI', 'Idaho' => 'ID', 'Illinois' => 'IL', 'Indiana' => 'IN', 'Iowa' => 'IA', 'Kansas' => 'KS', 'Kentucky' => 'KY', 'Louisiana' => 'LA', 'Maine' => 'ME', 'Maryland' => 'MD', 'Massachusetts' => 'MA', 'Michigan' => 'MI', 'Minnesota' => 'MN', 'Mississippi' => 'MS', 'Missouri' => 'MO', 'Montana' => 'MT', 'Nebraska' => 'NE', 'Nevada' => 'NV', 'New Hampshire' => 'NH', 'New Jersey' => 'NJ', 'New Mexico' => 'NM', 'New York' => 'NY', 'North Carolina' => 'NC', 'North Dakota' => 'ND', 'Ohio' => 'OH', 'Oklahoma' => 'OK', 'Oregon' => 'OR', 'Pennsylvania' => 'PA', 'Rhode Island' => 'RI', 'South Carolina' => 'SC', 'South Dakota' => 'SD', 'Tennessee' => 'TN', 'Texas' => 'TX', 'Utah' => 'UT', 'Vermont' => 'VT', 'Virginia' => 'VA', 'Washington' => 'WA', 'West Virginia' => 'WV', 'Wisconsin' => 'WI', 'Wyoming' => 'WY' );
	return $m[ $name ] ?? $name;
}
/** "Lancaster, NY 14086" / "Toronto, Ontario, CA" / "US" / "". */
function cbm_place_label( $e ) {
	$cc = (string) ( $e['country'] ?? '' ); $us = 'US' === $cc;
	$rg = $us ? cbm_us_state( (string) ( $e['region'] ?? '' ) ) : (string) ( $e['region'] ?? '' );
	$p  = array_filter( array( (string) ( $e['city'] ?? '' ), $rg ) );
	if ( ! $p ) return $cc;
	$l = implode( ', ', array_unique( $p ) );
	if ( '' !== (string) ( $e['postal'] ?? '' ) ) $l .= ' ' . $e['postal'];
	return $us || '' === $cc ? $l : $l . ', ' . $cc;
}
/** Device, system and app from the browser string, as far as it tells. */
function cbm_device( $ua ) {
	$ua = (string) $ua; $dev = ''; $os = ''; $app = '';
	if ( '' === $ua ) return array( 'dev' => '', 'os' => '', 'app' => '' );
	if ( preg_match( '/GoogleImageProxy/i', $ua ) ) return array( 'dev' => '', 'os' => '', 'app' => 'Gmail (app or website; Gmail does not say which device)' );
	if ( preg_match( '/YahooMailProxy/i', $ua ) ) return array( 'dev' => '', 'os' => '', 'app' => 'Yahoo Mail (does not say which device)' );
	if ( 'Mozilla/5.0' === trim( $ua ) ) return array( 'dev' => 'Apple device (iPhone, iPad or Mac)', 'os' => '', 'app' => 'Apple Mail' );
	$v = function ( $s ) { $p = explode( '.', str_replace( '_', '.', (string) $s ) ); return $p[0] . ( isset( $p[1] ) && '0' !== $p[1] ? '.' . $p[1] : '' ); };
	if ( preg_match( '/\((iPhone|iPad|iPod)/', $ua, $m ) ) { $dev = $m[1]; $os = preg_match( '/OS (\d+[_\d]*)/', $ua, $o ) ? 'iOS ' . $v( $o[1] ) : 'iOS'; }
	elseif ( preg_match( '/Android ?([\d.]*)/', $ua, $m ) ) {
		$os  = 'Android' . ( $m[1] ? ' ' . $v( $m[1] ) : '' );
		$dev = preg_match( '/Android [\d.]+; ([^;)]+?)(?: Build|\))/', $ua, $mm ) && 'K' !== trim( $mm[1] ) ? trim( $mm[1] ) : ( false !== stripos( $ua, 'Mobile' ) ? 'Android phone' : 'Android tablet' );
	}
	elseif ( preg_match( '/Windows NT ([\d.]+)/', $ua, $m ) ) { $dev = 'Windows computer'; $os = '10.0' === $m[1] ? 'Windows 10/11' : 'Windows ' . $m[1]; }
	elseif ( false !== strpos( $ua, 'Macintosh' ) ) { $dev = 'Mac'; $os = 'macOS'; }
	elseif ( false !== strpos( $ua, 'CrOS' ) ) { $dev = 'Chromebook'; $os = 'ChromeOS'; }
	elseif ( false !== strpos( $ua, 'Linux' ) ) { $dev = 'Linux computer'; $os = 'Linux'; }
	if ( preg_match( '/ms-office|MSOffice (\d+)/i', $ua, $m ) ) $app = 'Outlook desktop' . ( ! empty( $m[1] ) ? ' (Office ' . $m[1] . ')' : '' );
	elseif ( preg_match( '/Microsoft Outlook ([\d.]+)|OneOutlook|Outlook-(iOS|Android)/i', $ua, $m ) ) $app = 'Outlook';
	elseif ( preg_match( '/Thunderbird\/([\d.]+)/', $ua, $m ) ) $app = 'Thunderbird ' . $v( $m[1] );
	elseif ( preg_match( '/SamsungBrowser\/([\d.]+)/', $ua, $m ) ) $app = 'Samsung Internet ' . $v( $m[1] );
	elseif ( preg_match( '/EdgA?\/([\d.]+)|EdgiOS\/([\d.]+)/', $ua, $m ) ) $app = 'Edge ' . $v( $m[1] ?: $m[2] );
	elseif ( preg_match( '/OPR\/([\d.]+)/', $ua, $m ) ) $app = 'Opera ' . $v( $m[1] );
	elseif ( preg_match( '/CriOS\/([\d.]+)/', $ua, $m ) ) $app = 'Chrome ' . $v( $m[1] );
	elseif ( preg_match( '/FxiOS\/([\d.]+)|Firefox\/([\d.]+)/', $ua, $m ) ) $app = 'Firefox ' . $v( $m[1] ?: $m[2] );
	elseif ( preg_match( '/FBAN|FBAV|FB_IAB/', $ua ) ) $app = 'Facebook app';
	elseif ( preg_match( '/GSA\/([\d.]+)/', $ua, $m ) ) $app = 'Google app';
	elseif ( preg_match( '/Chrome\/([\d.]+)/', $ua, $m ) ) $app = ( preg_match( '/; wv\)/', $ua ) ? 'In-app browser (Chrome ' : 'Chrome ' ) . explode( '.', $m[1] )[0] . ( preg_match( '/; wv\)/', $ua ) ? ')' : '' );
	elseif ( preg_match( '/Version\/([\d.]+).*Safari/', $ua, $m ) ) $app = 'Safari ' . $v( $m[1] );
	elseif ( preg_match( '/AppleWebKit/', $ua ) && $dev && in_array( $dev, array( 'iPhone', 'iPad', 'iPod', 'Mac' ), true ) ) $app = 'Apple Mail or an in-app browser';
	return array( 'dev' => $dev, 'os' => $os, 'app' => $app );
}

/**
 * Whose address this is. kind: real = the reader's own connection · mobile = their phone network (city is rough) ·
 * apple = Apple hides the exact address (general area only) · gmail / yahoo = the mail company's server ·
 * scan = email-security service · cloud = data center, VPN or company network · '' = no address kept.
 */
function cbm_where( $e ) {
	$ua = (string) ( $e['ua'] ?? '' ); $host = (string) ( $e['host'] ?? '' ); $asn = (int) ( $e['asn'] ?? 0 ); $ip = (string) ( $e['ip'] ?? '' );
	$kind = 'real'; $note = '';
	if ( '' === $ip ) { $kind = ''; $note = 'No address was kept for this one.'; }
	elseif ( preg_match( '/GoogleImageProxy/i', $ua ) || preg_match( '/(^|[.-])(google-proxy|rate-limited-proxy)-[\d-]+\.google\.com$/', $host ) ) { $kind = 'gmail'; $note = 'Gmail loads pictures through Google’s own servers, so this address and place are Google’s, not the reader’s. If they click a link, that shows their real location.'; }
	elseif ( preg_match( '/YahooMailProxy/i', $ua ) ) { $kind = 'yahoo'; $note = 'Yahoo Mail loads pictures through its own servers, so this address and place are Yahoo’s, not the reader’s. A click on a link shows their real location.'; }
	elseif ( 36183 === $asn || preg_match( '/akaquill\.net$|icloud-private|apple-relay/', $host ) || ( 'Mozilla/5.0' === trim( $ua ) && in_array( $asn, array( 13335, 54113, 714, 6185, 20940, 16625 ), true ) ) ) { $kind = 'apple'; $note = 'Apple (Mail Privacy Protection or iCloud Private Relay) hides the exact address. The place is only the general area the person is in.'; }
	elseif ( 'scan' === cbm_host_kind( $host ) ) { $kind = 'scan'; $note = 'This is an email-security service’s computer, not the reader.'; }
	elseif ( 'cloud' === cbm_host_kind( $host ) || in_array( $asn, array( 16509, 14618, 8075, 396982, 15169, 14061, 63949, 24940, 16276, 40021, 13335, 54113, 31898, 20473, 9009, 60068, 212238, 7203, 30633, 396362, 19148 ), true ) ) { $kind = 'cloud'; $note = 'This is a data-center computer (a mail company’s server, a security scanner, a VPN or a work network), so the place is probably not where the person is.'; }
	elseif ( in_array( $asn, array( 21928, 46690, 22394, 6167, 20057, 10507, 3651 ), true ) ) { $kind = 'mobile'; $note = 'A phone on a mobile network. Mobile addresses are only roughly placed, so the city can be off by a long way.'; }
	else $note = 'The reader’s own internet connection (home, office or Wi-Fi). The city comes from the address and is usually right to within the area, not the street.';
	$d = cbm_device( $ua );
	$lat = isset( $e['lat'] ) && null !== $e['lat'] && '' !== $e['lat'] ? (float) $e['lat'] : null; $lon = isset( $e['lon'] ) && null !== $e['lon'] && '' !== $e['lon'] ? (float) $e['lon'] : null;
	return array(
		'kind' => $kind, 'note' => $note, 'place' => cbm_place_label( $e ), 'city' => (string) ( $e['city'] ?? '' ), 'region' => (string) ( $e['region'] ?? '' ), 'postal' => (string) ( $e['postal'] ?? '' ),
		'cc' => (string) ( $e['country'] ?? '' ), 'tz' => (string) ( $e['tz'] ?? '' ), 'lat' => $lat, 'lon' => $lon, 'isp' => (string) ( $e['isp'] ?? '' ), 'asn' => $asn,
		'dev' => $d['dev'], 'os' => $d['os'], 'app' => $d['app'], 'lang' => (string) ( $e['lang'] ?? '' ), 'ref' => (string) ( $e['ref'] ?? '' ),
	);
}
/** Short place for one-line lists and notifications: only when it says something about the reader. */
function cbm_place_short( $e ) {
	$w = cbm_where( $e );
	if ( '' === $w['place'] || ! in_array( $w['kind'], array( 'real', 'mobile' ), true ) ) return ''; // Apple's hidden addresses are too rough for a one-line claim
	return ( 'real' === $w['kind'] ? '' : 'near ' ) . $w['place'];
}

/* ---------- last known place (remember each person's last real location … and show it on
   their Gmail opens", labelled as last known, not as where this open happened) ---------- */
/** email (lowercase) => [place, kind, at, type]: the person's newest open/click that came from their own connection
 *  (kind real; a phone network only when there is nothing better), from any email we sent them. Scanners are left out. */
function cbm_last_place( array $emails ) {
	global $wpdb;
	$t = cbm_t(); $out = array(); $mob = array();
	$emails = array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $emails ) ) ) ) );
	foreach ( array_chunk( $emails, 200 ) as $ch ) {
		$in   = implode( ',', array_fill( 0, count( $ch ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT e.type, e.ua, e.ip, e.host, e.country, e.city, e.region, e.postal, e.asn, e.created_at, LOWER(m.email) em
			FROM {$t['e']} e JOIN {$t['m']} m ON m.id = e.msg_id
			WHERE m.email IN ($in) AND m.kind <> 'all' AND e.type IN ('open','click') AND e.verdict IN ('human','unsure') AND e.ip <> '' AND e.city <> ''
			ORDER BY e.id DESC LIMIT 5000", $ch ), ARRAY_A );
		foreach ( $rows as $r ) {
			if ( isset( $out[ $r['em'] ] ) ) continue;
			$w = cbm_where( $r );
			if ( '' === $w['place'] || ! in_array( $w['kind'], array( 'real', 'mobile' ), true ) ) continue;
			$x = array( 'place' => $w['place'], 'kind' => $w['kind'], 'at' => $r['created_at'] . 'Z', 'type' => $r['type'] );
			if ( 'real' === $w['kind'] ) $out[ $r['em'] ] = $x; elseif ( ! isset( $mob[ $r['em'] ] ) ) $mob[ $r['em'] ] = $x;
		}
	}
	return $out + $mob;
}
function cbm_last_text( $l ) { return 'last seen ' . ( 'mobile' === $l['kind'] ? 'near ' : 'in ' ) . $l['place'] . ' on ' . wp_date( 'M j', strtotime( $l['at'] ) ); }
