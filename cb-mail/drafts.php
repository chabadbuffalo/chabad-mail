<?php
/**
 * Drafts for CB Mail.
 * The compose window autosaves to the server (POST /drafts, multipart: new files are uploaded once, kept ones by id).
 * Drafts folder lists them; opening one restores everything incl. attachments. Sending or scheduling with draft_id
 * deletes the draft (its files stay, the sent/scheduled message uses them); "Discard" deletes draft + files.
 * Drafts are shared by everyone who can open Chabad Mail (small team).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_draft_table() { global $wpdb; return $wpdb->prefix . 'cbm_draft'; }
function cbm_draft_install() {
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_draft_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  payload longtext NOT NULL,
  atts longtext NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY updated_at (updated_at)
) " . $wpdb->get_charset_collate() . ';' );
}
function cbm_draft_count() { global $wpdb; return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_draft_table() ); }
function cbm_draft_row( $id ) { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbm_draft_table() . ' WHERE id=%d', $id ), ARRAY_A ); }
function cbm_att_public( $a ) { return array( 'id' => $a['id'], 'name' => $a['name'], 'size' => (int) $a['size'], 'srv' => true ); }

/** The draft's saved attachments that the person kept (by id) — paths always come from the database, never the request. */
function cbm_draft_atts( $draft_id, $keep_ids ) {
	$row = cbm_draft_row( (int) $draft_id );
	if ( ! $row ) return array();
	$keep = array_map( 'strval', (array) $keep_ids );
	return array_values( array_filter( (array) json_decode( $row['atts'], true ), function ( $a ) use ( $keep ) {
		return in_array( (string) $a['id'], $keep, true ) && is_file( $a['path'] ) && 0 === strpos( realpath( $a['path'] ), realpath( CBM_FILES ) );
	} ) );
}
function cbm_draft_delete( $id, $with_files ) {
	global $wpdb;
	$row = cbm_draft_row( (int) $id );
	if ( ! $row ) return;
	if ( $with_files ) {
		foreach ( (array) json_decode( $row['atts'], true ) as $a ) {
			if ( ! empty( $a['path'] ) && is_file( $a['path'] ) && 0 === strpos( realpath( $a['path'] ), realpath( CBM_FILES ) . '/drafts/' ) ) @unlink( $a['path'] );
		}
		@rmdir( CBM_FILES . '/drafts/' . (int) $id );
	}
	$wpdb->delete( cbm_draft_table(), array( 'id' => (int) $id ) );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/drafts', array(
		array( 'methods' => 'GET', 'callback' => 'cbm_draft_r_list', 'permission_callback' => 'cbm_can' ),
		array( 'methods' => 'POST', 'callback' => 'cbm_draft_r_save', 'permission_callback' => 'cbm_can' ),
	) );
	register_rest_route( 'cbmail/v1', '/drafts/(?P<id>\d+)', array(
		array( 'methods' => 'GET', 'callback' => 'cbm_draft_r_get', 'permission_callback' => 'cbm_can' ),
		array( 'methods' => 'POST', 'callback' => 'cbm_draft_r_delete', 'permission_callback' => 'cbm_can' ),
	) );
} );

function cbm_draft_r_list() {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . cbm_draft_table() . ' ORDER BY updated_at DESC LIMIT 200', ARRAY_A ) as $r ) {
		$p = (array) json_decode( $r['payload'], true );
		$people = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $k ) foreach ( (array) json_decode( (string) ( $p[ $k ] ?? '' ), true ) as $x ) $people[] = ! empty( $x['name'] ) ? $x['name'] : ( $x['email'] ?? '' );
		$out[] = array( 'id' => (int) $r['id'], 'subject' => (string) ( $p['subject'] ?? '' ), 'people' => $people, 'updated' => $r['updated_at'] . 'Z',
			'snippet' => mb_substr( trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) ( $p['html'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) ) ), 0, 140 ),
			'attach' => count( (array) json_decode( $r['atts'], true ) ) );
	}
	return array( 'items' => $out, 'count' => count( $out ) );
}

function cbm_draft_r_get( WP_REST_Request $req ) {
	$row = cbm_draft_row( (int) $req['id'] );
	if ( ! $row ) return new WP_Error( 'cbm', 'That draft is gone (it may have been sent or discarded).', array( 'status' => 404 ) );
	$p = (array) json_decode( $row['payload'], true );
	$dec = function ( $k ) use ( $p ) { return (array) json_decode( (string) ( $p[ $k ] ?? '' ), true ); };
	return array( 'id' => (int) $row['id'], 'from' => (string) ( $p['from'] ?? '' ), 'to' => $dec( 'to' ), 'cc' => $dec( 'cc' ), 'bcc' => $dec( 'bcc' ),
		'subject' => (string) ( $p['subject'] ?? '' ), 'html' => (string) ( $p['html'] ?? '' ), 'separate' => ! empty( $p['separate'] ), 'save' => (string) ( $p['save'] ?? '' ), 'tag' => (string) ( $p['tag'] ?? '' ),
		'reply' => ( $p['reply'] ?? '' ) ? json_decode( (string) $p['reply'], true ) : null,
		'atts' => array_map( 'cbm_att_public', (array) json_decode( $row['atts'], true ) ), 'updated' => $row['updated_at'] . 'Z', 'ver' => cbm_draft_ver( $row ) );
}

