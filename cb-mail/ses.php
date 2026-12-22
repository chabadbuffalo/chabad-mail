<?php
/**
 * AMAZON SES.
 *
 * Sending: nothing special. Chabad Mail sends through CiviCRM's outgoing mail, so a Chabad house that uses Amazon SES
 * sets CiviCRM → Outbound Email to SMTP with the SES SMTP endpoint and SES SMTP credentials (SETUP.md step 6).
 *
 * Delivery status: SES reports deliveries, bounces and complaints through Amazon SNS. Subscribe this address to the
 * SNS topic (protocol HTTPS):  https://yoursite/m/s/<option cbm_hook_key>   (shown in Settings → Chabad Mail)
 *  - every SNS message's signature is checked against Amazon's certificate (sns.<region>.amazonaws.com) before use
 *  - the subscription is confirmed automatically; only topics confirmed here are accepted afterwards (option cbm_ses_topics)
 *  - works with identity notifications (notificationType) and configuration-set event publishing (eventType)
 *  - events are turned into the same shape as SMTP2GO's and handled by cbm_hook_event() (webhook.php): status per copy,
 *    hard bounce → CiviCRM email on hold, complaint → CiviCRM "No bulk emails"
 * Also here: cbm_out_name(), the name of the outgoing mail service shown in the app ("Amazon SES", "SMTP2GO", …).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/** Name of what CiviCRM sends through, from its Outbound Email settings (option cbm_out_name overrides). */
function cbm_out_name() {
	$o = trim( (string) get_option( 'cbm_out_name', '' ) );
	if ( '' !== $o ) return $o;
	if ( function_exists( 'cbm_civi' ) && ! cbm_civi() && function_exists( 'cbm_send_mode' ) ) { // 2.4.0: without CiviCRM (mailer.php)
		$m = cbm_send_mode();
		if ( 'smtp2go' === $m ) return 'SMTP2GO';
		if ( 'ses' === $m ) return 'Amazon SES';
		if ( 'smtp' === $m ) { $h = cbm_smtp_cfg()[0]; return $h ? $h : 'your mail server'; }
		$p = cbm_site_mailer_name();
		if ( defined( 'CBM_STANDALONE' ) ) return 'this server’s own mail (PHP mail)';
		return $p ? 'the website’s email (' . $p . ')' : 'the website’s email';
	}
	$pick = (string) get_option( 'cbm_out', 'keep' );
	if ( 'ses' === $pick ) return 'Amazon SES';
	if ( 'smtp2go' === $pick ) return 'SMTP2GO';
	$c = get_transient( 'cbm_out_name' );
	if ( false !== $c ) return $c;
	$name = 'your mail server';
	try {
		if ( function_exists( 'cbm_civi' ) && cbm_civi() ) {
			$mb   = (array) \Civi::settings()->get( 'mailing_backend' );
			$host = strtolower( (string) ( $mb['smtpServer'] ?? '' ) );
			$map  = array( 'amazonaws.com' => 'Amazon SES', 'smtp2go' => 'SMTP2GO', 'sendgrid' => 'SendGrid', 'mailgun' => 'Mailgun', 'postmarkapp' => 'Postmark', 'sparkpost' => 'SparkPost', 'brevo' => 'Brevo', 'sendinblue' => 'Brevo', 'mailjet' => 'Mailjet', 'gmail.com' => 'Gmail', 'office365' => 'Microsoft 365', 'outlook' => 'Microsoft 365' );
			foreach ( $map as $k => $v ) if ( false !== strpos( $host, $k ) ) { $name = $v; break; }
		}
	} catch ( Throwable $e ) {}
	set_transient( 'cbm_out_name', $name, HOUR_IN_SECONDS );
	return $name;
}

add_action( 'plugins_loaded', function () {
	$p = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! $p || ! preg_match( '#^/m/s/([A-Za-z0-9]{32})/?$#', $p, $m ) ) return;
	add_action( 'wp_loaded', function () use ( $m ) { cbm_ses_hook( $m[1] ); exit; }, 1 ); // needs CiviCRM, so wait until everything is loaded
}, 0 );

