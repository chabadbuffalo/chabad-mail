<?php
/**
 * Settings: default From address, send separately, undo time, start folder, look, quiet hours…
 * Saved on the server (per WordPress user; one shared copy for the /mail password sign-in), so phone and computer match.
 *   from        default From address for NEW messages ('' = the address used last). Replies keep the account the mail came to.
 *   sep         "Send separately" ticked by default
 *   save        new people: civi | mail | none
 *   undo        seconds to Undo a send (0 = send right away)
 *   sig_reply   put the signature on replies and forwards
 *   fallback    word used for {first_name} when the name is unknown ("Hi friend,")
 *   start       folder Chabad Mail opens on: smart | inbox | sent | opened | reports | activity
 *   unread      Inbox shows unread only by default
 *   confirm     ask "Send to N people?" before sending to more than this many (0 = never)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cbmail/v1', '/settings', array( 'methods' => 'POST', 'callback' => 'cbm_r_settings', 'permission_callback' => 'cbm_can' ) );
} );

function cbm_settings_defaults() {
	return array( 'from' => '', 'sep' => 1, 'save' => 'civi', 'undo' => 6, 'sig_reply' => 1, 'fallback' => 'friend', 'start' => 'smart', 'unread' => 1, 'confirm' => 20,
		'later_am' => '08:00', 'later_pm' => '13:00', 'theme' => 'auto', 'size' => 100, 'reply' => 'reply' );
}
function cbm_settings() {
	$s = cbm_pref( 'cbm_settings' );
	$s = array_merge( cbm_settings_defaults(), is_array( $s ) ? $s : array() );
	if ( function_exists( 'cbm_quiet' ) ) foreach ( cbm_quiet() as $k => $v ) $s[ 'quiet_' . $k ] = $v; // notification quiet hours (whole app)
	return $s;
}
function cbm_fallback_name() {
	$f = trim( (string) cbm_settings()['fallback'] );
	return '' !== $f ? $f : 'friend';
}
/** The From a new message starts with: the chosen default, else the last one used. */
function cbm_default_from() {
	$s = cbm_settings();
	return '' !== $s['from'] ? $s['from'] : (string) cbm_pref( 'cbm_from' );
}

function cbm_r_settings( WP_REST_Request $req ) {
	$in  = (array) $req->get_json_params();
	$def = cbm_settings_defaults();
	$s   = array_intersect_key( cbm_settings(), $def );
	if ( isset( $in['from'] ) ) {
		$e = cbm_email_of( $in['from'] );
		$s['from'] = '';
		if ( '' !== $e ) foreach ( cbm_from_list() as $f ) if ( cbm_email_of( $f ) === $e ) { $s['from'] = $e; break; } // only an address we can send from
	}
	foreach ( array( 'sep', 'sig_reply', 'unread' ) as $k ) if ( isset( $in[ $k ] ) ) $s[ $k ] = $in[ $k ] ? 1 : 0;
	if ( isset( $in['save'] ) ) $s['save'] = function_exists( 'cbm_save_mode' ) ? cbm_save_mode( $in['save'] ) : 'civi';
	if ( isset( $in['undo'] ) ) $s['undo'] = max( 0, min( 30, (int) $in['undo'] ) );
	if ( isset( $in['confirm'] ) ) $s['confirm'] = max( 0, min( 300, (int) $in['confirm'] ) );
	if ( isset( $in['fallback'] ) ) $s['fallback'] = mb_substr( trim( sanitize_text_field( (string) $in['fallback'] ) ), 0, 30 );
	if ( isset( $in['start'] ) ) $s['start'] = in_array( $in['start'], array( 'smart', 'inbox', 'sent', 'opened', 'reports', 'activity' ), true ) ? $in['start'] : 'smart';
	foreach ( array( 'later_am', 'later_pm' ) as $k ) if ( isset( $in[ $k ] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $in[ $k ] ) ) $s[ $k ] = (string) $in[ $k ];
	if ( isset( $in['theme'] ) ) $s['theme'] = in_array( $in['theme'], array( 'auto', 'light', 'dark' ), true ) ? $in['theme'] : 'auto';
	if ( isset( $in['size'] ) ) $s['size'] = in_array( (int) $in['size'], array( 90, 100, 112, 125 ), true ) ? (int) $in['size'] : 100;
	if ( isset( $in['reply'] ) ) $s['reply'] = 'all' === $in['reply'] ? 'all' : 'reply';
	// notification quiet hours are for the whole app (the phones that get notifications), kept in option cbm_quiet (extras.php)
	if ( isset( $in['quiet_on'] ) || isset( $in['quiet_from'] ) || isset( $in['quiet_to'] ) || isset( $in['quiet_shabbat'] ) ) {
		$q = cbm_quiet();
		if ( isset( $in['quiet_on'] ) ) $q['on'] = $in['quiet_on'] ? 1 : 0;
		if ( isset( $in['quiet_shabbat'] ) ) $q['shabbat'] = $in['quiet_shabbat'] ? 1 : 0;
		foreach ( array( 'from', 'to' ) as $k ) if ( isset( $in[ 'quiet_' . $k ] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $in[ 'quiet_' . $k ] ) ) $q[ $k ] = (string) $in[ 'quiet_' . $k ];
		update_option( 'cbm_quiet', $q, false );
	}
	cbm_pref( 'cbm_settings', array_intersect_key( $s, $def ) );
	return array( 'settings' => cbm_settings(), 'default_from' => cbm_default_from() );
}
