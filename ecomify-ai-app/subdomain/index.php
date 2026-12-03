<?php
/**
 * Front controller for app.teamecomify.com.
 * /api/* → WordPress plugin "Ecomify AI App"; everything else → the single-page app.
 * Set WP_ROOT to the main site's WordPress directory (relative to this folder).
 */
$path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );

if ( 0 === strpos( $path, '/api/' ) || '/api' === $path ) {
	$wp_root = getenv( 'ECOMIFY_WP_ROOT' ) ?: dirname( __DIR__ ) . '/public_html';
	define( 'WP_USE_THEMES', false );
	require $wp_root . '/wp-load.php';
	if ( ! function_exists( 'ecomify_app_serve_api' ) ) {
		http_response_code( 503 );
		header( 'Content-Type: application/json' );
		echo '{"error":"The Ecomify AI App plugin is not active."}';
		exit;
	}
	ecomify_app_serve_api();
	exit;
}

header( 'Content-Type: text/html; charset=utf-8' );
readfile( __DIR__ . '/app.html' );
