<?php
/**
 * Easy RSVP.
 *
 * - A link in a Chabad Mail email whose address has #rsvp (or ?rsvp / /rsvp) and points to one of our sites gets
 *   ?cbm=<that person's token> added when the person clicks it (in the /m/c/ redirect), or right away in a "Send test".
 * - A form on your site (prefill-forms.php for Gravity Forms) reads it and asks /m/p/<token>,
 *   fills in every empty field we know from CiviCRM, sets "How did you hear" to Email, and removes the token from the address bar.
 * - /m/p/<token> answers only for emails sent in the last CBM_PREFILL_DAYS days; it never creates or changes anything.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_PREFILL_DAYS', 30 );
function cbm_own_sites() { // links to these sites get the prefill token: this site, cbm_track_map domains, option cbm_own_sites (list)
	$h = array( preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) ) );
	$h = array_merge( $h, array_keys( (array) get_option( 'cbm_track_map', array() ) ), (array) get_option( 'cbm_own_sites', array() ) );
	return implode( '|', array_unique( array_filter( array_map( 'strtolower', $h ) ) ) );
}

/** Add ?cbm=<token> to a link to one of our sites (anything else is returned unchanged). */
function cbm_rsvp_url( $url, $token ) {
	$u = (string) $url;
	// every link to one of our sites carries it, not only #rsvp links — except files (pictures, PDFs…) and our own /m/
	// tracking/unsubscribe links
	$path = (string) parse_url( $u, PHP_URL_PATH );
	if ( preg_match( '/\.(jpe?g|png|gif|webp|svg|pdf|docx?|xlsx?|pptx?|zip|ics|mp[34]|mov)$/i', $path ) || preg_match( '#^/m/#', $path ) ) return $u;
	$host = strtolower( (string) parse_url( $u, PHP_URL_HOST ) );
	if ( ! preg_match( '/(^|\.)(' . str_replace( '.', '\.', cbm_own_sites() ) . ')$/', $host ) ) return $u;
	$hash = '';
	if ( false !== ( $p = strpos( $u, '#' ) ) ) { $hash = substr( $u, $p ); $u = substr( $u, 0, $p ); }
	$u = preg_replace( '/([?&])cbm=[^&]*&?/', '$1', $u );
	$u = rtrim( $u, '?&' );
	return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . 'cbm=' . $token . $hash;
}

/** For a "Send test": add the token to the RSVP links already in the HTML (no tracking redirect there). */
function cbm_rsvp_html( $html, $token ) {
	return preg_replace_callback( '/(\bhref\s*=\s*["\'])([^"\']+)(["\'])/i', function ( $m ) use ( $token ) {
		$url = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
		$new = cbm_rsvp_url( $url, $token );
		return $new === $url ? $m[0] : $m[1] . esc_url( $new ) . $m[3];
	}, (string) $html );
}

/** /m/p/<token> → JSON with what we know about the person. */
function cbm_prefill( $token ) {
	global $wpdb;
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: application/json; charset=utf-8' );
	$none = function () { echo '{"ok":false}'; exit; };
	$t    = cbm_t();
	$msg  = $wpdb->get_row( $wpdb->prepare( "SELECT contact_id, email, sent_at FROM {$t['m']} WHERE token = %s AND email <> ''", $token ) );
	if ( $msg ) {
		if ( strtotime( $msg->sent_at . ' UTC' ) < time() - CBM_PREFILL_DAYS * DAY_IN_SECONDS ) $none();
		$email = (string) $msg->email; $cid = (int) $msg->contact_id;
	} else {
		$test = get_transient( 'cbm_pt_' . $token ); // a "Send test" copy, filled in as its first person
		if ( ! is_array( $test ) || empty( $test['email'] ) ) $none();
		$email = (string) $test['email']; $cid = 0;
	}
	if ( ! function_exists( 'cbm_civi' ) || ! cbm_civi() ) { // 2.4.0: what Chabad Mail's own Contacts know
		$out = array( 'ok' => true, 'email' => $email );
		$b   = function_exists( 'cbm_book_get' ) ? cbm_book_get( $email ) : null;
		if ( $b ) $out += array_filter( array( 'first' => trim( strtok( (string) $b['first'], '&' ) ), 'last' => $b['last'], 'phone' => $b['phone'], 'address' => $b['street'], 'city' => $b['city'],
			'state' => $b['state'], 'zip' => $b['zip'], 'dob' => (string) $b['birth'] ), 'strlen' );
		echo wp_json_encode( $out ); exit;
	}
	$out = array( 'ok' => true, 'email' => $email );
	try {
		if ( ! $cid ) {
			$e   = \Civi\Api4\Email::get( false )->addSelect( 'contact_id' )->addWhere( 'email', '=', $email )->addWhere( 'contact_id.is_deleted', '=', false )->addOrderBy( 'is_primary', 'DESC' )->setLimit( 1 )->execute()->first();
			$cid = $e ? (int) $e['contact_id'] : 0;
		}
		if ( $cid ) {
			$c = \Civi\Api4\Contact::get( false )
				->addSelect( 'first_name', 'last_name', 'birth_date', 'phone_primary.phone', 'address_primary.street_address', 'address_primary.city', 'address_primary.state_province_id:abbr', 'address_primary.state_province_id:label', 'address_primary.postal_code' )
				->addWhere( 'id', '=', $cid )->addWhere( 'is_deleted', '=', false )->execute()->first();
			if ( $c ) {
				$d = function ( $v ) { return trim( html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ) ); };
				$first = $d( $c['first_name'] );
				if ( false !== strpos( $first, '&' ) ) $first = trim( strtok( $first, '&' ) ); // "Levi & Chana" → Levi
				$out += array_filter( array(
					'first' => $first, 'last' => $d( $c['last_name'] ), 'phone' => $d( $c['phone_primary.phone'] ),
					'address' => $d( $c['address_primary.street_address'] ), 'city' => $d( $c['address_primary.city'] ),
					'state' => $d( $c['address_primary.state_province_id:abbr'] ), 'state_name' => $d( $c['address_primary.state_province_id:label'] ), 'zip' => $d( $c['address_primary.postal_code'] ),
					'dob' => $c['birth_date'] ? substr( (string) $c['birth_date'], 0, 10 ) : '',
				), 'strlen' );
			}
		}
	} catch ( Throwable $e ) {}
	if ( empty( $out['first'] ) && function_exists( 'cbm_list_person' ) && ( $lp = cbm_list_person( $email ) ) && 'person' === ( $lp['kind'] ?? '' ) ) $out += array_filter( array( 'first' => (string) $lp['first'], 'last' => (string) $lp['last'] ), 'strlen' ); // kept list (not in CiviCRM)
	echo wp_json_encode( $out );
	exit;
}
