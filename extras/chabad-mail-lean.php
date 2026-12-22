<?php
/**
 * Plugin Name: Chabad Mail lean requests
 * Description: For Chabad Mail's own requests only — its REST API
 * (/wp-json/cbmail/…), the /mail page or the app's own address (mail.yourdomain.org), and the /m/ tracking/unsubscribe/prefill/webhook links — WordPress loads just the
 * plugins Chabad Mail needs instead of all of them (GiveWP, Gravity Forms, Jetpack, Rank Math, Kadence… are skipped).
 * Every other page, wp-admin and WP-Cron are untouched. To undo: delete this file.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

( function () {
	if ( defined( 'WP_CLI' ) && WP_CLI ) return;
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) return;
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$q   = isset( $_GET['rest_route'] ) ? (string) $_GET['rest_route'] : '';
	$app = defined( 'CBM_APP_HOST' ) ? (string) CBM_APP_HOST : (string) get_option( 'cbm_app_host', '' ); // the app's own address (Settings → Chabad Mail): only Chabad Mail answers there
	$hit = ( '' !== $app && strtolower( preg_replace( '/:\d+$/', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) ) === strtolower( $app ) )
		|| preg_match( '#^/wp-json/cbmail/#', $uri )
		|| 0 === strpos( $q, '/cbmail/' )
		|| preg_match( '#^/mail(/|\?|$)#', $uri ) // the app page, its manifest and service worker
		|| preg_match( '#^/m/[a-z]/#', $uri );
	if ( ! $hit ) return;
	define( 'CBM_LEAN', true );
	$keep = array(
		'cb-mail/cb-mail.php',          // the app
		'civicrm/civicrm.php',          // contacts, activities, sending through SMTP2GO
		'post-smtp/postman-smtp.php',   // WordPress's own emails (wp_mail) still go out the usual way (keep the mail plugin you use)
		'wp-mail-smtp/wp_mail_smtp.php',
		'wordfence/wordfence.php',      // security stays on
	);
	add_filter( 'option_active_plugins', function ( $plugins ) use ( $keep ) {
		return array_values( array_intersect( (array) $plugins, $keep ) );
	}, 1 );
} )();
