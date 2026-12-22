<?php
/**
 * Contacts: Chabad Mail's own contact book (2.4.0).
 *
 * Chabad Mail works with what the site has:
 *   - CiviCRM installed → it reads and writes your contacts in CiviCRM, as it always did (unless Settings → Chabad Mail →
 *     Contacts says to use Chabad Mail's own contacts instead).
 *   - No CiviCRM → Chabad Mail keeps its own contacts in the table {prefix}cbm_people, shown in the app under Contacts:
 *     name, title, organization, phone, address, birthday, Hebrew name, notes, groups. People you email are added for you
 *     (the compose "Save" choice), and Contacts can import from a spreadsheet (CSV) or from what the site already has:
 *     WordPress users, GiveWP donors, WooCommerce customers, CiviCRM.
 * Everything else (tracking, engagement, notes, groups, This week birthdays, bounces) works the same in both.
 *
 * cbm_civi() (cb-mail.php) is true only when CiviCRM is installed AND chosen, so every CiviCRM step is skipped in own mode.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_civi_installed() {
	static $ok = null;
	if ( null === $ok ) $ok = function_exists( 'civicrm_initialize' ) && civicrm_initialize();
	return $ok;
}
/** 'civi' or 'own'. */
function cbm_crm_mode() { return cbm_civi_installed() && 'own' !== get_option( 'cbm_crm', '' ) ? 'civi' : 'own'; }
function cbm_crm_own() { return 'own' === cbm_crm_mode(); }

function cbm_book_t() { global $wpdb; return $wpdb->prefix . 'cbm_people'; }
function cbm_book_fields() { return array( 'first', 'last', 'title', 'org', 'phone', 'street', 'city', 'state', 'zip', 'birth', 'hebrew', 'note', 'status', 'source' ); }

add_action( 'init', function () { if ( '2' !== get_option( 'cbm_book_db' ) ) cbm_book_install(); }, 5 );
function cbm_book_install() {
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_book_t() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		email varchar(190) NOT NULL,
		first varchar(100) NOT NULL DEFAULT '',
		last varchar(100) NOT NULL DEFAULT '',
		title varchar(60) NOT NULL DEFAULT '',
		org varchar(190) NOT NULL DEFAULT '',
		phone varchar(60) NOT NULL DEFAULT '',
		street varchar(190) NOT NULL DEFAULT '',
		city varchar(100) NOT NULL DEFAULT '',
		state varchar(60) NOT NULL DEFAULT '',
		zip varchar(20) NOT NULL DEFAULT '',
		birth date NULL,
		hebrew varchar(190) NOT NULL DEFAULT '',
		note text NULL,
		status varchar(20) NOT NULL DEFAULT '',
		source varchar(100) NOT NULL DEFAULT '',
		created datetime NOT NULL,
		updated datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY email (email),
		KEY last (last),
		KEY first (first)
	) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'cbm_book_db', '2', true );
	cbm_book_migrate();
}
/** People Chabad Mail kept before 2.4 (the "mail-contacts" list) move into Contacts. Safe to run again. */
function cbm_book_migrate() {
	if ( ! function_exists( 'cbm_lists' ) ) return;
	$l = cbm_lists();
	foreach ( (array) ( $l['mail-contacts']['people'] ?? array() ) as $e => $p ) cbm_book_save( $e, array( 'first' => $p['first'] ?? '', 'last' => $p['last'] ?? '', 'title' => $p['title'] ?? '', 'source' => 'Chabad Mail' ), true );
}