function cbm_ses_hook( $key ) {
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	$want = (string) get_option( 'cbm_hook_key', '' );
	if ( '' === $want || ! hash_equals( $want, $key ) ) { status_header( 404 ); echo 'Not found'; return; }
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { echo 'Chabad Mail Amazon SES address is ready. Subscribe it to your SNS topic (HTTPS).'; return; }
	$sns = json_decode( (string) file_get_contents( 'php://input' ), true );
	if ( ! is_array( $sns ) || empty( $sns['Type'] ) ) { status_header( 400 ); echo 'bad'; return; }
	if ( ! cbm_sns_verify( $sns ) ) { status_header( 403 ); echo 'signature'; error_log( 'Chabad Mail SES: an SNS message with a bad signature was refused.' ); return; }
	$topic  = (string) ( $sns['TopicArn'] ?? '' );
	$topics = (array) get_option( 'cbm_ses_topics', array() );

	if ( 'SubscriptionConfirmation' === $sns['Type'] ) {
		$u = (string) ( $sns['SubscribeURL'] ?? '' );
		if ( ! cbm_sns_host_ok( $u ) ) { status_header( 400 ); echo 'url'; return; }
		$r = wp_remote_get( $u, array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) { status_header( 502 ); echo 'confirm failed'; return; }
		if ( ! in_array( $topic, $topics, true ) ) { $topics[] = $topic; update_option( 'cbm_ses_topics', array_values( $topics ), false ); }
		echo 'confirmed';
		return;
	}
	if ( 'UnsubscribeConfirmation' === $sns['Type'] ) {
		update_option( 'cbm_ses_topics', array_values( array_diff( $topics, array( $topic ) ) ), false );
		echo 'ok';
		return;
	}
	if ( 'Notification' !== $sns['Type'] ) { echo 'ok'; return; }
	if ( ! in_array( $topic, $topics, true ) ) { status_header( 403 ); echo 'unknown topic'; return; } // only topics this site confirmed
	$msg = json_decode( (string) ( $sns['Message'] ?? '' ), true );
	if ( ! is_array( $msg ) ) { echo 'ok'; return; }
	foreach ( cbm_ses_events( $msg, (string) ( $sns['MessageId'] ?? '' ) ) as $e ) {
		try { cbm_hook_event( $e ); } catch ( Throwable $x ) { error_log( 'Chabad Mail SES: ' . $x->getMessage() ); }
	}
	update_option( 'cbm_ses_last', current_time( 'mysql', true ), false );
	echo 'ok';
}

