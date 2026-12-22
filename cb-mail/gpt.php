<?php
/**
 * CHATGPT CONNECTION.
 * ChatGPT connects to outside systems as "plugins" (custom MCP servers). Plugins only offer OAuth or no authentication,
 * so the secret key is part of the address: POST <site>/m/a/<key> (Streamable HTTP, JSON answers, no sessions).
 * Tools: get_info, find_people, send_email, save_draft, list_emails, get_email_tracking — they run the same code as the
 * Mail page (tracking, CiviCRM activities, {first_name}, {unsubscribe}, scheduling, drafts, Gmail or the outgoing mail service).
 *
 * Key: Settings → Chabad Mail → ChatGPT (or wp eval 'echo cbm_gpt_new_key();'). Only its SHA-256 is stored
 * (option cbm_gpt_key); making a new one turns the old address off. Requests act as WordPress user option cbm_gpt_user
 * (the admin who made the key), so that person's signatures and CiviCRM contact are used.
 * Optional option cbm_gpt_for: who the emails are for, in the instructions ChatGPT reads (default: the site name).
 * No extra limits beyond Chabad Mail's own (50 on one shared email / 300 sent separately).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_gpt_new_key() {
	$k = 'cbm_' . bin2hex( random_bytes( 24 ) );
	update_option( 'cbm_gpt_key', hash( 'sha256', $k ), false );
	return $k;
}

function cbm_gpt_uid() {
	$u = (int) get_option( 'cbm_gpt_user', 0 );
	if ( ! $u ) { $a = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID' ) ); $u = (int) ( $a[0] ?? 0 ); }
	return $u;
}

function cbm_gpt_local( $utc ) { return $utc ? get_date_from_gmt( $utc, 'D, M j Y, g:i A' ) . ' (local time)' : null; }

function cbm_gpt_info() {
	return array(
		'from_addresses' => array_values( cbm_from_list() ),
		'default_from'   => cbm_default_from(),
		'groups'         => function_exists( 'cbm_tag_names' ) ? array_values( cbm_tag_names() ) : array(),
		'max_people_per_send' => array( 'separate' => CBM_MAX_SEP, 'one_shared_email' => CBM_MAX_TO ),
		'now'            => current_time( 'D, M j Y, g:i A' ) . ' (local time, ' . wp_timezone_string() . ')',
		'fill_ins'       => '{first_name} = each person\'s first name (or "friend"); {unsubscribe} = unsubscribe link (use on list emails only)',
	);
}

function cbm_gpt_people( WP_REST_Request $req ) {
	$q = trim( (string) $req['q'] );
	if ( mb_strlen( $q ) < 2 ) return new WP_Error( 'cbm', 'Type at least 2 letters.', array( 'status' => 400 ) );
	$people = array(); $groups = array();
	foreach ( cbm_r_contacts( $req ) as $x ) {
		if ( isset( $x['group'] ) ) $groups[] = array( 'group' => $x['group'], 'people' => (int) $x['n'] );
		else $people[] = array( 'name' => $x['name'], 'email' => $x['email'], 'bouncing' => (bool) $x['on_hold'] );
	}
	return array( 'people' => $people, 'groups' => $groups );
}

/** [{email,name}] from an array of objects, "Name <email>" strings or a comma list. */
function cbm_gpt_list( $v ) {
	if ( is_string( $v ) ) $v = '' === trim( $v ) ? array() : preg_split( '/[,;\n]+(?![^<]*>)/', $v );
	$out = array();
	foreach ( (array) $v as $x ) {
		if ( is_array( $x ) ) { $e = (string) ( $x['email'] ?? '' ); $n = (string) ( $x['name'] ?? '' ); }
		else { $x = trim( (string) $x ); $e = cbm_email_of( $x ); $n = trim( preg_replace( '/<[^>]*>/', '', $x ), " \"'" ); if ( strtolower( $n ) === strtolower( $e ) ) $n = ''; }
		$e = sanitize_email( $e );
		if ( $e && is_email( $e ) ) $out[] = array( 'email' => $e, 'name' => sanitize_text_field( $n ) );
	}
	return $out;
}

