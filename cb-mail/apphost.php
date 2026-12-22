<?php
/**
 * Chabad Mail on its own address, for example mail.yourdomain.org (optional; Settings → Chabad Mail → Own address).
 * - Off (the default): the app is at yoursite/mail, as always.
 * - On: the app is the front page of the own address ("/"), with /sw.js, /manifest.webmanifest and its API under
 *   /wp-json/cbmail/. Nothing else of the website answers there: every other path goes to the main website.
 *   yoursite/mail then sends people to the new address. Anyone already signed in (a WordPress admin, or the team login)
 *   is carried over with a one-time ticket (60 seconds, single use), so nobody has to sign in again.
 *   New emails use the own address for their tracking links; links in older emails keep working.
 * - The own address must reach this same WordPress: in the hosting panel, add the subdomain with the SAME document root
 *   (folder) as the main site, and turn on HTTPS for it. Settings → Chabad Mail checks it before it can be switched on.
 * - WordPress admins: WordPress's own sign-in cookie belongs to the main address, so on the own address they get a
 *   Chabad Mail session that remembers which admin they are (their drafts, settings and "sent by" stay the same).
 *   It ends when the user stops being an admin.
 * Options: cbm_app_host (the address, e.g. "mail.yourdomain.org"), cbm_app_live ("1" = in use).
 * A wp-config.php line  define( 'CBM_APP_HOST', 'mail.yourdomain.org' );  overrides the address field.
 * Emergency switch back:  wp option update cbm_app_live 0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/** "mail.yourdomain.org" from whatever was typed ("https://Mail.YourDomain.org/"), or '' if it is not a usable address. */
function cbm_host_clean( $h ) {
	$h = strtolower( trim( (string) $h ) );
	$h = preg_replace( '#^[a-z]+://#', '', $h );
	$h = preg_replace( '#[/?\#].*$#', '', $h );
	$h = preg_replace( '/:\d+$/', '', $h );
	if ( ! preg_match( '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $h ) ) return '';
	$home = strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) );
	if ( $h === $home || $h === preg_replace( '/^www\./', '', $home ) || 'www.' . $h === $home ) return ''; // must be a different address than the website
	return $h;
}
if ( defined( 'CBM_APP_HOST' ) ) define( 'CBM_APP_HOST_FIXED', true ); // set in wp-config.php: the Settings field is read-only
else define( 'CBM_APP_HOST', cbm_host_clean( get_option( 'cbm_app_host', '' ) ) );

/** The own address ('' when none is set). */
function cbm_app_host() { return (string) CBM_APP_HOST; }
function cbm_req_host() { return strtolower( preg_replace( '/:\d+$/', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) ); }
function cbm_on_app_host() { return '' !== cbm_app_host() && cbm_app_host() === cbm_req_host(); }
function cbm_app_live() { return '' !== cbm_app_host() && '1' === (string) get_option( 'cbm_app_live', '' ); }
/** Path the app lives under on the address being used right now: "" on the own address, "/mail" on the website. */
function cbm_base() { return cbm_on_app_host() ? '' : '/mail'; }
/** The app page on the address being used right now. */
function cbm_self() { return cbm_on_app_host() ? 'https://' . cbm_app_host() . '/' : home_url( '/mail' ); }
/** Where the app is for everyone: the own address when it is switched on, else yoursite/mail. */
function cbm_app_url() { return cbm_app_live() ? 'https://' . cbm_app_host() . '/' : home_url( '/mail' ); }
/** A link inside the app for notifications ("?box=activity", "#t/…"); they open on the address the app lives at. */
function cbm_app_rel( $rel = '' ) { return ( cbm_app_live() ? '/' : '/mail' ) . $rel; }
function cbm_req_path() { return (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ); }

add_filter( 'allowed_redirect_hosts', function ( $h ) { if ( cbm_app_host() ) $h[] = cbm_app_host(); return $h; } );

/**
 * Cookie domain shared by the own address and the website (mail.yourdomain.org + www.yourdomain.org → yourdomain.org),
 * so the website still knows "this is the sender" and doesn't count your own opens. '' when they share nothing.
 */
function cbm_cookie_domain() {
	$a = array_reverse( explode( '.', cbm_app_host() ) );
	$b = array_reverse( explode( '.', strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) ) ) );
	$c = array();
	foreach ( $a as $i => $x ) { if ( ! isset( $b[ $i ] ) || $b[ $i ] !== $x ) break; $c[] = $x; }
	return count( $c ) >= 2 ? implode( '.', array_reverse( $c ) ) : '';
}

