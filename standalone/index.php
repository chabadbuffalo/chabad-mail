<?php
/**
 * Chabad Mail (standalone): every address on this site comes here.
 *   /mail            the app and its sign-in page          (cb-mail/front.php)
 *   /m/…             tracking, unsubscribe, webhooks       (cb-mail/track.php, unsub.php, ses.php, gpt.php)
 *   /wp-json/…       the app's API                         (sa/rest.php)
 *   /admin/…         settings and who can sign in          (sa/admin.php)
 * Chabad Mail's own code answers its addresses while it starts (the "init" step), like in WordPress.
 */
define( 'CBM_SA_DIR', __DIR__ );
require __DIR__ . '/sa/boot.php';

$cbm_path = '/' . ltrim( (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ), '/' );
if ( preg_match( '#^/wp-json(/.*)?$#', $cbm_path, $m ) ) cbm_sa_rest_serve( $m[1] ?? '/' );
if ( isset( $_GET['rest_route'] ) ) cbm_sa_rest_serve( (string) wp_unslash( $_GET['rest_route'] ) );
if ( preg_match( '#^/admin(?:/([a-z-]+\.php))?/?$#', $cbm_path, $m ) ) cbm_sa_admin( $m[1] ?? 'index.php' );
if ( '/' === $cbm_path ) { wp_redirect( home_url( '/mail' ) . ( ! empty( $_SERVER['QUERY_STRING'] ) ? '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) : '' ), 302 ); exit; }
if ( '/robots.txt' === $cbm_path ) { header( 'Content-Type: text/plain; charset=utf-8' ); echo "User-agent: *\nDisallow: /\n"; exit; }
if ( '/favicon.ico' === $cbm_path ) { wp_redirect( get_site_icon_url(), 301 ); exit; }
status_header( 404 );
header( 'X-Robots-Tag: noindex' );
wp_die( 'There’s nothing at this address.', 'Not found', array( 'response' => 404 ) );
