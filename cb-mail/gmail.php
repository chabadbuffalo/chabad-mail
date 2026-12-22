<?php
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_G_SCOPE', 'https://www.googleapis.com/auth/gmail.modify' );
define( 'CBM_G_API', 'https://gmail.googleapis.com/gmail/v1/users/me/' );

/* ---------- storage ---------- */
function cbm_g_key() { return hash( 'sha256', wp_salt( 'secure_auth' ) . '|cbm-gmail', true ); }
function cbm_g_enc( $s ) {
	$iv  = random_bytes( 12 );
	$tag = '';
	$c   = openssl_encrypt( $s, 'aes-256-gcm', cbm_g_key(), OPENSSL_RAW_DATA, $iv, $tag );
	return base64_encode( $iv . $tag . $c );
}
function cbm_g_dec( $s ) {
	$b = base64_decode( (string) $s );
	if ( strlen( $b ) < 29 ) return '';
	return (string) openssl_decrypt( substr( $b, 28 ), 'aes-256-gcm', cbm_g_key(), OPENSSL_RAW_DATA, substr( $b, 0, 12 ), substr( $b, 12, 16 ) );
}
function cbm_g_accounts() { return (array) get_option( 'cbm_gmail', array() ); }
function cbm_g_save( $all ) { update_option( 'cbm_gmail', $all, false ); }
/** The Google sign-in key: Settings → Chabad Mail (option cbm_google), else Post SMTP's if that plugin already has one. */
function cbm_g_client() {
	$g = (array) get_option( 'cbm_google', array() );
	if ( ! empty( $g['id'] ) && ! empty( $g['secret'] ) ) return array( (string) $g['id'], (string) cbm_g_dec( $g['secret'] ) );
	$o = (array) get_option( 'postman_options', array() );
	return array( (string) ( $o['oauth_client_id'] ?? '' ), (string) ( $o['oauth_client_secret'] ?? '' ) );
}
function cbm_g_own_key() { $g = (array) get_option( 'cbm_google', array() ); return ! empty( $g['id'] ); }
/** Where Google sends you back after you allow access. Paste this into Google Cloud → Credentials → Authorized redirect URIs. */
function cbm_g_redirect() { return cbm_g_own_key() ? admin_url( 'admin.php?page=cbm-google' ) : admin_url( 'options-general.php' ) . '?page=postman'; }
function cbm_g_has( $email ) { $a = cbm_g_accounts(); $e = strtolower( (string) $email ); return isset( $a[ $e ] ) && empty( $a[ $e ]['error'] ); }

/* ---------- connect (admins) ---------- */
add_action( 'admin_post_cbm_gconnect', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_gconnect' );
	list( $cid ) = cbm_g_client();
	if ( ! $cid ) wp_die( 'Add your Google sign-in key first: Settings → Chabad Mail.' );
	$state = 'cbm_' . wp_generate_password( 24, false );
	set_transient( 'cbm_gstate_' . $state, array( 'u' => get_current_user_id(), 'back' => esc_url_raw( wp_unslash( $_GET['back'] ?? '' ) ) ), 15 * MINUTE_IN_SECONDS );
	$q = array( 'client_id' => $cid, 'redirect_uri' => cbm_g_redirect(), 'response_type' => 'code', 'scope' => CBM_G_SCOPE, 'access_type' => 'offline', 'prompt' => 'consent select_account', 'include_granted_scopes' => 'false', 'state' => $state );
	if ( ! empty( $_GET['email'] ) && is_email( wp_unslash( $_GET['email'] ) ) ) $q['login_hint'] = sanitize_email( wp_unslash( $_GET['email'] ) );
	wp_redirect( 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( $q, '', '&', PHP_QUERY_RFC3986 ) );
	exit;
} );

