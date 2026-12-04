<?php
/**
 * JSON API for app.teamecomify.com. The subdomain's index.php loads WordPress
 * and calls Ecomify_App_API::serve(). Auth is a bearer token (sellers are
 * WordPress users with the "subscriber" role).
 */

defined( 'ABSPATH' ) || exit;

class Ecomify_App_API {

	const MAX_UPLOAD_BYTES = 25 * 1024 * 1024;

	private static ?int $user = null;

	public static function serve( string $method, string $path ): void {
		nocache_headers();
		self::cors();
		if ( 'OPTIONS' === $method ) {
			status_header( 204 );
			exit;
		}
		$path = '/' . trim( preg_replace( '#^/api#', '', $path ), '/' );
		self::$user = self::auth_user();

		try {
			$routes = array(
				'POST /auth/register'     => 'register',
				'POST /auth/login'        => 'login',
				'POST /auth/logout'       => 'logout',
				'GET /auth/me'            => 'me',
				'POST /chat'              => 'chat',
				'POST /ppc/audit'         => 'ppc_audit',
				'GET /ppc/last'           => 'ppc_last',
				'GET /ppc/download'       => 'ppc_download',
				'POST /listing/audit'     => 'listing_audit',
				'POST /profit/fees'       => 'profit_fees',
				'GET /amazon/status'      => 'amazon_status',
				'GET /amazon/sp/connect'  => 'sp_connect',
				'GET /amazon/ads/connect' => 'ads_connect',
				'GET /amazon/sp/callback' => 'sp_callback',
				'GET /amazon/ads/callback' => 'ads_callback',
				'POST /amazon/sp/disconnect'  => 'sp_disconnect',
				'POST /amazon/ads/disconnect' => 'ads_disconnect',
				'POST /amazon/ads/report'     => 'ads_report_start',
				'GET /amazon/ads/report'      => 'ads_report_poll',
				'GET /dashboard'          => 'dashboard',
				'POST /lead'              => 'lead',
				'GET /health'             => 'health',
			);
			$handler = $routes[ $method . ' ' . $path ] ?? null;
			if ( ! $handler ) {
				self::json( array( 'error' => 'Not found' ), 404 );
			}
			self::json( self::$handler() );
		} catch ( Ecomify_Http_Error $e ) {
			self::json( array( 'error' => $e->getMessage() ), $e->getCode() );
		} catch ( Throwable $e ) {
			error_log( '[ecomify-app] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			self::json( array( 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Something went wrong. Please try again.' ), 500 );
		}
	}

	/* ---------------- Plumbing ---------------- */

	private static function cors(): void {
		$origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
		$allowed = array( rtrim( Ecomify_App_Settings::app_url(), '/' ), 'https://teamecomify.com', 'https://www.teamecomify.com' );
		if ( in_array( $origin, $allowed, true ) ) {
			header( 'Access-Control-Allow-Origin: ' . $origin );
			header( 'Vary: Origin' );
			header( 'Access-Control-Allow-Headers: Authorization, Content-Type' );
			header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		}
	}

	private static function json( $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $data );
		exit;
	}

	private static function body(): array {
		static $b = null;
		if ( null === $b ) {
			$b = json_decode( (string) file_get_contents( 'php://input' ), true );
			$b = is_array( $b ) ? $b : array();
		}
		return $b;
	}

	private static function fail( string $msg, int $code = 400 ): void {
		throw new Ecomify_Http_Error( $msg, $code );
	}

	private static function need_user(): int {
		if ( ! self::$user ) {
			self::fail( 'Please sign in first.', 401 );
		}
		return self::$user;
	}

	private static function ip(): string {
		return sanitize_text_field( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown' );
	}

	/** Simple fixed-window limiter. */
	private static function limit( string $bucket, int $max, int $window ): void {
		$key = 'ecomify_rl_' . md5( $bucket );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			self::fail( 'Limit reached for now. Please try again later, or message us on WhatsApp for help.', 429 );
		}
		set_transient( $key, $n + 1, $window );
	}

	/* ---------------- Auth (bearer tokens) ---------------- */

	private static function auth_user(): ?int {
		$h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if ( ! preg_match( '/^Bearer\s+([a-f0-9]{64})$/i', $h, $m ) ) {
			return null;
		}
		$hash  = hash( 'sha256', strtolower( $m[1] ) );
		$users = get_users( array( 'meta_key' => 'ecomify_token_' . $hash, 'number' => 1, 'fields' => 'ID' ) );
		if ( ! $users ) {
			return null;
		}
		$uid = (int) $users[0];
		$exp = (int) get_user_meta( $uid, 'ecomify_token_' . $hash, true );
		if ( $exp < time() ) {
			delete_user_meta( $uid, 'ecomify_token_' . $hash );
			return null;
		}
		return $uid;
	}

	private static function issue_token( int $uid ): string {
		$token = bin2hex( random_bytes( 32 ) );
		update_user_meta( $uid, 'ecomify_token_' . hash( 'sha256', $token ), time() + 30 * DAY_IN_SECONDS );
		return $token;
	}

	private static function user_payload( int $uid ): array {
		$u = get_userdata( $uid );
		return array( 'id' => $uid, 'name' => $u->display_name, 'email' => $u->user_email, 'amazon' => Ecomify_Amazon::status( $uid ) );
	}

	private static function register(): array {
		self::limit( 'reg_' . self::ip(), 5, HOUR_IN_SECONDS );
		$b     = self::body();
		$email = sanitize_email( $b['email'] ?? '' );
		$name  = sanitize_text_field( $b['name'] ?? '' );
		$pass  = (string) ( $b['password'] ?? '' );
		if ( ! is_email( $email ) ) {
			self::fail( 'Please enter a valid email address.' );
		}
		if ( strlen( $pass ) < 8 ) {
			self::fail( 'Password must be at least 8 characters.' );
		}
		if ( email_exists( $email ) ) {
			self::fail( 'An account with this email already exists. Please sign in.' );
		}
		$uid = wp_insert_user(
			array(
				'user_login'   => 'seller_' . wp_generate_password( 10, false, false ),
				'user_email'   => $email,
				'user_pass'    => $pass,
				'display_name' => $name ?: strstr( $email, '@', true ),
				'role'         => 'subscriber',
			)
		);
		if ( is_wp_error( $uid ) ) {
			self::fail( $uid->get_error_message() );
		}
		update_user_meta( $uid, 'ecomify_app_user', 1 );
		return array( 'token' => self::issue_token( $uid ), 'user' => self::user_payload( $uid ) );
	}

	private static function login(): array {
		self::limit( 'login_' . self::ip(), 10, 15 * MINUTE_IN_SECONDS );
		$b = self::body();
		$u = get_user_by( 'email', sanitize_email( $b['email'] ?? '' ) );
		if ( ! $u || ! wp_check_password( (string) ( $b['password'] ?? '' ), $u->user_pass, $u->ID ) ) {
			self::fail( 'Email or password is incorrect.', 401 );
		}
		return array( 'token' => self::issue_token( $u->ID ), 'user' => self::user_payload( $u->ID ) );
	}

	private static function logout(): array {
		$h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if ( self::$user && preg_match( '/^Bearer\s+([a-f0-9]{64})$/i', $h, $m ) ) {
			delete_user_meta( self::$user, 'ecomify_token_' . hash( 'sha256', strtolower( $m[1] ) ) );
		}
		return array( 'ok' => true );
	}

	private static function me(): array {
		return array( 'user' => self::user_payload( self::need_user() ) );
	}

	/* ---------------- AI assistant ---------------- */

	private static function chat(): array {
		$b   = self::body();
		$msg = trim( (string) ( $b['message'] ?? '' ) );
		if ( '' === $msg ) {
			self::fail( 'Type a question first.' );
		}
		if ( mb_strlen( $msg ) > 4000 ) {
			self::fail( 'That message is too long. Please keep it under 4,000 characters.' );
		}
		$limit = (int) Ecomify_App_Settings::get( 'daily_ai_limit' );
		if ( self::$user ) {
			self::limit( 'chat_u' . self::$user . '_' . gmdate( 'Ymd' ), $limit, DAY_IN_SECONDS );
		} else {
			self::limit( 'chat_ip' . self::ip() . '_' . gmdate( 'Ymd' ), max( 5, intdiv( $limit, 3 ) ), DAY_IN_SECONDS );
		}
		$history = is_array( $b['history'] ?? null ) ? $b['history'] : array();
		return ( new Ecomify_Assistant( (int) self::$user ) )->chat( $history, $msg );
	}

	/* ---------------- PPC audit ---------------- */

	private static function ppc_audit(): array {
		self::limit( 'ppc_' . ( self::$user ?: self::ip() ), 30, HOUR_IN_SECONDS );
		if ( empty( $_FILES['files'] ) ) {
			self::fail( 'Upload at least one report (search term report, bulk file, placement or targeting report).' );
		}
		$f     = $_FILES['files'];
		$names = (array) $f['name'];
		$tmps  = (array) $f['tmp_name'];
		$sizes = (array) $f['size'];
		$errs  = (array) $f['error'];
		if ( count( $names ) > 8 ) {
			self::fail( 'Upload up to 8 files at a time.' );
		}
		$audit = new Ecomify_PPC_Audit(
			array(
				'target_acos' => max( 1, min( 200, (float) ( $_POST['target_acos'] ?? 25 ) ) ),
				'min_spend'   => max( 0, (float) ( $_POST['min_spend'] ?? 15 ) ),
				'min_orders'  => max( 1, (int) ( $_POST['min_orders'] ?? 2 ) ),
			)
		);
		foreach ( $names as $i => $name ) {
			if ( UPLOAD_ERR_OK !== (int) $errs[ $i ] ) {
				self::fail( 'Upload failed for ' . sanitize_file_name( $name ) . '. Please try again.' );
			}
			if ( (int) $sizes[ $i ] > self::MAX_UPLOAD_BYTES ) {
				self::fail( sanitize_file_name( $name ) . ' is larger than 25 MB.' );
			}
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'csv', 'tsv', 'txt', 'xlsx' ), true ) ) {
				self::fail( 'Only CSV, TXT/TSV or XLSX files are supported.' );
			}
			if ( ! is_uploaded_file( $tmps[ $i ] ) ) {
				self::fail( 'Invalid upload.' );
			}
			$audit->add_file( sanitize_file_name( $name ), Ecomify_Report_Reader::read( $tmps[ $i ], $name ) );
		}
		$result = $audit->run();
		$id     = bin2hex( random_bytes( 12 ) );
		$dl     = array( 'negatives' => $result['negatives'], 'harvest' => $result['harvest'], 'bids' => $result['bids'], 'bulk' => $result['can_build_bulk'] ? $audit->bulk_negative_rows( $result['negatives'] ) : null, 'owner' => (int) self::$user );
		set_transient( 'ecomify_ppcdl_' . $id, $dl, DAY_IN_SECONDS );
		$result['download_id'] = $id;
		if ( self::$user ) {
			update_user_meta( self::$user, 'ecomify_last_ppc_audit', wp_slash( wp_json_encode( $result ) ) );
		}
		return $result;
	}

	private static function ppc_last(): array {
		$raw = get_user_meta( self::need_user(), 'ecomify_last_ppc_audit', true );
		return array( 'audit' => $raw ? json_decode( $raw, true ) : null );
	}

	private static function ppc_download(): void {
		$id   = preg_replace( '/[^a-f0-9]/', '', (string) ( $_GET['id'] ?? '' ) );
		$kind = (string) ( $_GET['kind'] ?? 'actions' );
		$dl   = $id ? get_transient( 'ecomify_ppcdl_' . $id ) : false;
		if ( ! $dl ) {
			self::fail( 'This download has expired. Please run the audit again.', 404 );
		}
		if ( $dl['owner'] && $dl['owner'] !== self::$user ) {
			self::fail( 'Not allowed.', 403 );
		}
		if ( 'bulk' === $kind ) {
			if ( empty( $dl['bulk'] ) || count( $dl['bulk'] ) < 2 ) {
				self::fail( 'A bulk upload file needs your bulk file in the audit (for campaign and ad group IDs).', 400 );
			}
			$tmp = wp_tempnam( 'ecomify-bulk' );
			Ecomify_Xlsx_Writer::write( $tmp, 'Sponsored Products Campaigns', $dl['bulk'] );
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="ecomify-negatives-bulk-upload.xlsx"' );
			readfile( $tmp );
			@unlink( $tmp );
			exit;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ecomify-ppc-actions.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Action', 'Search term / target', 'Campaign', 'Ad group', 'Detail' ), ',', '"', '\\' );
		foreach ( $dl['negatives'] as $n ) {
			fputcsv( $out, array( $n['action'], $n['term'], $n['campaign'], $n['adgroup'], $n['reason'] ?? '' ), ',', '"', '\\' );
		}
		foreach ( $dl['harvest'] as $h ) {
			fputcsv( $out, array( 'Add as exact keyword', $h['term'], $h['from_campaign'] ?? '', '', 'Suggested bid ' . ( $h['suggested_bid'] ?? '' ) ), ',', '"', '\\' );
		}
		foreach ( $dl['bids'] as $b ) {
			fputcsv( $out, array( 'Change bid', $b['target'], $b['campaign'] ?? '', $b['adgroup'] ?? '', $b['current_bid'] . ' -> ' . $b['new_bid'] ), ',', '"', '\\' );
		}
		fclose( $out );
		exit;
	}

	/* ---------------- Listing audit ---------------- */

	private static function listing_audit(): array {
		self::limit( 'listing_' . ( self::$user ?: self::ip() ), 40, HOUR_IN_SECONDS );
		$b    = self::body();
		$item = null;
		$asin = '';
		if ( ! empty( $b['asin'] ) ) {
			if ( preg_match( '#(?:/dp/|/gp/product/|^)([A-Z0-9]{10})(?:[/?]|$)#i', trim( (string) $b['asin'] ), $m ) ) {
				$asin = strtoupper( $m[1] );
			} else {
				self::fail( 'Enter a 10-character ASIN or an Amazon product link.' );
			}
			$uid  = ( self::$user && Ecomify_Amazon::connection( self::$user, 'sp' ) ) ? self::$user : null;
			$item = Ecomify_Amazon::catalog_item( $uid, $asin );
		}
		$args = array(
			'title'        => (string) ( $b['title'] ?? ( $item['title'] ?? '' ) ),
			'bullets'      => is_array( $b['bullets'] ?? null ) ? $b['bullets'] : ( $item['bullets'] ?? array() ),
			'description'  => (string) ( $b['description'] ?? ( $item['description'] ?? '' ) ),
			'image_count'  => (int) ( $b['image_count'] ?? ( $item['image_count'] ?? 0 ) ),
			'main_keyword' => (string) ( $b['main_keyword'] ?? '' ),
		);
		if ( '' === trim( $args['title'] ) ) {
			self::fail( 'Enter an ASIN or paste at least the listing title.' );
		}
		if ( ! class_exists( 'Ecomify_AI_Connector' ) ) {
			self::fail( 'Listing audit is not available right now.', 503 );
		}
		$r = Ecomify_AI_Connector::run_tool( 'listing_quick_audit', $args );
		return array( 'asin' => $asin, 'listing' => $item ?: $args, 'report' => $r['text'], 'is_error' => $r['is_error'] );
	}

	/* ---------------- Profit ---------------- */

	private static function profit_fees(): array {
		self::limit( 'fees_' . ( self::$user ?: self::ip() ), 60, HOUR_IN_SECONDS );
		$b    = self::body();
		$asin = strtoupper( (string) ( $b['asin'] ?? '' ) );
		if ( ! preg_match( '/^[A-Z0-9]{10}$/', $asin ) ) {
			self::fail( 'Enter a valid ASIN to fetch Amazon\'s fees, or type the fees in manually.' );
		}
		$price = (float) ( $b['price'] ?? 0 );
		if ( $price <= 0 ) {
			self::fail( 'Enter a selling price.' );
		}
		$uid = ( self::$user && Ecomify_Amazon::connection( self::$user, 'sp' ) ) ? self::$user : null;
		return array(
			'fba' => Ecomify_Amazon::fees( $uid, $asin, $price, true ),
			'fbm' => Ecomify_Amazon::fees( $uid, $asin, $price, false ),
		);
	}

	/* ---------------- Amazon connections ---------------- */

	private static function amazon_status(): array {
		return Ecomify_Amazon::status( self::need_user() );
	}

	private static function region(): string {
		$r = (string) ( $_GET['region'] ?? 'na' );
		return in_array( $r, array( 'na', 'eu', 'fe' ), true ) ? $r : 'na';
	}

	private static function sp_connect(): array {
		return array( 'url' => Ecomify_Amazon::sp_consent_url( self::need_user(), self::region() ) );
	}

	private static function ads_connect(): array {
		return array( 'url' => Ecomify_Amazon::ads_consent_url( self::need_user(), self::region() ) );
	}

	private static function back_to_app( string $kind, string $error = '' ): void {
		$url = rtrim( Ecomify_App_Settings::app_url(), '/' ) . '/#connect?' . http_build_query( $error ? array( 'error' => $error, 'kind' => $kind ) : array( 'connected' => $kind ) );
		wp_redirect( $url );
		exit;
	}

	private static function sp_callback(): void {
		try {
			$state = Ecomify_Amazon::take_state( (string) ( $_GET['state'] ?? '' ), 'sp' );
			$code  = (string) ( $_GET['spapi_oauth_code'] ?? '' );
			if ( '' === $code ) {
				throw new RuntimeException( 'Amazon did not return an authorization code.' );
			}
			Ecomify_Amazon::sp_finish( $state, $code, sanitize_text_field( (string) ( $_GET['selling_partner_id'] ?? '' ) ) );
			self::back_to_app( 'sp' );
		} catch ( RuntimeException $e ) {
			self::back_to_app( 'sp', $e->getMessage() );
		}
	}

	private static function ads_callback(): void {
		try {
			$state = Ecomify_Amazon::take_state( (string) ( $_GET['state'] ?? '' ), 'ads' );
			if ( ! empty( $_GET['error'] ) ) {
				throw new RuntimeException( 'Amazon Ads sign-in was cancelled.' );
			}
			Ecomify_Amazon::ads_finish( $state, (string) ( $_GET['code'] ?? '' ) );
			self::back_to_app( 'ads' );
		} catch ( RuntimeException $e ) {
			self::back_to_app( 'ads', $e->getMessage() );
		}
	}

	private static function sp_disconnect(): array {
		Ecomify_Amazon::disconnect( self::need_user(), 'sp' );
		return array( 'ok' => true );
	}

	private static function ads_disconnect(): array {
		Ecomify_Amazon::disconnect( self::need_user(), 'ads' );
		return array( 'ok' => true );
	}

	private static function ads_profile( int $uid ): string {
		$conn = Ecomify_Amazon::connection( $uid, 'ads' );
		$want = (string) ( self::body()['profile_id'] ?? $_GET['profile_id'] ?? '' );
		foreach ( $conn['profiles'] ?? array() as $p ) {
			if ( '' === $want || $p['id'] === $want ) {
				return $p['id'];
			}
		}
		self::fail( 'No Amazon Ads profile found. Reconnect Amazon Ads.' );
	}

	/** Pull a search term report straight from the Ads API instead of uploading one. */
	private static function ads_report_start(): array {
		$uid = self::need_user();
		self::limit( 'adsrep_' . $uid, 10, DAY_IN_SECONDS );
		$days = max( 7, min( 60, (int) ( self::body()['days'] ?? 30 ) ) );
		$pid  = self::ads_profile( $uid );
		return array( 'report_id' => Ecomify_Amazon::ads_request_search_term_report( $uid, $pid, $days ), 'profile_id' => $pid );
	}

	private static function ads_report_poll(): array {
		$uid = self::need_user();
		$pid = self::ads_profile( $uid );
		$res = Ecomify_Amazon::ads_report_status( $uid, $pid, (string) ( $_GET['report_id'] ?? '' ) );
		if ( 'COMPLETED' !== $res['status'] ) {
			return array( 'status' => $res['status'] );
		}
		$headers = $res['rows'] ? array_keys( $res['rows'][0] ) : array();
		$audit   = new Ecomify_PPC_Audit( array( 'target_acos' => max( 1, (float) ( $_GET['target_acos'] ?? 25 ) ) ) );
		$audit->add_file( 'Amazon Ads search term report (API)', array( 'sheets' => array( 'Search Term Report' => array( 'headers' => $headers, 'rows' => $res['rows'] ) ) ) );
		$result = $audit->run();
		$id     = bin2hex( random_bytes( 12 ) );
		set_transient( 'ecomify_ppcdl_' . $id, array( 'negatives' => $result['negatives'], 'harvest' => $result['harvest'], 'bids' => $result['bids'], 'bulk' => null, 'owner' => $uid ), DAY_IN_SECONDS );
		$result['download_id'] = $id;
		update_user_meta( $uid, 'ecomify_last_ppc_audit', wp_slash( wp_json_encode( $result ) ) );
		return array( 'status' => 'COMPLETED', 'audit' => $result );
	}

	/* ---------------- Dashboard ---------------- */

	private static function dashboard(): array {
		$uid    = self::need_user();
		$status = Ecomify_Amazon::status( $uid );
		$out    = array( 'amazon' => $status, 'sales' => null, 'ppc' => null );
		if ( $status['sp']['connected'] ) {
			$cache = get_transient( 'ecomify_dash_' . $uid );
			if ( ! $cache ) {
				try {
					$cache = Ecomify_Amazon::sales_summary( $uid, 30 );
					set_transient( 'ecomify_dash_' . $uid, $cache, 30 * MINUTE_IN_SECONDS );
				} catch ( RuntimeException $e ) {
					$cache = array( 'error' => $e->getMessage() );
				}
			}
			$out['sales'] = $cache;
		}
		$ppc = get_user_meta( $uid, 'ecomify_last_ppc_audit', true );
		if ( $ppc ) {
			$p          = json_decode( $ppc, true );
			$out['ppc'] = array( 'kpis' => $p['kpis'] ?? null, 'issues' => array_slice( $p['issues'] ?? array(), 0, 3 ), 'total_monthly_impact' => $p['total_monthly_impact'] ?? 0 );
		}
		return $out;
	}

	/* ---------------- Lead ---------------- */

	private static function lead(): array {
		$b = self::body();
		if ( ! class_exists( 'Ecomify_AI_Connector' ) ) {
			self::fail( 'Please message us on WhatsApp instead.', 503 );
		}
		$r = Ecomify_AI_Connector::run_tool(
			'submit_consultation_request',
			array(
				'name'     => (string) ( $b['name'] ?? '' ),
				'email'    => (string) ( $b['email'] ?? '' ),
				'whatsapp' => (string) ( $b['whatsapp'] ?? '' ),
				'service'  => (string) ( $b['service'] ?? '' ),
				'message'  => (string) ( $b['message'] ?? '' ),
				'consent'  => ! empty( $b['consent'] ),
				'source'   => 'Ecomify AI app',
			)
		);
		if ( $r['is_error'] ) {
			self::fail( $r['text'] );
		}
		return array( 'ok' => true, 'message' => $r['text'] );
	}

	private static function health(): array {
		return array(
			'ok'         => true,
			'ai'         => (bool) Ecomify_App_Settings::get( 'anthropic_api_key' ),
			'sp_api'     => (bool) Ecomify_App_Settings::get( 'sp_client_id' ),
			'sp_lookups' => (bool) Ecomify_App_Settings::get( 'sp_platform_refresh_token' ),
			'ads_api'    => (bool) Ecomify_App_Settings::get( 'ads_client_id' ),
			'connector'  => class_exists( 'Ecomify_AI_Connector' ),
		);
	}
}

class Ecomify_Http_Error extends RuntimeException {}
