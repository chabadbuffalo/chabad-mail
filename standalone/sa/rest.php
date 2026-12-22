<?php
/**
 * Chabad Mail without WordPress: the REST API at /wp-json/… (the app calls cbmail/v1/…).
 * The same request and response classes WordPress has, and the same rules:
 * a signed-in admin's cookie counts only with the X-WP-Nonce the page gave out (so other sites can't use it).
 */
defined( 'CBM_SA_DIR' ) || exit;

class WP_REST_Server {
	const READABLE = 'GET';
	const CREATABLE = 'POST';
	const EDITABLE = 'POST, PUT, PATCH';
	const DELETABLE = 'DELETE';
	const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
}

class WP_REST_Request implements ArrayAccess {
	protected $method = 'GET', $route = '', $headers = array(), $body = null, $attributes = array();
	protected $params = array( 'URL' => array(), 'GET' => array(), 'POST' => array(), 'FILES' => array(), 'JSON' => null, 'defaults' => array() );
	protected $parsed_json = false;

	public function __construct( $method = 'GET', $route = '', $attributes = array() ) { $this->method = strtoupper( $method ); $this->route = $route; $this->attributes = $attributes; }
	public function get_method() { return $this->method; }
	public function set_method( $m ) { $this->method = strtoupper( $m ); }
	public function get_route() { return $this->route; }
	public function set_route( $r ) { $this->route = $r; }
	public function get_attributes() { return $this->attributes; }
	public function set_attributes( $a ) { $this->attributes = $a; }
	public static function canonicalize_header_name( $k ) { return str_replace( '-', '_', strtolower( (string) $k ) ); }
	public function get_headers() { return $this->headers; }
	public function get_header( $k ) { $k = self::canonicalize_header_name( $k ); return isset( $this->headers[ $k ] ) ? implode( ',', $this->headers[ $k ] ) : null; }
	public function get_header_as_array( $k ) { return $this->headers[ self::canonicalize_header_name( $k ) ] ?? null; }
	public function set_header( $k, $v ) { $this->headers[ self::canonicalize_header_name( $k ) ] = (array) $v; }
	public function add_header( $k, $v ) { $this->headers[ self::canonicalize_header_name( $k ) ][] = $v; }
	public function remove_header( $k ) { unset( $this->headers[ self::canonicalize_header_name( $k ) ] ); }
	public function set_headers( $h, $override = true ) { if ( $override ) $this->headers = array(); foreach ( $h as $k => $v ) $this->set_header( $k, $v ); }
	public function get_content_type() {
		$v = $this->get_header( 'content-type' );
		if ( ! $v ) return null;
		$p = explode( ';', $v ); $t = strtolower( trim( $p[0] ) );
		return array( 'value' => $t, 'parameters' => trim( $p[1] ?? '' ) );
	}
	public function is_json_content_type() { $c = $this->get_content_type(); return $c && ( 'application/json' === $c['value'] || '+json' === substr( $c['value'], -5 ) ); }
	protected function order() {
		$o = array();
		if ( $this->is_json_content_type() ) $o[] = 'JSON';
		$this->parse_json();
		if ( ! in_array( $this->method, array( 'GET', 'HEAD' ), true ) ) $o[] = 'POST';
		$o[] = 'GET'; $o[] = 'URL'; $o[] = 'defaults';
		return $o;
	}
	protected function parse_json() {
		if ( $this->parsed_json ) return;
		$this->parsed_json = true;
		if ( ! $this->is_json_content_type() ) return;
		$b = (string) $this->get_body();
		if ( '' === $b ) return;
		$j = json_decode( $b, true );
		if ( is_array( $j ) ) $this->params['JSON'] = $j;
	}
	public function get_param( $k ) {
		foreach ( $this->order() as $t ) if ( is_array( $this->params[ $t ] ) && array_key_exists( $k, $this->params[ $t ] ) ) return $this->params[ $t ][ $k ];
		return null;
	}
	public function has_param( $k ) { foreach ( $this->order() as $t ) if ( is_array( $this->params[ $t ] ) && array_key_exists( $k, $this->params[ $t ] ) ) return true; return false; }
	public function set_param( $k, $v ) {
		$o = $this->order(); $done = false;
		foreach ( $o as $t ) if ( is_array( $this->params[ $t ] ) && array_key_exists( $k, $this->params[ $t ] ) ) { $this->params[ $t ][ $k ] = $v; $done = true; }
		if ( ! $done ) { $t = $o[0]; if ( ! is_array( $this->params[ $t ] ) ) $this->params[ $t ] = array(); $this->params[ $t ][ $k ] = $v; }
	}
	public function get_params() {
		$out = array();
		foreach ( array_reverse( $this->order() ) as $t ) foreach ( (array) $this->params[ $t ] as $k => $v ) $out[ $k ] = $v;
		return $out;
	}
	public function get_url_params() { return $this->params['URL']; }
	public function set_url_params( $p ) { $this->params['URL'] = (array) $p; }
	public function get_query_params() { return $this->params['GET']; }
	public function set_query_params( $p ) { $this->params['GET'] = (array) $p; }
	public function get_body_params() { return $this->params['POST']; }
	public function set_body_params( $p ) { $this->params['POST'] = (array) $p; }
	public function get_file_params() { return $this->params['FILES']; }
	public function set_file_params( $p ) { $this->params['FILES'] = (array) $p; }
	public function get_default_params() { return $this->params['defaults']; }
	public function set_default_params( $p ) { $this->params['defaults'] = (array) $p; }
	public function get_json_params() { $this->parse_json(); return $this->params['JSON']; }
	public function get_body() { return $this->body; }
	public function set_body( $b ) { $this->body = $b; $this->parsed_json = false; $this->params['JSON'] = null; }
	#[\ReturnTypeWillChange] public function offsetExists( $k ) { return $this->has_param( $k ); }
	#[\ReturnTypeWillChange] public function offsetGet( $k ) { return $this->get_param( $k ); }
	#[\ReturnTypeWillChange] public function offsetSet( $k, $v ) { $this->set_param( $k, $v ); }
	#[\ReturnTypeWillChange] public function offsetUnset( $k ) { foreach ( $this->params as $t => $x ) if ( is_array( $x ) ) unset( $this->params[ $t ][ $k ] ); }
}

