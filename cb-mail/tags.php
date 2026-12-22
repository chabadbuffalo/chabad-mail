<?php
/**
 * Save new people + tag a group.
 *
 * Compose has a "Save" row:
 *   save = civi  new addresses become CiviCRM contacts (source "CB Mail") — the default
 *          mail  new addresses are kept only in Chabad Mail (kept list "mail-contacts", lists.php)
 *          none  new addresses are not saved anywhere (the email is still sent and tracked)
 *   tag  = optional group name for EVERYONE on the email:
 *          - people in CiviCRM get the CiviCRM tag (created if missing)
 *          - Chabad Mail also keeps the whole list (option cbm_groups), so people who are not in CiviCRM are in it too
 * Typing the tag name in To/Cc/Bcc offers "Group: <name> (N people)", which adds everyone: CiviCRM contacts with that tag
 * (primary email, not deleted/deceased/do-not-email) plus the people Chabad Mail kept for that group.
 * Existing people in CiviCRM are never changed by "save"; the kept community-outreach list never goes to CiviCRM.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/group', array( 'methods' => 'GET', 'callback' => 'cbm_r_group', 'permission_callback' => 'cbm_can' ) );
} );

function cbm_save_mode( $v ) { return in_array( (string) $v, array( 'civi', 'mail', 'none' ), true ) ? (string) $v : 'civi'; }

function cbm_groups() { $g = get_option( 'cbm_groups', array() ); return is_array( $g ) ? $g : array(); }
function cbm_group_key( $label ) { return strtolower( trim( preg_replace( '/\s+/', ' ', (string) $label ) ) ); }

/** CiviCRM contact tag id for a name (created when $create). */
function cbm_civi_tag_id( $label, $create ) {
	if ( ! cbm_civi() ) return 0;
	try {
		$t = \Civi\Api4\Tag::get( false )->addSelect( 'id' )->addWhere( 'name', '=', $label )->setLimit( 1 )->execute()->first();
		if ( $t ) return (int) $t['id'];
		if ( ! $create ) return 0;
		$t = \Civi\Api4\Tag::create( false )->setValues( array( 'name' => $label, 'label' => $label, 'used_for' => array( 'civicrm_contact' ), 'description' => 'Made in Chabad Mail' ) )->execute()->first();
		return (int) $t['id'];
	} catch ( Throwable $e ) { return 0; }
}

/** Tag everyone on an email: CiviCRM tag for contacts, and the full list in Chabad Mail. $to = [ [email, name, cid], ... ] */
function cbm_tag_apply( $label, $to ) {
	$label = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $label ) ) );
	if ( '' === $label ) return;
	$label = mb_substr( $label, 0, 60 );
	$cids  = array_values( array_unique( array_filter( array_map( function ( $r ) { return (int) ( $r['cid'] ?? 0 ); }, $to ) ) ) );
	if ( $cids && ( $tid = cbm_civi_tag_id( $label, true ) ) ) {
		try {
			$have = \Civi\Api4\EntityTag::get( false )->addSelect( 'entity_id' )->addWhere( 'tag_id', '=', $tid )->addWhere( 'entity_table', '=', 'civicrm_contact' )->addWhere( 'entity_id', 'IN', $cids )->execute()->column( 'entity_id' );
			$add  = array_diff( $cids, array_map( 'intval', $have ) );
			if ( $add ) \Civi\Api4\EntityTag::save( false )->setRecords( array_map( function ( $c ) use ( $tid ) { return array( 'entity_table' => 'civicrm_contact', 'entity_id' => $c, 'tag_id' => $tid ); }, array_values( $add ) ) )->execute();
		} catch ( Throwable $e ) {}
	}
	$g = cbm_groups();
	$k = cbm_group_key( $label );
	if ( empty( $g[ $k ] ) ) $g[ $k ] = array( 'label' => $label, 'created' => current_time( 'mysql' ), 'people' => array() );
	foreach ( $to as $r ) {
		$e = strtolower( trim( (string) ( $r['email'] ?? '' ) ) );
		if ( ! is_email( $e ) ) continue;
		$n = trim( (string) ( $r['name'] ?? '' ) );
		if ( ! isset( $g[ $k ]['people'][ $e ] ) || ( '' !== $n && '' === $g[ $k ]['people'][ $e ] ) ) $g[ $k ]['people'][ $e ] = $n;
	}
	$g[ $k ]['updated'] = current_time( 'mysql' );
	update_option( 'cbm_groups', $g, false );
}

