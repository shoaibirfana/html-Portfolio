<?php
/**
 * Mock Anthropic + Amazon endpoints for local tests (php -S 127.0.0.1:8111 mock-server.php).
 */
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$body = json_decode( (string) file_get_contents( 'php://input' ), true ) ?: array();
header( 'Content-Type: application/json' );
file_put_contents( sys_get_temp_dir() . '/ecomify-mock.log', date( 'H:i:s' ) . " $path " . substr( json_encode( $body ), 0, 300 ) . "\n", FILE_APPEND );

/* ---- Anthropic ---- */
if ( '/v1/messages' === $path ) {
	$last = end( $body['messages'] );
	$msg  = is_string( $last['content'] ) ? $last['content'] : '';
	$has_tool_result = is_array( $last['content'] ) && isset( $last['content'][0]['type'] ) && 'tool_result' === $last['content'][0]['type'];
	if ( $has_tool_result ) {
		$txt = $last['content'][0]['content'];
		echo json_encode( array( 'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => 'Tool said: ' . substr( $txt, 0, 160 ) ) ), 'usage' => array( 'input_tokens' => 10, 'output_tokens' => 10 ) ) );
		exit;
	}
	if ( preg_match( '/B0[A-Z0-9]{8}/', $msg, $m ) ) {
		echo json_encode( array( 'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'stop_reason' => 'tool_use', 'content' => array( array( 'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup_asin', 'input' => array( 'asin' => $m[0] ) ) ), 'usage' => array( 'input_tokens' => 10, 'output_tokens' => 10 ) ) );
		exit;
	}
	if ( false !== stripos( $msg, 'ppc' ) ) {
		echo json_encode( array( 'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'stop_reason' => 'tool_use', 'content' => array( array( 'type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'my_last_ppc_audit', 'input' => array() ) ), 'usage' => array( 'input_tokens' => 10, 'output_tokens' => 10 ) ) );
		exit;
	}
	echo json_encode( array( 'id' => 'msg_0', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => 'Echo: ' . $msg . ' | system has ' . count( $body['tools'] ) . ' tools, effort=' . ( $body['output_config']['effort'] ?? '?' ) ) ), 'usage' => array( 'input_tokens' => 10, 'output_tokens' => 10 ) ) );
	exit;
}

/* ---- Amazon LWA ---- */
if ( '/auth/o2/token' === $path ) {
	parse_str( (string) file_get_contents( 'php://input' ), $f );
	echo json_encode( array( 'access_token' => 'Atza|mock-' . ( $f['grant_type'] ?? '' ), 'refresh_token' => 'Atzr|mock-refresh', 'token_type' => 'bearer', 'expires_in' => 3600 ) );
	exit;
}
/* ---- SP-API ---- */
if ( preg_match( '#^/catalog/2022-04-01/items/(\w+)$#', $path, $m ) ) {
	echo json_encode( array(
		'asin' => $m[1],
		'summaries' => array( array( 'itemName' => 'Mock Garlic Press Stainless Steel', 'brand' => 'MockBrand' ) ),
		'attributes' => array( 'bullet_point' => array( array( 'value' => 'Easy to clean' ), array( 'value' => 'Durable' ) ), 'product_description' => array( array( 'value' => 'A garlic press.' ) ) ),
		'images' => array( array( 'images' => array( array( 'variant' => 'MAIN', 'link' => 'x' ), array( 'variant' => 'PT01', 'link' => 'y' ) ) ) ),
		'salesRanks' => array( array( 'displayGroupRanks' => array( array( 'rank' => 1234, 'title' => 'Kitchen & Dining' ) ) ) ),
	) );
	exit;
}
if ( preg_match( '#/feesEstimate$#', $path ) ) {
	$fba = $body['FeesEstimateRequest']['IsAmazonFulfilled'] ?? true;
	echo json_encode( array( 'payload' => array( 'FeesEstimateResult' => array( 'FeesEstimate' => array( 'TotalFeesEstimate' => array( 'Amount' => $fba ? 7.85 : 3.0 ), 'FeeDetailList' => array( array( 'FeeType' => 'ReferralFee', 'FinalFee' => array( 'Amount' => 3.0 ) ), array( 'FeeType' => 'FBAFees', 'FinalFee' => array( 'Amount' => 4.85 ) ) ) ) ) ) ) );
	exit;
}
if ( '/sales/v1/orderMetrics' === $path ) {
	$prev = str_contains( $_SERVER['REQUEST_URI'], gmdate( 'Y-m-d', time() - 60 * 86400 ) );
	echo json_encode( array( 'payload' => array( array( 'totalSales' => array( 'amount' => $prev ? 9000 : 12000 ), 'unitCount' => $prev ? 300 : 400, 'orderCount' => $prev ? 280 : 380 ) ) ) );
	exit;
}
/* ---- Ads ---- */
if ( '/v2/profiles' === $path ) {
	echo json_encode( array( array( 'profileId' => 123456, 'countryCode' => 'US', 'currencyCode' => 'USD', 'accountInfo' => array( 'type' => 'seller', 'name' => 'Mock Seller' ) ) ) );
	exit;
}
http_response_code( 404 );
echo json_encode( array( 'errors' => array( array( 'message' => 'mock: no route ' . $path ) ) ) );
