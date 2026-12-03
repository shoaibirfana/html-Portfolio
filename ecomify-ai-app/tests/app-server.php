<?php
/**
 * Local app server: php -S 127.0.0.1:8112 app-server.php  (uses WP stubs).
 */
require __DIR__ . '/wp-stubs.php';
require dirname( __DIR__ ) . '/plugin/ecomify-ai-app.php';
require dirname( __DIR__, 2 ) . '/ecomify-ai-connector/ecomify-ai-connector.php'; // for run_tool

// Seed settings once.
if ( ! get_option( 'ecomify_app_settings' ) ) {
	update_option(
		'ecomify_app_settings',
		array(
			'app_url'                   => 'http://127.0.0.1:8112',
			'anthropic_api_key'         => Ecomify_App_Settings::encrypt( 'sk-ant-test' ),
			'claude_model'              => 'claude-opus-5-5',
			'sp_app_id'                 => 'amzn1.sp.solution.test',
			'sp_client_id'              => 'amzn1.application-oa2-client.test',
			'sp_client_secret'          => Ecomify_App_Settings::encrypt( 'secret' ),
			'sp_draft_app'              => '1',
			'sp_platform_refresh_token' => Ecomify_App_Settings::encrypt( 'Atzr|platform' ),
			'ads_client_id'             => 'amzn1.application-oa2-client.ads',
			'ads_client_secret'         => Ecomify_App_Settings::encrypt( 'adsecret' ),
		)
	);
}

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( str_starts_with( $path, '/api' ) ) {
	ecomify_app_serve_api();
	exit;
}
if ( '/' === $path ) {
	readfile( dirname( __DIR__ ) . '/subdomain/app.html' );
	exit;
}
return false;
