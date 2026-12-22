<?php
/**
 * Sending without CiviCRM (2.4.0).
 *
 * Chabad Mail builds every email itself (with PHPMailer, which comes with WordPress) and sends it through what the site has:
 *   - From addresses connected to Gmail always go through Gmail (gmail.php).
 *   - Every other From address goes out the way Settings → Chabad Mail → Outgoing mail says (option cbm_send):
 *       wp       the website's own email (wp_mail): whatever SMTP plugin or mail setup this WordPress already uses. The default.
 *       smtp2go  SMTP2GO's mail server
 *       ses      Amazon SES's mail server
 *       smtp     any other mail server (host, port, username, password)
 *     With a mail server, each person gets their own copy (so opens and clicks are tracked per person) while the To and Cc
 *     lines still show everyone, like Gmail. With the website's email each copy shows only that person on the To line.
 * When CiviCRM is the contact system (crm.php), CiviCRM's own mailer is used exactly as before.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_phpmailer_load() {
	if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) && function_exists( 'cbm_sa_phpmailer_load' ) ) cbm_sa_phpmailer_load(); // standalone: its own copy
	if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
	}
	if ( ! class_exists( 'CBM_PHPMailer' ) ) require_once __DIR__ . '/lib/cbm-phpmailer.php';
}

/** Outgoing mail choice when Chabad Mail keeps its own contacts: wp | smtp2go | ses | smtp. */
function cbm_send_mode() {
	$m = (string) get_option( 'cbm_send', 'wp' );
	return in_array( $m, array( 'wp', 'smtp2go', 'ses', 'smtp' ), true ) ? $m : 'wp';
}
/** Mail server settings for smtp2go / ses / smtp: [host, port, secure, user, pass]. */
function cbm_smtp_cfg() {
	$c    = (array) get_option( 'cbm_smtp', array() );
	$mode = cbm_send_mode();
	$host = 'smtp2go' === $mode ? 'mail.smtp2go.com' : ( 'ses' === $mode ? 'email-smtp.' . ( $c['region'] ?? 'us-east-1' ) . '.amazonaws.com' : (string) ( $c['host'] ?? '' ) );
	$port = 'smtp2go' === $mode ? 2525 : ( 'ses' === $mode ? 587 : (int) ( $c['port'] ?? 587 ) );
	$sec  = 'smtp' === $mode ? (string) ( $c['secure'] ?? 'tls' ) : 'tls';
	$pass = ! empty( $c['pass'] ) && function_exists( 'cbm_g_dec' ) ? (string) cbm_g_dec( $c['pass'] ) : '';
	return array( $host, $port, $sec, (string) ( $c['user'] ?? '' ), $pass );
}
/** What the website's own email goes through, by the plugin that handles it (shown in Settings and in the app). */
function cbm_site_mailer_name() {
	$p = (array) get_option( 'active_plugins', array() );
	$known = array( 'wp-mail-smtp' => 'WP Mail SMTP', 'fluent-smtp' => 'FluentSMTP', 'post-smtp' => 'Post SMTP', 'easy-wp-smtp' => 'Easy WP SMTP', 'smtp-mailer' => 'SMTP Mailer',
		'wp-ses' => 'WP Offload SES', 'sendgrid' => 'SendGrid', 'mailgun' => 'Mailgun', 'gosmtp' => 'GoSMTP', 'suremails' => 'SureMail', 'brevo' => 'Brevo', 'mailin' => 'Brevo', 'smtp2go' => 'SMTP2GO' );
	foreach ( $p as $f ) { $d = strtolower( dirname( $f ) ); foreach ( $known as $k => $n ) if ( 0 === strpos( $d, $k ) ) return $n; }
	return '';
}

/** Split '"Name" <a@b.c>' → [name, email]. */
function cbm_hdr_split( $h ) {
	$h = trim( (string) $h );
	if ( preg_match( '/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/', $h, $m ) ) return array( trim( $m[1] ), trim( $m[2] ) );
	return array( '', $h );
}

