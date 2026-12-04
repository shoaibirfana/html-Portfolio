<?php
/**
 * Minimal WordPress stand-ins so the plugin can run under PHP's built-in server
 * for local tests. State lives in a JSON file so it survives across requests.
 * NOT used in production.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['wp_state_file'] = sys_get_temp_dir() . '/ecomify-wp-state.json';
$GLOBALS['wp_state']      = file_exists( $GLOBALS['wp_state_file'] ) ? json_decode( file_get_contents( $GLOBALS['wp_state_file'] ), true ) : array();
register_shutdown_function( fn() => file_put_contents( $GLOBALS['wp_state_file'], json_encode( $GLOBALS['wp_state'] ) ) );

function &wps( $k ) { if ( ! isset( $GLOBALS['wp_state'][ $k ] ) ) { $GLOBALS['wp_state'][ $k ] = array(); } return $GLOBALS['wp_state'][ $k ]; }

function get_option( $k, $d = false ) { $o = &wps( 'options' ); return $o[ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $o = &wps( 'options' ); $o[ $k ] = $v; return true; }
function get_transient( $k ) { $t = &wps( 'transients' ); if ( isset( $t[ $k ] ) && $t[ $k ][0] > time() ) { return $t[ $k ][1]; } return false; }
function set_transient( $k, $v, $ttl = 0 ) { $t = &wps( 'transients' ); $t[ $k ] = array( time() + ( $ttl ?: 999999 ), $v ); return true; }
function delete_transient( $k ) { $t = &wps( 'transients' ); unset( $t[ $k ] ); return true; }
function get_user_meta( $u, $k, $s = false ) { $m = &wps( 'usermeta' ); return $m[ $u ][ $k ] ?? ''; }
function update_user_meta( $u, $k, $v ) { $m = &wps( 'usermeta' ); $m[ $u ][ $k ] = $v; return true; }
function delete_user_meta( $u, $k ) { $m = &wps( 'usermeta' ); unset( $m[ $u ][ $k ] ); return true; }
function get_users( $args ) { $m = &wps( 'usermeta' ); $out = array(); foreach ( $m as $uid => $meta ) { if ( isset( $meta[ $args['meta_key'] ] ) ) { $out[] = (int) $uid; } } return $out; }
function wp_insert_user( $a ) { $u = &wps( 'users' ); $id = count( $u ) + 1; $a['ID'] = $id; $a['user_pass'] = password_hash( $a['user_pass'], PASSWORD_DEFAULT ); $u[ $id ] = $a; return $id; }
function get_userdata( $id ) { $u = &wps( 'users' ); return isset( $u[ $id ] ) ? (object) $u[ $id ] : false; }
function get_user_by( $f, $v ) { $u = &wps( 'users' ); foreach ( $u as $x ) { if ( $x['user_email'] === $v ) { return (object) $x; } } return false; }
function email_exists( $e ) { return get_user_by( 'email', $e ) ? 1 : false; }
function wp_check_password( $p, $h, $id = 0 ) { return password_verify( $p, $h ); }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
class WP_Error { public function __construct( public $code = '', public $msg = '' ) {} public function get_error_message() { return $this->msg; } }

function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wp_salt( $s = '' ) { return 'test-salt-' . $s; }
function wp_generate_password( $n = 12, $sp = true, $x = true ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function wp_unslash( $v ) { return $v; }
function wp_tempnam( $p = '' ) { return tempnam( sys_get_temp_dir(), $p ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_email( $s ) { return filter_var( trim( (string) $s ), FILTER_SANITIZE_EMAIL ); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $s ); }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s ); }
function esc_url( $s ) { return $s; }
function admin_url( $p = '' ) { return 'http://localhost/wp-admin/' . $p; }
function add_action( ...$a ) {}
function apply_filters( $h, $v, ...$a ) { return $v; }
function current_user_can( $c ) { return true; }
function status_header( $c ) { http_response_code( $c ); }
function nocache_headers() { header( 'Cache-Control: no-cache' ); }
function wp_redirect( $u, $c = 302 ) { header( 'Location: ' . $u, true, $c ); return true; }
function wp_safe_redirect( $u ) { wp_redirect( $u ); }
function wp_die( $m ) { die( $m ); }

/* HTTP: route Amazon hosts to the local mock server when ECOMIFY_TEST_AMAZON is set. */
function wp_remote_request( $url, $args = array() ) {
	$mock = getenv( 'ECOMIFY_TEST_AMAZON' );
	if ( $mock ) { $url = preg_replace( '#^https://[^/]+#', $mock, $url ); }
	$ch = curl_init( $url );
	$h  = array();
	foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) { $h[] = "$k: $v"; }
	$body = $args['body'] ?? null;
	if ( is_array( $body ) ) { $body = http_build_query( $body ); }
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $args['method'] ?? 'GET', CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20 ) );
	if ( null !== $body ) { curl_setopt( $ch, CURLOPT_POSTFIELDS, $body ); }
	$out = curl_exec( $ch );
	if ( false === $out ) { return new WP_Error( 'http', curl_error( $ch ) ); }
	return array( 'code' => curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), 'body' => $out );
}
function wp_remote_post( $u, $a = array() ) { $a['method'] = 'POST'; return wp_remote_request( $u, $a ); }
function wp_remote_get( $u, $a = array() ) { $a['method'] = 'GET'; return wp_remote_request( $u, $a ); }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['code'] : 0; }

/* Connector deps */
function get_page_by_path( $s, $o = OBJECT, $t = 'page' ) { return null; }
function get_posts( $a = array() ) { return array(); }
function get_permalink( $p ) { return 'http://localhost/page/'; }
function home_url( $p = '' ) { return 'https://teamecomify.com' . $p; }
function get_bloginfo( $k = '' ) { return 'Amazon & Walmart account management agency'; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function strip_shortcodes( $s ) { return $s; }
function wp_insert_post( $a ) { $p = &wps( 'posts' ); $p[] = $a; return count( $p ); }
function wp_mail( ...$a ) { return true; }
function get_option_stub() {}
function register_post_type( ...$a ) {}
function register_rest_route( ...$a ) {}
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $s ) ); }
function sanitize_title( $s ) { return sanitize_key( str_replace( ' ', '-', $s ) ); }
function wp_kses_post( $s ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function esc_url_raw( $s ) { return $s; }
function current_time( $t ) { return date( 'Y-m-d H:i:s' ); }
function get_the_title( $p ) { return 'Page'; }
function update_post_meta( ...$a ) { return true; }
function do_action( ...$a ) {}
function get_post_meta( $p, $k = '', $s = false ) { return ''; }
function wp_trim_words( $t, $n = 55, $m = '…' ) { $w = preg_split( '/\s+/', trim( $t ) ); return count( $w ) > $n ? implode( ' ', array_slice( $w, 0, $n ) ) . $m : $t; }
function wp_slash( $v ) { return $v; }