/** The session cookie. On the own address it is set for the shared domain (see above). */
function cbm_set_cookie( $tok, $expires = null ) {
	$o = array( 'expires' => null === $expires ? time() + CBM_SESSION_DAYS * DAY_IN_SECONDS : $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' );
	if ( cbm_on_app_host() && cbm_cookie_domain() ) $o['domain'] = cbm_cookie_domain();
	setcookie( CBM_COOKIE, $tok, $o );
}

/** Save a new session; $uid is the WordPress admin it belongs to (0 = the team login). */
function cbm_session_add( $tok, $uid = 0 ) {
	$all = array_filter( (array) get_option( 'cbm_sessions', array() ), function ( $x ) { return $x['exp'] > time(); } );
	uasort( $all, function ( $a, $b ) { return $b['at'] - $a['at']; } );
	$all = array_slice( $all, 0, 49, true );
	$all[ hash( 'sha256', $tok ) ] = array( 'exp' => time() + CBM_SESSION_DAYS * DAY_IN_SECONDS, 'ps' => $uid ? '' : cbm_pass_sig(), 'uid' => (int) $uid, 'at' => time(), 'ip' => cbm_ip(), 'ua' => substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 160 ) );
	update_option( 'cbm_sessions', $all, false );
}

add_filter( 'determine_current_user', function ( $uid ) {
	if ( ! cbm_on_app_host() ) return $uid;
	$s = cbm_session();
	if ( ! $s || empty( $s['uid'] ) ) return 0;
	$page = '' === rtrim( cbm_req_path(), '/' );
	return ( $page || hash_equals( $s['csrf'], (string) ( $_SERVER['HTTP_X_CBM_TOKEN'] ?? '' ) ) ) ? (int) $s['uid'] : 0;
}, 99 );

/** yoursite/mail once the own address is in use: send the visitor there, signed in if they were. */
function cbm_handoff() {
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Accel-Expires: 0' );
	$admin = current_user_can( 'manage_options' );

	// "Connect a Google account" starts in the app but needs the WordPress admin session, which lives on the website.
	if ( isset( $_GET['gconnect'] ) || isset( $_GET['wp'] ) ) {
		if ( ! is_user_logged_in() ) auth_redirect();
		$g = explode( '.', (string) wp_unslash( $_GET['gconnect'] ?? '' ) );
		if ( $admin && 2 === count( $g ) && abs( time() - (int) $g[0] ) < 6 * HOUR_IN_SECONDS && hash_equals( hash_hmac( 'sha256', 'gconnect|' . get_current_user_id() . '|' . (int) $g[0], wp_salt( 'auth' ) ), $g[1] ) ) {
			$a = array( 'action' => 'cbm_gconnect', '_wpnonce' => wp_create_nonce( 'cbm_gconnect' ), 'back' => rawurlencode( esc_url_raw( wp_unslash( $_GET['back'] ?? '' ) ) ) );
			if ( ! empty( $_GET['email'] ) ) $a['email'] = rawurlencode( sanitize_email( wp_unslash( $_GET['email'] ) ) );
			wp_safe_redirect( add_query_arg( $a, admin_url( 'admin-post.php' ) ) );
			exit;
		}
	}

	$q = array();
	foreach ( array( 'box', 'compose', 'app', 'cbm_g', 'out' ) as $k ) if ( isset( $_GET[ $k ] ) ) $q[ $k ] = (string) wp_unslash( $_GET[ $k ] );
	$t = null;
	$s = cbm_session();
	if ( $admin ) { if ( ! $s || (int) ( $s['uid'] ?? 0 ) !== get_current_user_id() ) $t = array( 'uid' => get_current_user_id() ); }
	elseif ( $s ) $t = array( 'tok' => (string) $_COOKIE[ CBM_COOKIE ] );
	if ( $t ) {
		$k = wp_generate_password( 40, false, false );
		set_transient( 'cbm_sso_' . hash( 'sha256', $k ), $t, MINUTE_IN_SECONDS );
		$q['sso'] = $k;
	}
	wp_redirect( 'https://' . cbm_app_host() . '/' . ( $q ? '?' . http_build_query( $q, '', '&', PHP_QUERY_RFC3986 ) : '' ), 302 );
	exit;
}