class WP_HTTP_Response {
	public $data, $headers = array(), $status = 200;
	public function __construct( $data = null, $status = 200, $headers = array() ) { $this->set_data( $data ); $this->set_status( $status ); $this->set_headers( $headers ); }
	public function get_headers() { return $this->headers; }
	public function set_headers( $h ) { $this->headers = (array) $h; }
	public function header( $k, $v, $replace = true ) { if ( $replace || ! isset( $this->headers[ $k ] ) ) $this->headers[ $k ] = $v; else $this->headers[ $k ] .= ', ' . $v; }
	public function get_status() { return $this->status; }
	public function set_status( $s ) { $this->status = (int) $s; }
	public function get_data() { return $this->data; }
	public function set_data( $d ) { $this->data = $d; }
	public function jsonSerialize() { return $this->get_data(); }
}
class WP_REST_Response extends WP_HTTP_Response {
	public function is_error() { return $this->get_status() >= 400; }
	public function as_error() {
		$d = $this->get_data();
		return new WP_Error( $d['code'] ?? 'error', $d['message'] ?? 'Error', array( 'status' => $this->get_status() ) );
	}
}
function rest_ensure_response( $r ) {
	if ( is_wp_error( $r ) || $r instanceof WP_REST_Response ) return $r;
	if ( $r instanceof WP_HTTP_Response ) return new WP_REST_Response( $r->get_data(), $r->get_status(), $r->get_headers() );
	return new WP_REST_Response( $r );
}
function rest_authorization_required_code() { return is_user_logged_in() ? 403 : 401; }
function rest_sanitize_boolean( $v ) { if ( is_string( $v ) ) { $v = strtolower( $v ); if ( in_array( $v, array( 'false', '0' ), true ) ) return false; } return (bool) $v; }

$GLOBALS['cbm_sa_routes'] = array();
function register_rest_route( $ns, $route, $args = array(), $override = false ) {
	$full = '/' . trim( $ns, '/' ) . '/' . ltrim( $route, '/' );
	$full = rtrim( $full, '/' ) ?: '/';
	$eps = isset( $args['callback'] ) ? array( $args ) : array_values( array_filter( $args, 'is_array' ) );
	foreach ( $eps as &$e ) {
		$m = $e['methods'] ?? 'GET';
		if ( is_string( $m ) ) $m = array_map( 'trim', explode( ',', $m ) );
		$e['methods'] = array_fill_keys( array_map( 'strtoupper', (array) $m ), true );
	}
	unset( $e );
	if ( $override || ! isset( $GLOBALS['cbm_sa_routes'][ $full ] ) ) $GLOBALS['cbm_sa_routes'][ $full ] = $eps;
	else $GLOBALS['cbm_sa_routes'][ $full ] = array_merge( $GLOBALS['cbm_sa_routes'][ $full ], $eps );
	return true;
}

