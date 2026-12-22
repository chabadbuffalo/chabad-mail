<?php
/**
 * Kept lists
 * Recipient groups that live only in Chabad Mail (option cbm_lists), NOT in CiviCRM. A list with 'nocivi' => true means:
 * sending to one of its addresses never looks up, creates or logs anything in CiviCRM (no contact, no Email activity).
 * Opens/clicks/unsubscribes are still tracked in Chabad Mail's own tables.
 *   cbm_lists = [ key => [ 'label' =>, 'nocivi' => true, 'created' =>, 'people' => [ email => [ name, first, last, org, kind person|org, label ] ] ] ]
 * Organizations (kind org) get "Hello," instead of "Hi {first_name}," (no invented names).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_lists() { $l = get_option( 'cbm_lists', array() ); return is_array( $l ) ? $l : array(); }

/** The kept-list entry for an address on a no-CiviCRM list, or null. */
function cbm_list_person( $email, $reset = false ) {
	static $idx = null;
	if ( $reset ) $idx = null;
	if ( null === $idx ) {
		$idx = array();
		foreach ( cbm_lists() as $key => $l ) {
			if ( empty( $l['nocivi'] ) ) continue;
			foreach ( (array) ( $l['people'] ?? array() ) as $e => $p ) {
				$e = strtolower( trim( $e ) );
				if ( ! isset( $idx[ $e ] ) || empty( $l['soft'] ) ) $idx[ $e ] = $p + array( 'list' => $key, 'soft' => ! empty( $l['soft'] ) ); // a real kept list beats mail-contacts
			}
		}
	}
	$e = strtolower( trim( (string) $email ) );
	return $e && isset( $idx[ $e ] ) ? $idx[ $e ] : null;
}

/** Same shape as cbm_contact_for(): [contact_id 0, first, display, last, title]. */
function cbm_list_contact( $p, $email ) {
	return array( 0, (string) ( $p['first'] ?? '' ), '' !== (string) ( $p['name'] ?? '' ) ? $p['name'] : ( '' !== (string) ( $p['org'] ?? '' ) ? $p['org'] : $email ), (string) ( $p['last'] ?? '' ), (string) ( $p['title'] ?? '' ) );
}

/**
 * New people emailed from Chabad Mail.
 * Kept in the list "mail-contacts" (nocivi + soft): never created in CiviCRM. "soft" means that if someone later adds a
 * CiviCRM contact with the same address, that contact wins (and gets the Email activity).
 */
function cbm_list_remember( $email, $first, $last, $title = '' ) {
	$email = strtolower( trim( (string) $email ) );
	$first = trim( (string) $first ); $last = trim( (string) $last ); $title = trim( (string) $title );
	if ( ! is_email( $email ) ) return;
	if ( function_exists( 'cbm_crm_own' ) && cbm_crm_own() ) { cbm_book_save( $email, array( 'first' => $first, 'last' => $last, 'title' => $title, 'source' => 'Emailed from Chabad Mail' ), true ); return; } // 2.4.0: Contacts
	$lists = cbm_lists();
	foreach ( $lists as $k => $l ) if ( 'mail-contacts' !== $k && ! empty( $l['nocivi'] ) && isset( $l['people'][ $email ] ) ) return; // already on another kept list
	if ( empty( $lists['mail-contacts'] ) ) $lists['mail-contacts'] = array( 'label' => 'People added in Chabad Mail (not in CiviCRM)', 'nocivi' => true, 'soft' => true, 'created' => current_time( 'mysql' ), 'people' => array() );
	$name = trim( $first . ' ' . $last );
	if ( '' === $name && isset( $lists['mail-contacts']['people'][ $email ] ) ) return; // already kept, nothing new to add
	$lists['mail-contacts']['people'][ $email ] = array( 'name' => $name, 'first' => $first, 'last' => $last, 'title' => $title, 'org' => '', 'kind' => 'person', 'label' => trim( ( $title ? $title . ' ' : '' ) . $name ), 'added' => current_time( 'mysql' ) );
	update_option( 'cbm_lists', $lists, false );
	cbm_list_person( "", true );
}

/** An organization on a kept list: "Hi {first_name}," → "Hello,". */
function cbm_list_greeting( $s, $r ) {
	if ( empty( $r['email'] ) ) return $s;
	$p = cbm_list_person( $r['email'] );
	if ( ! $p || 'org' !== ( $p['kind'] ?? '' ) ) return $s;
	return preg_replace( '/\b(Hi|Hey|Hello|Dear)\s+\{(first_name|full_name)\}/', 'Hello', (string) $s );
}
