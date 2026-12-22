<?php
/**
 * Chabad Mail without WordPress: the small part of WordPress that Chabad Mail uses, written again on its own.
 * Same function names and the same behavior, so the cb-mail folder runs unchanged in both places.
 * Data lives in MySQL / MariaDB tables: {prefix}options, {prefix}users, {prefix}usermeta, plus Chabad Mail's own.
 */
defined( 'CBM_SA_DIR' ) || exit;

define( 'CBM_STANDALONE', true );
if ( ! defined( 'WPINC' ) ) define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'YEAR_IN_SECONDS', 31536000 );
define( 'OBJECT', 'OBJECT' );
define( 'OBJECT_K', 'OBJECT_K' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );

/* ================= hooks ================= */
$GLOBALS['cbm_sa_hooks'] = array();
$GLOBALS['cbm_sa_did']   = array();
$GLOBALS['cbm_sa_cur']   = array();

function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['cbm_sa_hooks'][ $tag ][ (int) $prio ][] = array( $cb, (int) $args );
	return true;
}
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return add_filter( $tag, $cb, $prio, $args ); }
function has_filter( $tag, $cb = false ) {
	if ( empty( $GLOBALS['cbm_sa_hooks'][ $tag ] ) ) return false;
	if ( false === $cb ) return true;
	foreach ( $GLOBALS['cbm_sa_hooks'][ $tag ] as $p => $L ) foreach ( $L as $h ) if ( $h[0] === $cb ) return $p;
	return false;
}
function has_action( $tag, $cb = false ) { return has_filter( $tag, $cb ); }
function remove_filter( $tag, $cb, $prio = 10 ) {
	if ( empty( $GLOBALS['cbm_sa_hooks'][ $tag ][ $prio ] ) ) return false;
	foreach ( $GLOBALS['cbm_sa_hooks'][ $tag ][ $prio ] as $i => $h ) {
		if ( $h[0] === $cb ) { unset( $GLOBALS['cbm_sa_hooks'][ $tag ][ $prio ][ $i ] ); return true; }
	}
	return false;
}
function remove_action( $tag, $cb, $prio = 10 ) { return remove_filter( $tag, $cb, $prio ); }
function remove_all_actions( $tag, $prio = false ) {
	if ( false === $prio ) unset( $GLOBALS['cbm_sa_hooks'][ $tag ] );
	else unset( $GLOBALS['cbm_sa_hooks'][ $tag ][ $prio ] );
	return true;
}
function remove_all_filters( $tag, $prio = false ) { return remove_all_actions( $tag, $prio ); }
function cbm_sa_run_hooks( $tag, $args, $filter ) {
	$GLOBALS['cbm_sa_did'][ $tag ] = ( $GLOBALS['cbm_sa_did'][ $tag ] ?? 0 ) + 1;
	if ( empty( $GLOBALS['cbm_sa_hooks'][ $tag ] ) ) return $filter ? $args[0] : null;
	$GLOBALS['cbm_sa_cur'][] = $tag;
	$prios = array_keys( $GLOBALS['cbm_sa_hooks'][ $tag ] );
	sort( $prios );
	$done = array();
	// a callback may add more callbacks for the same hook while it runs: those run too, in order
	while ( true ) {
		$next = null;
		foreach ( $prios as $p ) if ( ! isset( $done[ $p ] ) ) { $next = $p; break; }
		if ( null === $next ) break;
		$done[ $next ] = 1;
		$i = 0;
		while ( true ) {
			$L = $GLOBALS['cbm_sa_hooks'][ $tag ][ $next ] ?? array();
			$keys = array_keys( $L );
			if ( $i >= count( $keys ) ) break;
			$h = $L[ $keys[ $i++ ] ];
			$r = call_user_func_array( $h[0], array_slice( $args, 0, max( 0, $h[1] ) ) );
			if ( $filter ) $args[0] = $r;
		}
		$prios = array_keys( $GLOBALS['cbm_sa_hooks'][ $tag ] ?? array() );
		sort( $prios );
	}
	array_pop( $GLOBALS['cbm_sa_cur'] );
	return $filter ? $args[0] : null;
}
function apply_filters( $tag, $value, ...$more ) { return cbm_sa_run_hooks( $tag, array_merge( array( $value ), $more ), true ); }
function apply_filters_ref_array( $tag, $args ) { return cbm_sa_run_hooks( $tag, $args, true ); }
function do_action( $tag, ...$args ) { cbm_sa_run_hooks( $tag, $args, false ); }
function do_action_ref_array( $tag, $args ) { cbm_sa_run_hooks( $tag, $args, false ); }
function did_action( $tag ) { return (int) ( $GLOBALS['cbm_sa_did'][ $tag ] ?? 0 ); }
function current_filter() { $c = $GLOBALS['cbm_sa_cur']; return $c ? end( $c ) : false; }
function current_action() { return current_filter(); }
function doing_action( $tag = null ) { return null === $tag ? ! empty( $GLOBALS['cbm_sa_cur'] ) : in_array( $tag, $GLOBALS['cbm_sa_cur'], true ); }
function __return_true() { return true; }
function __return_false() { return false; }
function __return_empty_array() { return array(); }
function __return_null() { return null; }

$GLOBALS['cbm_sa_activation'] = array();
function register_activation_hook( $file, $cb ) { $GLOBALS['cbm_sa_activation'][] = $cb; }
function register_deactivation_hook( $file, $cb ) {}
function register_uninstall_hook( $file, $cb ) {}

/* ================= errors ================= */
class WP_Error {
	public $errors = array();
	public $error_data = array();
	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' === $code ) return;
		$this->add( $code, $message, $data );
	}
	public function add( $code, $message, $data = '' ) {
		$this->errors[ $code ][] = $message;
		if ( '' !== $data && null !== $data ) $this->error_data[ $code ] = $data;
	}
	public function get_error_codes() { return array_keys( $this->errors ); }
	public function get_error_code() { $c = $this->get_error_codes(); return $c ? $c[0] : ''; }
	public function get_error_messages( $code = '' ) {
		if ( '' === $code ) { $a = array(); foreach ( $this->errors as $m ) $a = array_merge( $a, $m ); return $a; }
		return $this->errors[ $code ] ?? array();
	}
	public function get_error_message( $code = '' ) {
		if ( '' === $code ) $code = $this->get_error_code();
		$m = $this->errors[ $code ] ?? array();
		return $m ? $m[0] : '';
	}
	public function get_error_data( $code = '' ) {
		if ( '' === $code ) $code = $this->get_error_code();
		return $this->error_data[ $code ] ?? null;
	}
	public function add_data( $data, $code = '' ) {
		if ( '' === $code ) $code = $this->get_error_code();
		$this->error_data[ $code ] = $data;
	}
	public function has_errors() { return ! empty( $this->errors ); }
	public function remove( $code ) { unset( $this->errors[ $code ], $this->error_data[ $code ] ); }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }

/* ================= options + transients ================= */
$GLOBALS['cbm_sa_opt'] = array();      // loaded values (and known misses as a special marker)
$GLOBALS['cbm_sa_opt_miss'] = array();

