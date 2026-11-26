<?php
/**
 * Standalone entry point for https://mcp.teamecomify.com/mcp
 *
 * Runs the Team Ecomify AI Connector plugin on its own subdomain so that the
 * main site's OAuth discovery documents (/.well-known/*, published by another
 * plugin) do not make AI clients think this public connector needs a login.
 */
$path = rtrim( (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH ), '/' );

if ( '' !== $path && '/mcp' !== $path ) {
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

$request = new WP_REST_Request( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' );
$request->set_body( (string) file_get_contents( 'php://input' ) );
$request->set_header( 'accept', isset( $_SERVER['HTTP_ACCEPT'] ) ? $_SERVER['HTTP_ACCEPT'] : '' );
Ecomify_AI_Connector::handle( $request );
