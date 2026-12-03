<?php
/**
 * Ecomify AI assistant: Claude with a manual tool loop over the app's own tools.
 * Runs inside one PHP request (shared hosting has no long-lived workers), so the
 * loop is capped and conversation history is kept as plain text turns.
 */

defined( 'ABSPATH' ) || exit;

class Ecomify_Assistant {

	const MAX_TOOL_ROUNDS = 6;
	const MAX_HISTORY     = 20;

	private int $user_id;

	public function __construct( int $user_id ) {
		$this->user_id = $user_id;
	}

	private function system_prompt(): string {
		$wa = 'https://wa.me/19413050102';
		return <<<TXT
You are Ecomify AI, the assistant inside Team Ecomify's free Amazon seller toolkit (teamecomify.com).
You help sellers with product research, keywords, listings, PPC, profit and account health.

How to answer:
- Be direct and practical. Short paragraphs or tight lists. Lead with the answer, then the why.
- Use the tools whenever the question touches the seller's own data (connected Seller Central / Ads accounts, their last PPC audit) or an ASIN; do not guess numbers you could look up.
- If a number comes from a tool, say where it came from. If data is missing, say what to connect or upload instead of inventing it.
- Reply in the language the seller writes in (English, Urdu, Roman Urdu, Hindi, Arabic and so on).
- Never quote Team Ecomify service prices. If the seller wants hands-on help, offer a free consultation (submit_consultation_request only after they agree to share contact details) or WhatsApp: {$wa}.
- Do not help with anything that breaks Amazon policy (review manipulation, fake accounts, scraping, black-hat reinstatement).
TXT;
	}

