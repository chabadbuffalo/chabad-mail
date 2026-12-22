<?php
/**
 * Plugin Name: CiviCRM SMTP2GO login fix
 * Description: CiviCRM's mail library picks SCRAM-SHA-256 to log in to SMTP2GO, and that login fails now and then
 *   ("SCRAM Server verification on step 3 not successful").
 *   Use PLAIN instead; it is sent inside the encrypted (STARTTLS) connection. Applies to CiviMail and the Mail page.
 *   To undo: delete this file.
 */
add_action( 'civicrm_alterMailer', function ( $mailer, $driver, $params ) {
	if ( 'smtp' === $driver && ! empty( $params['auth'] ) && is_object( $mailer ) ) {
		$mailer->auth = 'PLAIN';
	}
}, 10, 3 );
