<?php
/**
 * Plugin Name: Ecomify AI App
 * Description: Backend for app.teamecomify.com — AI assistant (Claude), PPC audit from uploaded reports, listing audit, profit/fees, and Amazon Seller Central + Ads connections.
 * Version: 0.1.0
 * Author: Team Ecomify
 * Requires PHP: 8.1
 */

defined( 'ABSPATH' ) || exit;

define( 'ECOMIFY_APP_DIR', __DIR__ );

if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}
foreach ( array( 'settings', 'report-reader', 'ppc-audit', 'xlsx-writer', 'amazon', 'assistant', 'api' ) as $f ) {
	require_once __DIR__ . '/includes/class-' . $f . '.php';
}

Ecomify_App_Settings::init();

/**
 * Serve the app from the main site too (https://teamecomify.com/app/), so no
 * subdomain is needed: /app → app.html, /app/api/* → the JSON API.
 */
add_action( 'init', function () {
	$path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	$home = rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( $home && 0 === strpos( $path, $home ) ) {
		$path = substr( $path, strlen( $home ) );
	}
	if ( ! preg_match( '#^/app(/.*)?$#', $path, $m ) ) {
		return;
	}
	$rest = $m[1] ?? '';
	if ( '' === $rest ) {
		wp_redirect( home_url( '/app/' ), 301 );
		exit;
	}
	if ( 0 === strpos( $rest, '/api' ) ) {
		Ecomify_App_API::serve( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), $rest );
	}
	if ( '/' === $rest || '/index.html' === $rest ) {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		readfile( __DIR__ . '/public/app.html' );
		exit;
	}
}, 0 );

/** Called by the subdomain's index.php for every /api/* request. */
function ecomify_app_serve_api(): void {
	$path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	Ecomify_App_API::serve( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), $path );
}