/** One SES notification → events in the SMTP2GO shape that cbm_hook_event() understands (one per recipient). */
function cbm_ses_events( array $m, $sns_id ) {
	$type = strtolower( (string) ( $m['notificationType'] ?? ( $m['eventType'] ?? '' ) ) );
	$mail = (array) ( $m['mail'] ?? array() );
	$ch   = (array) ( $mail['commonHeaders'] ?? array() );
	$mid  = (string) ( $ch['messageId'] ?? '' );
	foreach ( (array) ( $mail['headers'] ?? array() ) as $h ) if ( 0 === strcasecmp( (string) ( $h['name'] ?? '' ), 'Message-ID' ) ) $mid = (string) $h['value'];
	$base = array( 'message-id' => $mid, 'subject' => (string) ( $ch['subject'] ?? '' ), 'sendtime' => (string) ( $mail['timestamp'] ?? '' ) );
	$out  = array();
	$add  = function ( $ev, $rcpt, $extra = array() ) use ( &$out, $base, $sns_id ) {
		$out[] = array_merge( $base, array( 'event' => $ev, 'rcpt' => (string) $rcpt, 'id' => substr( 'ses-' . $sns_id . '-' . md5( strtolower( (string) $rcpt ) ), 0, 64 ) ), $extra );
	};
	switch ( $type ) {
		case 'delivery':
			$d = (array) ( $m['delivery'] ?? array() );
			foreach ( (array) ( $d['recipients'] ?? array() ) as $r ) $add( 'delivered', $r, array( 'message' => (string) ( $d['smtpResponse'] ?? '' ), 'host' => (string) ( $d['remoteMtaIp'] ?? '' ) ) );
			break;
		case 'bounce':
			$b    = (array) ( $m['bounce'] ?? array() );
			$hard = 'Permanent' === ( $b['bounceType'] ?? '' );
			foreach ( (array) ( $b['bouncedRecipients'] ?? array() ) as $r ) $add( 'bounce', $r['emailAddress'] ?? '', array( 'bounce' => $hard ? 'hard' : 'soft', 'message' => (string) ( $r['diagnosticCode'] ?? ( $b['bounceSubType'] ?? '' ) ) ) );
			break;
		case 'complaint':
			$c = (array) ( $m['complaint'] ?? array() );
			foreach ( (array) ( $c['complainedRecipients'] ?? array() ) as $r ) $add( 'spam', $r['emailAddress'] ?? '', array( 'message' => (string) ( $c['complaintFeedbackType'] ?? '' ) ) );
			break;
		case 'reject':
			foreach ( (array) ( $mail['destination'] ?? array() ) as $r ) $add( 'reject', $r, array( 'message' => (string) ( $m['reject']['reason'] ?? 'Rejected by Amazon SES' ) ) );
			break;
		case 'deliverydelay':
			$d = (array) ( $m['deliveryDelay'] ?? array() );
			foreach ( (array) ( $d['delayedRecipients'] ?? array() ) as $r ) $add( 'bounce', $r['emailAddress'] ?? '', array( 'bounce' => 'soft', 'message' => (string) ( $r['diagnosticCode'] ?? ( $d['delayType'] ?? '' ) ) ) );
			break;
	}
	return $out;
}

/** Amazon's signing certificate must come from sns.<region>.amazonaws.com over https. */
function cbm_sns_host_ok( $url ) {
	$u = wp_parse_url( (string) $url );
	return is_array( $u ) && 'https' === ( $u['scheme'] ?? '' ) && preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', strtolower( (string) ( $u['host'] ?? '' ) ) );
}

/** Check an SNS message's signature (SignatureVersion 1 = SHA1, 2 = SHA256). $cert_pem is only passed by tests. */
function cbm_sns_verify( array $s, $cert_pem = null ) {
	if ( null === $cert_pem ) {
		$cu = (string) ( $s['SigningCertURL'] ?? ( $s['SigningCertUrl'] ?? '' ) );
		if ( ! cbm_sns_host_ok( $cu ) || ! preg_match( '#\.pem$#', (string) wp_parse_url( $cu, PHP_URL_PATH ) ) ) return false;
		$ck       = 'cbm_snsc_' . md5( $cu );
		$cert_pem = get_transient( $ck );
		if ( ! $cert_pem ) {
			$r = wp_remote_get( $cu, array( 'timeout' => 10 ) );
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return false;
			$cert_pem = (string) wp_remote_retrieve_body( $r );
			if ( false === strpos( $cert_pem, 'BEGIN CERTIFICATE' ) ) return false;
			set_transient( $ck, $cert_pem, DAY_IN_SECONDS );
		}
	}
	$type = (string) ( $s['Type'] ?? '' );
	$keys = 'Notification' === $type ? array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' ) : array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
	$str  = '';
	foreach ( $keys as $k ) {
		if ( 'Subject' === $k && ! isset( $s['Subject'] ) ) continue; // only signed when present
		if ( ! isset( $s[ $k ] ) ) return false;
		$str .= $k . "\n" . $s[ $k ] . "\n";
	}
	$sig = base64_decode( (string) ( $s['Signature'] ?? '' ), true );
	if ( ! $sig ) return false;
	$pub = openssl_pkey_get_public( $cert_pem );
	if ( ! $pub ) return false;
	return 1 === openssl_verify( $str, $sig, $pub, '2' === (string) ( $s['SignatureVersion'] ?? '1' ) ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1 );
}