/** Plain text (or light Markdown) → the same simple HTML the compose box makes. HTML is kept as is. */
function cbm_gpt_html( $body ) {
	$body = str_replace( "\r", '', (string) $body );
	if ( preg_match( '#<(p|br|div|a|b|strong|i|em|ul|ol|li|h[1-6]|table|img|span)\b#i', $body ) ) return $body;
	$paras = preg_split( "/\n\s*\n/", trim( $body ) );
	$out   = array();
	foreach ( $paras as $p ) {
		$p = esc_html( $p );
		$p = preg_replace( '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '<a href="$2">$1</a>', $p ); // [text](url)
		$p = preg_replace( '/\*\*(.+?)\*\*/s', '<b>$1</b>', $p );
		$p = preg_replace( '/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<i>$1</i>', $p );
		$p = make_clickable( $p );
		$out[] = '<div>' . str_replace( "\n", '<br>', $p ) . '</div>';
	}
	return implode( '<div><br></div>', $out );
}

function cbm_gpt_send( WP_REST_Request $req, $draft ) {
	$in = (array) $req->get_json_params();
	if ( ! $in ) $in = $req->get_body_params();
	$to = cbm_gpt_list( $in['to'] ?? array() ); $cc = cbm_gpt_list( $in['cc'] ?? array() ); $bcc = cbm_gpt_list( $in['bcc'] ?? array() );
	$group = trim( (string) ( $in['group'] ?? '' ) );
	if ( '' !== $group ) {
		$match = null;
		foreach ( ( function_exists( 'cbm_tag_names' ) ? cbm_tag_names() : array() ) as $g ) if ( 0 === strcasecmp( $g, $group ) ) $match = $g;
		if ( ! $match ) return new WP_Error( 'cbm', 'No saved group called "' . $group . '". Groups: ' . implode( ', ', function_exists( 'cbm_tag_names' ) ? cbm_tag_names() : array() ), array( 'status' => 400 ) );
		foreach ( cbm_group_people( $match ) as $p ) $to[] = array( 'email' => $p['email'], 'name' => (string) ( $p['name'] ?? '' ) );
	}
	$n = count( array_unique( array_map( 'strtolower', wp_list_pluck( array_merge( $to, $cc, $bcc ), 'email' ) ) ) );
	if ( ! $n ) return new WP_Error( 'cbm', 'Add at least one recipient with an email address.', array( 'status' => 400 ) );

	$from = trim( (string) ( $in['from'] ?? '' ) );
	if ( '' === $from ) $from = cbm_default_from();
	$ok_from = '';
	foreach ( cbm_from_list() as $f ) if ( cbm_email_of( $f ) === cbm_email_of( $from ) ) $ok_from = $f;
	if ( ! $ok_from ) return new WP_Error( 'cbm', 'From must be one of: ' . implode( ', ', array_map( 'cbm_email_of', cbm_from_list() ) ), array( 'status' => 400 ) );

	$html = cbm_gpt_html( $in['body'] ?? '' );
	if ( ! isset( $in['signature'] ) || $in['signature'] ) {
		$sigs = function_exists( 'cbm_sigs' ) ? cbm_sigs() : array();
		$fe   = cbm_email_of( $ok_from );
		$sig  = array_key_exists( $fe, $sigs ) ? $sigs[ $fe ] : (string) cbm_pref( 'cbm_signature' );
		if ( '' !== trim( wp_strip_all_tags( $sig ) ) ) $html .= '<div><br></div><div class="cbm-sig">' . $sig . '</div>';
	}
	$separate = $n > 1 && ( ! isset( $in['separate'] ) || $in['separate'] || '' !== $group );
	if ( $separate && ( $cc || $bcc ) ) { $to = array_merge( $to, $cc, $bcc ); $cc = $bcc = array(); } // separate copies have no Cc/Bcc lines

	$p = array( 'from' => $ok_from, 'to' => wp_json_encode( $to ), 'cc' => wp_json_encode( $cc ), 'bcc' => wp_json_encode( $bcc ),
		'subject' => (string) ( $in['subject'] ?? '' ), 'html' => $html, 'separate' => $separate ? '1' : '', 'save' => 'civi', 'tag' => '' );

	$r = new WP_REST_Request( 'POST', $draft ? '/cbmail/v1/drafts' : '/cbmail/v1/send' );
	if ( $draft ) {
		$r->set_body_params( $p + array( 'cbm_internal' => 1, 'keep_atts' => '[]' ) );
		$res = cbm_draft_r_save( $r );
		if ( is_wp_error( $res ) ) return $res;
		if ( function_exists( 'cbm_log_add' ) ) cbm_log_add( array( 'kind' => 'draft', 'subject' => $p['subject'], 'who' => cbm_log_people( $to ), 'detail' => 'from ChatGPT' ) );
		return array( 'saved_as_draft' => (int) $res['id'], 'people' => $n, 'open' => home_url( '/mail' ) . ' → Drafts', 'note' => 'Not sent. Open Chabad Mail → Drafts to check it and press Send.' );
	}

	$when = trim( (string) ( $in['send_at'] ?? '' ) );
	if ( '' !== $when ) {
		try {
			$has_tz = preg_match( '/(Z|[+-]\d\d:?\d\d)$/i', $when );
			$dt = $has_tz ? new DateTime( $when ) : new DateTime( $when, wp_timezone() ); // no offset given = the site's time zone
		} catch ( Exception $e ) { return new WP_Error( 'cbm', 'send_at was not understood. Use e.g. 2026-12-14T09:00 (local time).', array( 'status' => 400 ) ); }
		$p['send_at'] = gmdate( 'c', $dt->getTimestamp() );
	}
	$r->set_body_params( $p );
	$res = cbm_r_send( $r );
	if ( is_wp_error( $res ) ) {
		if ( function_exists( 'cbm_log_add' ) ) cbm_log_add( array( 'kind' => 'send', 'ok' => 0, 'subject' => $p['subject'], 'who' => cbm_log_people( $to ), 'detail' => cbm_email_of( $ok_from ) . ' (ChatGPT)', 'error' => $res->get_error_message() ) );
		return $res;
	}
	if ( ! empty( $res['scheduled'] ) ) {
		if ( function_exists( 'cbm_log_add' ) ) cbm_log_add( array( 'kind' => 'schedule', 'subject' => $p['subject'], 'who' => cbm_log_people( $to ), 'detail' => (string) $res['send_at'] ) );
		return array( 'scheduled' => (int) $res['scheduled'], 'send_at' => cbm_gpt_local( gmdate( 'Y-m-d H:i:s', strtotime( $res['send_at'] ) ) ), 'people' => $n, 'note' => 'It is in Chabad Mail → Scheduled (can be edited or cancelled there).' );
	}
	return array( 'email_id' => (int) $res['id'], 'sent' => (int) $res['sent'], 'failed' => (array) $res['failed'], 'skipped_unsubscribed' => array_values( (array) ( $res['skipped'] ?? array() ) ),
		'from' => cbm_email_of( $ok_from ), 'separate_copies' => ! empty( $res['separate'] ), 'tracking' => 'Opens and clicks are tracked. Ask for email ' . (int) $res['id'] . ' later to see who opened it.' );
}

function cbm_gpt_emails( WP_REST_Request $req ) {
	$r = new WP_REST_Request( 'GET', '/cbmail/v1/messages' );
	$r->set_query_params( array( 'box' => 'sent', 'q' => (string) $req['q'], 'older' => $req['q'] || $req['all'] ? 1 : '', 'page' => max( 1, (int) $req['page'] ) ) );
	$d = cbm_r_messages( $r );
	$out = array();
	foreach ( $d['items'] as $x ) {
		$out[] = array( 'email_id' => $x['id'], 'subject' => $x['subject'], 'sent' => cbm_gpt_local( substr( $x['date'], 0, -1 ) ), 'to' => $x['names'], 'people' => $x['n'],
			'opened' => $x['group'] ? 'shared email (one copy, per-person opens not known)' : $x['opened'] . ' of ' . $x['n'], 'clicks' => $x['clicks'], 'failed' => $x['failed'] );
	}
	return array( 'emails' => $out, 'more' => $d['more'], 'note' => '' === (string) $req['q'] && ! $req['all'] ? 'Last 7 days. Pass all=1 or q=<words> to look further back.' : '' );
}

function cbm_gpt_email( WP_REST_Request $req ) {
	global $wpdb;
	$t = cbm_t();
	$b = $wpdb->get_row( $wpdb->prepare( "SELECT id, subject, from_header, created_at, separate FROM {$t['b']} WHERE id = %d", (int) $req['id'] ), ARRAY_A );
	if ( ! $b ) return new WP_Error( 'cbm', 'No email with that id.', array( 'status' => 404 ) );
	$ms = $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, email, name, status, error, delivery, opens, clicks, first_open, last_open, last_click FROM {$t['m']} WHERE batch_id = %d ORDER BY id", $b['id'] ), ARRAY_A );
	$ids = array_map( 'intval', wp_list_pluck( $ms, 'id' ) );
	$links = array();
	if ( $ids ) foreach ( $wpdb->get_results( "SELECT msg_id, url FROM {$t['e']} WHERE type = 'click' AND auto = 0 AND msg_id IN (" . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) as $e ) {
		$u = function_exists( 'cbm_dest_of' ) && cbm_dest_of( $e['url'] ) ? cbm_dest_of( $e['url'] ) : ( function_exists( 'cbm_unsafe' ) ? cbm_unsafe( $e['url'] ) : $e['url'] );
		$links[ $e['msg_id'] ][ $u ] = 1;
	}
	$people = array();
	foreach ( $ms as $m ) {
		$people[] = array( 'name' => 'all' === $m['kind'] ? '(everyone — shared copy)' : $m['name'], 'email' => 'all' === $m['kind'] ? '' : $m['email'],
			'status' => 'failed' === $m['status'] ? 'not sent: ' . $m['error'] : ( $m['delivery'] ? $m['delivery'] : 'sent' ),
			'opened' => (int) $m['opens'] > 0, 'opens' => (int) $m['opens'], 'first_open' => cbm_gpt_local( $m['first_open'] ), 'last_open' => cbm_gpt_local( $m['last_open'] ),
			'clicks' => (int) $m['clicks'], 'last_click' => cbm_gpt_local( $m['last_click'] ), 'links_clicked' => array_keys( $links[ $m['id'] ] ?? array() ) );
	}
	return array( 'email_id' => (int) $b['id'], 'subject' => $b['subject'], 'from' => $b['from_header'], 'sent' => cbm_gpt_local( $b['created_at'] ), 'people' => $people,
		'view' => home_url( '/mail#m' . (int) $b['id'] ) );
}

/* ---------- MCP server ---------- */
add_action( 'plugins_loaded', function () {
	$p = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! $p || ! preg_match( '#^/m/a/([A-Za-z0-9_]{10,100})/?$#', $p, $m ) ) return;
	add_action( 'wp_loaded', function () use ( $m ) { cbm_mcp( $m[1] ); exit; }, 1 );
}, 0 );

