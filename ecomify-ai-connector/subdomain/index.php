<?php
/**
 * Standalone entry point for https://mcp.teamecomify.com/mcp
 *
 * Runs the Team Ecomify AI Connector plugin on its own subdomain so that the
 * main site's OAuth discovery documents (/.well-known/*, published by another
 * plugin) do not make AI clients think this public connector needs a login.
 */
// Lightweight request log (last ~300 lines) to debug AI-client connections.
function ecomify_mcp_log( $status_note ) {
	$f    = __DIR__ . '/request-log.txt';
	$line = gmdate( 'c' ) . ' ' . ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '-' )
		. ' ' . ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '-' )
		. ' ' . ( isset( $_SERVER['REQUEST_URI'] ) ? substr( $_SERVER['REQUEST_URI'], 0, 200 ) : '-' )
		. ' ua=' . ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( $_SERVER['HTTP_USER_AGENT'], 0, 120 ) : '-' )
		. ' accept=' . ( isset( $_SERVER['HTTP_ACCEPT'] ) ? substr( $_SERVER['HTTP_ACCEPT'], 0, 80 ) : '-' )
		. ' auth=' . ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? 'yes' : 'no' )
		. ' ' . $status_note . "\n";
	$old = is_readable( $f ) ? @file( $f ) : array();
	$old = is_array( $old ) ? array_slice( $old, -300 ) : array();
	@file_put_contents( $f, implode( '', $old ) . $line, LOCK_EX );
}

$path = rtrim( (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH ), '/' );

if ( '' !== $path && '/mcp' !== $path ) {
	ecomify_mcp_log( '404' );
	http_response_code( 404 );
	header( 'Content-Type: application/json' );
	header( 'Cache-Control: no-store' );
	echo '{"error":"not_found","mcp_endpoint":"https://mcp.teamecomify.com/mcp"}';
	exit;
}

define( 'ECOMIFY_MCP_PUBLIC_URL', 'https://mcp.teamecomify.com/mcp' );
define( 'WP_USE_THEMES', false );
define( 'DONOTCACHEPAGE', true );
require dirname( __DIR__ ) . '/wp-load.php';

if ( ! class_exists( 'Ecomify_AI_Connector' ) ) {
	http_response_code( 503 );
	header( 'Content-Type: application/json' );
	echo '{"error":"connector_plugin_inactive"}';
	exit;
}

$body = (string) file_get_contents( 'php://input' );
ecomify_mcp_log( 'mcp body=' . substr( preg_replace( '/\s+/', ' ', $body ), 0, 160 ) );
$request = new WP_REST_Request( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' );
$request->set_body( $body );
$request->set_header( 'accept', isset( $_SERVER['HTTP_ACCEPT'] ) ? $_SERVER['HTTP_ACCEPT'] : '' );
Ecomify_AI_Connector::handle( $request );