function maybe_serialize( $v ) { return ( is_array( $v ) || is_object( $v ) || is_bool( $v ) || null === $v || is_serialized( $v ) ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) {
	if ( ! is_serialized( $v ) ) return $v;
	$u = @unserialize( trim( $v ), array( 'allowed_classes' => array( 'stdClass' ) ) );
	return ( false === $u && 'b:0;' !== trim( $v ) ) ? $v : $u;
}
function is_serialized( $data ) {
	if ( ! is_string( $data ) ) return false;
	$data = trim( $data );
	if ( 'N;' === $data ) return true;
	if ( strlen( $data ) < 4 || ':' !== $data[1] ) return false;
	return (bool) preg_match( '/^(?:[aOs]:\d+:.*[;}]|[bid]:[0-9.E+-]+;)$/s', $data );
}
function cbm_sa_load_options() {
	global $wpdb;
	$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')" );
	foreach ( (array) $rows as $r ) $GLOBALS['cbm_sa_opt'][ $r->option_name ] = maybe_unserialize( $r->option_value );
}
function get_option( $name, $default = false ) {
	global $wpdb;
	$name = trim( (string) $name );
	if ( '' === $name ) return $default;
	if ( array_key_exists( $name, $GLOBALS['cbm_sa_opt'] ) ) return $GLOBALS['cbm_sa_opt'][ $name ];
	if ( isset( $GLOBALS['cbm_sa_opt_miss'][ $name ] ) ) return cbm_sa_core_option( $name, $default );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
	if ( ! $row ) { $GLOBALS['cbm_sa_opt_miss'][ $name ] = 1; return cbm_sa_core_option( $name, $default ); }
	return $GLOBALS['cbm_sa_opt'][ $name ] = maybe_unserialize( $row->option_value );
}
/** WordPress options Chabad Mail reads that have a fixed answer here. */
function cbm_sa_core_option( $name, $default ) {
	switch ( $name ) {
		case 'active_plugins': return array();
		case 'permalink_structure': return '/%postname%/';
		case 'home': case 'siteurl': return home_url();
		case 'gmt_offset': return 0;
		case 'timezone_string': return 'UTC';
		case 'date_format': return 'F j, Y';
		case 'time_format': return 'g:i a';
	}
	return $default;
}
function update_option( $name, $value, $autoload = null ) {
	global $wpdb;
	$name = trim( (string) $name );
	if ( '' === $name ) return false;
	if ( is_object( $value ) ) $value = clone $value;
	$had = array_key_exists( $name, $GLOBALS['cbm_sa_opt'] ) || ( ! isset( $GLOBALS['cbm_sa_opt_miss'][ $name ] ) && null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name=%s", $name ) ) );
	if ( $had && array_key_exists( $name, $GLOBALS['cbm_sa_opt'] ) && $GLOBALS['cbm_sa_opt'][ $name ] === $value ) return false;
	$auto = null === $autoload ? 'yes' : ( ( false === $autoload || 'no' === $autoload || 'off' === $autoload ) ? 'no' : 'yes' );
	$ser  = maybe_serialize( $value );
	if ( $had && null === $autoload ) $r = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s", $ser, $name ) );
	else $r = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value=VALUES(option_value), autoload=VALUES(autoload)", $name, $ser, $auto ) );
	if ( false === $r ) return false;
	$GLOBALS['cbm_sa_opt'][ $name ] = $value;
	unset( $GLOBALS['cbm_sa_opt_miss'][ $name ] );
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( false !== get_option( $name, false ) || array_key_exists( $name, $GLOBALS['cbm_sa_opt'] ) ) return false;
	return update_option( $name, $value, $autoload );
}
function delete_option( $name ) {
	global $wpdb;
	unset( $GLOBALS['cbm_sa_opt'][ $name ] );
	$GLOBALS['cbm_sa_opt_miss'][ $name ] = 1;
	return (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s", $name ) );
}
function set_transient( $k, $v, $exp = 0 ) {
	$exp = (int) $exp;
	if ( $exp ) update_option( '_transient_timeout_' . $k, time() + $exp, false );
	else delete_option( '_transient_timeout_' . $k );
	return update_option( '_transient_' . $k, $v, $exp ? false : null ) || true;
}
function get_transient( $k ) {
	$t = get_option( '_transient_timeout_' . $k, false );
	if ( false !== $t && (int) $t < time() ) { delete_option( '_transient_' . $k ); delete_option( '_transient_timeout_' . $k ); return false; }
	return get_option( '_transient_' . $k, false );
}
function delete_transient( $k ) { delete_option( '_transient_timeout_' . $k ); return delete_option( '_transient_' . $k ); }
function set_site_transient( $k, $v, $e = 0 ) { return set_transient( 'site_' . $k, $v, $e ); }
function get_site_transient( $k ) { return get_transient( 'site_' . $k ); }
function delete_site_transient( $k ) { return delete_transient( 'site_' . $k ); }
/** Old transients are removed once a day (WordPress does the same). */
function cbm_sa_clean_transients() {
	global $wpdb;
	$now = time();
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', $now ) );
	foreach ( (array) $names as $n ) { $k = substr( $n, 19 ); delete_option( '_transient_' . $k ); delete_option( $n ); }
}

/* object cache: this request only */
$GLOBALS['cbm_sa_cache'] = array();
function wp_cache_get( $k, $g = '', $force = false, &$found = null ) {
	$found = isset( $GLOBALS['cbm_sa_cache'][ $g ] ) && array_key_exists( $k, $GLOBALS['cbm_sa_cache'][ $g ] );
	return $found ? $GLOBALS['cbm_sa_cache'][ $g ][ $k ] : false;
}
function wp_cache_set( $k, $v, $g = '', $exp = 0 ) { $GLOBALS['cbm_sa_cache'][ $g ][ $k ] = $v; return true; }
function wp_cache_add( $k, $v, $g = '', $exp = 0 ) { if ( isset( $GLOBALS['cbm_sa_cache'][ $g ][ $k ] ) ) return false; return wp_cache_set( $k, $v, $g ); }
function wp_cache_delete( $k, $g = '' ) { unset( $GLOBALS['cbm_sa_cache'][ $g ][ $k ] ); return true; }

/* ================= addresses ================= */
function cbm_sa_base() { return rtrim( (string) CBM_SA_URL, '/' ); }
function home_url( $path = '', $scheme = null ) {
	$u = cbm_sa_base();
	if ( '' !== (string) $path ) $u .= '/' . ltrim( (string) $path, '/' );
	return $u;
}
function site_url( $path = '', $scheme = null ) { return home_url( $path ); }
function network_home_url( $path = '' ) { return home_url( $path ); }
function admin_url( $path = '' ) { return home_url( '/admin/' . ltrim( (string) $path, '/' ) ); }
function rest_url( $path = '' ) { return home_url( '/wp-json/' . ltrim( (string) $path, '/' ) ); }
function get_rest_url( $blog = null, $path = '' ) { return rest_url( $path ); }
function cbm_sa_rel( $file ) {
	$f = str_replace( '\\', '/', (string) $file );
	$pl = str_replace( '\\', '/', (string) realpath( CBM_SA_PLUGIN ) );
	if ( '' !== $pl && 0 === strpos( $f, $pl . '/' ) ) return 'cb-mail/' . substr( $f, strlen( $pl ) + 1 ); // the plugin folder, even through a link
	$b = str_replace( '\\', '/', CBM_SA_DIR );
	return 0 === strpos( $f, $b . '/' ) ? substr( $f, strlen( $b ) + 1 ) : basename( $f );
}
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . '/'; }
function plugin_dir_url( $file ) { $d = dirname( cbm_sa_rel( $file ) ); return home_url( '/' . ( '.' === $d ? '' : $d . '/' ) ); }
function plugins_url( $path = '', $file = '' ) {
	$base = '' !== $file ? rtrim( plugin_dir_url( $file ), '/' ) : home_url();
	return $base . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
}
function plugin_basename( $file ) { return cbm_sa_rel( $file ); }
function is_ssl() {
	if ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) return true;
	if ( '443' === (string) ( $_SERVER['SERVER_PORT'] ?? '' ) ) return true;
	if ( 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) ) ) return true;
	return false !== strpos( (string) ( $_SERVER['HTTP_CF_VISITOR'] ?? '' ), 'https' );
}
function is_admin() { return defined( 'CBM_SA_ADMIN' ); }
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return defined( 'DOING_CRON' ); }
function wp_is_json_request() { return false !== strpos( (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' ), 'json' ); }
function get_bloginfo( $show = '' ) {
	switch ( $show ) {
		case 'name': case '': return (string) get_option( 'blogname', 'Chabad Mail' );
		case 'url': case 'wpurl': return home_url();
		case 'admin_email': return (string) get_option( 'admin_email', '' );
		case 'charset': return 'UTF-8';
		case 'language': return 'en-US';
		case 'version': return CBM_SA_VER;
	}
	return '';
}
function bloginfo( $show = '' ) { echo esc_html( get_bloginfo( $show ) ); }
function get_site_icon_url( $size = 512, $url = '' ) { return home_url( '/cb-mail/icons/icon-192-v3.png' ); }
function get_theme_mod( $name, $default = false ) { return $default; }
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) { return false; }
function wp_upload_dir() {
	$dir = CBM_SA_DIR . '/uploads';
	if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
	return array( 'path' => $dir, 'url' => home_url( '/uploads' ), 'subdir' => '', 'basedir' => $dir, 'baseurl' => home_url( '/uploads' ), 'error' => false );
}

/* ================= redirects + responses ================= */
function status_header( $code, $desc = '' ) {
	if ( headers_sent() ) return;
	http_response_code( (int) $code );
}
function nocache_headers() {
	if ( headers_sent() ) return;
	header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
	header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
	header_remove( 'Last-Modified' );
}
function wp_redirect( $location, $status = 302, $by = '' ) {
	$location = apply_filters( 'wp_redirect', $location, $status );
	if ( ! $location ) return false;
	$location = preg_replace( '|[^a-z0-9-~+_.?#=&;,/:%!*\[\]()@]|i', '', str_replace( ' ', '%20', (string) $location ) );
	if ( ! headers_sent() ) header( 'Location: ' . $location, true, (int) $status );
	return true;
}
function wp_validate_redirect( $location, $fallback = '' ) {
	$location = trim( (string) $location );
	if ( 0 === strpos( $location, '//' ) ) $location = 'http:' . $location;
	$host = strtolower( (string) parse_url( $location, PHP_URL_HOST ) );
	if ( '' === $host && preg_match( '#^/(?!/)#', $location ) ) return $location; // same site
	$ok = apply_filters( 'allowed_redirect_hosts', array( strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) ) ), $host );
	return ( '' !== $host && in_array( $host, $ok, true ) ) ? $location : $fallback;
}
function wp_safe_redirect( $location, $status = 302, $by = '' ) {
	return wp_redirect( wp_validate_redirect( $location, admin_url() ), $status );
}
function wp_die( $message = '', $title = '', $args = array() ) {
	if ( is_wp_error( $message ) ) $message = $message->get_error_message();
	if ( is_int( $title ) ) { $args = array( 'response' => $title ); $title = ''; }
	$code = (int) ( ( is_array( $args ) ? ( $args['response'] ?? 0 ) : 0 ) ?: 500 );
	if ( ! headers_sent() ) { status_header( $code ); header( 'Content-Type: text/html; charset=utf-8' ); nocache_headers(); }
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ? $title : 'Chabad Mail' ) . '</title>'
		. '<style>body{font:16px/1.5 -apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f6f8fc;color:#202124;margin:0;padding:40px 16px}main{max-width:560px;margin:0 auto;background:#fff;border-radius:16px;padding:28px 30px;box-shadow:0 1px 3px rgba(0,0,0,.12)}a{color:#8b1e3f}</style></head><body><main>'
		. ( $title ? '<h1 style="font-size:22px;margin:0 0 10px">' . esc_html( $title ) . '</h1>' : '' ) . '<p>' . $message . '</p><p><a href="' . esc_url( home_url( '/mail' ) ) . '">Back to Chabad Mail</a></p></main></body></html>';
	exit;
}
function wp_send_json( $data, $status = null ) {
	if ( ! headers_sent() ) { header( 'Content-Type: application/json; charset=UTF-8' ); if ( $status ) status_header( $status ); }
	echo wp_json_encode( $data );
	exit;
}
function wp_send_json_success( $data = null, $status = null ) { wp_send_json( array( 'success' => true, 'data' => $data ), $status ); }
function wp_send_json_error( $data = null, $status = null ) { wp_send_json( array( 'success' => false, 'data' => $data ), $status ); }