	private function tools(): array {
		$tools = array(
			array(
				'name'         => 'team_ecomify_knowledge',
				'description'  => 'Search Team Ecomify\'s knowledge base (services, guides, Amazon/Walmart/Shopify/TikTok Shop selling advice). Use for general how-to questions and anything about Team Ecomify.',
				'input_schema' => array( 'type' => 'object', 'properties' => array( 'question' => array( 'type' => 'string' ) ), 'required' => array( 'question' ) ),
			),
			array(
				'name'         => 'lookup_asin',
				'description'  => 'Get an Amazon product\'s catalog data (title, brand, bullets, description, image count, best seller rank) from the Selling Partner API.',
				'input_schema' => array( 'type' => 'object', 'properties' => array( 'asin' => array( 'type' => 'string', 'description' => '10-character ASIN' ) ), 'required' => array( 'asin' ) ),
			),
			array(
				'name'         => 'amazon_fees',
				'description'  => 'Amazon\'s own fee estimate (referral fee + FBA fulfilment fee) for an ASIN at a given price.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array( 'asin' => array( 'type' => 'string' ), 'price' => array( 'type' => 'number' ), 'fba' => array( 'type' => 'boolean', 'description' => 'true for FBA, false for FBM. Default true.' ) ),
					'required'   => array( 'asin', 'price' ),
				),
			),
			array(
				'name'         => 'listing_audit',
				'description'  => 'Score an Amazon listing (title, bullets, description, images, main keyword) and return ranked fixes.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'title'        => array( 'type' => 'string' ),
						'bullets'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'description'  => array( 'type' => 'string' ),
						'image_count'  => array( 'type' => 'integer' ),
						'main_keyword' => array( 'type' => 'string' ),
					),
					'required'   => array( 'title' ),
				),
			),
			array(
				'name'         => 'my_last_ppc_audit',
				'description'  => 'The signed-in seller\'s most recent PPC audit from uploaded reports: KPIs, top issues, negatives, harvest and bid changes.',
				'input_schema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			),
			array(
				'name'         => 'my_sales',
				'description'  => 'The signed-in seller\'s sales, units and orders for the last N days from their connected Seller Central account, with change vs the previous period.',
				'input_schema' => array( 'type' => 'object', 'properties' => array( 'days' => array( 'type' => 'integer', 'description' => '1-90, default 30' ) ) ),
			),
			array(
				'name'         => 'submit_consultation_request',
				'description'  => 'Send the seller\'s request for a free consultation to Team Ecomify. Only call after the seller explicitly agrees to share their name and email or WhatsApp.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'name'     => array( 'type' => 'string' ),
						'email'    => array( 'type' => 'string' ),
						'whatsapp' => array( 'type' => 'string' ),
						'service'  => array( 'type' => 'string' ),
						'message'  => array( 'type' => 'string' ),
						'consent'  => array( 'type' => 'boolean', 'description' => 'true only if the seller explicitly agreed to share these contact details' ),
					),
					'required'   => array( 'name', 'email', 'message', 'consent' ),
				),
			),
		);
		return $tools;
	}

	/* ---------------- Tools ---------------- */

	private function run_tool( string $name, array $in ): array {
		try {
			switch ( $name ) {
				case 'team_ecomify_knowledge':
					return $this->connector( 'ask_team_ecomify', array( 'question' => (string) ( $in['question'] ?? '' ) ) );
				case 'listing_audit':
					return $this->connector( 'listing_quick_audit', $in );
				case 'submit_consultation_request':
					$in['source'] = 'Ecomify AI app';
					return $this->connector( 'submit_consultation_request', $in );
				case 'lookup_asin':
					$asin = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $in['asin'] ?? '' ) ) );
					if ( ! preg_match( '/^[A-Z0-9]{10}$/', $asin ) ) {
						return array( 'That is not a valid ASIN.', true );
					}
					return array( wp_json_encode( Ecomify_Amazon::catalog_item( $this->sp_user(), $asin ) ), false );
				case 'amazon_fees':
					$asin = strtoupper( (string) ( $in['asin'] ?? '' ) );
					return array( wp_json_encode( Ecomify_Amazon::fees( $this->sp_user(), $asin, (float) ( $in['price'] ?? 0 ), (bool) ( $in['fba'] ?? true ) ) ), false );
				case 'my_last_ppc_audit':
					$a = get_user_meta( $this->user_id, 'ecomify_last_ppc_audit', true );
					if ( ! $a ) {
						return array( 'No PPC audit yet. Ask the seller to upload a search term report (and ideally a bulk file) in PPC Audit.', false );
					}
					$a = json_decode( $a, true );
					unset( $a['products'] );
					foreach ( array( 'negatives', 'harvest', 'bids' ) as $k ) {
						$a[ $k ] = array_slice( $a[ $k ] ?? array(), 0, 15 );
					}
					return array( wp_json_encode( $a ), false );
				case 'my_sales':
					if ( ! $this->user_id ) {
						return array( 'The seller is not signed in. Ask them to sign in and connect Seller Central.', false );
					}
					$days = max( 1, min( 90, (int) ( $in['days'] ?? 30 ) ) );
					return array( wp_json_encode( Ecomify_Amazon::sales_summary( $this->user_id, $days ) + array( 'days' => $days ) ), false );
			}
			return array( 'Unknown tool.', true );
		} catch ( Throwable $e ) {
			return array( $e->getMessage(), true );
		}
	}

	/** Use the seller's own SP-API connection when they have one, else the platform's. */
	private function sp_user(): ?int {
		return ( $this->user_id && Ecomify_Amazon::connection( $this->user_id, 'sp' ) ) ? $this->user_id : null;
	}

	private function connector( string $tool, array $args ): array {
		if ( ! class_exists( 'Ecomify_AI_Connector' ) || ! method_exists( 'Ecomify_AI_Connector', 'run_tool' ) ) {
			return array( 'This tool is not available right now.', true );
		}
		$r = Ecomify_AI_Connector::run_tool( $tool, $args );
		return array( $r['text'], $r['is_error'] );
	}

	/* ---------------- Chat ---------------- */

	/**
	 * @param array $history list of ['role'=>'user'|'assistant','text'=>string]
	 * @return array{text:string, tools_used:string[]}
	 */
	public function chat( array $history, string $message ): array {
		$key = Ecomify_App_Settings::get( 'anthropic_api_key' );
		if ( ! $key ) {
			throw new RuntimeException( 'The AI assistant is not configured yet.' );
		}
		$opts   = array( 'apiKey' => $key );
		$base   = getenv( 'ECOMIFY_ANTHROPIC_BASE_URL' ); // tests only
		if ( $base ) {
			$opts['baseUrl'] = $base;
		}
		$client = new Anthropic\Client( ...$opts );

		$messages = array();
		foreach ( array_slice( $history, -self::MAX_HISTORY ) as $turn ) {
			$role = 'assistant' === ( $turn['role'] ?? '' ) ? 'assistant' : 'user';
			$text = trim( (string) ( $turn['text'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			// Keep strict user/assistant alternation.
			if ( $messages && end( $messages )['role'] === $role ) {
				$messages[ count( $messages ) - 1 ]['content'] .= "\n\n" . $text;
			} else {
				$messages[] = array( 'role' => $role, 'content' => $text );
			}
		}
		if ( $messages && 'user' === end( $messages )['role'] ) {
			array_pop( $messages );
		}
		if ( $messages && 'assistant' === $messages[0]['role'] ) {
			array_shift( $messages );
		}
		$messages[] = array( 'role' => 'user', 'content' => $message );

		$used = array();
		for ( $round = 0; $round <= self::MAX_TOOL_ROUNDS; $round++ ) {
			$resp = $client->beta->messages->create(
				model: Ecomify_App_Settings::get( 'claude_model' ),
				maxTokens: 8000,
				system: $this->system_prompt(),
				messages: $messages,
				tools: $this->tools(),
				outputConfig: array( 'effort' => 'low' ),
				betas: array( 'server-side-fallback-2026-07-01' ),
				fallbacks: 'default',
				metadata: array( 'userID' => 'ecomify-' . ( $this->user_id ?: 'guest' ) ),
			);

			$tool_calls = array();
			$text       = '';
			foreach ( $resp->content as $block ) {
				if ( 'text' === $block->type ) {
					$text .= $block->text;
				} elseif ( 'tool_use' === $block->type ) {
					$tool_calls[] = $block;
				}
			}

			if ( 'tool_use' !== $resp->stopReason || ! $tool_calls || $round === self::MAX_TOOL_ROUNDS ) {
				if ( 'refusal' === $resp->stopReason && '' === trim( $text ) ) {
					$text = 'Sorry, I can\'t help with that one. For anything else about selling on Amazon, ask away.';
				}
				return array( 'text' => trim( $text ), 'tools_used' => array_values( array_unique( $used ) ) );
			}

			$messages[] = array( 'role' => 'assistant', 'content' => $resp->content );
			$results    = array();
			foreach ( $tool_calls as $call ) {
				$used[]                = $call->name;
				list( $out, $is_err ) = $this->run_tool( $call->name, (array) $call->input );
				$results[]             = array(
					'type'      => 'tool_result',
					'toolUseID' => $call->id,
					'content'   => mb_substr( (string) $out, 0, 20000 ),
					'isError'   => (bool) $is_err,
				);
			}
			$messages[] = array( 'role' => 'user', 'content' => $results );
		}
		return array( 'text' => '', 'tools_used' => $used );
	}
}