function cbm_book_clean( $k, $v ) {
	$v = trim( wp_unslash( (string) $v ) );
	if ( 'note' === $k ) return mb_substr( sanitize_textarea_field( $v ), 0, 5000 );
	if ( 'birth' === $k ) {
		if ( '' === $v ) return null;
		$t = preg_match( '/^\d{4}-\d{1,2}-\d{1,2}$/', $v ) ? strtotime( $v ) : strtotime( str_replace( '.', '/', $v ) );
		return $t && $t < time() && $t > strtotime( '1900-01-01' ) ? gmdate( 'Y-m-d', $t ) : null;
	}
	if ( 'status' === $k ) return in_array( $v, array( '', 'hold', 'optout' ), true ) ? $v : '';
	$max = array( 'first' => 100, 'last' => 100, 'title' => 60, 'org' => 190, 'phone' => 60, 'street' => 190, 'city' => 100, 'state' => 60, 'zip' => 20, 'hebrew' => 190, 'source' => 100 );
	return mb_substr( sanitize_text_field( $v ), 0, $max[ $k ] ?? 190 );
}
function cbm_book_get( $email ) {
	global $wpdb;
	$email = strtolower( trim( (string) $email ) );
	if ( ! is_email( $email ) ) return null;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbm_book_t() . ' WHERE email = %s', $email ), ARRAY_A );
}
function cbm_book_get_id( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbm_book_t() . ' WHERE id = %d', (int) $id ), ARRAY_A );
}
/** Add or update a person by email. $fill_only: only fill fields that are empty now (imports, people added while emailing). Returns the id (0 = not saved). */
function cbm_book_save( $email, $vals, $fill_only = false ) {
	global $wpdb;
	$email = strtolower( trim( (string) $email ) );
	if ( ! is_email( $email ) ) return 0;
	$row = cbm_book_get( $email );
	$set = array();
	foreach ( cbm_book_fields() as $k ) {
		if ( ! array_key_exists( $k, (array) $vals ) ) continue;
		$v = cbm_book_clean( $k, $vals[ $k ] );
		if ( $row && $fill_only && ( '' !== (string) $row[ $k ] && null !== $row[ $k ] ) ) continue;
		if ( $row && $fill_only && ( null === $v || '' === $v ) ) continue;
		$set[ $k ] = $v;
	}
	$now = current_time( 'mysql' );
	if ( $row ) {
		if ( $set ) { $set['updated'] = $now; $wpdb->update( cbm_book_t(), $set, array( 'id' => (int) $row['id'] ) ); }
		return (int) $row['id'];
	}
	$set['email'] = $email; $set['created'] = $now; $set['updated'] = $now;
	if ( empty( $set['source'] ) ) $set['source'] = 'Chabad Mail';
	$wpdb->insert( cbm_book_t(), $set );
	return (int) $wpdb->insert_id;
}
function cbm_book_name( $r ) {
	$n = trim( ( $r['first'] ?? '' ) . ' ' . ( $r['last'] ?? '' ) );
	return '' !== $n ? $n : ( '' !== (string) ( $r['org'] ?? '' ) ? $r['org'] : '' );
}
/** "Rabbi Dovid Cohen" → [Dovid, Cohen, Rabbi]. */
function cbm_split_name( $typed ) {
	$typed = trim( (string) $typed );
	$title = preg_match( '/^(rabbi|rebbetzin|dr\.?|mr\.?|mrs\.?|ms\.?)\s+/i', $typed, $tm ) ? rtrim( ucfirst( strtolower( $tm[1] ) ), '.' ) . ( false !== strpos( $tm[1], '.' ) ? '.' : '' ) : '';
	if ( $title && ! in_array( strtolower( rtrim( $title, '.' ) ), array( 'rabbi', 'rebbetzin' ), true ) ) { $typed = substr( $typed, strlen( $tm[0] ) ); $title = ''; } // Mr./Mrs. are dropped, not kept as a title
	elseif ( $title ) $typed = substr( $typed, strlen( $tm[0] ) );
	$parts = '' === trim( $typed ) ? array() : preg_split( '/\s+/', trim( $typed ), 2 );
	return array( (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ), $title );
}
/** Same answer as cbm_contact_for(): [id, first, display, last, title]. $save: civi|mail = add new people to Contacts, none = don't. */
function cbm_book_contact_for( $email, $typed_name, $save ) {
	$r = cbm_book_get( $email );
	if ( $r ) {
		if ( '' === cbm_book_name( $r ) && '' !== trim( (string) $typed_name ) && 'none' !== $save ) { // a name typed on the chip fills an empty contact
			list( $f, $l, $ti ) = cbm_split_name( $typed_name );
			cbm_book_save( $email, array( 'first' => $f, 'last' => $l, 'title' => $ti ), true );
			$r = cbm_book_get( $email );
		}
		$disp = cbm_book_name( $r );
		return array( (int) $r['id'], (string) $r['first'], '' !== $disp ? $disp : $email, (string) $r['last'], (string) $r['title'] );
	}
	list( $f, $l, $ti ) = cbm_split_name( $typed_name );
	$id = 'none' === $save ? 0 : cbm_book_save( $email, array( 'first' => $f, 'last' => $l, 'title' => $ti, 'source' => 'Emailed from Chabad Mail' ) );
	return array( $id, $f, '' !== trim( (string) $typed_name ) ? trim( (string) $typed_name ) : $email, $l, $ti );
}
/** Search for the To field: [ [email, name, contact_id, on_hold] ]. */
function cbm_book_suggest( $q, $limit = 10 ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( $q ) . '%';
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cbm_book_t() . " WHERE status <> 'optout' AND (email LIKE %s OR CONCAT(first, ' ', last) LIKE %s OR last LIKE %s OR org LIKE %s)
		ORDER BY (first LIKE %s) DESC, last, first LIMIT %d", $like, $like, $like, $like, $wpdb->esc_like( $q ) . '%', $limit ), ARRAY_A );
	return array_map( function ( $r ) { return array( 'email' => $r['email'], 'name' => cbm_book_name( $r ), 'contact_id' => (int) $r['id'], 'on_hold' => 'hold' === $r['status'] ); }, $rows );
}
/** For the To field chips: { email: {cid, name, first, last, title, on_hold} }. */
function cbm_book_lookup( $emails ) {
	global $wpdb;
	$emails = array_values( array_filter( array_map( 'strtolower', (array) $emails ), 'is_email' ) );
	if ( ! $emails ) return array();
	$ph   = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cbm_book_t() . " WHERE email IN ($ph)", $emails ), ARRAY_A );
	$out  = array();
	foreach ( $rows as $r ) $out[ $r['email'] ] = array( 'cid' => (int) $r['id'], 'name' => cbm_book_name( $r ), 'first' => $r['first'], 'last' => $r['last'], 'title' => $r['title'], 'on_hold' => 'hold' === $r['status'] );
	return $out;
}
/** Groups (tags.php) this address is in. */
function cbm_book_groups_of( $email ) {
	$out = array();
	if ( function_exists( 'cbm_groups' ) ) foreach ( cbm_groups() as $g ) if ( isset( $g['people'][ $email ] ) ) $out[] = $g['label'];
	return $out;
}
/** Put a person in exactly these groups (creates new groups by name). */
function cbm_book_set_groups( $email, $labels, $name ) {
	if ( ! function_exists( 'cbm_groups' ) ) return;
	$g = cbm_groups(); $want = array();
	foreach ( (array) $labels as $l ) { $l = mb_substr( trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $l ) ) ), 0, 60 ); if ( '' !== $l ) $want[ cbm_group_key( $l ) ] = $l; }
	foreach ( $g as $k => $x ) if ( isset( $x['people'][ $email ] ) && ! isset( $want[ $k ] ) ) unset( $g[ $k ]['people'][ $email ] );
	foreach ( $want as $k => $l ) {
		if ( empty( $g[ $k ] ) ) $g[ $k ] = array( 'label' => $l, 'created' => current_time( 'mysql' ), 'people' => array() );
		$g[ $k ]['people'][ $email ] = (string) $name;
		$g[ $k ]['updated'] = current_time( 'mysql' );
	}
	update_option( 'cbm_groups', $g, false );
}
/** Bounces and spam complaints (webhook.php, ses.php): hold = bounced, optout = asked for no email. */
function cbm_book_status( $email, $status ) {
	global $wpdb;
	$r = cbm_book_get( $email );
	if ( ! $r ) return 'no contact';
	if ( 'optout' === $r['status'] || $r['status'] === $status ) return 'already ' . ( 'hold' === $status ? 'on hold' : 'opted out' );
	$wpdb->update( cbm_book_t(), array( 'status' => $status, 'updated' => current_time( 'mysql' ) ), array( 'id' => (int) $r['id'] ) );
	return 'hold' === $status ? 'on hold' : 'opted out';
}
/** Gifts this address gave through GiveWP, when GiveWP is on this site: [n, total, year, last {amount, date}]. */
function cbm_book_gifts( $email ) {
	global $wpdb;
	$m = $wpdb->prefix . 'give_donationmeta';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $m ) ) !== $m ) return null;
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.post_date d, a.meta_value amt FROM {$wpdb->posts} p
		JOIN $m e ON e.donation_id = p.ID AND e.meta_key = '_give_payment_donor_email' AND e.meta_value = %s
		JOIN $m a ON a.donation_id = p.ID AND a.meta_key = '_give_payment_total'
		LEFT JOIN $m md ON md.donation_id = p.ID AND md.meta_key = '_give_payment_mode'
		WHERE p.post_type = 'give_payment' AND p.post_status IN ('publish', 'give_subscription') AND IFNULL(md.meta_value, 'live') = 'live'
		ORDER BY p.post_date DESC LIMIT 500", $email ), ARRAY_A );
	$y = gmdate( 'Y' );
	return array( 'n' => count( $rows ), 'total' => round( array_sum( array_column( $rows, 'amt' ) ), 2 ),
		'year' => round( array_sum( array_map( function ( $r ) use ( $y ) { return substr( $r['d'], 0, 4 ) === $y ? (float) $r['amt'] : 0; }, $rows ) ), 2 ),
		'last' => $rows ? array( 'amount' => (float) $rows[0]['amt'], 'date' => substr( $rows[0]['d'], 0, 10 ) ) : null );
}
/** The person panel and popup read p.civi; in own mode the same shape comes from Contacts (with own = true). */
function cbm_book_person( $email ) {
	$r = cbm_book_get( $email );
	if ( ! $r ) return null;
	$st = trim( $r['state'] . ' ' . $r['zip'] );
	$out = array( 'id' => (int) $r['id'], 'own' => true, 'url' => '', 'email' => $r['email'], 'name' => '' !== cbm_book_name( $r ) ? cbm_book_name( $r ) : $r['email'], 'first' => $r['first'], 'last' => $r['last'],
		'title' => $r['title'], 'employer' => $r['org'], 'org' => $r['org'], 'hebrew' => $r['hebrew'], 'birth' => (string) $r['birth'], 'hbirth' => '', 'phone' => $r['phone'],
		'street' => $r['street'], 'city' => $r['city'], 'state' => $r['state'], 'zip' => $r['zip'], 'note' => (string) $r['note'], 'status' => $r['status'], 'source' => $r['source'],
		'address' => trim( implode( ', ', array_filter( array( $r['street'], $r['city'], $st ) ) ) ), 'no_email' => 'optout' === $r['status'], 'on_hold' => 'hold' === $r['status'],
		'tags' => array(), 'groups' => cbm_book_groups_of( $r['email'] ), 'events' => array(), 'acts' => array(), 'added' => $r['created'] );
	$g = cbm_book_gifts( $r['email'] );
	if ( $g ) $out['gifts'] = $g; else $out['nogive'] = true;
	return $out;
}
/** This week: birthdays in the next 7 days (Contacts keeps the English birthday). */
function cbm_book_thisweek() {
	global $wpdb;
	$tz = wp_timezone(); $today = new DateTime( 'today', $tz ); $end = ( clone $today )->modify( '+7 days' );
	$items = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . cbm_book_t() . " WHERE birth IS NOT NULL AND status <> 'optout' LIMIT 20000", ARRAY_A ) as $r ) {
		$b = new DateTime( $r['birth'], $tz );
		$md = $b->format( 'm-d' );
		if ( '02-29' === $md && ! checkdate( 2, 29, (int) $today->format( 'Y' ) ) ) $md = '02-28';
		$next = new DateTime( $today->format( 'Y' ) . '-' . $md, $tz );
		if ( $next < $today ) $next->modify( '+1 year' );
		if ( $next > $end ) continue;
		$age = (int) $next->format( 'Y' ) - (int) $b->format( 'Y' );
		$items[] = array( 'kind' => 'birthday', 'date' => $next->format( 'Y-m-d' ), 'cid' => (int) $r['id'], 'name' => cbm_book_name( $r ), 'first' => $r['first'], 'title' => $r['title'], 'email' => 'hold' === $r['status'] ? '' : $r['email'], 'note' => $age > 0 && $age < 120 ? 'turns ' . $age : '' );
	}
	usort( $items, function ( $a, $b ) { return strcmp( $a['date'], $b['date'] ); } );
	return array( 'items' => $items, 'stats' => array( 'dob' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_book_t() . ' WHERE birth IS NOT NULL' ) ), 'own' => true );
}

