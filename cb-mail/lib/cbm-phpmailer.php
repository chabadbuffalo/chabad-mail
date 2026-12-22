<?php
/**
 * PHPMailer that can SHOW To/Cc lines different from who the copy is delivered to (mailer.php): like Gmail, everyone sees the
 * whole To and Cc lines, while each person gets their own copy so opens and clicks are counted per person.
 * A Bcc line is written only for Gmail, which reads it to deliver and then removes it.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CBM_PHPMailer extends \PHPMailer\PHPMailer\PHPMailer {
	/** Header name ('To', 'Cc', 'Bcc') => the address list readers see, as '"Name" <a@b.c>, …'. */
	public $cbm_show = array();
	/** Plain ASCII headers written as they are (List-Unsubscribe, In-Reply-To, References): PHPMailer would encode a long one, and mail apps then can't read it. */
	public $cbm_raw = array();

	/** Names may hold Hebrew or accents: encode each quoted name, leave the addresses as they are. */
	protected function cbmList( $s ) {
		$s = $this->secureHeader( (string) $s );
		return preg_replace_callback( '/"([^"]*)"/', function ( $m ) { return $this->encodeHeader( $m[1], 'phrase' ); }, $s );
	}
	public function addrAppend( $type, $addr ) {
		if ( isset( $this->cbm_show[ $type ] ) ) return $type . ': ' . $this->cbmList( $this->cbm_show[ $type ] ) . static::$LE;
		return parent::addrAppend( $type, $addr );
	}
	public function createHeader() {
		$h = parent::createHeader();
		foreach ( array( 'Cc', 'Bcc' ) as $k ) if ( ! empty( $this->cbm_show[ $k ] ) ) $h .= $k . ': ' . $this->cbmList( $this->cbm_show[ $k ] ) . static::$LE;
		foreach ( $this->cbm_raw as $k => $v ) {
			$v = preg_replace( '/[^\x20-\x7e]/', '', (string) $v ); // ASCII only, no line breaks
			$h .= $k . ': ' . ( strlen( $v ) > 900 ? str_replace( ', ', ',' . static::$LE . ' ', $v ) : $v ) . static::$LE;
		}
		return $h;
	}
}