function cbm_sa_rest_error( $code, $msg, $status ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }
function cbm_sa_rest_headers() {
	$h = array();
	foreach ( wp_unslash( $_SERVER ) as $k => $v ) {
		if ( 0 === strpos( $k, 'HTTP_' ) ) $h[ substr( $k, 5 ) ] = $v;
		elseif ( in_array( $k, array( 'CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5' ), true ) ) $h[ $k ] = $v;
	}
	return $h;
}

/** Answer one /wp-json/… request and stop. */
function cbm_sa_rest_serve( $route ) {
	if ( ! defined( 'REST_REQUEST' ) ) define( 'REST_REQUEST', true );
	$route = '/' . trim( (string) $route, '/' );
	$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
	if ( isset( $_GET['_method'] ) ) $method = strtoupper( (string) $_GET['_method'] );
	elseif ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) $method = strtoupper( (string) $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );

	// the admin cookie counts only with the page's nonce (like WordPress)
	$err = null;
	if ( wp_validate_auth_cookie() ) {
		$nonce = (string) ( $_SERVER['HTTP_X_WP_NONCE'] ?? ( $_REQUEST['_wpnonce'] ?? '' ) );
		$GLOBALS['cbm_sa_uid'] = (int) wp_validate_auth_cookie(); // the nonce belongs to this user
		if ( '' === $nonce ) $GLOBALS['cbm_sa_uid'] = 0; // no nonce: this request doesn't count as the admin
		elseif ( ! wp_verify_nonce( wp_unslash( $nonce ), 'wp_rest' ) ) $err = cbm_sa_rest_error( 'rest_cookie_invalid_nonce', 'Cookie check failed', 403 );
	}
	do_action( 'rest_api_init', null );

	$req = new WP_REST_Request( 'HEAD' === $method ? 'GET' : $method, $route );
	$q = wp_unslash( $_GET ); unset( $q['rest_route'] );
	$req->set_query_params( $q );
	$req->set_body_params( wp_unslash( $_POST ) );
	$req->set_file_params( $_FILES );
	$req->set_headers( cbm_sa_rest_headers() );
	$req->set_body( file_get_contents( 'php://input' ) );

	$handler = null; $match = false;
	if ( ! $err ) {
		foreach ( $GLOBALS['cbm_sa_routes'] as $pattern => $eps ) {
			if ( ! preg_match( '@^' . $pattern . '$@i', $route, $m ) ) continue;
			$match = true;
			foreach ( $eps as $e ) if ( isset( $e['methods'][ $req->get_method() ] ) ) { $handler = $e; break 2; }
		}
		if ( ! $handler ) $err = cbm_sa_rest_error( 'rest_no_route', 'No route was found matching the URL and request method.', 404 );
		else {
			$url = array(); foreach ( $m as $k => $v ) if ( is_string( $k ) ) $url[ $k ] = $v;
			$req->set_url_params( $url );
			$def = array(); foreach ( (array) ( $handler['args'] ?? array() ) as $k => $a ) if ( is_array( $a ) && array_key_exists( 'default', $a ) ) $def[ $k ] = $a['default'];
			$req->set_default_params( $def );
		}
	}

	$resp = $err;
	if ( ! $resp ) {
		$resp = apply_filters( 'rest_request_before_callbacks', null, $handler, $req );
		if ( null === $resp ) {
			$perm = $handler['permission_callback'] ?? null;
			$ok = null === $perm ? true : call_user_func( $perm, $req );
			if ( is_wp_error( $ok ) ) $resp = $ok;
			elseif ( ! $ok ) $resp = cbm_sa_rest_error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', rest_authorization_required_code() );
			else $resp = call_user_func( $handler['callback'], $req );
		}
		$resp = apply_filters( 'rest_request_after_callbacks', $resp, $handler, $req );
	}

	$resp = rest_ensure_response( $resp );
	if ( is_wp_error( $resp ) ) {
		$d = $resp->get_error_data();
		$status = is_array( $d ) && isset( $d['status'] ) ? (int) $d['status'] : 500;
		$body = array( 'code' => $resp->get_error_code(), 'message' => $resp->get_error_message(), 'data' => $d ? $d : array( 'status' => $status ) );
		$resp = new WP_REST_Response( $body, $status );
	}
	if ( ! headers_sent() ) {
		status_header( $resp->get_status() );
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		foreach ( $resp->get_headers() as $k => $v ) header( $k . ': ' . $v );
		if ( apply_filters( 'rest_send_nocache_headers', is_user_logged_in() ) ) nocache_headers();
	}
	if ( 'HEAD' !== $method ) {
		$j = wp_json_encode( $resp->get_data() );
		echo false === $j ? '{"code":"rest_json","message":"The answer could not be written as JSON."}' : $j;
	}
	exit;
}