// Google sends the user back to Post SMTP's page; catch our own state before Post SMTP looks at it.
add_action( 'admin_init', function () {
	$state = (string) ( $_GET['state'] ?? '' );
	if ( ! in_array( ( $_GET['page'] ?? '' ), array( 'postman', 'cbm-google' ), true ) || strncmp( $state, 'cbm_', 4 ) !== 0 ) return;
	$t = get_transient( 'cbm_gstate_' . preg_replace( '/[^A-Za-z0-9_]/', '', $state ) );
	delete_transient( 'cbm_gstate_' . preg_replace( '/[^A-Za-z0-9_]/', '', $state ) );
	$back = ( $t && $t['back'] ) ? $t['back'] : admin_url( 'admin.php?page=cb-mail' );
	$go   = function ( $msg ) use ( $back ) { wp_safe_redirect( add_query_arg( 'cbm_g', rawurlencode( $msg ), $back ) . '#accounts' ); exit; };
	if ( ! $t || (int) $t['u'] !== get_current_user_id() || ! current_user_can( 'manage_options' ) ) $go( 'The Google sign-in expired. Please try again.' );
	if ( ! empty( $_GET['error'] ) ) $go( 'Google said: ' . sanitize_text_field( wp_unslash( $_GET['error'] ) ) );
	list( $cid, $sec ) = cbm_g_client();
	$r = wp_remote_post( 'https://oauth2.googleapis.com/token', array( 'timeout' => 20, 'body' => array(
		'code' => sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ), 'client_id' => $cid, 'client_secret' => $sec, 'redirect_uri' => cbm_g_redirect(), 'grant_type' => 'authorization_code',
	) ) );
	$d = is_wp_error( $r ) ? array() : (array) json_decode( wp_remote_retrieve_body( $r ), true );
	if ( empty( $d['access_token'] ) ) $go( 'Google did not accept the sign-in: ' . ( $d['error_description'] ?? ( $d['error'] ?? ( is_wp_error( $r ) ? $r->get_error_message() : 'unknown error' ) ) ) );
	if ( empty( $d['refresh_token'] ) ) $go( 'Google did not give a lasting sign-in. Please remove the app at myaccount.google.com/permissions and connect again.' );
	if ( false === strpos( (string) ( $d['scope'] ?? '' ), 'gmail.modify' ) ) $go( 'Please tick the Gmail permission box on Google’s screen and connect again.' );
	$p = wp_remote_get( CBM_G_API . 'profile', array( 'timeout' => 20, 'headers' => array( 'Authorization' => 'Bearer ' . $d['access_token'] ) ) );
	$pd = is_wp_error( $p ) ? array() : (array) json_decode( wp_remote_retrieve_body( $p ), true );
	if ( empty( $pd['emailAddress'] ) ) $go( 'Connected, but Gmail could not be opened: ' . ( $pd['error']['message'] ?? 'unknown error' ) );
	$email = strtolower( $pd['emailAddress'] );
	$all   = cbm_g_accounts();
	$all[ $email ] = array( 'rt' => cbm_g_enc( $d['refresh_token'] ), 'added' => time(), 'by' => get_current_user_id(), 'error' => '' );
	cbm_g_save( $all );
	$ttl = max( 60, (int) ( $d['expires_in'] ?? 3600 ) - 120 );
	set_transient( 'cbm_gat_' . md5( $email ), $d['access_token'], $ttl );
	update_option( 'cbm_gat_exp_' . md5( $email ), time() + $ttl, false ); // so the 5-minute job can renew it before it runs out
	$go( $email . ' is connected.' );
}, 0 );

/* ---------- calls ---------- */
function cbm_g_token( $email ) {
	$email = strtolower( $email );
	$tk    = get_transient( 'cbm_gat_' . md5( $email ) );
	if ( $tk ) return $tk;
	$all = cbm_g_accounts();
	if ( empty( $all[ $email ]['rt'] ) ) return new WP_Error( 'cbm_g', $email . ' is not connected.' );
	list( $cid, $sec ) = cbm_g_client();
	$r = wp_remote_post( 'https://oauth2.googleapis.com/token', array( 'timeout' => 20, 'body' => array( 'client_id' => $cid, 'client_secret' => $sec, 'refresh_token' => cbm_g_dec( $all[ $email ]['rt'] ), 'grant_type' => 'refresh_token' ) ) );
	if ( is_wp_error( $r ) ) return $r;
	$d = (array) json_decode( wp_remote_retrieve_body( $r ), true );
	if ( empty( $d['access_token'] ) ) {
		if ( in_array( $d['error'] ?? '', array( 'invalid_grant', 'unauthorized_client' ), true ) ) { $all[ $email ]['error'] = 'reconnect'; cbm_g_save( $all ); }
		return new WP_Error( 'cbm_g', 'Google sign-in for ' . $email . ' stopped working (' . ( $d['error'] ?? 'unknown' ) . '). Please reconnect it under Accounts.' );
	}
	$ttl = max( 60, (int) ( $d['expires_in'] ?? 3600 ) - 120 );
	set_transient( 'cbm_gat_' . md5( $email ), $d['access_token'], $ttl );
	update_option( 'cbm_gat_exp_' . md5( $email ), time() + $ttl, false ); // the 5-minute job renews it before it runs out
	return $d['access_token'];
}
function cbm_g_qs( $q ) { // repeated keys for arrays (metadataHeaders=From&metadataHeaders=To)
	$o = array();
	foreach ( $q as $k => $v ) foreach ( (array) $v as $x ) $o[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $x );
	return $o ? '?' . implode( '&', $o ) : '';
}
function cbm_g_call( $email, $method, $path, $q = array(), $body = null ) {
	$tk = cbm_g_token( $email );
	if ( is_wp_error( $tk ) ) return $tk;
	$r = wp_remote_request( CBM_G_API . $path . cbm_g_qs( $q ), array( 'method' => $method, 'timeout' => 45, 'headers' => array( 'Authorization' => 'Bearer ' . $tk, 'Content-Type' => 'application/json' ), 'body' => null === $body ? null : wp_json_encode( $body ) ) );
	if ( is_wp_error( $r ) ) return $r;
	$code = wp_remote_retrieve_response_code( $r );
	$d    = json_decode( wp_remote_retrieve_body( $r ), true );
	if ( $code >= 400 ) return new WP_Error( 'cbm_g', 'Gmail (' . $email . '): ' . ( $d['error']['message'] ?? 'error ' . $code ), array( 'status' => 502 ) );
	return is_array( $d ) ? $d : array();
}
/** Many GETs at once (one per thread). $reqs = [key => [email, path, query]] → [key => array|null] */
function cbm_g_multi( $reqs ) {
	$out = array();
	$rq  = array();
	foreach ( $reqs as $k => $r ) {
		$tk = cbm_g_token( $r[0] );
		if ( is_wp_error( $tk ) ) { $out[ $k ] = null; continue; }
		$rq[ $k ] = array( 'url' => CBM_G_API . $r[1] . cbm_g_qs( $r[2] ), 'headers' => array( 'Authorization' => 'Bearer ' . $tk ), 'type' => 'GET' );
	}
	foreach ( array_chunk( $rq, 20, true ) as $chunk ) {
		$res = \WpOrg\Requests\Requests::request_multiple( $chunk, array( 'timeout' => 30, 'connect_timeout' => 10 ) );
		foreach ( $res as $k => $x ) $out[ $k ] = ( $x instanceof \WpOrg\Requests\Response && $x->status_code < 400 ) ? json_decode( $x->body, true ) : null;
	}
	return $out;
}
function cbm_g_b64d( $s ) { return base64_decode( strtr( (string) $s, '-_', '+/' ) ); }
function cbm_g_b64e( $s ) { return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); }
function cbm_g_hdr( $m, $name ) {
	foreach ( (array) ( $m['payload']['headers'] ?? array() ) as $h ) if ( 0 === strcasecmp( $h['name'], $name ) ) return (string) $h['value'];
	return '';
}