/* ---------- import: what this site already has ---------- */
function cbm_book_table_ok( $t ) { global $wpdb; return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t; }
/** Import choices this site offers: [key, label, n]. */
function cbm_book_sources() {
	global $wpdb;
	$out = array();
	$c = count_users();
	if ( ! defined( 'CBM_STANDALONE' ) ) $out[] = array( 'key' => 'wp_users', 'label' => 'WordPress users', 'n' => (int) $c['total_users'] ); // standalone: those are only the people who sign in
	if ( cbm_book_table_ok( $wpdb->prefix . 'give_donors' ) ) $out[] = array( 'key' => 'give', 'label' => 'GiveWP donors', 'n' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}give_donors WHERE email <> ''" ) );
	if ( cbm_book_table_ok( $wpdb->prefix . 'wc_customer_lookup' ) ) $out[] = array( 'key' => 'woo', 'label' => 'WooCommerce customers', 'n' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup WHERE email <> ''" ) );
	if ( cbm_civi_installed() ) {
		try { $out[] = array( 'key' => 'civi', 'label' => 'CiviCRM contacts', 'n' => (int) \Civi\Api4\Email::get( false )->selectRowCount()->addWhere( 'is_primary', '=', true )->addWhere( 'contact_id.is_deleted', '=', false )->execute()->count() ); } catch ( Throwable $e ) {}
	}
	return $out;
}
/** Rows for one source: [ [email, vals], … ]. */
function cbm_book_source_rows( $key ) {
	global $wpdb;
	$rows = array();
	if ( 'wp_users' === $key ) {
		foreach ( get_users( array( 'fields' => array( 'ID', 'user_email', 'display_name' ), 'number' => 20000 ) ) as $u ) {
			$f = (string) get_user_meta( $u->ID, 'first_name', true ); $l = (string) get_user_meta( $u->ID, 'last_name', true );
			if ( '' === $f && '' === $l ) list( $f, $l ) = cbm_split_name( $u->display_name );
			$rows[] = array( $u->user_email, array( 'first' => $f, 'last' => $l, 'source' => 'WordPress user' ) );
		}
	} elseif ( 'give' === $key ) {
		$meta = $wpdb->prefix . 'give_donormeta';
		$has  = cbm_book_table_ok( $meta );
		foreach ( $wpdb->get_results( "SELECT id, email, name, phone FROM {$wpdb->prefix}give_donors WHERE email <> '' LIMIT 50000", ARRAY_A ) as $d ) {
			$f = $l = '';
			if ( $has ) { $f = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $meta WHERE donor_id = %d AND meta_key = '_give_donor_first_name' LIMIT 1", $d['id'] ) ); $l = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $meta WHERE donor_id = %d AND meta_key = '_give_donor_last_name' LIMIT 1", $d['id'] ) ); }
			if ( '' === $f && '' === $l ) list( $f, $l ) = cbm_split_name( $d['name'] );
			$rows[] = array( $d['email'], array( 'first' => $f, 'last' => $l, 'phone' => (string) $d['phone'], 'source' => 'GiveWP donor' ) );
		}
	} elseif ( 'woo' === $key ) {
		foreach ( $wpdb->get_results( "SELECT email, first_name, last_name, city, state, postcode FROM {$wpdb->prefix}wc_customer_lookup WHERE email <> '' LIMIT 50000", ARRAY_A ) as $c )
			$rows[] = array( $c['email'], array( 'first' => $c['first_name'], 'last' => $c['last_name'], 'city' => $c['city'], 'state' => $c['state'], 'zip' => $c['postcode'], 'source' => 'WooCommerce customer' ) );
	} elseif ( 'civi' === $key && cbm_civi_installed() ) {
		try {
			$d = function ( $v ) { return html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ); };
			foreach ( \Civi\Api4\Email::get( false )->addSelect( 'email', 'on_hold', 'contact_id.first_name', 'contact_id.last_name', 'contact_id.job_title', 'contact_id.organization_name', 'contact_id.contact_type', 'contact_id.birth_date', 'contact_id.is_opt_out', 'contact_id.do_not_email' )
				->addWhere( 'is_primary', '=', true )->addWhere( 'contact_id.is_deleted', '=', false )->addWhere( 'contact_id.is_deceased', '=', false )->setLimit( 50000 )->execute() as $x )
				$rows[] = array( $x['email'], array( 'first' => $d( $x['contact_id.first_name'] ), 'last' => $d( $x['contact_id.last_name'] ), 'title' => $d( $x['contact_id.job_title'] ), 'org' => $d( $x['contact_id.organization_name'] ),
					'birth' => (string) $x['contact_id.birth_date'], 'status' => ( $x['contact_id.is_opt_out'] || $x['contact_id.do_not_email'] ) ? 'optout' : ( $x['on_hold'] ? 'hold' : '' ), 'source' => 'CiviCRM' ) );
		} catch ( Throwable $e ) {}
	}
	return $rows;
}
/** A spreadsheet saved as CSV: the first row names the columns (any order, common names understood). */
function cbm_book_csv_rows( $csv ) {
	$csv = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $csv );
	$lines = preg_split( '/\r\n|\n|\r/', $csv );
	$sep   = substr_count( (string) ( $lines[0] ?? '' ), ';' ) > substr_count( (string) ( $lines[0] ?? '' ), ',' ) ? ';' : ( false !== strpos( (string) ( $lines[0] ?? '' ), "\t" ) ? "\t" : ',' );
	$fh = fopen( 'php://temp', 'r+' ); fwrite( $fh, $csv ); rewind( $fh );
	$head = fgetcsv( $fh, 0, $sep, '"', '\\' );
	if ( ! $head ) return array( array(), 'The file is empty.' );
	$map = array( 'email' => '/^e-?mail( address)?$|^email ?1$|^primary email/', 'first' => '/^first( name)?$|^given( name)?$|^first_name$/', 'last' => '/^last( name)?$|^surname$|^family( name)?$|^last_name$/',
		'name' => '/^(full )?name$|^display name$|^contact$/', 'title' => '/^title$|^prefix$|^job title$/', 'org' => '/^org(ani[sz]ation)?$|^company$|^employer$|^business$/',
		'phone' => '/^phone|^mobile|^cell|^telephone/', 'street' => '/^street|^address( ?1| line 1)?$/', 'city' => '/^city$|^town$/', 'state' => '/^state|^province|^region$/',
		'zip' => '/^zip|^post(al)? ?code/', 'birth' => '/^birth|^dob$|^date of birth/', 'hebrew' => '/^hebrew name$/', 'note' => '/^notes?$|^comments?$/', 'groups' => '/^groups?$|^tags?$|^lists?$/' );
	$col = array();
	foreach ( $head as $i => $h ) { $h = strtolower( trim( (string) $h ) ); foreach ( $map as $k => $re ) if ( ! isset( $col[ $k ] ) && preg_match( $re, $h ) ) { $col[ $k ] = $i; break; } }
	if ( ! isset( $col['email'] ) ) {
		fclose( $fh );
		return array( array(), 'No email column was found. The first row should name the columns, for example: Email, First name, Last name.' );
	}
	$rows = array();
	while ( false !== ( $r = fgetcsv( $fh, 0, $sep, '"', '\\' ) ) ) {
		$g = function ( $k ) use ( $r, $col ) { return isset( $col[ $k ] ) ? trim( (string) ( $r[ $col[ $k ] ] ?? '' ) ) : ''; };
		$e = strtolower( $g( 'email' ) );
		if ( ! is_email( $e ) ) continue;
		$v = array( 'source' => 'Imported' );
		foreach ( array( 'first', 'last', 'title', 'org', 'phone', 'street', 'city', 'state', 'zip', 'birth', 'hebrew', 'note' ) as $k ) if ( '' !== $g( $k ) ) $v[ $k ] = $g( $k );
		if ( empty( $v['first'] ) && empty( $v['last'] ) && '' !== $g( 'name' ) ) { list( $f, $l, $t ) = cbm_split_name( $g( 'name' ) ); $v['first'] = $f; $v['last'] = $l; if ( $t && empty( $v['title'] ) ) $v['title'] = $t; }
		if ( '' !== $g( 'groups' ) ) $v['_groups'] = array_filter( array_map( 'trim', preg_split( '/[;|]/', $g( 'groups' ) ) ) );
		$rows[] = array( $e, $v );
	}
	fclose( $fh );
	return array( $rows, '' );
}