function cbm_mcp_out( $code, $data = null ) {
	status_header( $code );
	nocache_headers();
	header( 'Cache-Control: no-store, private' );
	if ( null !== $data ) { header( 'Content-Type: application/json; charset=utf-8' ); echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }
	exit;
}

function cbm_mcp( $key ) {
	$hash = (string) get_option( 'cbm_gpt_key', '' );
	$ipk  = 'cbm_gptf_' . md5( function_exists( 'cbm_ip' ) ? cbm_ip() : (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	if ( '' === $hash ) cbm_mcp_out( 403, array( 'error' => 'off' ) );
	if ( (int) get_transient( $ipk ) >= 10 ) cbm_mcp_out( 429, array( 'error' => 'wait' ) );
	if ( ! hash_equals( $hash, hash( 'sha256', $key ) ) ) { set_transient( $ipk, (int) get_transient( $ipk ) + 1, 15 * MINUTE_IN_SECONDS ); cbm_mcp_out( 404, array( 'error' => 'not found' ) ); }
	$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	if ( 'POST' !== $method ) { header( 'Allow: POST' ); cbm_mcp_out( 405 ); } // no server-sent event stream
	wp_set_current_user( (int) cbm_gpt_uid() );
	$in = json_decode( (string) file_get_contents( 'php://input' ), true );
	if ( ! is_array( $in ) ) cbm_mcp_out( 400, array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32700, 'message' => 'Parse error' ) ) );
	$batch = isset( $in[0] );
	$out   = array();
	foreach ( $batch ? $in : array( $in ) as $msg ) { $r = cbm_mcp_one( (array) $msg ); if ( null !== $r ) $out[] = $r; }
	if ( ! $out ) cbm_mcp_out( 202 ); // only notifications
	cbm_mcp_out( 200, $batch ? $out : $out[0] );
}

