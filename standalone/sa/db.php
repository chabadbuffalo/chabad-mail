<?php
/**
 * Chabad Mail without WordPress: the database ($wpdb), on MySQL / MariaDB through mysqli,
 * with the same methods WordPress has (prepare, get_results, insert, update…), and dbDelta() for the tables.
 */
defined( 'CBM_SA_DIR' ) || exit;

class wpdb {
	public $prefix = '';
	public $base_prefix = '';
	public $options, $users, $usermeta, $posts = '', $postmeta = '';
	public $insert_id = 0;
	public $rows_affected = 0;
	public $num_rows = 0;
	public $last_error = '';
	public $last_query = '';
	public $last_result = array();
	public $charset = 'utf8mb4';
	public $collate = '';
	public $show_errors = false;
	public $suppress_errors = false;
	public $dbh;
	public $ready = false;

	public function __construct( $user, $pass, $name, $host, $prefix ) {
		mysqli_report( MYSQLI_REPORT_OFF );
		$port = null; $socket = null;
		if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) { $host = $m[1]; $port = (int) $m[2]; }
		elseif ( preg_match( '/^(.*):(\/.+)$/', $host, $m ) ) { $host = '' !== $m[1] ? $m[1] : 'localhost'; $socket = $m[2]; }
		$this->dbh = mysqli_init();
		if ( ! @mysqli_real_connect( $this->dbh, $host, $user, $pass, $name, $port, $socket ) ) {
			$this->last_error = mysqli_connect_error() ? mysqli_connect_error() : 'Could not connect to the database.';
			return;
		}
		if ( ! mysqli_set_charset( $this->dbh, 'utf8mb4' ) ) { mysqli_set_charset( $this->dbh, 'utf8' ); $this->charset = 'utf8'; }
		$this->collate = 'utf8mb4' === $this->charset ? 'utf8mb4_unicode_ci' : 'utf8_general_ci';
		@mysqli_query( $this->dbh, "SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', ''), 'ONLY_FULL_GROUP_BY', ''), 'STRICT_TRANS_TABLES', '')" );
		@mysqli_query( $this->dbh, "SET time_zone = '+00:00'" );
		$this->ready = true;
		$this->set_prefix( $prefix );
	}
	public function set_prefix( $p ) {
		$this->prefix = $this->base_prefix = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $p );
		$this->options  = $this->prefix . 'options';
		$this->users    = $this->prefix . 'users';
		$this->usermeta = $this->prefix . 'usermeta';
		$this->posts    = $this->prefix . 'posts';     // not used without WordPress; the tables are never there
		$this->postmeta = $this->prefix . 'postmeta';
	}
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET ' . $this->charset . ( $this->collate ? ' COLLATE ' . $this->collate : '' ); }
	public function db_version() { return preg_replace( '/[^0-9.].*/', '', (string) mysqli_get_server_info( $this->dbh ) ); }
	public function db_server_info() { return (string) mysqli_get_server_info( $this->dbh ); }
	public function suppress_errors( $s = true ) { $o = $this->suppress_errors; $this->suppress_errors = (bool) $s; return $o; }
	public function show_errors( $s = true ) { $o = $this->show_errors; $this->show_errors = (bool) $s; return $o; }
	public function hide_errors() { return $this->show_errors( false ); }

	public function _real_escape( $s ) { return mysqli_real_escape_string( $this->dbh, (string) $s ); }
	public function _escape( $d ) { return is_array( $d ) ? array_map( array( $this, '_escape' ), $d ) : $this->_real_escape( $d ); }
	public function escape( $d ) { return $this->_escape( $d ); }
	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }

	/** %s %d %f %i (and %1$s …), %% for a percent sign. Like WordPress: strings are quoted. */
	public function prepare( $query, ...$args ) {
		if ( null === $query ) return null;
		if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) $args = $args[0];
		$query = (string) $query;
		$i = 0;
		$out = preg_replace_callback( '/%(?:(\d+)\$)?(%|[sdFfi])/', function ( $m ) use ( &$i, $args ) {
			if ( '%' === $m[2] ) return '%';
			$idx = '' !== $m[1] ? (int) $m[1] - 1 : $i++;
			$v = $args[ $idx ] ?? null;
			switch ( $m[2] ) {
				case 'd': return (string) (int) $v;
				case 'f': case 'F': return sprintf( '%F', (float) $v );
				case 'i': return '`' . str_replace( '`', '``', (string) $v ) . '`';
				default: return "'" . $this->_real_escape( is_scalar( $v ) || null === $v ? (string) $v : '' ) . "'";
			}
		}, $query );
		return $out;
	}

	public function query( $query ) {
		if ( ! $this->ready ) return false;
		$this->last_error = ''; $this->last_result = array(); $this->num_rows = 0; $this->rows_affected = 0;
		$this->last_query = $query;
		$r = @mysqli_query( $this->dbh, (string) $query );
		if ( false === $r ) {
			$this->last_error = mysqli_error( $this->dbh );
			if ( ! $this->suppress_errors ) error_log( 'Chabad Mail database error: ' . $this->last_error . ' — in: ' . substr( (string) $query, 0, 300 ) );
			return false;
		}
		if ( preg_match( '/^\s*(create|alter|truncate|drop)\s/i', $query ) ) return true;
		if ( preg_match( '/^\s*(insert|delete|update|replace)\s/i', $query ) ) {
			$this->rows_affected = mysqli_affected_rows( $this->dbh );
			if ( preg_match( '/^\s*(insert|replace)\s/i', $query ) ) $this->insert_id = (int) mysqli_insert_id( $this->dbh );
			return $this->rows_affected;
		}
		if ( $r instanceof mysqli_result ) {
			while ( $row = mysqli_fetch_object( $r ) ) $this->last_result[] = $row;
			mysqli_free_result( $r );
			$this->num_rows = count( $this->last_result );
			return $this->num_rows;
		}
		return true;
	}
	public function get_results( $query = null, $output = OBJECT ) {
		if ( $query && false === $this->query( $query ) ) return null;
		$out = array();
		foreach ( $this->last_result as $row ) {
			if ( OBJECT === $output ) $out[] = $row;
			elseif ( OBJECT_K === $output ) { $v = get_object_vars( $row ); $k = reset( $v ); if ( ! isset( $out[ $k ] ) ) $out[ $k ] = $row; }
			elseif ( ARRAY_A === $output ) $out[] = get_object_vars( $row );
			elseif ( ARRAY_N === $output ) $out[] = array_values( get_object_vars( $row ) );
		}
		return $out;
	}
	public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
		if ( $query && false === $this->query( $query ) ) return null;
		if ( ! isset( $this->last_result[ $y ] ) ) return null;
		$row = $this->last_result[ $y ];
		if ( ARRAY_A === $output ) return get_object_vars( $row );
		if ( ARRAY_N === $output ) return array_values( get_object_vars( $row ) );
		return $row;
	}
	public function get_var( $query = null, $x = 0, $y = 0 ) {
		if ( $query && false === $this->query( $query ) ) return null;
		if ( ! isset( $this->last_result[ $y ] ) ) return null;
		$v = array_values( get_object_vars( $this->last_result[ $y ] ) );
		return isset( $v[ $x ] ) && '' !== $v[ $x ] ? $v[ $x ] : ( isset( $v[ $x ] ) ? $v[ $x ] : null );
	}
	public function get_col( $query = null, $x = 0 ) {
		if ( $query && false === $this->query( $query ) ) return array();
		$out = array();
		foreach ( $this->last_result as $row ) { $v = array_values( get_object_vars( $row ) ); $out[] = $v[ $x ] ?? null; }
		return $out;
	}

	private function fmt( $data, $format ) {
		$f = (array) $format; $i = 0; $out = array();
		foreach ( $data as $k => $v ) {
			$fm = $f ? ( $f[ $i ] ?? $f[0] ) : ( is_int( $v ) ? '%d' : ( is_float( $v ) ? '%f' : '%s' ) );
			$i++;
			$out[ $k ] = null === $v ? 'NULL' : $this->prepare( $fm, $v );
		}
		return $out;
	}
	private function write( $type, $table, $data, $format ) {
		$v = $this->fmt( $data, $format );
		$cols = '`' . implode( '`,`', array_keys( $v ) ) . '`';
		return $this->query( "$type INTO `$table` ($cols) VALUES (" . implode( ',', $v ) . ')' );
	}
	public function insert( $table, $data, $format = null ) { return $this->write( 'INSERT', $table, $data, $format ); }
	public function replace( $table, $data, $format = null ) { return $this->write( 'REPLACE', $table, $data, $format ); }
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( ! is_array( $data ) || ! is_array( $where ) ) return false;
		$set = array(); foreach ( $this->fmt( $data, $format ) as $k => $v ) $set[] = "`$k` = $v";
		$w = array(); foreach ( $this->fmt( $where, $where_format ) as $k => $v ) $w[] = 'NULL' === $v ? "`$k` IS NULL" : "`$k` = $v";
		return $this->query( "UPDATE `$table` SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $w ) );
	}
	public function delete( $table, $where, $where_format = null ) {
		if ( ! is_array( $where ) ) return false;
		$w = array(); foreach ( $this->fmt( $where, $where_format ) as $k => $v ) $w[] = 'NULL' === $v ? "`$k` IS NULL" : "`$k` = $v";
		return $this->query( "DELETE FROM `$table` WHERE " . implode( ' AND ', $w ) );
	}
	public function check_connection( $die = true ) { return $this->ready && @mysqli_ping( $this->dbh ); }
	public function flush() { $this->last_result = array(); $this->last_query = ''; $this->last_error = ''; }
}