/** Unsent drafts (written in Gmail, Apple Mail, a phone…) sit in the conversation like real messages. Leave them out. */
function cbm_g_no_drafts( $ms ) {
	return array_values( array_filter( (array) $ms, function ( $m ) { return ! in_array( 'DRAFT', (array) ( $m['labelIds'] ?? array() ), true ); } ) );
}

/* ---------- REST ---------- */
add_action( 'rest_api_init', function () {
	foreach ( array(
		array( '/g/accounts', 'GET', 'cbm_g_r_accounts' ),
		array( '/g/accounts/remove', 'POST', 'cbm_g_r_remove' ),
		array( '/g/list', 'GET', 'cbm_g_r_list' ),
		array( '/g/thread', 'GET', 'cbm_g_r_thread' ),
		array( '/g/modify', 'POST', 'cbm_g_r_modify' ),
		array( '/g/attachment', 'GET', 'cbm_g_r_attachment' ),
	) as $r ) {
		register_rest_route( 'cbmail/v1', $r[0], array( 'methods' => $r[1], 'callback' => $r[2], 'permission_callback' => 'cbm_can' ) );
	}
} );

function cbm_g_r_accounts() {
	$out = array();
	foreach ( cbm_g_accounts() as $e => $a ) $out[] = array( 'email' => $e, 'ok' => empty( $a['error'] ), 'added' => gmdate( 'c', (int) $a['added'] ) );
	$can = current_user_can( 'manage_options' );
	return array(
		'accounts' => $out,
		'can_connect' => $can,
		'connect' => ! $can ? '' : ( cbm_on_app_host() // on the app's own address there is no WordPress cookie, so go through yoursite/mail, which checks this signed, timed link and the admin's WordPress sign-in (apphost.php)
			? home_url( '/mail' ) . '?gconnect=' . time() . '.' . hash_hmac( 'sha256', 'gconnect|' . get_current_user_id() . '|' . time(), wp_salt( 'auth' ) )
			: add_query_arg( array( 'action' => 'cbm_gconnect', '_wpnonce' => wp_create_nonce( 'cbm_gconnect' ) ), admin_url( 'admin-post.php' ) ) ),
	);
}
function cbm_g_r_remove( WP_REST_Request $req ) {
	if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'cbm', ( defined( 'CBM_STANDALONE' ) ? 'Only someone who signs in with their own login (not the team login) can remove an account.' : 'Only a WordPress admin can remove an account.' ), array( 'status' => 403 ) );
	$e   = strtolower( (string) $req['email'] );
	$all = cbm_g_accounts();
	if ( isset( $all[ $e ] ) ) {
		list( $cid ) = cbm_g_client();
		wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'timeout' => 10, 'body' => array( 'token' => cbm_g_dec( $all[ $e ]['rt'] ) ) ) );
		unset( $all[ $e ] );
		cbm_g_save( $all );
		delete_transient( 'cbm_gat_' . md5( $e ) );
	}
	return array( 'ok' => true );
}

