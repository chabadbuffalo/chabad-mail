<?php
/**
 * JSON SEND + CLIENT ERROR LOG.
 * From one Mac, Safari's normal send (multipart upload) failed before it reached the server, while small JSON requests
 * worked. When that happens the app now sends the same email again as JSON, with attachments as base64 (files_b64).
 * Here they are written to temporary files and handed to cbm_r_send() as if they had been uploaded the normal way.
 * POST /client-log: the app reports what the browser said when a send failed (sizes only, no message text)
 * → cb-mail-files/client-errors.log (outside the web root).
 * To undo: remove the require line in cb-mail.php (the JSON fallback in app.js then just fails like before).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_filter( 'rest_request_before_callbacks', function ( $resp, $handler, $req ) {
	if ( '/cbmail/v1/send' !== $req->get_route() || 'POST' !== $req->get_method() ) return $resp;
	$json = $req->get_json_params();
	if ( ! function_exists( 'cbm_can' ) || ! cbm_can() ) return $resp; // the permission check then refuses it
	$f = array( 'name' => array(), 'type' => array(), 'tmp_name' => array(), 'error' => array(), 'size' => array() );
	// attachments uploaded beforehand in small pieces (/upload-chunk)
	if ( ! empty( $json['uploaded'] ) && is_array( $json['uploaded'] ) ) {
		clearstatcache();
		$total = 0;
		foreach ( array_slice( $json['uploaded'], 0, 20 ) as $x ) {
			$up = (string) ( $x['up'] ?? '' );
			$fp = cbm_chunk_dir( $up ) . '/f';
			if ( ! preg_match( '/^[A-Za-z0-9]{16}$/', $up ) || ! is_file( $fp ) || filesize( $fp ) !== (int) ( $x['size'] ?? -1 ) ) return new WP_Error( 'cbm', 'An attachment did not finish uploading. Press Send again.', array( 'status' => 400 ) );
			$total += filesize( $fp );
			if ( $total > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
			$GLOBALS['cbm_json_tmp'][ $fp ] = 1;
			$f['name'][] = (string) ( $x['name'] ?? 'file' ); $f['type'][] = (string) ( $x['type'] ?? '' );
			$f['tmp_name'][] = $fp; $f['error'][] = UPLOAD_ERR_OK; $f['size'][] = filesize( $fp );
		}
		$req->set_file_params( array( 'files' => $f ) );
		return $resp;
	}
	if ( empty( $json['files_b64'] ) || ! is_array( $json['files_b64'] ) ) return $resp;
	$total = 0;
	foreach ( array_slice( $json['files_b64'], 0, 20 ) as $x ) {
		$bin = base64_decode( (string) ( $x['data'] ?? '' ), true );
		if ( false === $bin ) return new WP_Error( 'cbm', 'An attachment did not upload. Try again.', array( 'status' => 400 ) );
		$total += strlen( $bin );
		if ( $total > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'cbm' );
		file_put_contents( $tmp, $bin );
		$GLOBALS['cbm_json_tmp'][ $tmp ] = 1;
		$f['name'][] = (string) ( $x['name'] ?? 'file' ); $f['type'][] = (string) ( $x['type'] ?? '' );
		$f['tmp_name'][] = $tmp; $f['error'][] = UPLOAD_ERR_OK; $f['size'][] = strlen( $bin );
	}
	$req->set_file_params( array( 'files' => $f ) );
	$req->set_param( 'files_b64', null );
	return $resp;
}, 5, 3 );

// temporary files that were not used (an error before saving) are removed at the end
add_action( 'shutdown', function () { foreach ( array_keys( (array) ( $GLOBALS['cbm_json_tmp'] ?? array() ) ) as $t ) if ( is_file( $t ) ) @unlink( $t ); } );

/* ---------- upload in small pieces: a big single upload stalled from one Mac; small requests got through ---------- */
function cbm_chunk_dir( $up ) { return CBM_FILES . '/chunks/' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $up ); }
function cbm_r_upload_chunk( WP_REST_Request $req ) {
	$j    = (array) $req->get_json_params();
	$up   = (string) ( $j['up'] ?? '' );
	$off  = (int) ( $j['off'] ?? 0 );
	$size = (int) ( $j['size'] ?? 0 );
	if ( $size <= 0 || $size > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
	if ( '' === $up ) {
		if ( 0 !== $off ) return new WP_Error( 'cbm', 'Upload out of order.', array( 'status' => 400 ) );
		foreach ( (array) glob( CBM_FILES . '/chunks/*', GLOB_ONLYDIR ) as $old ) if ( filemtime( $old ) < time() - DAY_IN_SECONDS ) { array_map( 'unlink', (array) glob( $old . '/*' ) ); @rmdir( $old ); }
		$up = wp_generate_password( 16, false );
		wp_mkdir_p( cbm_chunk_dir( $up ) );
	}
	if ( ! preg_match( '/^[A-Za-z0-9]{16}$/', $up ) || ! is_dir( cbm_chunk_dir( $up ) ) ) return new WP_Error( 'cbm', 'Upload not found. Press Send again.', array( 'status' => 400 ) );
	$bin = base64_decode( (string) ( $j['data'] ?? '' ), true );
	if ( false === $bin || '' === $bin ) return new WP_Error( 'cbm', 'A piece of the attachment was damaged. Press Send again.', array( 'status' => 400 ) );
	$fp  = cbm_chunk_dir( $up ) . '/f';
	clearstatcache();
	$have = is_file( $fp ) ? filesize( $fp ) : 0;
	if ( $have === $off ) {
		if ( $off + strlen( $bin ) > $size ) return new WP_Error( 'cbm', 'Upload too long.', array( 'status' => 400 ) );
		file_put_contents( $fp, $bin, FILE_APPEND | LOCK_EX );
		$have += strlen( $bin );
	} elseif ( $have < $off + strlen( $bin ) ) {
		return new WP_Error( 'cbm', 'Upload out of order. Press Send again.', array( 'status' => 409 ) );
	} // else: a retry of a piece that already arrived
	return array( 'up' => $up, 'have' => $have, 'done' => $have === $size );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/upload-chunk', array( 'methods' => 'POST', 'permission_callback' => 'cbm_can', 'callback' => 'cbm_r_upload_chunk' ) );
	register_rest_route( 'cbmail/v1', '/client-log', array( 'methods' => 'POST', 'permission_callback' => 'cbm_can', 'callback' => function ( WP_REST_Request $req ) {
		$j    = (array) $req->get_json_params();
		$line = wp_json_encode( array(
			't' => gmdate( 'c' ), 'user' => get_current_user_id(), 'what' => substr( (string) ( $j['what'] ?? '' ), 0, 60 ), 'err' => substr( (string) ( $j['err'] ?? '' ), 0, 300 ),
			'sizes' => is_array( $j['sizes'] ?? null ) ? array_slice( $j['sizes'], 0, 30 ) : null, 'online' => ! empty( $j['online'] ), 'conn' => substr( (string) ( $j['conn'] ?? '' ), 0, 20 ),
			'ua' => substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 200 ), 'ip' => (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ),
		) );
		wp_mkdir_p( CBM_FILES );
		file_put_contents( CBM_FILES . '/client-errors.log', $line . "\n", FILE_APPEND | LOCK_EX );
		return array( 'ok' => true );
	} ) );
} );