/**
 * Build one email. $p uses the same keys Chabad Mail has always used: from, subject, html, text, attachments
 * [ [fullPath, mime_type, cleanName] ], toEmail (the To line to show), cc (Cc line to show), bcc (only for Gmail),
 * cbm_mid (Message-ID), cbm_extra (more headers). $rcpt = the addresses this copy is really delivered to.
 */
function cbm_mime( $p, $rcpt = array() ) {
	cbm_phpmailer_load();
	$m          = new CBM_PHPMailer( true );
	$m->CharSet = 'UTF-8';
	$m->XMailer = ' '; // no "X-Mailer: PHPMailer" line
	list( $fn, $fe ) = cbm_hdr_split( $p['from'] ?? '' );
	$m->setFrom( $fe, $fn, false );
	$m->Sender = $fe;
	$m->addAddress( $rcpt ? reset( $rcpt ) : $fe ); // PHPMailer needs one; what readers see is cbm_show below
	foreach ( array_slice( (array) $rcpt, 1 ) as $e ) $m->addAddress( $e );
	$m->cbm_show['To'] = '' !== trim( (string) ( $p['toEmail'] ?? '' ) ) ? (string) $p['toEmail'] : 'undisclosed-recipients:;';
	if ( ! empty( $p['cc'] ) ) $m->cbm_show['Cc'] = (string) $p['cc'];
	if ( ! empty( $p['bcc'] ) ) $m->cbm_show['Bcc'] = (string) $p['bcc']; // only for Gmail: it reads the line to deliver, then removes it
	if ( ! empty( $p['replyTo'] ) ) { list( $rn, $re ) = cbm_hdr_split( $p['replyTo'] ); $m->addReplyTo( $re, $rn ); }
	$m->Subject = (string) ( $p['subject'] ?? '' );
	$m->isHTML( true );
	$m->Body    = (string) ( $p['html'] ?? '' );
	$m->AltBody = (string) ( $p['text'] ?? '' );
	if ( ! empty( $p['cbm_mid'] ) ) $m->MessageID = (string) $p['cbm_mid'];
	foreach ( (array) ( $p['cbm_extra'] ?? array() ) as $k => $v ) {
		if ( 'To' === $k ) continue;
		if ( preg_match( '/[^\x20-\x7e]/', (string) $v ) ) $m->addCustomHeader( $k, (string) $v ); else $m->cbm_raw[ $k ] = (string) $v;
	}
	foreach ( (array) ( $p['attachments'] ?? array() ) as $a ) $m->addAttachment( $a['fullPath'], $a['cleanName'] ?? '', 'base64', $a['mime_type'] ?? '' );
	$m->preSend();
	return $m;
}
/** The finished email as text (headers + body), e.g. for Gmail. */
function cbm_mime_raw( $p ) { return cbm_mime( $p )->getSentMIMEMessage(); }