/** A few requests at once (different accounts). $reqs = [key => [email, method, path, query, body|null]] → [key => array|WP_Error] */
function cbm_g_par( $reqs ) {
	$out = array(); $rq = array();
	foreach ( $reqs as $k => $r ) {
		$tk = cbm_g_token( $r[0] );
		if ( is_wp_error( $tk ) ) { $out[ $k ] = $tk; continue; }
		$rq[ $k ] = array( 'url' => CBM_G_API . $r[2] . cbm_g_qs( $r[3] ), 'type' => $r[1], 'headers' => array( 'Authorization' => 'Bearer ' . $tk, 'Content-Type' => 'application/json' ), 'data' => null === $r[4] ? array() : wp_json_encode( $r[4] ) );
	}
	if ( $rq ) {
		$res = \WpOrg\Requests\Requests::request_multiple( $rq, array( 'timeout' => 30, 'connect_timeout' => 10 ) );
		foreach ( $res as $k => $x ) {
			if ( ! ( $x instanceof \WpOrg\Requests\Response ) ) { $out[ $k ] = new WP_Error( 'cbm_g', 'Gmail (' . $reqs[ $k ][0] . '): could not connect.' ); continue; }
			$d = json_decode( $x->body, true );
			$out[ $k ] = $x->status_code >= 400 ? new WP_Error( 'cbm_g', 'Gmail (' . $reqs[ $k ][0] . '): ' . ( $d['error']['message'] ?? 'error ' . $x->status_code ) ) : ( is_array( $d ) ? $d : array() );
		}
	}
	return $out;
}
/** Gmail batch endpoint: many GETs for one account in ONE http call. $by = [email => [key => path+query]], all accounts in parallel. → [key => array|null] */
function cbm_g_batch( $by ) {
	$out = array(); $rq = array(); $keys = array();
	foreach ( $by as $e => $list ) {
		foreach ( array_chunk( $list, 100, true ) as $ci => $chunk ) {
			$tk = cbm_g_token( $e );
			if ( is_wp_error( $tk ) ) continue;
			$b = 'cbm' . wp_generate_password( 16, false ); $body = ''; $i = 0; $map = array();
			foreach ( $chunk as $k => $path ) { $map[ 'i' . $i ] = $k; $body .= "--$b\r\nContent-Type: application/http\r\nContent-ID: <i$i>\r\n\r\nGET /gmail/v1/users/me/$path\r\n\r\n"; $i++; }
			$body .= "--$b--";
			$rk = $e . '#' . $ci; $keys[ $rk ] = $map;
			$rq[ $rk ] = array( 'url' => 'https://gmail.googleapis.com/batch/gmail/v1', 'type' => 'POST', 'headers' => array( 'Authorization' => 'Bearer ' . $tk, 'Content-Type' => 'multipart/mixed; boundary=' . $b ), 'data' => $body );
		}
	}
	if ( ! $rq ) return $out;
	$res = \WpOrg\Requests\Requests::request_multiple( $rq, array( 'timeout' => 30, 'connect_timeout' => 10 ) );
	foreach ( $res as $rk => $x ) {
		if ( ! ( $x instanceof \WpOrg\Requests\Response ) || $x->status_code >= 400 ) continue;
		if ( ! preg_match( '/boundary="?([^";]+)/i', (string) $x->headers['content-type'], $bm ) ) continue;
		foreach ( explode( '--' . $bm[1], $x->body ) as $part ) {
			if ( ! preg_match( '/Content-ID:\s*<response-(i\d+)>/i', $part, $cm ) || empty( $keys[ $rk ][ $cm[1] ] ) ) continue;
			if ( ! preg_match( '/HTTP\/[\d.]+ (\d+)/', $part, $sm ) || (int) $sm[1] >= 400 ) continue;
			$j = strpos( $part, '{' );
			$d = false === $j ? null : json_decode( rtrim( substr( $part, $j ) ), true );
			if ( is_array( $d ) ) $out[ $keys[ $rk ][ $cm[1] ] ] = $d;
		}
	}
	return $out;
}

/** Inbox / Starred / Sent / search across all connected accounts (or one), newest first, duplicates (forwarded copies) merged.
 *  Fast path: thread lists for all accounts in parallel, then only threads whose historyId changed are fetched,
 *  one Gmail batch call per account; the rest come from the object cache (Redis). unread=1 → Inbox shows only unread. */