/** Group names for the Tag box: Chabad Mail groups + CiviCRM contact tags. */
function cbm_tag_names() {
	$out = array();
	foreach ( cbm_groups() as $g ) $out[ cbm_group_key( $g['label'] ) ] = $g['label'];
	if ( cbm_civi() ) {
		try {
			foreach ( \Civi\Api4\Tag::get( false )->addSelect( 'name' )->addWhere( 'is_tagset', '=', false )->addWhere( 'used_for', 'CONTAINS', 'civicrm_contact' )->setLimit( 200 )->execute() as $t ) {
				$k = cbm_group_key( $t['name'] ); if ( ! isset( $out[ $k ] ) ) $out[ $k ] = (string) $t['name'];
			}
		} catch ( Throwable $e ) {}
	}
	natcasesort( $out );
	return array_values( $out );
}

/** Everyone in a group: CiviCRM contacts with the tag + people Chabad Mail kept for it. */
function cbm_group_people( $label ) {
	$out = array();
	$tid = cbm_civi_tag_id( $label, false );
	if ( $tid ) {
		try {
			$ids = \Civi\Api4\EntityTag::get( false )->addSelect( 'entity_id' )->addWhere( 'tag_id', '=', $tid )->addWhere( 'entity_table', '=', 'civicrm_contact' )->setLimit( 2000 )->execute()->column( 'entity_id' );
			if ( $ids ) {
				$rows = \Civi\Api4\Email::get( false )
					->addSelect( 'email', 'on_hold', 'contact_id', 'contact_id.display_name' )
					->addWhere( 'contact_id', 'IN', array_map( 'intval', $ids ) )->addWhere( 'is_primary', '=', true )
					->addWhere( 'contact_id.is_deleted', '=', false )->addWhere( 'contact_id.is_deceased', '=', false )->addWhere( 'contact_id.do_not_email', '=', false )
					->execute();
				foreach ( $rows as $x ) {
					$e = strtolower( $x['email'] );
					if ( is_email( $e ) && ! isset( $out[ $e ] ) ) $out[ $e ] = array( 'email' => $x['email'], 'name' => html_entity_decode( (string) $x['contact_id.display_name'], ENT_QUOTES, 'UTF-8' ), 'on_hold' => (bool) $x['on_hold'], 'known' => true );
				}
			}
		} catch ( Throwable $e ) {}
	}
	$g = cbm_groups()[ cbm_group_key( $label ) ] ?? null;
	if ( $g ) foreach ( (array) $g['people'] as $e => $n ) if ( ! isset( $out[ $e ] ) ) $out[ $e ] = array( 'email' => $e, 'name' => (string) $n );
	return array_values( $out );
}

/** Autocomplete: groups whose name matches what was typed. */
function cbm_group_matches( $q ) {
	$q = cbm_group_key( $q );
	if ( mb_strlen( $q ) < 2 ) return array();
	$out = array();
	foreach ( cbm_tag_names() as $label ) {
		if ( false === mb_strpos( cbm_group_key( $label ), $q ) ) continue;
		$n = count( cbm_group_people( $label ) );
		if ( $n ) $out[] = array( 'group' => $label, 'n' => $n );
		if ( count( $out ) >= 4 ) break;
	}
	return $out;
}

function cbm_r_group( WP_REST_Request $req ) {
	$label = trim( (string) $req['name'] );
	if ( '' === $label ) return array();
	return cbm_group_people( $label );
}