function cbm_mcp_tools() {
	$person = array( 'type' => 'array', 'items' => array( 'type' => 'object', 'properties' => array( 'email' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ) ), 'required' => array( 'email' ) ) );
	$mail = array( 'type' => 'object', 'properties' => array(
		'to' => $person + array( 'description' => 'Recipients. Each gets a tracked copy.' ), 'cc' => $person, 'bcc' => $person,
		'group' => array( 'type' => 'string', 'description' => 'Name of a saved group (get_info / find_people). Its members get separate copies.' ),
		'from' => array( 'type' => 'string', 'description' => 'One of from_addresses from get_info. Empty = default.' ),
		'subject' => array( 'type' => 'string' ),
		'body' => array( 'type' => 'string', 'description' => 'Plain text (blank line = new paragraph, **bold**, [text](url)) or simple HTML. May use {first_name} and {unsubscribe}. No signature: it is added automatically.' ),
		'separate' => array( 'type' => 'boolean', 'description' => 'Default true: each person gets their own email with only their address. false = one shared email.' ),
		'signature' => array( 'type' => 'boolean', 'description' => 'Default true.' ),
	), 'required' => array( 'subject', 'body' ) );
	$send = $mail; $send['properties']['send_at'] = array( 'type' => 'string', 'description' => 'Optional: schedule instead of sending now, e.g. 2026-12-14T09:00 (local time). Not on Shabbat.' );
	$ro = array( 'readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false );
	return array(
		array( 'name' => 'get_info', 'title' => 'Chabad Mail settings', 'description' => 'From addresses, default From, saved groups, size limits and the current local time. Call once at the start.', 'inputSchema' => array( 'type' => 'object', 'properties' => (object) array() ), 'annotations' => $ro ),
		array( 'name' => 'find_people', 'title' => 'Find people', 'description' => 'Search the contacts (name or email) and saved groups. Use before emailing someone by name; never guess addresses.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'query' => array( 'type' => 'string' ) ), 'required' => array( 'query' ) ), 'annotations' => $ro ),
		array( 'name' => 'send_email', 'title' => 'Send tracked email', 'description' => 'Send a tracked email through Chabad Mail now (or schedule it with send_at). Opens/clicks are tracked and it is saved to the contact history. Show the user the full email and get their OK first.', 'inputSchema' => $send, 'annotations' => array( 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true ) ),
		array( 'name' => 'save_draft', 'title' => 'Save draft', 'description' => 'Save the email to Chabad Mail Drafts without sending, for the user to check and send.', 'inputSchema' => $mail, 'annotations' => array( 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false ) ),
		array( 'name' => 'list_emails', 'title' => 'Recent tracked emails', 'description' => 'Recent tracked emails with how many opened and clicked (last 7 days unless query or include_older).', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'query' => array( 'type' => 'string', 'description' => 'Search subject, text or recipient' ), 'include_older' => array( 'type' => 'boolean' ), 'page' => array( 'type' => 'integer' ) ) ), 'annotations' => $ro ),
		array( 'name' => 'get_email_tracking', 'title' => 'Who opened / clicked', 'description' => 'For one email (email_id from send_email or list_emails): each person, delivered or not, opened when, links clicked.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'email_id' => array( 'type' => 'integer' ) ), 'required' => array( 'email_id' ) ), 'annotations' => $ro ),
	);
}