function cbm_g_r_list( WP_REST_Request $req ) {
	$accts = array_keys( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) );
	$only  = strtolower( (string) $req['acct'] );
	if ( $only ) $accts = array_values( array_intersect( $accts, array( $only ) ) );
	if ( ! $accts ) return array( 'items' => array(), 'next' => null, 'unread' => array(), 'errors' => array() );
	$box   = (string) $req['box'];
	$q     = trim( (string) $req['q'] );
	$label = array( 'inbox' => 'INBOX', 'starred' => 'STARRED', 'gsent' => 'SENT' )[ $box ] ?? 'INBOX';
	$pt    = (array) json_decode( (string) $req['pt'], true );
	$per   = 25;
	$errors = array();
	$next  = array();
	$calls = array();
	$bysent = 'gsent' === $box && '' === $q;
	foreach ( $accts as $e ) {
		if ( $pt && empty( $pt[ $e ] ) ) continue; // this account has no older page
		$qq = array( 'maxResults' => $per, 'fields' => 'threads(id,historyId),nextPageToken' );
		if ( '' !== $q ) $qq['q'] = $q;
		elseif ( 'inbox' === $box && $req['unread'] ) $qq['q'] = 'is:unread';
		if ( '' === $q || 'inbox' !== $box ) $qq['labelIds'] = $label; // a search from the Inbox looks through all mail, like Gmail
		if ( ! empty( $pt[ $e ] ) ) $qq['pageToken'] = $pt[ $e ];
		// Gmail lists threads by when the conversation STARTED, so a reply in an older conversation was buried. Sent = newest sent MESSAGES
		// first.
		if ( $bysent ) { $qq['maxResults'] = 40; $qq['fields'] = 'messages(id,threadId),nextPageToken'; }
		$calls[ $e ] = array( $e, 'GET', $bysent ? 'messages' : 'threads', $qq, null );
	}
	$want = array(); $have = array(); $need = array(); $hist = array();
	foreach ( cbm_g_par( $calls ) as $e => $r ) {
		if ( is_wp_error( $r ) ) { $errors[] = $r->get_error_message(); continue; }
		$list = (array) ( $r['threads'] ?? array() );
		if ( $bysent ) { // one row per conversation, in the order of its newest sent message
			$list = array(); $u = array();
			foreach ( (array) ( $r['messages'] ?? array() ) as $m ) if ( ! isset( $u[ $m['threadId'] ] ) ) { $u[ $m['threadId'] ] = 1; $list[] = array( 'id' => $m['threadId'], 'newest' => $m['id'] ); }
			$list = array_slice( $list, 0, $per );
		}
		foreach ( $list as $t ) {
			$k = $e . '|' . $t['id'];
			if ( in_array( $k, $want, true ) ) continue;
			$want[] = $k; $hist[ $k ] = (string) ( $t['historyId'] ?? '' );
			$c = wp_cache_get( 'gt2:' . $k, 'cbm_g' );
			// no historyId from the message list: use a cached copy only if it already has that sent message and is < 5 min old
			$fresh = $bysent && is_array( $c ) && ! empty( $c['at'] ) && $c['at'] > time() - 300 && in_array( $t['newest'], array_column( (array) ( $c['t']['messages'] ?? array() ), 'id' ), true );
			if ( $fresh ) $have[ $k ] = $c['t'];
			elseif ( ! $bysent && is_array( $c ) && $c['h'] === $hist[ $k ] && '' !== $c['h'] ) $have[ $k ] = $c['t'];
			else $need[ $e ][ $k ] = 'threads/' . $t['id'] . cbm_g_qs( array( 'format' => 'metadata', 'metadataHeaders' => array( 'From', 'To', 'Subject', 'Date', 'Message-ID', 'Reply-To' ), 'fields' => 'id,messages(id,labelIds,snippet,internalDate,payload/mimeType,payload/headers)' ) );
		}
		if ( ! empty( $r['nextPageToken'] ) ) $next[ $e ] = $r['nextPageToken'];
	}
	if ( $need ) {
		$got = cbm_g_batch( $need );
		$miss = array();
		foreach ( $need as $e => $list ) foreach ( $list as $k => $path ) {
			if ( isset( $got[ $k ] ) ) { $have[ $k ] = $got[ $k ]; wp_cache_set( 'gt2:' . $k, array( 'h' => $hist[ $k ], 't' => $got[ $k ], 'at' => time() ), 'cbm_g', 3 * DAY_IN_SECONDS ); }
			else $miss[ $k ] = array( $e, strtok( $path, '?' ), array( 'format' => 'metadata', 'metadataHeaders' => array( 'From', 'To', 'Subject', 'Date', 'Message-ID', 'Reply-To' ), 'fields' => 'id,messages(id,labelIds,snippet,internalDate,payload/mimeType,payload/headers)' ) );
		}
		if ( $miss ) foreach ( cbm_g_multi( $miss ) as $k => $t ) if ( $t ) $have[ $k ] = $t; // batch failed for some: old one-by-one way
	}
	$items = array();
	$seen  = array();
	foreach ( $want as $k ) {
		$t = $have[ $k ] ?? null;
		if ( ! $t || empty( $t['messages'] ) ) continue;
		list( $e ) = explode( '|', $k, 2 );
		$ms    = cbm_g_no_drafts( $t['messages'] );
		if ( ! $ms ) continue; // only an unsent draft
		$first = $ms[0];
		$last  = end( $ms );
		$unread = false; $star = false; $att = false; $people = array(); $pe = ''; // pe = the other person's address
		foreach ( $ms as $m ) {
			$lb = (array) ( $m['labelIds'] ?? array() );
			if ( in_array( 'UNREAD', $lb, true ) ) $unread = true;
			if ( in_array( 'STARRED', $lb, true ) ) $star = true;
			if ( 0 === stripos( (string) ( $m['payload']['mimeType'] ?? '' ), 'multipart/mixed' ) ) $att = true;
			$f = cbm_g_hdr( $m, 'From' );
			$n = preg_match( '/^\s*"?([^"<]+?)"?\s*</', $f, $mm ) ? $mm[1] : preg_replace( '/[<>]/', '', $f );
			if ( ! in_array( 'SENT', $lb, true ) && preg_match( '/[^\s<>"]+@[^\s<>"]+/', $f, $pm ) ) $pe = strtolower( $pm[0] );
			if ( in_array( 'SENT', $lb, true ) ) $n = 'me';
			$people[ $n ] = true;
		}
		// website form notifications come FROM our own account with the visitor in Reply-To. Show and link that person instead of "me", and
		// never link one of our own addresses as "the other person".
		$own = array_keys( cbm_g_accounts() );
		if ( $pe && in_array( $pe, $own, true ) ) $pe = '';
		$rt = cbm_g_hdr( $last, 'Reply-To' );
		if ( ( ! $pe || array( 'me' ) === array_keys( $people ) ) && $rt && preg_match( '/[^\s<>"]+@[^\s<>"]+/', $rt, $pm ) && ! in_array( strtolower( $pm[0] ), $own, true ) ) {
			$pe = strtolower( $pm[0] );
			$rn = preg_match( '/^\s*"?([^"<]+?)"?\s*</', $rt, $mm ) ? trim( $mm[1] ) : $pe;
			if ( array( 'me' ) === array_keys( $people ) ) $people = array( $rn => true );
		}
		$key = cbm_g_hdr( $first, 'Message-ID' ) ?: $k;
		$row = array(
			'acct' => $e, 'id' => $t['id'], 'accts' => array( $e ),
			'from' => implode( ', ', array_slice( array_keys( $people ), -3 ) ), 'to' => cbm_g_hdr( $last, 'To' ),
			'subject' => html_entity_decode( cbm_g_hdr( $first, 'Subject' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'snippet' => html_entity_decode( (string) ( $last['snippet'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
			'date' => gmdate( 'c', (int) ( (int) $last['internalDate'] / 1000 ) ), 'ts' => (int) $last['internalDate'],
			'count' => count( $ms ), 'unread' => $unread, 'starred' => $star, 'attach' => $att,
			'pe' => $pe ?: ( preg_match( '/[^\s<>",]+@[^\s<>",]+/', cbm_g_hdr( $last, 'To' ), $pm ) && ! in_array( strtolower( $pm[0] ), $own, true ) ? strtolower( $pm[0] ) : '' ),
		);
		if ( isset( $seen[ $key ] ) ) { // same email delivered to two of our accounts (forwarding): show it once
			$i = $seen[ $key ];
			$items[ $i ]['accts'][] = $e;
			$items[ $i ]['unread'] = $items[ $i ]['unread'] || $unread;
			continue;
		}
		$seen[ $key ] = count( $items );
		$items[] = $row;
	}
	usort( $items, function ( $a, $b ) { return $b['ts'] - $a['ts']; } );
	if ( '' === $q && 'inbox' === $box && $req['unread'] ) $items = array_values( array_filter( $items, function ( $x ) { return $x['unread']; } ) ); // Gmail's is:unread also matches threads whose unread message is outside the Inbox
	return array( 'items' => $items, 'next' => $next ? $next : null, 'unread' => cbm_g_unread( $accts ), 'errors' => $errors );
}
function cbm_g_unread( $accts, $force = false ) {
	$c = $force ? false : get_transient( 'cbm_gunread' );
	if ( is_array( $c ) && ! array_diff( $accts, array_keys( $c ) ) ) return $c;
	if ( ! $accts ) return array();
	$stale = get_option( 'cbm_gunread_last' );
	if ( ! $force && is_array( $stale ) && ! empty( $stale['c'] ) && time() - (int) $stale['t'] < 900 && ! array_diff( $accts, array_keys( $stale['c'] ) ) ) {
		static $queued = false;
		if ( ! $queued ) { $queued = true; add_action( 'shutdown', function () use ( $accts ) { if ( function_exists( 'fastcgi_finish_request' ) ) @fastcgi_finish_request(); cbm_g_unread( $accts, true ); } ); }
		return $stale['c'];
	}
	$c = array();
	$all = array_keys( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) );
	$res = cbm_g_par( array_combine( $all, array_map( function ( $e ) { return array( $e, 'GET', 'labels/INBOX', array( 'fields' => 'threadsUnread' ), null ); }, $all ) ) );
	foreach ( $res as $e => $r ) $c[ $e ] = is_wp_error( $r ) ? 0 : (int) ( $r['threadsUnread'] ?? 0 );
	set_transient( 'cbm_gunread', $c, 45 );
	update_option( 'cbm_gunread_last', array( 't' => time(), 'c' => $c ), false );
	return $c; // every account, so the Inbox number is the total even when one account is picked
}

/** One conversation, every message with its body and attachments. Marks it read. */
function cbm_g_r_thread( WP_REST_Request $req ) {
	$e = strtolower( (string) $req['acct'] );
	if ( ! cbm_g_has( $e ) ) return new WP_Error( 'cbm', 'That account is not connected.', array( 'status' => 404 ) );
	$t = cbm_g_call( $e, 'GET', 'threads/' . rawurlencode( (string) $req['id'] ), array( 'format' => 'full' ) );
	if ( is_wp_error( $t ) ) return $t;
	$t['messages'] = cbm_g_no_drafts( $t['messages'] ?? array() );
	if ( ! $t['messages'] ) return new WP_Error( 'cbm', 'This is only an unsent draft in Gmail.', array( 'status' => 404 ) );
	$out    = array();
	$unread = false;
	foreach ( (array) ( $t['messages'] ?? array() ) as $m ) {
		$lb = (array) ( $m['labelIds'] ?? array() );
		if ( in_array( 'UNREAD', $lb, true ) ) $unread = true;
		$parts = array( 'html' => '', 'text' => '', 'atts' => array(), 'cid' => array() );
		cbm_g_walk( $m['payload'] ?? array(), $parts );
		$html = $parts['html'] !== '' ? $parts['html'] : ( $parts['text'] !== '' ? '<div style="white-space:pre-wrap">' . make_clickable( esc_html( $parts['text'] ) ) . '</div>' : '' );
		// inline pictures (cid:) → data: URLs, up to ~4 MB per message
		if ( $parts['cid'] && false !== stripos( $html, 'cid:' ) ) {
			$budget = 4 * 1048576;
			$need   = array();
			foreach ( $parts['cid'] as $cid => $a ) if ( $a['size'] < $budget && false !== stripos( $html, 'cid:' . $cid ) ) { $need[ $cid ] = array( $e, 'messages/' . $m['id'] . '/attachments/' . $a['id'], array() ); $budget -= $a['size']; }
			foreach ( cbm_g_multi( $need ) as $cid => $d ) {
				if ( empty( $d['data'] ) ) continue;
				$html = str_ireplace( 'cid:' . $cid, 'data:' . $parts['cid'][ $cid ]['mime'] . ';base64,' . base64_encode( cbm_g_b64d( $d['data'] ) ), $html );
			}
		}
		$out[] = array(
			'id' => $m['id'], 'from' => cbm_g_hdr( $m, 'From' ), 'to' => cbm_g_hdr( $m, 'To' ), 'cc' => cbm_g_hdr( $m, 'Cc' ), 'reply_to' => cbm_g_hdr( $m, 'Reply-To' ),
			'subject' => html_entity_decode( cbm_g_hdr( $m, 'Subject' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'date' => gmdate( 'c', (int) ( (int) $m['internalDate'] / 1000 ) ), 'mid' => cbm_g_hdr( $m, 'Message-ID' ), 'refs' => cbm_g_hdr( $m, 'References' ),
			'snippet' => html_entity_decode( (string) ( $m['snippet'] ?? '' ), ENT_QUOTES, 'UTF-8' ), 'unread' => in_array( 'UNREAD', $lb, true ), 'sent' => in_array( 'SENT', $lb, true ),
			'html' => cbm_clean_ours( $html ), 'atts' => $parts['atts'], // no live pixels of ours in your own view or in quotes
		);
	}
	if ( $unread && ! $req['peek'] ) { cbm_g_call( $e, 'POST', 'threads/' . rawurlencode( (string) $req['id'] ) . '/modify', array(), array( 'removeLabelIds' => array( 'UNREAD' ) ) ); delete_transient( 'cbm_gunread' ); }
	$lbs = array();
	foreach ( (array) ( $t['messages'] ?? array() ) as $m ) $lbs = array_merge( $lbs, (array) ( $m['labelIds'] ?? array() ) );
	return array( 'acct' => $e, 'id' => $t['id'], 'messages' => $out, 'inbox' => in_array( 'INBOX', $lbs, true ), 'starred' => in_array( 'STARRED', $lbs, true ), 'trash' => in_array( 'TRASH', $lbs, true ) );
}
function cbm_g_walk( $p, &$o ) {
	$mime = strtolower( (string) ( $p['mimeType'] ?? '' ) );
	$fn   = (string) ( $p['filename'] ?? '' );
	$body = (array) ( $p['body'] ?? array() );
	$cid  = '';
	foreach ( (array) ( $p['headers'] ?? array() ) as $h ) if ( 0 === strcasecmp( $h['name'], 'Content-ID' ) ) $cid = trim( $h['value'], '<> ' );
	if ( ! empty( $body['attachmentId'] ) ) {
		if ( $cid && 0 === strpos( $mime, 'image/' ) ) $o['cid'][ $cid ] = array( 'id' => $body['attachmentId'], 'mime' => $mime, 'size' => (int) ( $body['size'] ?? 0 ) );
		if ( '' !== $fn ) $o['atts'][] = array( 'name' => $fn, 'mime' => $mime, 'size' => (int) ( $body['size'] ?? 0 ), 'id' => $body['attachmentId'], 'inline' => (bool) $cid );
	} elseif ( isset( $body['data'] ) && '' === $fn ) {
		$txt = cbm_g_b64d( $body['data'] );
		if ( 'text/html' === $mime && '' === $o['html'] ) $o['html'] = $txt;
		elseif ( 'text/plain' === $mime && '' === $o['text'] ) $o['text'] = $txt;
	}
	foreach ( (array) ( $p['parts'] ?? array() ) as $c ) cbm_g_walk( $c, $o );
}

function cbm_g_r_modify( WP_REST_Request $req ) {
	$e = strtolower( (string) $req['acct'] );
	if ( ! cbm_g_has( $e ) ) return new WP_Error( 'cbm', 'That account is not connected.', array( 'status' => 404 ) );
	$id  = rawurlencode( (string) $req['id'] );
	$act = (string) $req['action'];
	$map = array(
		'archive' => array( 'removeLabelIds' => array( 'INBOX' ) ), 'inbox' => array( 'addLabelIds' => array( 'INBOX' ) ),
		'unread' => array( 'addLabelIds' => array( 'UNREAD' ) ), 'read' => array( 'removeLabelIds' => array( 'UNREAD' ) ),
		'star' => array( 'addLabelIds' => array( 'STARRED' ) ), 'unstar' => array( 'removeLabelIds' => array( 'STARRED' ) ),
	);
	if ( 'trash' === $act ) $r = cbm_g_call( $e, 'POST', 'threads/' . $id . '/trash' );
	elseif ( 'untrash' === $act ) $r = cbm_g_call( $e, 'POST', 'threads/' . $id . '/untrash' );
	elseif ( isset( $map[ $act ] ) ) $r = cbm_g_call( $e, 'POST', 'threads/' . $id . '/modify', array(), $map[ $act ] );
	else return new WP_Error( 'cbm', 'Unknown action.', array( 'status' => 400 ) );
	delete_transient( 'cbm_gunread' );
	return is_wp_error( $r ) ? $r : array( 'ok' => true );
}

function cbm_g_r_attachment( WP_REST_Request $req ) {
	$e = strtolower( (string) $req['acct'] );
	if ( ! cbm_g_has( $e ) ) return new WP_Error( 'cbm', 'That account is not connected.', array( 'status' => 404 ) );
	$d = cbm_g_call( $e, 'GET', 'messages/' . rawurlencode( (string) $req['msg'] ) . '/attachments/' . rawurlencode( (string) $req['id'] ) );
	if ( is_wp_error( $d ) ) return $d;
	return array( 'data' => base64_encode( cbm_g_b64d( $d['data'] ?? '' ) ) );
}

/** Send one MIME message through Gmail. Recipients come from the To/Cc/Bcc headers. Returns Gmail's {id, threadId} or WP_Error. */
function cbm_g_send( $email, $params, $thread_id = '' ) {
	if ( ! cbm_civi() ) { // 2.4.0: without CiviCRM, Chabad Mail builds the email itself (mailer.php)
		try { $raw = cbm_mime_raw( $params ); } catch ( Throwable $x ) { return new WP_Error( 'cbm', $x->getMessage() ); }
	} else {
	try {
		list( $headers, $message ) = CRM_Utils_Mail::setEmailHeaders( $params );
	} catch ( Throwable $x ) {
		return new WP_Error( 'cbm', $x->getMessage() );
	}
	unset( $headers['Return-Path'] );
	if ( ! empty( $params['cbm_extra'] ) ) foreach ( $params['cbm_extra'] as $k => $v ) $headers[ $k ] = $v;
	$raw = '';
	foreach ( $headers as $k => $v ) $raw .= $k . ': ' . $v . "\r\n";
	$raw .= "\r\n" . $message;
	}
	$body = array( 'raw' => cbm_g_b64e( $raw ) );
	if ( $thread_id ) $body['threadId'] = $thread_id;
	// Gmail allows only so many sends per minute per account. Big sends hit it after about 99 emails a minute. On a rate/quota error wait
	// for the minute to roll over and try again.
	$waits = array( 20, 40, 65, 65 );
	for ( $i = 0; ; $i++ ) {
		$r = cbm_g_call( $email, 'POST', 'messages/send', array(), $body );
		if ( ! is_wp_error( $r ) || $i >= count( $waits ) || ! preg_match( '/quota|rate.?limit|too many|try again later|backend error|error 5\d\d/i', $r->get_error_message() ) ) return $r;
		if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
		sleep( $waits[ $i ] );
	}
}

add_action( 'cbm_sched_tick', function () {
	if ( ! function_exists( 'cbm_g_accounts' ) ) return;
	$ok = array();
	foreach ( cbm_g_accounts() as $e => $a ) {
		if ( ! empty( $a['error'] ) ) continue;
		$ok[] = $e;
		$exp = (int) get_option( 'cbm_gat_exp_' . md5( strtolower( $e ) ), 0 );
		if ( $exp < time() + 600 ) { delete_transient( 'cbm_gat_' . md5( strtolower( $e ) ) ); cbm_g_token( $e ); }
	}
	if ( $ok ) cbm_g_unread( $ok, true );
}, 20 );