/**
 * Make or bring up to date a table from its CREATE TABLE text (WordPress's dbDelta, simpler):
 * a missing table is made; a table that is there gets any missing columns and keys.
 */
function dbDelta( $queries = '', $execute = true ) {
	global $wpdb;
	$out = array();
	foreach ( (array) ( is_array( $queries ) ? $queries : array_filter( array_map( 'trim', explode( ';', (string) $queries ) ) ) ) as $q ) {
		if ( ! preg_match( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?\s*\((.*)\)([^)]*)$/is', trim( $q ), $m ) ) { if ( trim( $q ) ) $wpdb->query( $q ); continue; }
		$table = $m[1];
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( ! $exists ) {
			$sql = preg_replace( '/PRIMARY KEY\s+\(/i', 'PRIMARY KEY (', trim( $q ) );
			$wpdb->query( $sql );
			$out[ $table ] = 'Created table ' . $table;
			continue;
		}
		$have = array();
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `$table`" ) as $c ) $have[ strtolower( $c->Field ) ] = 1;
		$keys = array();
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `$table`" ) as $k ) $keys[ strtolower( $k->Key_name ) ] = 1;
		foreach ( preg_split( '/,\s*\n/', $m[2] ) as $line ) {
			$line = trim( trim( $line ), ',' );
			if ( '' === $line ) continue;
			if ( preg_match( '/^PRIMARY\s+KEY/i', $line ) ) continue;
			if ( preg_match( '/^(UNIQUE\s+KEY|UNIQUE\s+INDEX|KEY|INDEX|FULLTEXT\s+KEY|FULLTEXT)\s+`?([A-Za-z0-9_]+)`?\s*(\(.+\))$/i', $line, $k ) ) {
				if ( ! isset( $keys[ strtolower( $k[2] ) ] ) ) { $wpdb->query( "ALTER TABLE `$table` ADD " . strtoupper( preg_replace( '/\s+/', ' ', $k[1] ) ) . " `{$k[2]}` {$k[3]}" ); $out[] = "Added key {$k[2]} to $table"; }
				continue;
			}
			if ( preg_match( '/^`?([A-Za-z0-9_]+)`?\s+(.+)$/s', $line, $c ) && ! isset( $have[ strtolower( $c[1] ) ] ) ) {
				$wpdb->query( "ALTER TABLE `$table` ADD COLUMN `{$c[1]}` {$c[2]}" );
				$out[] = "Added column {$c[1]} to $table";
			}
		}
	}
	return $out;
}

/** The tables this layer needs (Chabad Mail makes its own). */
function cbm_sa_core_tables() {
	global $wpdb;
	$c = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$wpdb->options} (
  option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  option_name varchar(191) NOT NULL DEFAULT '',
  option_value longtext NOT NULL,
  autoload varchar(20) NOT NULL DEFAULT 'yes',
  PRIMARY KEY  (option_id),
  UNIQUE KEY option_name (option_name),
  KEY autoload (autoload)
) $c;" );
	dbDelta( "CREATE TABLE {$wpdb->users} (
  ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_login varchar(191) NOT NULL DEFAULT '',
  user_pass varchar(255) NOT NULL DEFAULT '',
  user_email varchar(191) NOT NULL DEFAULT '',
  display_name varchar(250) NOT NULL DEFAULT '',
  user_registered datetime NOT NULL,
  PRIMARY KEY  (ID),
  UNIQUE KEY user_login (user_login),
  KEY user_email (user_email)
) $c;" );
	dbDelta( "CREATE TABLE {$wpdb->usermeta} (
  umeta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  meta_key varchar(191) DEFAULT NULL,
  meta_value longtext,
  PRIMARY KEY  (umeta_id),
  KEY user_id (user_id),
  KEY meta_key (meta_key)
) $c;" );
	$GLOBALS['cbm_sa_opt_miss'] = array();
	update_option( 'cbm_sa_db', CBM_SA_DB, true );
}
