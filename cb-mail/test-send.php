<?php
/**
 * "Send test".
 * Sends ONE copy of what's in the compose window to the From address itself, filled in as the first person
 * on the To line (so "Hi {first_name}," shows a real name). Nothing is recorded: no batch, no tracking links,
 * no open pixel, no CiviCRM contact or activity, recipients untouched. Subject starts with "[Test] ".
 * The {unsubscribe} link points to a harmless test page.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_TEST_TOKEN', 'cbmtestcbmtestcbmtes' ); // 20 chars, like a real token; /m/u/ shows "this is a test"

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/test', array( 'methods' => 'POST', 'callback' => 'cbm_r_test', 'permission_callback' => 'cbm_can' ) );
} );

/** Who the test is "addressed as": CiviCRM's name for the first recipient, without creating anyone. */
function cbm_test_person( $email, $typed ) {
	if ( function_exists( 'cbm_list_person' ) && ( $lp = cbm_list_person( $email ) ) && ( empty( $lp['soft'] ) || cbm_civi() ) ) return array( 'first' => (string) $lp['first'], 'last' => (string) $lp['last'], 'title' => '', 'name' => (string) $lp['name'], 'email' => strtolower( $email ) );
	$p = array( 'first' => '', 'last' => '', 'title' => '', 'name' => trim( (string) $typed ) );
	if ( ! cbm_civi() && ( $b = cbm_book_get( $email ) ) ) return array( 'first' => $b['first'], 'last' => $b['last'], 'title' => $b['title'], 'name' => '' !== $p['name'] ? $p['name'] : cbm_book_name( $b ) ); // 2.4.0: Contacts
	if ( cbm_civi() ) try {
		$rows = \Civi\Api4\Email::get( false )->addSelect( 'contact_id.first_name', 'contact_id.last_name', 'contact_id.job_title' )
			->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )->addOrderBy( 'is_primary', 'DESC' )->setLimit( 10 )->execute()->getArrayCopy();
		$d    = function ( $v ) { return html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ); };
		$want = strtolower( trim( preg_replace( '/^(rabbi|rebbetzin|dr\.?|mr\.?|mrs\.?|ms\.?)\s+/i', '', $p['name'] ) ) );
		$pick = $rows ? $rows[0] : null;
		if ( '' !== $want ) foreach ( $rows as $x ) if ( strtolower( trim( $d( $x['contact_id.first_name'] ) . ' ' . $d( $x['contact_id.last_name'] ) ) ) === $want ) { $pick = $x; break; }
		if ( $pick ) return array( 'first' => $d( $pick['contact_id.first_name'] ), 'last' => $d( $pick['contact_id.last_name'] ), 'title' => $d( $pick['contact_id.job_title'] ), 'name' => '' !== $p['name'] ? $p['name'] : trim( $d( $pick['contact_id.first_name'] ) . ' ' . $d( $pick['contact_id.last_name'] ) ) );
	} catch ( Throwable $e ) {}
	$title = preg_match( '/^(rabbi|rebbetzin)\s+/i', $p['name'], $tm ) ? ucfirst( strtolower( $tm[1] ) ) : '';
	$parts = preg_split( '/\s+/', trim( $title ? substr( $p['name'], strlen( $tm[0] ) ) : $p['name'] ), 2 );
	return array( 'first' => (string) ( $parts[0] ?? '' ), 'last' => (string) ( $parts[1] ?? '' ), 'title' => $title, 'name' => $p['name'] );
}