/** Version of a saved draft (changes with every save, even two in the same second). */
function cbm_draft_ver( $row ) { return substr( md5( $row['updated_at'] . '|' . $row['payload'] . '|' . $row['atts'] ), 0, 16 ); }

function cbm_draft_r_save( WP_REST_Request $req ) {
	global $wpdb;
	$T   = cbm_draft_table();
	$id  = (int) $req['id'];
	$row = $id ? cbm_draft_row( $id ) : null;
	$now = current_time( 'mysql', true );
	// an editor that opened an older copy must not overwrite a newer save (another window, another person, or Claude) (a page loaded
	// before this check sends no version at all: refused too, a reload fixes it; server-side scripts pass cbm_internal)
	if ( $row && empty( $req['cbm_internal'] ) && cbm_draft_ver( $row ) !== (string) $req['base'] )
		return new WP_Error( 'cbm_conflict', 'This draft was changed somewhere else, so this copy was not saved. Close it and open it again from Drafts to get the latest version.', array( 'status' => 409 ) );
	$payload = array();
	foreach ( array( 'from', 'to', 'cc', 'bcc', 'subject', 'reply' ) as $k ) $payload[ $k ] = sanitize_textarea_field( (string) $req[ $k ] );
	$payload['from'] = substr( trim( preg_replace( '/[\x00-\x1f\x7f]+/', ' ', (string) $req['from'] ) ), 0, 300 ); // keep "Name <email>" (sanitize_textarea_field strips <email> as a tag); checked against the From list when sending
	foreach ( array( 'to', 'cc', 'bcc', 'reply' ) as $k ) $payload[ $k ] = (string) $req[ $k ]; // JSON, validated when sending
	$payload['html']     = cbm_kses( (string) $req['html'] ); // keeps data: pictures (quoted logos)
	$payload['separate'] = ! empty( $req['separate'] ) ? '1' : '';
	$payload['save'] = function_exists( 'cbm_save_mode' ) ? cbm_save_mode( $req['save'] ) : 'civi';
	$payload['tag']  = sanitize_text_field( (string) $req['tag'] );
	if ( ! $row ) {
		$wpdb->insert( $T, array( 'user_id' => get_current_user_id(), 'payload' => wp_json_encode( $payload ), 'atts' => '[]', 'created_at' => $now, 'updated_at' => $now ) );
		$id  = (int) $wpdb->insert_id;
		$row = cbm_draft_row( $id );
	}
	// attachments: keep the ones still listed, add new uploads
	$keep  = array_map( 'strval', (array) json_decode( (string) $req['keep_atts'], true ) );
	$atts  = array(); $drop = array();
	foreach ( (array) json_decode( $row['atts'], true ) as $a ) { if ( in_array( (string) $a['id'], $keep, true ) ) $atts[] = $a; else $drop[] = $a; }
	$total = array_sum( array_column( $atts, 'size' ) );
	$files = $req->get_file_params();
	if ( ! empty( $files['files']['name'] ) ) {
		$dir = CBM_FILES . '/drafts/' . $id;
		wp_mkdir_p( $dir );
		foreach ( (array) $files['files']['name'] as $k => $name ) {
			if ( UPLOAD_ERR_OK !== $files['files']['error'][ $k ] ) continue;
			$total += (int) $files['files']['size'][ $k ];
			if ( $total > CBM_MAX_BYTES ) return new WP_Error( 'cbm', 'Attachments can be up to 20 MB in total.', array( 'status' => 400 ) );
			$aid   = wp_generate_password( 10, false );
			$clean = sanitize_file_name( $name );
			$path  = $dir . '/' . $aid . '-' . $clean;
			if ( ! move_uploaded_file( $files['files']['tmp_name'][ $k ], $path ) ) continue;
			$type   = wp_check_filetype( $clean );
			$atts[] = array( 'id' => $aid, 'path' => $path, 'name' => $clean, 'size' => (int) $files['files']['size'][ $k ], 'mime' => $type['type'] ? $type['type'] : 'application/octet-stream' );
		}
	}
	foreach ( $drop as $a ) if ( ! empty( $a['path'] ) && 0 === strpos( (string) realpath( $a['path'] ), realpath( CBM_FILES ) . '/drafts/' ) ) @unlink( $a['path'] );
	$wpdb->update( $T, array( 'payload' => wp_json_encode( $payload ), 'atts' => wp_json_encode( $atts ), 'updated_at' => $now ), array( 'id' => $id ) );
	return array( 'id' => $id, 'atts' => array_map( 'cbm_att_public', $atts ), 'saved' => $now . 'Z', 'ver' => cbm_draft_ver( cbm_draft_row( $id ) ), 'count' => cbm_draft_count() );
}

function cbm_draft_r_delete( WP_REST_Request $req ) {
	cbm_draft_delete( (int) $req['id'], true );
	return array( 'ok' => true, 'count' => cbm_draft_count() );
}