/** Hand a finished email to the mail server, delivered only to $rcpts. One connection is kept for a whole send. */
function cbm_smtp_raw( $from, $rcpts, $raw, &$err ) {
	static $s = null;
	cbm_phpmailer_load();
	list( $host, $port, $sec, $user, $pass ) = cbm_smtp_cfg();
	if ( '' === $host ) { $err = 'No mail server is set up (Settings → Chabad Mail → Outgoing mail).'; return false; }
	for ( $try = 1; $try <= 2; $try++ ) {
		try {
			if ( ! $s || ! $s->connected() ) {
				$s = new \PHPMailer\PHPMailer\SMTP();
				$s->Timeout = 25;
				if ( ! $s->connect( ( 'ssl' === $sec ? 'ssl://' : '' ) . $host, $port, 25 ) ) throw new Exception( 'Could not reach ' . $host . ':' . $port );
				$me = preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) );
				if ( ! $s->hello( $me ) ) throw new Exception( 'The mail server did not answer.' );
				if ( 'tls' === $sec || ( '' === $sec && $s->getServerExt( 'STARTTLS' ) ) ) { // 'none' = never encrypt (a local relay)
					if ( ! $s->startTLS() ) throw new Exception( 'Could not start a secure connection.' );
					$s->hello( $me );
				}
				if ( '' !== $user && ! $s->authenticate( $user, $pass ) ) throw new Exception( 'The mail server did not accept the username and password.' );
			} else {
				$s->reset();
			}
			if ( ! $s->mail( $from ) ) throw new Exception( 'The mail server refused the From address ' . $from . '.' );
			$ok = 0;
			foreach ( (array) $rcpts as $r ) if ( $s->recipient( $r ) ) $ok++;
			if ( ! $ok ) throw new Exception( 'The mail server refused the address.' );
			if ( ! $s->data( $raw ) ) throw new Exception( 'The mail server did not accept the message.' );
			return true;
		} catch ( Throwable $e ) {
			$last = $s ? $s->getError() : array();
			$err  = $e->getMessage() . ( ! empty( $last['detail'] ) ? ' (' . trim( $last['detail'] ) . ')' : ( ! empty( $last['smtp_code'] ) ? ' (' . $last['smtp_code'] . ')' : '' ) );
			if ( $s ) { try { $s->quit(); } catch ( Throwable $x ) {} $s->close(); }
			$s = null;
		}
	}
	return false;
}

/** One copy through the website's own email (wp_mail). Readers see only their own address on the To line. */
function cbm_wp_mail_one( $envelope, $p, &$err ) {
	$headers = array( 'From: ' . $p['from'], 'Content-Type: text/html; charset=UTF-8' );
	foreach ( (array) ( $p['cbm_extra'] ?? array() ) as $k => $v ) if ( ! in_array( strtolower( $k ), array( 'to', 'cc', 'bcc' ), true ) ) $headers[] = $k . ': ' . $v;
	$atts = array_map( function ( $a ) { return $a['fullPath']; }, (array) ( $p['attachments'] ?? array() ) );
	$init = function ( $m ) use ( $p ) { // the plain-text part and our Message-ID (lets bounce reports find this copy)
		$m->AltBody = (string) ( $p['text'] ?? '' );
		if ( ! empty( $p['cbm_mid'] ) ) $m->MessageID = (string) $p['cbm_mid'];
	};
	$fail = function ( $e ) use ( &$err ) { $err = $e->get_error_message(); };
	add_action( 'phpmailer_init', $init );
	add_action( 'wp_mail_failed', $fail );
	$ok = wp_mail( $envelope, (string) $p['subject'], (string) $p['html'], $headers, $atts );
	remove_action( 'phpmailer_init', $init );
	remove_action( 'wp_mail_failed', $fail );
	if ( ! $ok && ! $err ) $err = 'The website could not send the email.';
	return (bool) $ok;
}

/** Send one copy without CiviCRM: To/Cc lines as given, delivered only to $envelope. */
function cbm_mail_one_own( $envelope, $to_hdr, $cc_hdr, $params, &$err ) {
	if ( 'wp' === cbm_send_mode() ) return cbm_wp_mail_one( $envelope, $params, $err );
	try {
		$params['toEmail'] = $to_hdr ? $to_hdr : 'undisclosed-recipients:;';
		$params['cc']      = $cc_hdr;
		unset( $params['bcc'] );
		$m = cbm_mime( $params, array( $envelope ) );
	} catch ( Throwable $e ) { $err = $e->getMessage(); return false; }
	list( , $fe ) = cbm_hdr_split( $params['from'] );
	$ok = cbm_smtp_raw( $fe, array( $envelope ), $m->getSentMIMEMessage(), $err );
	if ( ! $ok ) error_log( 'Chabad Mail: could not send to ' . $envelope . ': ' . $err );
	return $ok;
}
