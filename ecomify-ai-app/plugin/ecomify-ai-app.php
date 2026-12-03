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

/** Called by the subdomain's index.php for every /api/* request. */
function ecomify_app_serve_api(): void {
	$path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	Ecomify_App_API::serve( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), $path );
}