/** own-address/?sso=<ticket>: use the ticket once, set the cookie, and show a clean address. */
function cbm_sso_in() {
	$k   = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET['sso'] ) );
	$key = 'cbm_sso_' . hash( 'sha256', $k );
	$t   = $k ? get_transient( $key ) : false;
	delete_transient( $key );
	if ( is_array( $t ) ) {
		if ( ! empty( $t['uid'] ) && user_can( (int) $t['uid'], 'manage_options' ) ) {
			$tok = wp_generate_password( 40, false, false );
			cbm_session_add( $tok, (int) $t['uid'] );
			cbm_set_cookie( $tok );
		} elseif ( ! empty( $t['tok'] ) && preg_match( '/^[A-Za-z0-9]{40}$/', (string) $t['tok'] ) ) {
			cbm_set_cookie( (string) $t['tok'] ); // the same session, now known on this address too
		}
	}
	$q = array();
	foreach ( array( 'box', 'compose', 'app', 'cbm_g' ) as $x ) if ( isset( $_GET[ $x ] ) ) $q[ $x ] = (string) wp_unslash( $_GET[ $x ] );
	wp_redirect( cbm_self() . ( $q ? '?' . http_build_query( $q, '', '&', PHP_QUERY_RFC3986 ) : '' ), 303 );
	exit;
}

/** On the own address only Chabad Mail answers (its page, app files, API, tracking links and the notification fetch). Everything else belongs to the website. */
add_action( 'init', function () {
	if ( ! cbm_on_app_host() ) return;
	$p = cbm_req_path();
	if ( preg_match( '#^/wp-json/cbmail/#', $p ) || 0 === strpos( $p, '/m/' ) ) return;
	if ( isset( $_GET['rest_route'] ) && 0 === strpos( (string) $_GET['rest_route'], '/cbmail/' ) ) return;
	header( 'X-Robots-Tag: noindex, nofollow' );
	if ( '/robots.txt' === $p ) { header( 'Content-Type: text/plain; charset=utf-8' ); echo "User-agent: *\nDisallow: /\n"; exit; }
	$qs = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY );
	if ( preg_match( '#^/mail/?$#', $p ) ) wp_redirect( cbm_self() . ( '' !== $qs ? '?' . $qs : '' ), 302 ); // old bookmarks typed onto the new address
	elseif ( '' !== rtrim( $p, '/' ) && ! preg_match( '#^/(sw\.js|manifest\.webmanifest)$#', $p ) ) wp_redirect( home_url( $p ) . ( '' !== $qs ? '?' . $qs : '' ), 302 );
	else return;
	exit;
}, 3 );

/**
 * The address check (Settings → Chabad Mail → Own address → Check). The admin's browser asks
 * https://<address>/wp-json/cbmail/v1/hostcheck; only this WordPress can sign the answer, so a good answer proves that
 * the address reaches this site over HTTPS. The browser hands the signed answer to the settings form.
 */
function cbm_hostcheck_sig( $host, $t ) { return hash_hmac( 'sha256', 'cbm-host|' . $host . '|' . (int) $t, wp_salt( 'auth' ) ); }
add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/hostcheck', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () {
		$h = cbm_req_host(); $t = time();
		$r = new WP_REST_Response( array( 'ok' => true, 'app' => 'chabad-mail', 'host' => $h, 'https' => is_ssl(), 't' => $t, 'sig' => cbm_hostcheck_sig( $h, $t ) ) );
		$r->header( 'Access-Control-Allow-Origin', '*' );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	} ) );
} );
/** The same check from the server itself (used when the form is saved without a browser check; many hosts can't reach themselves, so a failure here is not final). */
function cbm_hostcheck_server( $host ) {
	$r = wp_remote_get( 'https://' . $host . '/wp-json/cbmail/v1/hostcheck', array( 'timeout' => 12, 'redirection' => 0 ) );
	if ( is_wp_error( $r ) ) return $r->get_error_message();
	$d = json_decode( (string) wp_remote_retrieve_body( $r ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $r ) || ! is_array( $d ) || empty( $d['sig'] ) ) return 'The address answered, but not with Chabad Mail (code ' . wp_remote_retrieve_response_code( $r ) . ').';
	return hash_equals( cbm_hostcheck_sig( $host, (int) $d['t'] ), (string) $d['sig'] ) ? true : 'The address reaches a different WordPress site.';
}
