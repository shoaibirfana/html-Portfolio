<?php
/**
 * Amazon connections: Selling Partner API (website authorization workflow) and
 * Amazon Ads API (Login with Amazon), token storage and small API clients.
 *
 * Docs:
 *  - https://developer-docs.amazon.com/sp-api/docs/website-authorization-workflow
 *  - https://advertising.amazon.com/API/docs/en-us/guides/get-started/overview
 */

defined( 'ABSPATH' ) || exit;

class Ecomify_Amazon {

	const LWA_TOKEN_URL = 'https://api.amazon.com/auth/o2/token';

	/** Seller Central consent pages and SP-API hosts per region. */
	const SP_REGIONS = array(
		'na' => array( 'consent' => 'https://sellercentral.amazon.com', 'api' => 'https://sellingpartnerapi-na.amazon.com', 'marketplace' => 'ATVPDKIKX0DER' ),
		'eu' => array( 'consent' => 'https://sellercentral-europe.amazon.com', 'api' => 'https://sellingpartnerapi-eu.amazon.com', 'marketplace' => 'A1F83G8C2ARO7P' ),
		'fe' => array( 'consent' => 'https://sellercentral.amazon.co.jp', 'api' => 'https://sellingpartnerapi-fe.amazon.com', 'marketplace' => 'A1VC38T7YXB528' ),
	);

	/** Amazon Ads API hosts and Login with Amazon authorization pages per region. */
	const ADS_REGIONS = array(
		'na' => array( 'auth' => 'https://www.amazon.com/ap/oa', 'api' => 'https://advertising-api.amazon.com' ),
		'eu' => array( 'auth' => 'https://eu.account.amazon.com/ap/oa', 'api' => 'https://advertising-api-eu.amazon.com' ),
		'fe' => array( 'auth' => 'https://apac.account.amazon.com/ap/oa', 'api' => 'https://advertising-api-fe.amazon.com' ),
	);

	/* ---------------- OAuth: start ---------------- */

	public static function sp_consent_url( int $user_id, string $region = 'na' ): string {
		$app_id = Ecomify_App_Settings::get( 'sp_app_id' );
		if ( ! $app_id ) {
			throw new RuntimeException( 'Seller Central connection is not configured yet.' );
		}
		$state = self::new_state( $user_id, 'sp', $region );
		$args  = array( 'application_id' => $app_id, 'state' => $state );
		if ( Ecomify_App_Settings::get( 'sp_draft_app' ) ) {
			$args['version'] = 'beta'; // required while the app is in Draft status
		}
		$base = self::SP_REGIONS[ $region ]['consent'] ?? self::SP_REGIONS['na']['consent'];
		return $base . '/apps/authorize/consent?' . http_build_query( $args );
	}

	public static function ads_consent_url( int $user_id, string $region = 'na' ): string {
		$client_id = Ecomify_App_Settings::get( 'ads_client_id' );
		if ( ! $client_id ) {
			throw new RuntimeException( 'Amazon Ads connection is not configured yet.' );
		}
		$state = self::new_state( $user_id, 'ads', $region );
		$base  = self::ADS_REGIONS[ $region ]['auth'] ?? self::ADS_REGIONS['na']['auth'];
		return $base . '?' . http_build_query(
			array(
				'client_id'     => $client_id,
				'scope'         => 'advertising::campaign_management',
				'response_type' => 'code',
				'redirect_uri'  => self::redirect_uri( 'ads' ),
				'state'         => $state,
			)
		);
	}

	public static function redirect_uri( string $kind ): string {
		return rtrim( Ecomify_App_Settings::app_url(), '/' ) . '/api/amazon/' . $kind . '/callback';
	}

	private static function new_state( int $user_id, string $kind, string $region ): string {
		$state = bin2hex( random_bytes( 24 ) );
		set_transient( 'ecomify_oauth_' . $state, array( 'user' => $user_id, 'kind' => $kind, 'region' => $region ), 15 * MINUTE_IN_SECONDS );
		return $state;
	}