function cbm_r_test( WP_REST_Request $req ) {
	$from = (string) $req['from'];
	foreach ( cbm_from_list() as $f ) if ( cbm_email_of( $f ) === cbm_email_of( $from ) ) { $ok_from = $f; break; }
	if ( empty( $ok_from ) ) return new WP_Error( 'cbm', 'Choose a From address.', array( 'status' => 400 ) );
	$from       = $ok_from;
	$from_email = cbm_email_of( $from );
	$subject    = trim( sanitize_text_field( (string) $req['subject'] ) );
	$html       = trim( cbm_kses( (string) $req['html'] ) );
	if ( '' === wp_strip_all_tags( $html ) && '' === $subject ) return new WP_Error( 'cbm', 'The message is empty.', array( 'status' => 400 ) );

	// filled in as the first person on the To line (then Cc, Bcc); nobody → "friend"
	$who = array( 'first' => '', 'last' => '', 'title' => '', 'name' => '' );
	foreach ( array( 'to', 'cc', 'bcc' ) as $k ) {
		foreach ( (array) json_decode( (string) $req[ $k ], true ) as $r ) {
			$e = sanitize_email( $r['email'] ?? '' );
			if ( $e && is_email( $e ) ) { $who = cbm_test_person( $e, sanitize_text_field( $r['name'] ?? '' ) ); $who['email'] = $e; break 2; }
		}
	}

	// attachments: the draft's saved ones + any just added (kept only for this send, then deleted)
	$atts = array(); $tmp = array(); $total = 0;
	if ( (int) $req['draft_id'] && function_exists( 'cbm_draft_atts' ) ) {
		$atts  = cbm_draft_atts( (int) $req['draft_id'], (array) json_decode( (string) $req['keep_atts'], true ) );
		$total = array_sum( array_column( $atts, 'size' ) );
	}
	$files = $req->get_file_params();
	if ( ! empty( $files['files']['name'] ) ) {
		$dir = CBM_FILES . '/tests/' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		foreach ( (array) $files['files']['name'] as $k => $name ) {
			if ( UPLOAD_ERR_OK !== $files['files']['error'][ $k ] ) continue;
			$total += (int) $files['files']['size'][ $k ];
			if ( $total > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
			$clean = sanitize_file_name( $name );
			$path  = $dir . '/' . $clean;
			if ( ! move_uploaded_file( $files['files']['tmp_name'][ $k ], $path ) ) continue;
			$type   = wp_check_filetype( $clean );
			$atts[] = array( 'path' => $path, 'name' => $clean, 'size' => (int) $files['files']['size'][ $k ], 'mime' => $type['type'] ? $type['type'] : 'application/octet-stream' );
			$tmp[]  = $path;
		}
	}
	$mail_atts = array_map( function ( $a ) { return array( 'fullPath' => $a['path'], 'mime_type' => $a['mime'], 'cleanName' => $a['name'] ); }, $atts );

	$base = cbm_track_base( $from );
	list( $html ) = cbm_wrap_links( $html, $base ); // same clean-up as a real send (pictures hosted), but links stay as they are: no tracking
	$body = cbm_unsub_apply( cbm_fill( $html, $who, true ), $base, CBM_TEST_TOKEN );
	if ( function_exists( 'cbm_rsvp_html' ) && ! empty( $who['email'] ) ) { // RSVP links in the test fill the form in as the first person, for 7 days
		$pt = wp_generate_password( 20, false );
		set_transient( 'cbm_pt_' . $pt, array( 'email' => $who['email'] ), 7 * DAY_IN_SECONDS );
		$body = cbm_rsvp_html( $body, $pt );
	}
	$doc  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0">'
		. '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222222">' . $body . '</div></body></html>';
	$params = array(
		'from' => $from, 'subject' => '[Test] ' . cbm_fill( $subject, $who, false ), 'html' => $doc, 'text' => cbm_text( $body ), 'attachments' => $mail_atts,
		'toName' => '', 'toEmail' => '<' . $from_email . '>', 'cbm_extra' => array(),
	);
	if ( cbm_unsub_has( $html ) ) cbm_unsub_headers( $params, $base, CBM_TEST_TOKEN );

	$err = null;
	if ( function_exists( 'cbm_g_has' ) && cbm_g_has( $from_email ) ) {
		$res = cbm_g_send( $from_email, $params, '' );
		$ok  = ! is_wp_error( $res );
		if ( ! $ok ) $err = $res->get_error_message();
	} else {
		$ok = cbm_mail_one( $from_email, '<' . $from_email . '>', '', $params, $err );
	}
	foreach ( $tmp as $p ) @unlink( $p );
	if ( $tmp ) @rmdir( dirname( $tmp[0] ) );
	if ( ! $ok ) return new WP_Error( 'cbm', 'The test was not sent: ' . ( $err ? $err : 'the mail server did not accept it.' ), array( 'status' => 502 ) );
	return array( 'ok' => true, 'to' => $from_email, 'as' => '' !== $who['name'] ? $who['name'] : ( $who['email'] ?? '' ) );
}