function cbm_gpt_for() { $f = trim( (string) get_option( 'cbm_gpt_for', '' ) ); return '' !== $f ? $f : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ); }

function cbm_mcp_instructions() {
	return 'Chabad Mail sends tracked emails for ' . cbm_gpt_for() . '. Look people up with find_people; never guess addresses; if several match, ask. Before send_email, show From, To, Subject and the full text and wait for the user to say send. For several people greet with {first_name}. Rabbis are always "Rabbi + first name". Write warm, short and plain. No signature (added automatically). Never schedule on Shabbat. '
		. 'List or event emails get {unsubscribe} on its own last line; personal emails do not. After sending, give the email_id; use list_emails / get_email_tracking for who opened or clicked.';
}

function cbm_mcp_one( $msg ) {
	$id = $msg['id'] ?? null;
	$m  = (string) ( $msg['method'] ?? '' );
	if ( ! array_key_exists( 'id', $msg ) ) return null; // notification (e.g. notifications/initialized)
	$ok  = function ( $res ) use ( $id ) { return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $res ); };
	$err = function ( $c, $t ) use ( $id ) { return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $c, 'message' => $t ) ); };
	$pr  = (array) ( $msg['params'] ?? array() );
	switch ( $m ) {
		case 'initialize':
			$v = (string) ( $pr['protocolVersion'] ?? '' );
			return $ok( array( 'protocolVersion' => in_array( $v, array( '2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25' ), true ) ? $v : '2025-06-18',
				'capabilities' => array( 'tools' => array( 'listChanged' => false ) ), 'serverInfo' => array( 'name' => 'chabad-mail', 'title' => 'Chabad Mail', 'version' => CBM_VER ), 'instructions' => cbm_mcp_instructions() ) );
		case 'ping': return $ok( (object) array() );
		case 'tools/list': return $ok( array( 'tools' => cbm_mcp_tools() ) );
		case 'resources/list': return $ok( array( 'resources' => array() ) );
		case 'prompts/list': return $ok( array( 'prompts' => array() ) );
		case 'tools/call':
			$a = (array) ( $pr['arguments'] ?? array() );
			try { $res = cbm_mcp_call( (string) ( $pr['name'] ?? '' ), $a ); } catch ( Throwable $e ) { $res = new WP_Error( 'cbm', 'Chabad Mail error: ' . $e->getMessage() ); }
			if ( null === $res ) return $err( -32602, 'Unknown tool' );
			if ( is_wp_error( $res ) ) return $ok( array( 'content' => array( array( 'type' => 'text', 'text' => $res->get_error_message() ) ), 'isError' => true ) );
			if ( $res instanceof WP_REST_Response ) $res = $res->get_data();
			return $ok( array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) ), 'structuredContent' => (object) $res ) );
	}
	return $err( -32601, 'Method not found' );
}

function cbm_mcp_call( $name, $a ) {
	$q = function ( $params ) { $r = new WP_REST_Request( 'GET' ); $r->set_query_params( $params ); return $r; };
	$j = function ( $a ) { $r = new WP_REST_Request( 'POST' ); $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $a ) ); return $r; };
	switch ( $name ) {
		case 'get_info': return cbm_gpt_info();
		case 'find_people': return cbm_gpt_people( $q( array( 'q' => (string) ( $a['query'] ?? '' ) ) ) );
		case 'send_email': return cbm_gpt_send( $j( $a ), false );
		case 'save_draft': unset( $a['send_at'] ); return cbm_gpt_send( $j( $a ), true );
		case 'list_emails': return cbm_gpt_emails( $q( array( 'q' => (string) ( $a['query'] ?? '' ), 'all' => ! empty( $a['include_older'] ) ? 1 : '', 'page' => (int) ( $a['page'] ?? 1 ) ) ) );
		case 'get_email_tracking': return cbm_gpt_email( $q( array( 'id' => (int) ( $a['email_id'] ?? 0 ) ) ) );
	}
	return null;
}