	public static function take_state( string $state, string $kind ): array {
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $state ) ) {
			throw new RuntimeException( 'Invalid sign-in state. Please start the connection again.' );
		}
		$data = get_transient( 'ecomify_oauth_' . $state );
		delete_transient( 'ecomify_oauth_' . $state );
		if ( ! $data || $data['kind'] !== $kind ) {
			throw new RuntimeException( 'This sign-in link has expired. Please start the connection again.' );
		}
		return $data;
	}

	/* ---------------- OAuth: finish ---------------- */

	public static function sp_finish( array $state, string $code, string $selling_partner_id ): void {
		$tok = self::lwa_token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => Ecomify_App_Settings::get( 'sp_client_id' ),
				'client_secret' => Ecomify_App_Settings::get( 'sp_client_secret' ),
			)
		);
		self::save_connection(
			$state['user'],
			'sp',
			array(
				'refresh_token'      => $tok['refresh_token'],
				'selling_partner_id' => $selling_partner_id,
				'region'             => $state['region'],
				'connected_at'       => time(),
			)
		);
	}

	public static function ads_finish( array $state, string $code ): void {
		$tok     = self::lwa_token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri( 'ads' ),
				'client_id'     => Ecomify_App_Settings::get( 'ads_client_id' ),
				'client_secret' => Ecomify_App_Settings::get( 'ads_client_secret' ),
			)
		);
		$conn    = array( 'refresh_token' => $tok['refresh_token'], 'region' => $state['region'], 'connected_at' => time(), 'profiles' => array() );
		$access  = $tok['access_token'];
		$res     = self::ads_request( 'GET', '/v2/profiles', $access, $state['region'] );
		foreach ( (array) $res as $p ) {
			if ( isset( $p['profileId'] ) ) {
				$conn['profiles'][] = array(
					'id'          => (string) $p['profileId'],
					'country'     => $p['countryCode'] ?? '',
					'currency'    => $p['currencyCode'] ?? '',
					'type'        => $p['accountInfo']['type'] ?? '',
					'name'        => $p['accountInfo']['name'] ?? '',
				);
			}
		}
		self::save_connection( $state['user'], 'ads', $conn );
	}

	/* ---------------- Tokens ---------------- */

	private static function lwa_token( array $body ): array {
		$res = wp_remote_post(
			self::LWA_TOKEN_URL,
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8' ),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'Could not reach Amazon: ' . $res->get_error_message() );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || empty( $data['access_token'] ) ) {
			throw new RuntimeException( 'Amazon refused the sign-in: ' . ( $data['error_description'] ?? $data['error'] ?? 'unknown error' ) );
		}
		return $data;
	}

	private static function access_token( string $kind, array $conn, string $cache_key ): string {
		$cached = get_transient( $cache_key );
		if ( $cached ) {
			return Ecomify_App_Settings::decrypt( $cached );
		}
		$client = 'sp' === $kind ? 'sp' : 'ads';
		$tok    = self::lwa_token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $conn['refresh_token'],
				'client_id'     => Ecomify_App_Settings::get( $client . '_client_id' ),
				'client_secret' => Ecomify_App_Settings::get( $client . '_client_secret' ),
			)
		);
		set_transient( $cache_key, Ecomify_App_Settings::encrypt( $tok['access_token'] ), max( 60, (int) ( $tok['expires_in'] ?? 3600 ) - 120 ) );
		return $tok['access_token'];
	}

	/* ---------------- Connection storage ---------------- */

	public static function save_connection( int $user_id, string $kind, array $data ): void {
		update_user_meta( $user_id, 'ecomify_conn_' . $kind, Ecomify_App_Settings::encrypt( wp_json_encode( $data ) ) );
		delete_transient( 'ecomify_at_' . $kind . '_' . $user_id );
	}

	public static function connection( int $user_id, string $kind ): ?array {
		$raw = get_user_meta( $user_id, 'ecomify_conn_' . $kind, true );
		if ( ! $raw ) {
			return null;
		}
		$data = json_decode( Ecomify_App_Settings::decrypt( $raw ), true );
		return is_array( $data ) && ! empty( $data['refresh_token'] ) ? $data : null;
	}

	public static function disconnect( int $user_id, string $kind ): void {
		delete_user_meta( $user_id, 'ecomify_conn_' . $kind );
		delete_transient( 'ecomify_at_' . $kind . '_' . $user_id );
	}

	public static function status( int $user_id ): array {
		$sp  = self::connection( $user_id, 'sp' );
		$ads = self::connection( $user_id, 'ads' );
		return array(
			'sp'  => $sp ? array( 'connected' => true, 'seller_id' => $sp['selling_partner_id'] ?? '', 'since' => $sp['connected_at'] ?? 0, 'region' => $sp['region'] ?? 'na' ) : array( 'connected' => false ),
			'ads' => $ads ? array( 'connected' => true, 'profiles' => $ads['profiles'] ?? array(), 'since' => $ads['connected_at'] ?? 0 ) : array( 'connected' => false ),
			'configured' => array(
				'sp'  => (bool) Ecomify_App_Settings::get( 'sp_app_id' ),
				'ads' => (bool) Ecomify_App_Settings::get( 'ads_client_id' ),
			),
		);
	}

	/* ---------------- SP-API client ---------------- */

	/**
	 * @param int|null $user_id null = use the platform's own authorization (for public catalog/fee lookups).
	 */
	public static function sp_request( ?int $user_id, string $method, string $path, array $query = array(), ?array $body = null ): array {
		if ( null === $user_id ) {
			$rt = Ecomify_App_Settings::get( 'sp_platform_refresh_token' );
			if ( ! $rt ) {
				throw new RuntimeException( 'Amazon lookups are not configured yet.' );
			}
			$conn = array( 'refresh_token' => $rt, 'region' => Ecomify_App_Settings::get( 'sp_platform_region' ) ?: 'na' );
			$key  = 'ecomify_at_sp_platform';
		} else {
			$conn = self::connection( $user_id, 'sp' );
			if ( ! $conn ) {
				throw new RuntimeException( 'Connect Seller Central first.' );
			}
			$key = 'ecomify_at_sp_' . $user_id;
		}
		$token = self::access_token( 'sp', $conn, $key );
		$host  = self::SP_REGIONS[ $conn['region'] ?? 'na' ]['api'];
		$url   = $host . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$args  = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array(
				'x-amz-access-token' => $token,
				'Accept'             => 'application/json',
				'Content-Type'       => 'application/json',
				'User-Agent'         => 'EcomifyAI/1.0 (Language=PHP)',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'Could not reach Amazon: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true ) ?: array();
		if ( $code >= 400 ) {
			$msg = $data['errors'][0]['message'] ?? ( 'HTTP ' . $code );
			throw new RuntimeException( 'Amazon returned an error: ' . $msg );
		}
		return $data;
	}

	public static function marketplace_id( ?int $user_id ): string {
		$conn   = $user_id ? self::connection( $user_id, 'sp' ) : null;
		$region = $conn['region'] ?? ( Ecomify_App_Settings::get( 'sp_platform_region' ) ?: 'na' );
		return self::SP_REGIONS[ $region ]['marketplace'];
	}

	/** Catalog details for any ASIN. */
	public static function catalog_item( ?int $user_id, string $asin ): array {
		$mp   = self::marketplace_id( $user_id );
		$data = self::sp_request(
			$user_id,
			'GET',
			'/catalog/2022-04-01/items/' . rawurlencode( $asin ),
			array( 'marketplaceIds' => $mp, 'includedData' => 'summaries,attributes,images,salesRanks,dimensions' )
		);
		$attr    = $data['attributes'] ?? array();
		$bullets = array();
		foreach ( $attr['bullet_point'] ?? array() as $b ) {
			$bullets[] = $b['value'] ?? '';
		}
		$images = array();
		foreach ( $data['images'] ?? array() as $set ) {
			foreach ( $set['images'] ?? array() as $img ) {
				if ( 'MAIN' === ( $img['variant'] ?? '' ) || ! in_array( $img['variant'] ?? '', array_column( $images, 'variant' ), true ) ) {
					$images[ $img['variant'] ?? count( $images ) ] = array( 'variant' => $img['variant'] ?? '', 'link' => $img['link'] ?? '' );
				}
			}
		}
		$rank = null;
		foreach ( $data['salesRanks'] ?? array() as $sr ) {
			foreach ( $sr['displayGroupRanks'] ?? array() as $r ) {
				$rank = array( 'rank' => $r['rank'] ?? null, 'category' => $r['title'] ?? '' );
				break 2;
			}
		}
		return array(
			'asin'        => $asin,
			'title'       => $data['summaries'][0]['itemName'] ?? ( $attr['item_name'][0]['value'] ?? '' ),
			'brand'       => $data['summaries'][0]['brand'] ?? '',
			'bullets'     => array_values( array_filter( $bullets ) ),
			'description' => $attr['product_description'][0]['value'] ?? '',
			'image_count' => count( $images ),
			'bsr'         => $rank,
		);
	}

	/** Amazon's own fee estimate (referral + FBA) for an ASIN at a price. */
	public static function fees( ?int $user_id, string $asin, float $price, bool $fba = true ): array {
		$data = self::sp_request(
			$user_id,
			'POST',
			'/products/fees/v0/items/' . rawurlencode( $asin ) . '/feesEstimate',
			array(),
			array(
				'FeesEstimateRequest' => array(
					'MarketplaceId'       => self::marketplace_id( $user_id ),
					'IsAmazonFulfilled'   => $fba,
					'PriceToEstimateFees' => array( 'ListingPrice' => array( 'CurrencyCode' => 'USD', 'Amount' => $price ) ),
					'Identifier'          => 'ecomify-' . wp_generate_password( 8, false ),
				),
			)
		);
		$out = array( 'total' => null, 'referral' => null, 'fba' => null );
		$est = $data['payload']['FeesEstimateResult']['FeesEstimate'] ?? null;
		if ( $est ) {
			$out['total'] = $est['TotalFeesEstimate']['Amount'] ?? null;
			foreach ( $est['FeeDetailList'] ?? array() as $f ) {
				if ( 'ReferralFee' === $f['FeeType'] ) {
					$out['referral'] = $f['FinalFee']['Amount'] ?? null;
				} elseif ( 'FBAFees' === $f['FeeType'] ) {
					$out['fba'] = $f['FinalFee']['Amount'] ?? null;
				}
			}
		}
		return $out;
	}

	/** Sales totals for the seller's account (Sales API order metrics). */
	public static function sales_summary( int $user_id, int $days = 30 ): array {
		$end   = gmdate( 'Y-m-d\TH:i:s\Z', time() - 300 );
		$start = gmdate( 'Y-m-d\TH:i:s\Z', time() - $days * 86400 );
		$prev  = gmdate( 'Y-m-d\TH:i:s\Z', time() - 2 * $days * 86400 );
		$mp    = self::marketplace_id( $user_id );
		$get   = function ( $from, $to ) use ( $user_id, $mp ) {
			$d = self::sp_request( $user_id, 'GET', '/sales/v1/orderMetrics', array( 'marketplaceIds' => $mp, 'interval' => $from . '--' . $to, 'granularity' => 'Total' ) );
			$m = $d['payload'][0] ?? array();
			return array( 'sales' => (float) ( $m['totalSales']['amount'] ?? 0 ), 'units' => (int) ( $m['unitCount'] ?? 0 ), 'orders' => (int) ( $m['orderCount'] ?? 0 ) );
		};
		$now  = $get( $start, $end );
		$was  = $get( $prev, $start );
		$now['change_pct'] = $was['sales'] > 0 ? round( ( $now['sales'] - $was['sales'] ) / $was['sales'] * 100, 1 ) : null;
		return $now;
	}

	/* ---------------- Ads API client ---------------- */

	public static function ads_request( string $method, string $path, string $access_token, string $region = 'na', ?string $profile_id = null, $body = null, array $extra_headers = array() ) {
		$host    = self::ADS_REGIONS[ $region ]['api'] ?? self::ADS_REGIONS['na']['api'];
		$headers = array_merge(
			array(
				'Authorization'                   => 'Bearer ' . $access_token,
				'Amazon-Advertising-API-ClientId' => Ecomify_App_Settings::get( 'ads_client_id' ),
				'Accept'                          => 'application/json',
			),
			$extra_headers
		);
		if ( $profile_id ) {
			$headers['Amazon-Advertising-API-Scope'] = $profile_id;
		}
		$args = array( 'method' => $method, 'timeout' => 25, 'headers' => $headers );
		if ( null !== $body ) {
			$args['body'] = is_string( $body ) ? $body : wp_json_encode( $body );
			$args['headers']['Content-Type'] = $args['headers']['Content-Type'] ?? 'application/json';
		}
		$res = wp_remote_request( $host . $path, $args );
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'Could not reach Amazon Ads: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 ) {
			throw new RuntimeException( 'Amazon Ads returned an error: ' . ( $data['details'] ?? $data['message'] ?? ( 'HTTP ' . $code ) ) );
		}
		return $data;
	}

	public static function ads_access( int $user_id ): array {
		$conn = self::connection( $user_id, 'ads' );
		if ( ! $conn ) {
			throw new RuntimeException( 'Connect Amazon Ads first.' );
		}
		return array( self::access_token( 'ads', $conn, 'ecomify_at_ads_' . $user_id ), $conn );
	}

	/**
	 * Starts an async Sponsored Products search term report (Ads API v3 reporting).
	 * Returns the report id; poll with ads_report_status().
	 */
	public static function ads_request_search_term_report( int $user_id, string $profile_id, int $days = 30 ): string {
		list( $token, $conn ) = self::ads_access( $user_id );
		$res = self::ads_request(
			'POST',
			'/reporting/reports',
			$token,
			$conn['region'],
			$profile_id,
			array(
				'name'          => 'Ecomify AI search terms ' . gmdate( 'Y-m-d' ),
				'startDate'     => gmdate( 'Y-m-d', time() - $days * 86400 ),
				'endDate'       => gmdate( 'Y-m-d', time() - 86400 ),
				'configuration' => array(
					'adProduct'    => 'SPONSORED_PRODUCTS',
					'groupBy'      => array( 'searchTerm' ),
					'columns'      => array( 'campaignName', 'adGroupName', 'targeting', 'matchType', 'searchTerm', 'impressions', 'clicks', 'cost', 'sales7d', 'purchases7d' ),
					'reportTypeId' => 'spSearchTerm',
					'timeUnit'     => 'SUMMARY',
					'format'       => 'GZIP_JSON',
				),
			),
			array( 'Content-Type' => 'application/vnd.createasyncreportrequest.v3+json' )
		);
		return (string) ( $res['reportId'] ?? '' );
	}

	/** @return array{status:string, rows?:array} rows are in the same shape as an uploaded search term report. */
	public static function ads_report_status( int $user_id, string $profile_id, string $report_id ): array {
		list( $token, $conn ) = self::ads_access( $user_id );
		$res    = self::ads_request( 'GET', '/reporting/reports/' . rawurlencode( $report_id ), $token, $conn['region'], $profile_id );
		$status = $res['status'] ?? 'UNKNOWN';
		if ( 'COMPLETED' !== $status || empty( $res['url'] ) ) {
			return array( 'status' => $status );
		}
		$dl = wp_remote_get( $res['url'], array( 'timeout' => 60 ) );
		if ( is_wp_error( $dl ) ) {
			throw new RuntimeException( 'Could not download the Amazon Ads report.' );
		}
		$json = json_decode( (string) gzdecode( wp_remote_retrieve_body( $dl ) ), true ) ?: array();
		$rows = array();
		foreach ( $json as $r ) {
			$rows[] = array(
				'Campaign Name'          => $r['campaignName'] ?? '',
				'Ad Group Name'          => $r['adGroupName'] ?? '',
				'Targeting'              => $r['targeting'] ?? '',
				'Match Type'             => $r['matchType'] ?? '',
				'Customer Search Term'   => $r['searchTerm'] ?? '',
				'Impressions'            => (string) ( $r['impressions'] ?? 0 ),
				'Clicks'                 => (string) ( $r['clicks'] ?? 0 ),
				'Spend'                  => (string) ( $r['cost'] ?? 0 ),
				'7 Day Total Sales'      => (string) ( $r['sales7d'] ?? 0 ),
				'7 Day Total Orders (#)' => (string) ( $r['purchases7d'] ?? 0 ),
			);
		}
		return array( 'status' => 'COMPLETED', 'rows' => $rows );
	}
}