/* ================= text ================= */
function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	$j = json_encode( $data, $options, $depth );
	if ( false === $j && ( JSON_ERROR_UTF8 === json_last_error() ) ) $j = json_encode( cbm_sa_utf8( $data ), $options, $depth );
	return $j;
}
function cbm_sa_utf8( $d ) {
	if ( is_string( $d ) ) return mb_check_encoding( $d, 'UTF-8' ) ? $d : mb_convert_encoding( $d, 'UTF-8', 'ISO-8859-1' );
	if ( is_array( $d ) ) { foreach ( $d as $k => $v ) $d[ $k ] = cbm_sa_utf8( $v ); return $d; }
	if ( is_object( $d ) ) { foreach ( get_object_vars( $d ) as $k => $v ) $d->$k = cbm_sa_utf8( $v ); return $d; }
	return $d;
}
function wp_check_invalid_utf8( $s, $strip = false ) {
	$s = (string) $s;
	if ( '' === $s || mb_check_encoding( $s, 'UTF-8' ) ) return $s;
	return $strip ? mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : '';
}
function esc_html( $s ) { return htmlspecialchars( wp_check_invalid_utf8( (string) $s ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_attr__( $s, $d = '' ) { return esc_attr( $s ); }
function __( $s, $d = '' ) { return $s; }
function _e( $s, $d = '' ) { echo $s; }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function esc_js( $s ) {
	$s = esc_html( $s );
	$s = preg_replace( '/&#(x)?0*(?(1)27|39);?/i', "'", stripslashes( $s ) );
	$s = str_replace( "\r", '', $s );
	return str_replace( "\n", '\\n', addslashes( $s ) );
}
function wp_allowed_protocols() { return array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' ); }
function esc_url( $url, $protocols = null, $context = 'display' ) {
	$url = trim( (string) $url );
	if ( '' === $url ) return '';
	$url = str_replace( ' ', '%20', $url );
	$url = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );
	if ( '' === $url ) return '';
	if ( 0 !== stripos( $url, 'mailto:' ) ) { $url = str_replace( array( '%0d', '%0a', '%0D', '%0A' ), '', $url ); }
	$url = str_replace( ';//', '://', $url );
	if ( false === strpos( $url, ':' ) && ! in_array( $url[0], array( '/', '#', '?' ), true ) && ! preg_match( '/^[a-z0-9-]+?\.php/i', $url ) ) $url = 'http://' . $url;
	if ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', $url, $m ) ) {
		$p = null === $protocols ? wp_allowed_protocols() : (array) $protocols;
		if ( ! in_array( strtolower( $m[1] ), $p, true ) ) return '';
	}
	if ( 'display' === $context ) {
		$url = str_replace( '&amp;', '&#038;', $url );
		$url = preg_replace( '/&(?!#?\w+;)/', '&#038;', $url );
		$url = str_replace( "'", '&#039;', $url );
	}
	return $url;
}
function esc_url_raw( $url, $protocols = null ) { return esc_url( $url, $protocols, 'db' ); }
function sanitize_url( $url, $protocols = null ) { return esc_url_raw( $url, $protocols ); }
function wp_strip_all_tags( $text, $remove_breaks = false ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	$text = strip_tags( $text );
	if ( $remove_breaks ) $text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
	return trim( $text );
}
function cbm_sa_sanitize( $str, $keep_newlines ) {
	$str = wp_check_invalid_utf8( (string) $str );
	if ( false !== strpos( $str, '<' ) ) {
		$str = preg_replace_callback( '%<[^>]*?((?=<)|>|$)%', function ( $m ) { return false === strpos( $m[0], '>' ) ? esc_html( $m[0] ) : $m[0]; }, $str );
		$str = wp_strip_all_tags( $str, false );
		$str = str_replace( "<\n", "&lt;\n", $str );
	}
	if ( ! $keep_newlines ) $str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
	$str = trim( $str );
	$found = false;
	while ( preg_match( '/%[a-f0-9]{2}/i', $str, $m ) ) { $str = str_replace( $m[0], '', $str ); $found = true; }
	if ( $found ) $str = trim( preg_replace( '/ +/', ' ', $str ) );
	return $str;
}
function sanitize_text_field( $s ) { return is_object( $s ) || is_array( $s ) ? '' : cbm_sa_sanitize( $s, false ); }
function sanitize_textarea_field( $s ) { return is_object( $s ) || is_array( $s ) ? '' : cbm_sa_sanitize( $s, true ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_title( $t ) { $t = strtolower( remove_accents_simple( wp_strip_all_tags( (string) $t ) ) ); $t = preg_replace( '/[^a-z0-9]+/', '-', $t ); return trim( $t, '-' ); }
function remove_accents_simple( $s ) { $t = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $s ); return false === $t ? (string) $s : $t; }
function sanitize_file_name( $name ) {
	$name = remove_accents_simple( (string) $name );
	$name = str_replace( array( '?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+', '’', '«', '»', '”', '“', chr( 0 ) ), '', $name );
	$name = preg_replace( '/[\r\n\t -]+/', '-', $name );
	$name = trim( $name, '.-_' );
	if ( '' === $name ) $name = 'file';
	// a second extension that runs code (file.php.jpg) gets an underscore, like WordPress
	$parts = explode( '.', $name );
	if ( count( $parts ) > 2 ) { $ext = array_pop( $parts ); $first = array_shift( $parts ); $name = $first; foreach ( $parts as $p ) $name .= '.' . $p . ( preg_match( '/^(php\d?|phtml|phar|cgi|pl|py|asp|aspx|jsp|sh|exe|js|html?|svg)$/i', $p ) ? '_' : '' ); $name .= '.' . $ext; }
	return $name;
}
function is_email( $email ) {
	$email = (string) $email;
	if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) return false;
	list( $local, $domain ) = explode( '@', $email, 2 );
	if ( ! preg_match( '/^[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]+$/', $local ) ) return false;
	if ( preg_match( '/\.{2,}/', $domain ) || trim( $domain, " \t\n\r\0\x0B." ) !== $domain ) return false;
	$subs = explode( '.', $domain );
	if ( count( $subs ) < 2 ) return false;
	foreach ( $subs as $s ) { if ( trim( $s, " \t\n\r\0\x0B-" ) !== $s || ! preg_match( '/^[a-z0-9-]+$/i', $s ) ) return false; }
	return $email;
}
function sanitize_email( $email ) {
	$email = (string) $email;
	if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) return '';
	list( $local, $domain ) = explode( '@', $email, 2 );
	$local = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
	if ( '' === $local ) return '';
	$domain = preg_replace( '/\.{2,}/', '', $domain );
	$domain = trim( $domain, " \t\n\r\0\x0B." );
	$subs = array();
	foreach ( explode( '.', $domain ) as $s ) { $s = trim( preg_replace( '/[^a-z0-9-]+/i', '', $s ), " \t\n\r\0\x0B-" ); if ( '' !== $s ) $subs[] = $s; }
	if ( count( $subs ) < 2 ) return '';
	return $local . '@' . implode( '.', $subs );
}
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function stripslashes_deep( $v ) { return wp_unslash( $v ); }
function wp_specialchars_decode( $s, $quote_style = ENT_NOQUOTES ) {
	$s = (string) $s;
	if ( false === strpos( $s, '&' ) ) return $s;
	$map = array( '&amp;' => '&', '&#038;' => '&', '&#38;' => '&', '&lt;' => '<', '&#060;' => '<', '&gt;' => '>', '&#062;' => '>' );
	if ( ENT_QUOTES === $quote_style || 'double' === $quote_style || ENT_COMPAT === $quote_style ) $map += array( '&quot;' => '"', '&#034;' => '"', '&#34;' => '"' );
	if ( ENT_QUOTES === $quote_style || 'single' === $quote_style ) $map += array( '&#039;' => "'", '&#39;' => "'", '&#x27;' => "'" );
	return strtr( $s, $map );
}
function wp_html_excerpt( $str, $count, $more = '' ) {
	$str = wp_strip_all_tags( (string) $str, true );
	$ex  = mb_substr( $str, 0, (int) $count );
	$ex  = preg_replace( '/&[^;\s]{0,6}$/', '', $ex );
	if ( $ex !== $str ) $ex = trim( $ex ) . $more;
	return $ex;
}
function wp_trim_words( $text, $n = 55, $more = '…' ) {
	$w = preg_split( '/[\n\r\t ]+/', wp_strip_all_tags( (string) $text ), $n + 1, PREG_SPLIT_NO_EMPTY );
	if ( count( $w ) > $n ) { array_pop( $w ); return implode( ' ', $w ) . $more; }
	return implode( ' ', $w );
}
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function trailingslashit( $s ) { return untrailingslashit( $s ) . '/'; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, (int) $d ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_parse_args( $args, $defaults = array() ) {
	if ( is_object( $args ) ) $args = get_object_vars( $args );
	elseif ( ! is_array( $args ) ) { parse_str( (string) $args, $a ); $args = $a; }
	return array_merge( (array) $defaults, $args );
}
function wp_list_pluck( $list, $field, $index_key = null ) {
	$out = array();
	foreach ( (array) $list as $k => $v ) {
		$val = is_object( $v ) ? ( $v->$field ?? null ) : ( $v[ $field ] ?? null );
		if ( null === $index_key ) $out[ $k ] = $val;
		else { $ik = is_object( $v ) ? ( $v->$index_key ?? null ) : ( $v[ $index_key ] ?? null ); if ( null === $ik ) $out[] = $val; else $out[ $ik ] = $val; }
	}
	return $out;
}
function add_query_arg( ...$args ) {
	if ( is_array( $args[0] ) ) $uri = $args[1] ?? ( $_SERVER['REQUEST_URI'] ?? '' );
	else $uri = $args[2] ?? ( $_SERVER['REQUEST_URI'] ?? '' );
	$uri = (string) $uri;
	$frag = '';
	if ( false !== ( $h = strpos( $uri, '#' ) ) ) { $frag = substr( $uri, $h ); $uri = substr( $uri, 0, $h ); }
	if ( false !== strpos( $uri, '?' ) ) { list( $base, $query ) = explode( '?', $uri, 2 ); $base .= '?'; }
	elseif ( false !== strpos( $uri, '=' ) && false === strpos( $uri, '/' ) ) { $base = '?'; $query = $uri; }
	else { $base = $uri . '?'; $query = ''; }
	parse_str( $query, $qs );
	$qs = cbm_sa_urlencode_deep( $qs );
	if ( is_array( $args[0] ) ) { foreach ( $args[0] as $k => $v ) $qs[ $k ] = $v; }
	else $qs[ $args[0] ] = $args[1];
	$pairs = array();
	foreach ( $qs as $k => $v ) {
		if ( false === $v || null === $v ) continue;
		if ( is_array( $v ) ) { foreach ( $v as $vk => $vv ) $pairs[] = $k . '[' . $vk . ']=' . $vv; continue; }
		$pairs[] = $k . '=' . $v;
	}
	$ret = trim( $base . implode( '&', $pairs ), '?' );
	$ret = preg_replace( '#=(&|$)#', '$1', $ret );
	return rtrim( $ret, '?' ) . $frag;
}
function cbm_sa_urlencode_deep( $v ) { return is_array( $v ) ? array_map( 'cbm_sa_urlencode_deep', $v ) : urlencode( (string) $v ); }
function remove_query_arg( $key, $uri = false ) {
	$uri = false === $uri ? ( $_SERVER['REQUEST_URI'] ?? '' ) : $uri;
	foreach ( (array) $key as $k ) $uri = add_query_arg( $k, false, $uri );
	return $uri;
}
function selected( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " selected='selected'" : ''; if ( $echo ) echo $r; return $r; }
function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) echo $r; return $r; }
function disabled( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " disabled='disabled'" : ''; if ( $echo ) echo $r; return $r; }
function submit_button( $text = null, $type = 'primary', $name = 'submit', $wrap = true, $other = null ) {
	$cls = array();
	foreach ( (array) explode( ' ', (string) $type ) as $t ) { if ( 'secondary' === $t || 'button-secondary' === $t ) continue; if ( '' !== $t ) $cls[] = 0 === strpos( $t, 'button' ) ? $t : 'button-' . $t; }
	$c = 'button' . ( $cls ? ' ' . implode( ' ', array_unique( $cls ) ) : '' );
	$attr = '';
	if ( is_array( $other ) ) foreach ( $other as $k => $v ) $attr .= ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"'; elseif ( $other ) $attr = ' ' . $other;
	$b = '<input type="submit" name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" class="' . esc_attr( $c ) . '" value="' . esc_attr( null === $text ? 'Save Changes' : $text ) . '"' . $attr . '>';
	echo $wrap ? '<p class="submit">' . $b . '</p>' : $b;
}
function make_clickable( $text ) {
	$parts = preg_split( '/(<[^>]*>)/', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	$in_a = 0; $skip = 0; $out = '';
	foreach ( $parts as $p ) {
		if ( '' !== $p && '<' === $p[0] ) {
			if ( preg_match( '#^<a[\s>]#i', $p ) ) $in_a++;
			elseif ( preg_match( '#^</a>#i', $p ) ) $in_a = max( 0, $in_a - 1 );
			elseif ( preg_match( '#^<(script|style|code|pre)[\s>]#i', $p ) ) $skip++;
			elseif ( preg_match( '#^</(script|style|code|pre)>#i', $p ) ) $skip = max( 0, $skip - 1 );
			$out .= $p; continue;
		}
		if ( $in_a || $skip || '' === trim( $p ) ) { $out .= $p; continue; }
		$p = preg_replace_callback( '#(?<=^|[\s(>\[])((?:https?://|www\.)[^\s<>"\']+)#i', function ( $m ) {
			$url = $m[1]; $tail = '';
			while ( preg_match( '/[.,;:!?)\]]$/', $url ) ) { $tail = substr( $url, -1 ) . $tail; $url = substr( $url, 0, -1 ); }
			$href = 0 === stripos( $url, 'www.' ) ? 'http://' . $url : $url;
			$h = esc_url( $href ); if ( '' === $h ) return $m[0];
			return '<a href="' . $h . '" rel="nofollow">' . esc_html( $url ) . '</a>' . $tail;
		}, $p );
		$p = preg_replace_callback( '#(?<=^|[\s(>\[;])([a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,})#i', function ( $m ) { return '<a href="mailto:' . esc_attr( $m[1] ) . '">' . esc_html( $m[1] ) . '</a>'; }, $p );
		$out .= $p;
	}
	return $out;
}

/* ---------- allowed HTML (wp_kses): post tags, no scripts, no event attributes, safe link types ---------- */
function cbm_sa_kses_tags() {
	static $t = null;
	if ( $t ) return $t;
	$common = array( 'style', 'class', 'id', 'title', 'dir', 'lang', 'align', 'role', 'aria-label', 'aria-hidden' );
	$t = array();
	foreach ( array( 'a', 'abbr', 'acronym', 'address', 'article', 'aside', 'b', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'img', 'ins', 'kbd', 'label', 'li', 'main', 'mark', 'nav', 'ol', 'p', 'picture', 'pre', 'q', 's', 'samp', 'section', 'small', 'source', 'span', 'strike', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr' ) as $tag ) $t[ $tag ] = $common;
	$t['a'] = array_merge( $common, array( 'href', 'target', 'rel', 'name', 'download', 'hreflang' ) );
	$t['img'] = array_merge( $common, array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'border', 'hspace', 'vspace', 'loading' ) );
	$t['source'] = array( 'srcset', 'media', 'type', 'sizes' );
	foreach ( array( 'table', 'td', 'th', 'tr', 'tbody', 'thead', 'tfoot', 'col', 'colgroup' ) as $x ) $t[ $x ] = array_merge( $common, array( 'width', 'height', 'border', 'cellpadding', 'cellspacing', 'bgcolor', 'background', 'valign', 'colspan', 'rowspan', 'span', 'scope', 'nowrap', 'summary', 'abbr', 'headers', 'char', 'charoff', 'rules', 'frame' ) );
	$t['font'] = array_merge( $common, array( 'color', 'face', 'size' ) );
	foreach ( array( 'ol', 'ul', 'li' ) as $x ) $t[ $x ] = array_merge( $common, array( 'type', 'start', 'value', 'reversed' ) );
	foreach ( array( 'blockquote', 'q', 'del', 'ins' ) as $x ) $t[ $x ] = array_merge( $common, array( 'cite', 'datetime' ) );
	$t['time'][] = 'datetime';
	$t['hr'] = array_merge( $common, array( 'size', 'width', 'noshade', 'color' ) );
	$t['div'][] = 'width'; $t['p'][] = 'width';
	return $t;
}
function wp_kses( $html, $allowed = 'post', $protocols = array() ) {
	$html = (string) $html;
	if ( '' === trim( $html ) ) return $html;
	$protocols = $protocols ? $protocols : wp_allowed_protocols();
	$tags = cbm_sa_kses_tags();
	if ( ! class_exists( 'DOMDocument' ) ) return wp_strip_all_tags( $html );
	$doc = new DOMDocument();
	$prev = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><html><body><div id="cbm-kses-root">' . $html . '</div></body></html>', LIBXML_HTML_NODEFDTD | LIBXML_NONET );
	libxml_clear_errors(); libxml_use_internal_errors( $prev );
	$root = $doc->getElementById( 'cbm-kses-root' );
	if ( ! $root ) return wp_strip_all_tags( $html );
	$walk = function ( $node ) use ( &$walk, $tags, $protocols ) {
		for ( $c = $node->firstChild; $c; ) {
			$next = $c->nextSibling;
			if ( XML_COMMENT_NODE === $c->nodeType || XML_PI_NODE === $c->nodeType ) { $node->removeChild( $c ); }
			elseif ( XML_ELEMENT_NODE === $c->nodeType ) {
				$name = strtolower( $c->nodeName );
				if ( in_array( $name, array( 'script', 'style', 'head', 'title', 'iframe', 'object', 'embed', 'applet', 'frame', 'frameset', 'noscript', 'template', 'svg', 'math', 'textarea', 'select', 'button', 'input', 'form', 'meta', 'link', 'base' ), true ) ) { $node->removeChild( $c ); }
				elseif ( ! isset( $tags[ $name ] ) ) { // keep what is inside, drop the tag itself
					$walk( $c );
					while ( $c->firstChild ) $node->insertBefore( $c->firstChild, $c );
					$node->removeChild( $c );
				} else {
					$keep = $tags[ $name ];
					for ( $i = $c->attributes->length - 1; $i >= 0; $i-- ) {
						$a = $c->attributes->item( $i ); $an = strtolower( $a->nodeName ); $v = $a->nodeValue;
						$ok = in_array( $an, $keep, true );
						if ( $ok && in_array( $an, array( 'href', 'src', 'cite', 'background', 'srcset' ), true ) ) {
							$t = preg_replace( '/[\x00-\x20]+/', '', html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
							if ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', $t, $m ) && ! in_array( strtolower( $m[1] ), $protocols, true ) ) $ok = false;
						}
						if ( $ok && 'style' === $an && preg_match( '/expression\s*\(|javascript:|behavio(u)?r\s*:|-moz-binding/i', $v ) ) $ok = false;
						if ( ! $ok ) $c->removeAttribute( $a->nodeName );
					}
					if ( 'a' === $name && '_blank' === $c->getAttribute( 'target' ) && false === stripos( $c->getAttribute( 'rel' ), 'noopener' ) ) $c->setAttribute( 'rel', trim( $c->getAttribute( 'rel' ) . ' noopener' ) );
					$walk( $c );
				}
			}
			$c = $next;
		}
	};
	$walk( $root );
	$out = '';
	foreach ( $root->childNodes as $c ) $out .= $doc->saveHTML( $c );
	return $out;
}
function wp_kses_post( $html ) { return wp_kses( $html, 'post' ); }
function wp_kses_data( $html ) { return wp_kses( $html, 'data' ); }

/* ================= time ================= */
function wp_timezone_string() {
	$tz = (string) get_option( 'timezone_string', '' );
	if ( '' !== $tz ) return $tz;
	$off = (float) get_option( 'gmt_offset', 0 );
	$h = (int) $off; $m = abs( ( $off - $h ) * 60 );
	return sprintf( '%s%02d:%02d', $off < 0 ? '-' : '+', abs( $h ), $m );
}
function wp_timezone() { try { return new DateTimeZone( wp_timezone_string() ); } catch ( Exception $e ) { return new DateTimeZone( 'UTC' ); } }
function current_time( $type, $gmt = false ) {
	if ( 'timestamp' === $type || 'U' === $type ) return $gmt ? time() : time() + (int) ( wp_timezone()->getOffset( new DateTime( 'now' ) ) );
	if ( 'mysql' === $type ) $type = 'Y-m-d H:i:s';
	return $gmt ? gmdate( $type ) : ( new DateTime( 'now', wp_timezone() ) )->format( $type );
}
function current_datetime() { return new DateTimeImmutable( 'now', wp_timezone() ); }
function wp_date( $format, $ts = null, $tz = null ) {
	$d = new DateTime( '@' . ( null === $ts ? time() : (int) $ts ) );
	$d->setTimezone( $tz instanceof DateTimeZone ? $tz : wp_timezone() );
	return $d->format( $format );
}
function date_i18n( $format, $ts = false, $gmt = false ) { return wp_date( $format, false === $ts ? null : $ts ); }
function get_date_from_gmt( $date, $format = 'Y-m-d H:i:s' ) {
	try { $d = new DateTime( (string) $date, new DateTimeZone( 'UTC' ) ); } catch ( Exception $e ) { return gmdate( $format, 0 ); }
	return $d->setTimezone( wp_timezone() )->format( $format );
}
function get_gmt_from_date( $date, $format = 'Y-m-d H:i:s' ) {
	try { $d = new DateTime( (string) $date, wp_timezone() ); } catch ( Exception $e ) { return gmdate( $format, 0 ); }
	return $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( $format );
}
function mysql2date( $format, $date ) { $t = strtotime( (string) $date ); return false === $t ? false : ( 'U' === $format ? $t : wp_date( $format, $t ) ); }

/* ================= files ================= */
function wp_mkdir_p( $dir ) {
	$dir = rtrim( (string) $dir, '/\\' );
	if ( '' === $dir ) return false;
	if ( is_dir( $dir ) ) return true;
	return @mkdir( $dir, 0755, true ) || is_dir( $dir );
}
function wp_tempnam( $name = '', $dir = '' ) {
	$dir = $dir ? $dir : get_temp_dir();
	$base = preg_replace( '/[^A-Za-z0-9_-]/', '', pathinfo( (string) $name, PATHINFO_FILENAME ) );
	return tempnam( $dir, ( $base ? $base : 'cbm' ) . '-' );
}
function get_temp_dir() {
	foreach ( array( ini_get( 'upload_tmp_dir' ), sys_get_temp_dir(), CBM_SA_DIR . '/data/tmp' ) as $d ) {
		if ( $d && ( is_dir( $d ) || wp_mkdir_p( $d ) ) && is_writable( $d ) ) return rtrim( $d, '/\\' ) . '/';
	}
	return '/tmp/';
}
function wp_get_mime_types() {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg', 'gif' => 'image/gif', 'png' => 'image/png', 'bmp' => 'image/bmp', 'tiff|tif' => 'image/tiff', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'heic' => 'image/heic', 'heif' => 'image/heif', 'avif' => 'image/avif',
		'asf|asx' => 'video/x-ms-asf', 'wmv' => 'video/x-ms-wmv', 'avi' => 'video/avi', 'mov|qt' => 'video/quicktime', 'mpeg|mpg|mpe' => 'video/mpeg', 'mp4|m4v' => 'video/mp4', 'ogv' => 'video/ogg', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska', '3gp|3gpp' => 'video/3gpp',
		'txt|asc|c|cc|h|srt' => 'text/plain', 'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values', 'ics' => 'text/calendar', 'rtx' => 'text/richtext', 'vtt' => 'text/vtt', 'vcf' => 'text/vcard',
		'mp3|m4a|m4b' => 'audio/mpeg', 'aac' => 'audio/aac', 'ra|ram' => 'audio/x-realaudio', 'wav' => 'audio/wav', 'ogg|oga' => 'audio/ogg', 'flac' => 'audio/flac', 'mid|midi' => 'audio/midi', 'wma' => 'audio/x-ms-wma',
		'rtf' => 'application/rtf', 'pdf' => 'application/pdf', 'tar' => 'application/x-tar', 'zip' => 'application/zip', 'gz|gzip' => 'application/x-gzip', 'rar' => 'application/rar', '7z' => 'application/x-7z-compressed',
		'doc' => 'application/msword', 'pot|pps|ppt' => 'application/vnd.ms-powerpoint', 'xla|xls|xlt|xlw' => 'application/vnd.ms-excel', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'dotx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'ppsx' => 'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
		'odt' => 'application/vnd.oasis.opendocument.text', 'odp' => 'application/vnd.oasis.opendocument.presentation', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'odg' => 'application/vnd.oasis.opendocument.graphics',
		'key' => 'application/vnd.apple.keynote', 'numbers' => 'application/vnd.apple.numbers', 'pages' => 'application/vnd.apple.pages', 'psd' => 'application/octet-stream', 'xps' => 'application/vnd.ms-xpsdocument', 'epub' => 'application/epub+zip', 'eml' => 'message/rfc822',
	);
}
function get_allowed_mime_types( $user = null ) { return apply_filters( 'upload_mimes', wp_get_mime_types(), $user ); }
function wp_check_filetype( $filename, $mimes = null ) {
	$mimes = empty( $mimes ) ? get_allowed_mime_types() : $mimes;
	foreach ( $mimes as $ext => $type ) {
		if ( preg_match( '!\.(' . $ext . ')$!i', (string) $filename, $m ) ) return array( 'ext' => strtolower( $m[1] ), 'type' => $type );
	}
	return array( 'ext' => false, 'type' => false );
}

/* ================= random + salts ================= */
function wp_generate_password( $length = 12, $special = true, $extra = false ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	if ( $special ) $chars .= '!@#$%^&*()';
	if ( $extra ) $chars .= '-_ []{}<>~`+=,.;:/?|';
	$p = ''; $n = strlen( $chars ) - 1;
	for ( $i = 0; $i < $length; $i++ ) $p .= $chars[ random_int( 0, $n ) ];
	return $p;
}
function wp_rand( $min = 0, $max = 0 ) { return random_int( (int) $min, (int) ( $max ? $max : PHP_INT_MAX ) ); }
function wp_salt( $scheme = 'auth' ) { return hash_hmac( 'sha256', 'cbm-sa-salt|' . $scheme, CBM_SA_KEY ); }
function wp_hash( $data, $scheme = 'auth' ) { return hash_hmac( 'md5', (string) $data, wp_salt( $scheme ) ); }
function wp_hash_password( $pw ) { return password_hash( (string) $pw, PASSWORD_DEFAULT ); }
function wp_check_password( $pw, $hash, $uid = '' ) {
	$hash = (string) $hash;
	if ( '' === $hash ) return false;
	if ( strlen( $hash ) <= 32 ) return hash_equals( $hash, md5( (string) $pw ) ); // never written by Chabad Mail; old imports only
	return password_verify( (string) $pw, $hash );
}

/* ================= users ================= */
class CBM_SA_User {
	public $ID = 0, $user_login = '', $user_email = '', $user_pass = '', $display_name = '', $user_registered = '', $roles = array(), $caps = array();
	public $data;
	public function __construct( $row = null ) {
		if ( ! $row ) { $this->data = new stdClass(); return; }
		foreach ( (array) $row as $k => $v ) $this->$k = $v;
		$this->ID = (int) $this->ID;
		$this->roles = array( 'administrator' );
		$this->data = (object) (array) $row;
	}
	public function exists() { return $this->ID > 0; }
	public function has_cap( $cap ) { return $this->exists(); } // everyone who can sign in runs Chabad Mail
	public function __get( $k ) {
		if ( 'first_name' === $k || 'last_name' === $k || 'nickname' === $k ) return (string) get_user_meta( $this->ID, $k, true );
		return null;
	}
	public function __isset( $k ) { return in_array( $k, array( 'first_name', 'last_name', 'nickname' ), true ); }
}
class WP_User extends CBM_SA_User {}
$GLOBALS['cbm_sa_users'] = array();
function cbm_sa_user_row( $field, $value ) {
	global $wpdb;
	$col = array( 'id' => 'ID', 'ID' => 'ID', 'login' => 'user_login', 'email' => 'user_email' )[ $field ] ?? '';
	if ( ! $col ) return false;
	if ( 'ID' === $col && isset( $GLOBALS['cbm_sa_users'][ (int) $value ] ) ) return $GLOBALS['cbm_sa_users'][ (int) $value ];
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->users} WHERE $col = %s LIMIT 1", (string) $value ) );
	if ( ! $row ) return false;
	return $GLOBALS['cbm_sa_users'][ (int) $row->ID ] = new WP_User( $row );
}
function get_userdata( $id ) { return (int) $id > 0 ? cbm_sa_user_row( 'ID', (int) $id ) : false; }
function get_user_by( $field, $value ) { return cbm_sa_user_row( $field, $value ); }
function get_users( $args = array() ) {
	global $wpdb;
	$a = wp_parse_args( $args, array( 'fields' => 'all', 'number' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'include' => array(), 'search' => '' ) );
	$order = in_array( strtolower( (string) $a['orderby'] ), array( 'display_name', 'user_email', 'user_login', 'user_registered' ), true ) ? $a['orderby'] : 'ID';
	$sql = "SELECT * FROM {$wpdb->users}";
	if ( $a['include'] ) $sql .= ' WHERE ID IN (' . implode( ',', array_map( 'intval', (array) $a['include'] ) ) . ')';
	$sql .= " ORDER BY $order " . ( 'DESC' === strtoupper( (string) $a['order'] ) ? 'DESC' : 'ASC' );
	if ( (int) $a['number'] > 0 ) $sql .= ' LIMIT ' . (int) $a['number'];
	$out = array();
	foreach ( (array) $wpdb->get_results( $sql ) as $r ) {
		if ( 'ID' === $a['fields'] || 'ids' === $a['fields'] ) { $out[] = (int) $r->ID; continue; }
		if ( is_array( $a['fields'] ) ) { $o = new stdClass(); foreach ( $a['fields'] as $f ) $o->$f = 'ID' === $f ? (int) $r->ID : ( $r->$f ?? null ); $out[] = $o; continue; }
		$out[] = $GLOBALS['cbm_sa_users'][ (int) $r->ID ] = new WP_User( $r );
	}
	return $out;
}
function count_users() {
	global $wpdb;
	$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
	return array( 'total_users' => $n, 'avail_roles' => array( 'administrator' => $n ) );
}
function get_user_meta( $uid, $key = '', $single = false ) {
	global $wpdb;
	if ( '' === $key ) {
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id=%d", (int) $uid ) ) as $r ) $out[ $r->meta_key ][] = maybe_unserialize( $r->meta_value );
		return $out;
	}
	$k = 'um:' . (int) $uid . ':' . $key;
	if ( ! isset( $GLOBALS['cbm_sa_cache']['um'][ $k ] ) ) {
		$GLOBALS['cbm_sa_cache']['um'][ $k ] = array_map( 'maybe_unserialize', (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id", (int) $uid, (string) $key ) ) );
	}
	$v = $GLOBALS['cbm_sa_cache']['um'][ $k ];
	return $single ? ( $v ? $v[0] : '' ) : $v;
}
function update_user_meta( $uid, $key, $value ) {
	global $wpdb;
	unset( $GLOBALS['cbm_sa_cache']['um'][ 'um:' . (int) $uid . ':' . $key ] );
	$id = $wpdb->get_var( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key=%s LIMIT 1", (int) $uid, (string) $key ) );
	if ( $id ) return false !== $wpdb->update( $wpdb->usermeta, array( 'meta_value' => maybe_serialize( $value ) ), array( 'umeta_id' => (int) $id ) );
	return (bool) $wpdb->insert( $wpdb->usermeta, array( 'user_id' => (int) $uid, 'meta_key' => (string) $key, 'meta_value' => maybe_serialize( $value ) ) );
}
function add_user_meta( $uid, $key, $value, $unique = false ) { return update_user_meta( $uid, $key, $value ); }
function delete_user_meta( $uid, $key, $value = '' ) {
	global $wpdb;
	unset( $GLOBALS['cbm_sa_cache']['um'][ 'um:' . (int) $uid . ':' . $key ] );
	return (bool) $wpdb->delete( $wpdb->usermeta, array( 'user_id' => (int) $uid, 'meta_key' => (string) $key ) );
}
/** Add someone who can sign in. Returns the new ID or a WP_Error. */
function cbm_sa_add_user( $name, $email, $pw ) {
	global $wpdb;
	$email = sanitize_email( $email );
	if ( ! is_email( $email ) ) return new WP_Error( 'email', 'That email address doesn’t look right.' );
	if ( get_user_by( 'email', $email ) ) return new WP_Error( 'email', 'Someone with that email can already sign in.' );
	if ( strlen( (string) $pw ) < 10 ) return new WP_Error( 'pw', 'The password needs at least 10 characters.' );
	$name = sanitize_text_field( $name );
	$login = strtolower( $email );
	$ok = $wpdb->insert( $wpdb->users, array( 'user_login' => $login, 'user_email' => $email, 'user_pass' => wp_hash_password( $pw ), 'display_name' => '' !== $name ? $name : $email, 'user_registered' => gmdate( 'Y-m-d H:i:s' ) ) );
	if ( ! $ok ) return new WP_Error( 'db', 'Could not save: ' . $wpdb->last_error );
	$id = (int) $wpdb->insert_id;
	$p = preg_split( '/\s+/', $name, 2 );
	update_user_meta( $id, 'first_name', $p[0] ?? '' );
	update_user_meta( $id, 'last_name', $p[1] ?? '' );
	return $id;
}

/* ---------- who is signed in ---------- */
$GLOBALS['cbm_sa_uid'] = null;
function cbm_sa_auth_cookie_name() { return 'cbm_sa_' . substr( hash( 'sha256', home_url() ), 0, 10 ); }
function wp_set_auth_cookie( $uid, $remember = false, $secure = '' ) {
	$u = get_userdata( $uid );
	if ( ! $u ) return;
	$exp = time() + ( $remember ? 30 * DAY_IN_SECONDS : 2 * DAY_IN_SECONDS );
	$tok = wp_generate_password( 32, false );
	$val = $u->ID . '|' . $exp . '|' . $tok . '|' . hash_hmac( 'sha256', $u->ID . '|' . $exp . '|' . $tok, wp_salt( 'logged_in' ) . substr( $u->user_pass, 8, 4 ) );
	$o = array( 'expires' => $remember ? $exp : 0, 'path' => '/', 'secure' => '' === $secure ? is_ssl() : (bool) $secure, 'httponly' => true, 'samesite' => 'Lax' );
	setcookie( cbm_sa_auth_cookie_name(), $val, $o );
	$_COOKIE[ cbm_sa_auth_cookie_name() ] = $val;
}
function wp_clear_auth_cookie() {
	setcookie( cbm_sa_auth_cookie_name(), '', array( 'expires' => time() - YEAR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	unset( $_COOKIE[ cbm_sa_auth_cookie_name() ] );
}
function wp_validate_auth_cookie( $cookie = '', $scheme = '' ) {
	$c = '' !== $cookie ? $cookie : (string) ( $_COOKIE[ cbm_sa_auth_cookie_name() ] ?? '' );
	$p = explode( '|', $c );
	if ( 4 !== count( $p ) || (int) $p[1] < time() ) return false;
	$u = get_userdata( (int) $p[0] );
	if ( ! $u ) return false;
	$want = hash_hmac( 'sha256', $u->ID . '|' . $p[1] . '|' . $p[2], wp_salt( 'logged_in' ) . substr( $u->user_pass, 8, 4 ) );
	return hash_equals( $want, $p[3] ) ? $u->ID : false;
}
function cbm_sa_cookie_token() { $p = explode( '|', (string) ( $_COOKIE[ cbm_sa_auth_cookie_name() ] ?? '' ) ); return $p[2] ?? ''; }
function wp_set_current_user( $id, $name = '' ) { $GLOBALS['cbm_sa_uid'] = (int) $id; return wp_get_current_user(); }
function get_current_user_id() {
	if ( null === $GLOBALS['cbm_sa_uid'] ) {
		$GLOBALS['cbm_sa_uid'] = 0; // while the filter runs (it may ask who is signed in)
		$GLOBALS['cbm_sa_uid'] = (int) apply_filters( 'determine_current_user', (int) wp_validate_auth_cookie() );
	}
	return (int) $GLOBALS['cbm_sa_uid'];
}
function wp_get_current_user() { $id = get_current_user_id(); $u = $id ? get_userdata( $id ) : false; return $u ? $u : new WP_User(); }
function is_user_logged_in() { return get_current_user_id() > 0 && (bool) get_userdata( get_current_user_id() ); }
function current_user_can( $cap, ...$args ) { return is_user_logged_in(); }
function user_can( $user, $cap ) { $u = is_object( $user ) ? $user : get_userdata( (int) $user ); return $u && $u->ID > 0 && (bool) get_userdata( $u->ID ); }
function wp_authenticate( $login, $pw ) {
	$login = trim( (string) $login );
	$u = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', strtolower( $login ) );
	if ( ! $u && ! is_email( $login ) ) $u = get_user_by( 'login', $login );
	if ( ! $u || ! wp_check_password( $pw, $u->user_pass ) ) return new WP_Error( 'incorrect_password', 'That username or password isn’t right.' );
	if ( 0 === strpos( (string) $u->user_pass, '$' ) && password_needs_rehash( $u->user_pass, PASSWORD_DEFAULT ) ) { global $wpdb; $wpdb->update( $wpdb->users, array( 'user_pass' => wp_hash_password( $pw ) ), array( 'ID' => $u->ID ) ); }
	return $u;
}
function auth_redirect() {
	if ( is_user_logged_in() ) return;
	wp_redirect( home_url( '/mail' ) );
	exit;
}
function wp_login_url( $redirect = '' ) { return home_url( '/mail' ); }
function wp_logout_url( $redirect = '' ) { return home_url( '/mail?signout=1' ); }

/* ---------- nonces ---------- */
function wp_nonce_tick() { return (int) ceil( time() / ( DAY_IN_SECONDS / 2 ) ); }
function wp_create_nonce( $action = -1 ) {
	$uid = get_current_user_id();
	return substr( wp_hash( wp_nonce_tick() . '|' . $action . '|' . $uid . '|' . cbm_sa_cookie_token(), 'nonce' ), -12, 10 );
}
function wp_verify_nonce( $nonce, $action = -1 ) {
	$nonce = (string) $nonce;
	if ( '' === $nonce ) return false;
	$uid = get_current_user_id(); $tok = cbm_sa_cookie_token(); $i = wp_nonce_tick();
	if ( hash_equals( substr( wp_hash( $i . '|' . $action . '|' . $uid . '|' . $tok, 'nonce' ), -12, 10 ), $nonce ) ) return 1;
	if ( hash_equals( substr( wp_hash( ( $i - 1 ) . '|' . $action . '|' . $uid . '|' . $tok, 'nonce' ), -12, 10 ), $nonce ) ) return 2;
	return false;
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
	$f = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . wp_create_nonce( $action ) . '">';
	if ( $echo ) echo $f;
	return $f;
}
function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) { return add_query_arg( $name, wp_create_nonce( $action ), str_replace( '&amp;', '&', $url ) ); }
function check_admin_referer( $action = -1, $name = '_wpnonce' ) {
	$ok = wp_verify_nonce( (string) ( $_REQUEST[ $name ] ?? '' ), $action );
	if ( ! $ok ) wp_die( 'This page was open too long, or the link is not valid. Go back, reload the page and try again.', 'Please try again', array( 'response' => 403 ) );
	return $ok;
}
function check_ajax_referer( $action = -1, $name = false, $die = true ) { return check_admin_referer( $action, $name ? $name : '_wpnonce' ); }

/* ================= web requests (curl) ================= */
function wp_remote_request( $url, $args = array() ) {
	$a = wp_parse_args( $args, array( 'method' => 'GET', 'timeout' => 5, 'redirection' => 5, 'headers' => array(), 'body' => null, 'sslverify' => true, 'user-agent' => 'ChabadMail/' . ( defined( 'CBM_VER' ) ? CBM_VER : '2' ) . '; ' . home_url(), 'blocking' => true, 'stream' => false, 'filename' => null, 'decompress' => true ) );
	if ( ! function_exists( 'curl_init' ) ) return new WP_Error( 'http_request_failed', 'This server has no curl (PHP extension), so Chabad Mail cannot reach other sites.' );
	$ch = curl_init();
	$method = strtoupper( (string) $a['method'] );
	$h = array();
	$headers = is_array( $a['headers'] ) ? $a['headers'] : array();
	if ( is_string( $a['headers'] ) ) foreach ( preg_split( '/\r?\n/', $a['headers'] ) as $l ) if ( strpos( $l, ':' ) ) { list( $k, $v ) = explode( ':', $l, 2 ); $headers[ trim( $k ) ] = trim( $v ); }
	foreach ( $headers as $k => $v ) $h[] = $k . ': ' . $v;
	$body = $a['body'];
	if ( is_array( $body ) || is_object( $body ) ) { $body = http_build_query( (array) $body, '', '&' ); if ( ! preg_grep( '/^content-type:/i', $h ) ) $h[] = 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8'; }
	$opt = array(
		CURLOPT_URL => (string) $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_USERAGENT => (string) $a['user-agent'],
		CURLOPT_CONNECTTIMEOUT => max( 1, (int) ceil( (float) $a['timeout'] ) ), CURLOPT_TIMEOUT_MS => max( 1, (int) round( (float) $a['timeout'] * 1000 ) ),
		CURLOPT_FOLLOWLOCATION => (int) $a['redirection'] > 0, CURLOPT_MAXREDIRS => max( 0, (int) $a['redirection'] ),
		CURLOPT_SSL_VERIFYPEER => (bool) $a['sslverify'], CURLOPT_SSL_VERIFYHOST => $a['sslverify'] ? 2 : 0, CURLOPT_ENCODING => $a['decompress'] ? '' : null,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
	);
	if ( 'GET' === $method ) $opt[ CURLOPT_HTTPGET ] = true;
	elseif ( 'HEAD' === $method ) $opt[ CURLOPT_NOBODY ] = true;
	else { $opt[ CURLOPT_CUSTOMREQUEST ] = $method; if ( null !== $body ) $opt[ CURLOPT_POSTFIELDS ] = (string) $body; elseif ( 'POST' === $method ) $opt[ CURLOPT_POSTFIELDS ] = ''; }
	if ( defined( 'CURLOPT_REDIR_PROTOCOLS' ) ) $opt[ CURLOPT_REDIR_PROTOCOLS ] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
	if ( ! $a['blocking'] ) { $opt[ CURLOPT_TIMEOUT_MS ] = 500; $opt[ CURLOPT_NOSIGNAL ] = 1; }
	curl_setopt_array( $ch, $opt );
	$raw = curl_exec( $ch );
	if ( ! $a['blocking'] ) { curl_close( $ch ); return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => false, 'message' => false ), 'cookies' => array() ); }
	if ( false === $raw ) { $e = curl_error( $ch ); curl_close( $ch ); return new WP_Error( 'http_request_failed', $e ? $e : 'The request failed.' ); }
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$hs   = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	curl_close( $ch );
	$head = substr( $raw, 0, $hs ); $resp = (string) substr( $raw, $hs );
	$blocks = preg_split( "/\r?\n\r?\n/", trim( $head ) ); $last = end( $blocks );
	$rh = array(); $msg = '';
	foreach ( preg_split( '/\r?\n/', (string) $last ) as $i => $l ) {
		if ( 0 === $i ) { $msg = trim( (string) preg_replace( '#^HTTP/\S+\s+\d+\s*#', '', $l ) ); continue; }
		if ( strpos( $l, ':' ) ) { list( $k, $v ) = explode( ':', $l, 2 ); $k = strtolower( trim( $k ) ); $v = trim( $v ); $rh[ $k ] = isset( $rh[ $k ] ) ? array_merge( (array) $rh[ $k ], array( $v ) ) : $v; }
	}
	if ( $a['stream'] && $a['filename'] ) file_put_contents( $a['filename'], $resp );
	return array( 'headers' => $rh, 'body' => $a['stream'] ? '' : $resp, 'response' => array( 'code' => $code, 'message' => $msg ), 'cookies' => array(), 'filename' => $a['filename'] );
}
function wp_remote_get( $url, $args = array() ) { $args['method'] = 'GET'; return wp_remote_request( $url, $args ); }
function wp_remote_post( $url, $args = array() ) { $args['method'] = 'POST'; return wp_remote_request( $url, $args ); }
function wp_remote_head( $url, $args = array() ) { $args['method'] = 'HEAD'; return wp_remote_request( $url, $args ); }
function wp_safe_remote_get( $url, $args = array() ) { return wp_remote_get( $url, $args ); }
function wp_safe_remote_post( $url, $args = array() ) { return wp_remote_post( $url, $args ); }
function wp_remote_retrieve_body( $r ) { return is_wp_error( $r ) || ! isset( $r['body'] ) ? '' : (string) $r['body']; }
function wp_remote_retrieve_response_code( $r ) { return is_wp_error( $r ) || ! isset( $r['response']['code'] ) ? '' : $r['response']['code']; }
function wp_remote_retrieve_response_message( $r ) { return is_wp_error( $r ) || ! isset( $r['response']['message'] ) ? '' : $r['response']['message']; }
function wp_remote_retrieve_headers( $r ) { return is_wp_error( $r ) ? array() : (array) ( $r['headers'] ?? array() ); }
function wp_remote_retrieve_header( $r, $h ) { $x = wp_remote_retrieve_headers( $r ); $v = $x[ strtolower( $h ) ] ?? ''; return is_array( $v ) ? end( $v ) : $v; }

/* ================= email (wp_mail through PHPMailer) ================= */
function cbm_sa_phpmailer_load() {
	if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
		require_once CBM_SA_DIR . '/sa/PHPMailer/PHPMailer.php';
		require_once CBM_SA_DIR . '/sa/PHPMailer/SMTP.php';
		require_once CBM_SA_DIR . '/sa/PHPMailer/Exception.php';
	}
}
function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
	$atts = apply_filters( 'wp_mail', compact( 'to', 'subject', 'message', 'headers', 'attachments' ) );
	$pre = apply_filters( 'pre_wp_mail', null, $atts );
	if ( null !== $pre ) return $pre;
	extract( $atts ); // phpcs:ignore
	cbm_sa_phpmailer_load();
	global $phpmailer;
	$phpmailer = new \PHPMailer\PHPMailer\PHPMailer( true );
	$phpmailer->CharSet = 'UTF-8';
	$phpmailer::$validator = static function ( $email ) { return (bool) is_email( $email ); };
	$from = ''; $from_name = ''; $ctype = 'text/plain'; $cc = array(); $bcc = array(); $reply = array(); $custom = array();
	$hl = is_array( $headers ) ? $headers : preg_split( '/\r?\n/', (string) $headers );
	foreach ( $hl as $line ) {
		if ( false === strpos( (string) $line, ':' ) ) continue;
		list( $k, $v ) = explode( ':', $line, 2 ); $k = trim( $k ); $v = trim( $v );
		switch ( strtolower( $k ) ) {
			case 'from':
				if ( preg_match( '/^(.*)<(.+)>\s*$/', $v, $m ) ) { $from_name = trim( trim( $m[1] ), '"' ); $from = trim( $m[2] ); } else $from = $v;
				break;
			case 'content-type':
				$p = explode( ';', $v ); $ctype = trim( $p[0] );
				break;
			case 'cc': $cc = array_merge( $cc, explode( ',', $v ) ); break;
			case 'bcc': $bcc = array_merge( $bcc, explode( ',', $v ) ); break;
			case 'reply-to': $reply = array_merge( $reply, explode( ',', $v ) ); break;
			default: $custom[] = array( $k, $v );
		}
	}
	if ( '' === $from ) { $from = (string) get_option( 'admin_email' ); }
	if ( '' === $from_name ) $from_name = get_bloginfo( 'name' );
	$from = apply_filters( 'wp_mail_from', $from );
	$from_name = apply_filters( 'wp_mail_from_name', $from_name );
	$add = function ( $list, $method ) use ( $phpmailer ) {
		foreach ( (array) $list as $addr ) {
			$addr = trim( (string) $addr ); if ( '' === $addr ) continue;
			$n = '';
			if ( preg_match( '/^(.*)<(.+)>\s*$/', $addr, $m ) ) { $n = trim( trim( $m[1] ), '"' ); $addr = trim( $m[2] ); }
			$phpmailer->$method( $addr, $n );
		}
	};
	$data = compact( 'to', 'subject', 'message', 'headers', 'attachments' );
	try {
		$phpmailer->setFrom( $from, $from_name, false );
		$add( is_array( $to ) ? $to : explode( ',', (string) $to ), 'addAddress' );
		$add( $cc, 'addCC' ); $add( $bcc, 'addBCC' ); $add( $reply, 'addReplyTo' );
		$phpmailer->Subject = (string) $subject;
		$phpmailer->Body    = (string) $message;
		$ctype = apply_filters( 'wp_mail_content_type', $ctype );
		$phpmailer->ContentType = $ctype;
		if ( 'text/html' === $ctype ) $phpmailer->isHTML( true );
		foreach ( $custom as $c ) $phpmailer->addCustomHeader( $c[0], $c[1] );
		foreach ( (array) $attachments as $k => $f ) { if ( is_file( $f ) ) $phpmailer->addAttachment( $f, is_string( $k ) ? $k : '' ); }
		$phpmailer->isMail();
		// without WordPress there is no SMTP plugin: system emails (password resets, alerts) go out the way Settings → Outgoing mail says
		if ( function_exists( 'cbm_send_mode' ) && function_exists( 'cbm_smtp_cfg' ) && 'wp' !== cbm_send_mode() ) {
			list( $h, $port, $sec, $user, $pass ) = cbm_smtp_cfg();
			if ( '' !== $h ) {
				$phpmailer->isSMTP();
				$phpmailer->Host = $h; $phpmailer->Port = (int) $port; $phpmailer->Timeout = 20;
				$phpmailer->SMTPSecure = 'ssl' === $sec ? 'ssl' : ( 'tls' === $sec ? 'tls' : '' );
				$phpmailer->SMTPAutoTLS = 'none' !== $sec;
				if ( '' !== $user ) { $phpmailer->SMTPAuth = true; $phpmailer->Username = $user; $phpmailer->Password = $pass; }
			}
		}
		do_action_ref_array( 'phpmailer_init', array( &$phpmailer ) );
		$ok = $phpmailer->send();
		if ( $ok ) do_action( 'wp_mail_succeeded', $data );
		return $ok;
	} catch ( \PHPMailer\PHPMailer\Exception $e ) {
		$data['phpmailer_exception_code'] = $e->getCode();
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $e->getMessage(), $data ) );
		return false;
	}
}