/* ---------- REST: the Contacts screen ---------- */
add_action( 'rest_api_init', function () {
	$r = function ( $path, $method, $cb ) { register_rest_route( 'cbmail/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => 'cbm_can' ) ); };
	$r( '/book', 'GET', 'cbm_r_book' );
	$r( '/book/one', 'GET', 'cbm_r_book_one' );
	$r( '/book/save', 'POST', 'cbm_r_book_save' );
	$r( '/book/delete', 'POST', 'cbm_r_book_delete' );
	$r( '/book/sources', 'GET', function () { return cbm_book_sources(); } );
	$r( '/book/import', 'POST', 'cbm_r_book_import' );
	$r( '/book/export', 'GET', 'cbm_r_book_export' );
} );

function cbm_r_book( WP_REST_Request $req ) {
	global $wpdb;
	$q = trim( (string) $req['q'] ); $page = max( 1, (int) $req['page'] ); $per = 50; $group = trim( (string) $req['group'] );
	$where = array( '1=1' ); $args = array();
	if ( '' !== $q ) {
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$where[] = "(email LIKE %s OR CONCAT(first, ' ', last) LIKE %s OR org LIKE %s OR phone LIKE %s OR city LIKE %s)";
		array_push( $args, $like, $like, $like, $like, $like );
	}
	if ( '' !== $group && function_exists( 'cbm_groups' ) ) {
		$g = cbm_groups()[ cbm_group_key( $group ) ] ?? null;
		$em = $g ? array_keys( (array) $g['people'] ) : array();
		if ( ! $em ) return array( 'rows' => array(), 'total' => 0, 'page' => 1, 'per' => $per, 'groups' => cbm_book_group_list() );
		$where[] = 'email IN (' . implode( ',', array_fill( 0, count( $em ), '%s' ) ) . ')';
		$args = array_merge( $args, $em );
	}
	if ( 'hold' === $req['status'] || 'optout' === $req['status'] ) { $where[] = 'status = %s'; $args[] = (string) $req['status']; }
	$w = implode( ' AND ', $where );
	$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbm_book_t() . " WHERE $w", $args ) ) : $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_book_t() . " WHERE $w" ) );
	$sql  = 'SELECT id, email, first, last, title, org, phone, city, state, status, created FROM ' . cbm_book_t() . " WHERE $w ORDER BY (last = '' AND first = ''), last, first, email LIMIT %d OFFSET %d";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
	$ea = function_exists( 'cbm_eng_all' ) ? cbm_eng_all() : array();
	foreach ( $rows as &$x ) { $x['id'] = (int) $x['id']; $x['name'] = cbm_book_name( $x ); if ( ! empty( $ea[ $x['email'] ]['got'] ) && function_exists( 'cbm_eng_brief' ) ) $x['eng'] = cbm_eng_brief( $ea[ $x['email'] ] ); }
	return array( 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'all' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbm_book_t() ), 'groups' => cbm_book_group_list() );
}
function cbm_book_group_list() {
	$out = array();
	if ( function_exists( 'cbm_groups' ) ) foreach ( cbm_groups() as $g ) $out[] = array( 'label' => $g['label'], 'n' => count( (array) $g['people'] ) );
	usort( $out, function ( $a, $b ) { return strnatcasecmp( $a['label'], $b['label'] ); } );
	return $out;
}
function cbm_r_book_one( WP_REST_Request $req ) {
	$r = (int) $req['id'] ? cbm_book_get_id( (int) $req['id'] ) : cbm_book_get( (string) $req['email'] );
	if ( ! $r ) return new WP_Error( 'cbm', 'Not in Contacts.', array( 'status' => 404 ) );
	return cbm_book_person( $r['email'] );
}
function cbm_r_book_save( WP_REST_Request $req ) {
	global $wpdb;
	$email = strtolower( sanitize_email( (string) $req['email'] ) );
	if ( ! is_email( $email ) ) return new WP_Error( 'cbm', 'Enter a valid email address.', array( 'status' => 400 ) );
	$id  = (int) $req['id'];
	$old = $id ? cbm_book_get_id( $id ) : null;
	$dup = cbm_book_get( $email );
	if ( $dup && ( ! $old || (int) $dup['id'] !== (int) $old['id'] ) ) return new WP_Error( 'cbm', $email . ' is already in Contacts (' . ( cbm_book_name( $dup ) ?: $email ) . ').', array( 'status' => 400 ) );
	$vals = array();
	foreach ( cbm_book_fields() as $k ) if ( 'source' !== $k && null !== $req[ $k ] ) $vals[ $k ] = $req[ $k ];
	if ( $old && $old['email'] !== $email ) { // a new address for the same person: groups follow
		$wpdb->update( cbm_book_t(), array( 'email' => $email ), array( 'id' => (int) $old['id'] ) );
		$was = cbm_book_groups_of( $old['email'] );
		cbm_book_set_groups( $old['email'], array(), '' );
		if ( null === $req['groups'] ) cbm_book_set_groups( $email, $was, '' );
	}
	if ( ! $old ) $vals['source'] = 'Added by hand';
	$id = cbm_book_save( $email, $vals );
	if ( null !== $req['groups'] ) cbm_book_set_groups( $email, is_array( $req['groups'] ) ? $req['groups'] : explode( ',', (string) $req['groups'] ), cbm_book_name( cbm_book_get( $email ) ) );
	if ( function_exists( 'cbm_actlog' ) ) cbm_actlog( $old ? 'contact-edit' : 'contact-add', array( 'email' => $email ) );
	return cbm_book_person( $email );
}
function cbm_r_book_delete( WP_REST_Request $req ) {
	global $wpdb;
	$r = cbm_book_get_id( (int) $req['id'] );
	if ( ! $r ) return new WP_Error( 'cbm', 'Not in Contacts.', array( 'status' => 404 ) );
	$wpdb->delete( cbm_book_t(), array( 'id' => (int) $r['id'] ) );
	cbm_book_set_groups( $r['email'], array(), '' );
	return array( 'ok' => true, 'row' => $r ); // the row comes back so the app can offer Undo
}
function cbm_r_book_import( WP_REST_Request $req ) {
	if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
	$src = sanitize_key( (string) $req['source'] );
	if ( 'csv' === $src ) { list( $rows, $err ) = cbm_book_csv_rows( (string) $req['csv'] ); if ( $err ) return new WP_Error( 'cbm', $err, array( 'status' => 400 ) ); }
	else $rows = cbm_book_source_rows( $src );
	$group = trim( sanitize_text_field( (string) $req['group'] ) );
	$add = $upd = 0; $per_group = array();
	foreach ( $rows as $r ) {
		list( $e, $v ) = $r;
		$e = strtolower( trim( $e ) );
		if ( ! is_email( $e ) ) continue;
		$had = (bool) cbm_book_get( $e );
		$gs  = (array) ( $v['_groups'] ?? array() ); unset( $v['_groups'] );
		cbm_book_save( $e, $v, true );
		if ( $had ) $upd++; else $add++;
		if ( '' !== $group ) $gs[] = $group;
		foreach ( $gs as $gl ) $per_group[ $gl ][ $e ] = cbm_book_name( $v );
	}
	if ( $per_group && function_exists( 'cbm_groups' ) ) {
		$g = cbm_groups();
		foreach ( $per_group as $label => $people ) {
			$label = mb_substr( trim( $label ), 0, 60 ); $k = cbm_group_key( $label );
			if ( empty( $g[ $k ] ) ) $g[ $k ] = array( 'label' => $label, 'created' => current_time( 'mysql' ), 'people' => array() );
			foreach ( $people as $e => $n ) if ( ! isset( $g[ $k ]['people'][ $e ] ) ) $g[ $k ]['people'][ $e ] = $n;
			$g[ $k ]['updated'] = current_time( 'mysql' );
		}
		update_option( 'cbm_groups', $g, false );
	}
	if ( function_exists( 'cbm_actlog' ) ) cbm_actlog( 'contacts-import', array( 'source' => $src, 'added' => $add, 'updated' => $upd ) );
	return array( 'added' => $add, 'matched' => $upd, 'total' => count( $rows ) );
}
function cbm_r_book_export() {
	global $wpdb;
	$cols = array( 'email', 'first', 'last', 'title', 'org', 'phone', 'street', 'city', 'state', 'zip', 'birth', 'hebrew', 'note', 'status', 'source', 'created' );
	$head = array( 'Email', 'First name', 'Last name', 'Title', 'Organization', 'Phone', 'Street', 'City', 'State', 'Zip', 'Birthday', 'Hebrew name', 'Notes', 'Status', 'Source', 'Added', 'Groups' );
	$fh = fopen( 'php://temp', 'r+' );
	fputcsv( $fh, $head, ',', '"', '\\' );
	$gr = array();
	if ( function_exists( 'cbm_groups' ) ) foreach ( cbm_groups() as $g ) foreach ( array_keys( (array) $g['people'] ) as $e ) $gr[ $e ][] = $g['label'];
	foreach ( $wpdb->get_results( 'SELECT ' . implode( ',', $cols ) . ' FROM ' . cbm_book_t() . ' ORDER BY last, first, email', ARRAY_A ) as $r ) {
		$line = array_values( $r ); $line[] = implode( '; ', $gr[ $r['email'] ] ?? array() );
		fputcsv( $fh, array_map( function ( $v ) { return preg_match( '/^[=+\-@]/', (string) $v ) ? "'" . $v : $v; }, $line ), ',', '"', '\\' ); // no spreadsheet formulas
	}
	rewind( $fh ); $csv = stream_get_contents( $fh ); fclose( $fh );
	return array( 'csv' => $csv, 'name' => 'contacts-' . wp_date( 'Y-m-d' ) . '.csv' );
}