/* ================= scheduled jobs (instead of WP-Cron) ================= */
function wp_get_schedules() {
	return array_merge( array(
		'hourly' => array( 'interval' => HOUR_IN_SECONDS, 'display' => 'Once Hourly' ), 'twicedaily' => array( 'interval' => 12 * HOUR_IN_SECONDS, 'display' => 'Twice Daily' ),
		'daily' => array( 'interval' => DAY_IN_SECONDS, 'display' => 'Once Daily' ), 'weekly' => array( 'interval' => WEEK_IN_SECONDS, 'display' => 'Once Weekly' ),
	), (array) apply_filters( 'cron_schedules', array() ) );
}
function cbm_sa_cron() { $c = get_option( 'cron', array() ); return is_array( $c ) ? $c : array(); }
function cbm_sa_cron_save( $c ) { ksort( $c ); update_option( 'cron', $c, true ); }
function wp_schedule_single_event( $ts, $hook, $args = array(), $wp_error = false ) {
	$c = cbm_sa_cron(); $k = md5( serialize( $args ) );
	foreach ( $c as $t => $hooks ) if ( isset( $hooks[ $hook ][ $k ] ) && abs( $t - $ts ) < 600 ) return false; // the same job is already waiting
	$c[ (int) $ts ][ $hook ][ $k ] = array( 'schedule' => false, 'args' => $args );
	cbm_sa_cron_save( $c );
	return true;
}
function wp_schedule_event( $ts, $recurrence, $hook, $args = array(), $wp_error = false ) {
	$s = wp_get_schedules();
	if ( ! isset( $s[ $recurrence ] ) ) return false;
	$c = cbm_sa_cron(); $k = md5( serialize( $args ) );
	$c[ (int) $ts ][ $hook ][ $k ] = array( 'schedule' => $recurrence, 'args' => $args, 'interval' => (int) $s[ $recurrence ]['interval'] );
	cbm_sa_cron_save( $c );
	return true;
}
function wp_next_scheduled( $hook, $args = array() ) {
	$k = md5( serialize( $args ) );
	foreach ( cbm_sa_cron() as $t => $hooks ) if ( isset( $hooks[ $hook ][ $k ] ) ) return (int) $t;
	return false;
}
function wp_unschedule_event( $ts, $hook, $args = array() ) {
	$c = cbm_sa_cron(); $k = md5( serialize( $args ) );
	unset( $c[ $ts ][ $hook ][ $k ] );
	if ( empty( $c[ $ts ][ $hook ] ) ) unset( $c[ $ts ][ $hook ] );
	if ( empty( $c[ $ts ] ) ) unset( $c[ $ts ] );
	cbm_sa_cron_save( $c );
	return true;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$c = cbm_sa_cron(); $n = 0;
	foreach ( $c as $t => $hooks ) {
		if ( ! isset( $hooks[ $hook ] ) ) continue;
		foreach ( $hooks[ $hook ] as $k => $e ) if ( ! $args || md5( serialize( $args ) ) === $k ) { unset( $c[ $t ][ $hook ][ $k ] ); $n++; }
		if ( empty( $c[ $t ][ $hook ] ) ) unset( $c[ $t ][ $hook ] );
		if ( empty( $c[ $t ] ) ) unset( $c[ $t ] );
	}
	cbm_sa_cron_save( $c );
	return $n;
}
function cbm_sa_cron_due() { foreach ( cbm_sa_cron() as $t => $h ) return (int) $t <= time(); return false; }
/** Run the jobs that are due. One runner at a time (a MySQL lock). */
function cbm_sa_cron_run( $max_seconds = 50 ) {
	global $wpdb;
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $wpdb->prefix . 'cbm_cron' ) ) ) return 0;
	if ( ! defined( 'DOING_CRON' ) ) define( 'DOING_CRON', true );
	$start = time(); $n = 0;
	try {
		while ( time() - $start < $max_seconds ) {
			unset( $GLOBALS['cbm_sa_opt']['cron'] ); unset( $GLOBALS['cbm_sa_opt_miss']['cron'] ); // another request may have changed it
			$c = cbm_sa_cron(); $job = null;
			foreach ( $c as $t => $hooks ) {
				if ( (int) $t > time() ) break;
				foreach ( $hooks as $hook => $L ) foreach ( $L as $k => $e ) { $job = array( (int) $t, $hook, $k, $e ); break 3; }
			}
			if ( ! $job ) break;
			list( $t, $hook, $k, $e ) = $job;
			unset( $c[ $t ][ $hook ][ $k ] );
			if ( empty( $c[ $t ][ $hook ] ) ) unset( $c[ $t ][ $hook ] );
			if ( empty( $c[ $t ] ) ) unset( $c[ $t ] );
			if ( ! empty( $e['schedule'] ) && ! empty( $e['interval'] ) ) {
				$next = $t + (int) $e['interval'];
				if ( $next <= time() ) $next = time() + (int) $e['interval'];
				$c[ $next ][ $hook ][ $k ] = $e;
			}
			cbm_sa_cron_save( $c );
			try { do_action_ref_array( $hook, (array) $e['args'] ); } catch ( Throwable $x ) { error_log( 'Chabad Mail job ' . $hook . ': ' . $x->getMessage() ); }
			$n++;
		}
		if ( ! get_transient( 'cbm_sa_tclean' ) ) { set_transient( 'cbm_sa_tclean', 1, DAY_IN_SECONDS ); cbm_sa_clean_transients(); }
		update_option( 'cbm_sa_cron_last', time(), true );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . 'cbm_cron' ) );
	}
	return $n;
}

/* ================= scripts on admin pages ================= */
$GLOBALS['cbm_sa_assets'] = array( 'css' => array(), 'js' => array(), 'vars' => array() );
function wp_enqueue_style( $h, $src = '', $deps = array(), $ver = false ) { if ( $src ) $GLOBALS['cbm_sa_assets']['css'][ $h ] = $src . ( $ver ? '?ver=' . rawurlencode( (string) $ver ) : '' ); }
function wp_enqueue_script( $h, $src = '', $deps = array(), $ver = false, $footer = false ) { if ( $src ) $GLOBALS['cbm_sa_assets']['js'][ $h ] = $src . ( $ver ? '?ver=' . rawurlencode( (string) $ver ) : '' ); }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['cbm_sa_assets']['vars'][ $name ] = $data; return true; }
function wp_add_inline_script( $h, $data, $pos = 'after' ) { return true; }
function wp_register_style( ...$a ) { return true; }
function wp_register_script( ...$a ) { return true; }
