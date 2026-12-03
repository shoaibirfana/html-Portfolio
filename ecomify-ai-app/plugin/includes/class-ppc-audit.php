<?php
/**
 * Amazon Ads audit engine. Takes parsed report sheets (from Ecomify_Report_Reader)
 * and returns KPIs, negatives, harvest candidates, bid changes, placement advice,
 * structure checks and an issue list ranked by estimated monthly dollar impact.
 *
 * Pure PHP, no WordPress dependency.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

class Ecomify_PPC_Audit {

	/** Column name candidates (normalised) for each field we use. Order = preference. */
	const COLS = array(
		'date'      => array( 'date' ),
		'campaign'  => array( 'campaign name', 'campaign name informational only', 'campaign' ),
		'adgroup'   => array( 'ad group name', 'ad group name informational only', 'ad group' ),
		'term'      => array( 'customer search term', 'search term' ),
		'targeting' => array( 'targeting', 'keyword text', 'keyword', 'product targeting expression' ),
		'match'     => array( 'match type' ),
		'impr'      => array( 'impressions' ),
		'clicks'    => array( 'clicks' ),
		'spend'     => array( 'spend', 'cost' ),
		'sales'     => array( '7 day total sales', '14 day total sales', 'total sales', 'sales', 'attributed sales 7d', 'attributed sales 14d' ),
		'orders'    => array( '7 day total orders', '14 day total orders', 'total orders', 'orders', 'attributed conversions 7d', 'attributed conversions 14d' ),
		'placement' => array( 'placement' ),
		'bid'       => array( 'bid', 'max bid', 'keyword bid' ),
		'entity'    => array( 'entity', 'record type' ),
		'state'     => array( 'state', 'status' ),
		'targ_type' => array( 'targeting type', 'campaign targeting type' ),
		'camp_id'   => array( 'campaign id' ),
		'ag_id'     => array( 'ad group id' ),
		'asin'      => array( 'advertised asin', 'asin informational only' ),
		'sku'       => array( 'advertised sku', 'sku' ),
		'product'   => array( 'product' ),
		'budget'    => array( 'daily budget', 'budget' ),
		'sessions'  => array( 'sessions total', 'sessions' ),
		'bsales'    => array( 'ordered product sales' ),
	);

	private array $opt;
	private array $files   = array();
	private array $terms   = array(); // key => agg
	private array $targets = array();
	private array $places  = array();
	private array $products = array();
	private array $bulk    = array( 'campaigns' => array(), 'adgroups' => array(), 'keywords' => array(), 'negatives' => array() );
	private ?float $business_sales = null;
	private array $dates   = array();

	public function __construct( array $options = array() ) {
		$this->opt = array_merge(
			array(
				'target_acos'   => 25.0,
				'min_spend'     => 15.0,
				'min_orders'    => 3,
				'period_days'   => 0,
			),
			$options
		);
		$this->opt['target_acos'] = max( 1.0, (float) $this->opt['target_acos'] );
	}

	/* ---------------- Input ---------------- */

	public function add_file( string $name, array $parsed ): void {
		foreach ( $parsed['sheets'] as $sheet_name => $sheet ) {
			$type = Ecomify_Report_Reader::detect( (string) $sheet_name, $sheet['headers'] );
			if ( 'unknown' === $type && count( $parsed['sheets'] ) > 1 ) {
				continue; // ignore helper tabs inside bulk workbooks
			}
			$this->files[] = array( 'name' => $name, 'sheet' => (string) $sheet_name, 'type' => $type, 'label' => Ecomify_Report_Reader::label( $type ), 'rows' => count( $sheet['rows'] ) );
			if ( 'unknown' === $type || ! $sheet['rows'] ) {
				continue;
			}
			$map = $this->column_map( $sheet['headers'] );
			foreach ( $sheet['rows'] as $row ) {
				$this->ingest( $type, $row, $map, (string) $sheet_name );
			}
		}
	}

	private function column_map( array $headers ): array {
		$norm = array();
		foreach ( $headers as $h ) {
			$norm[ Ecomify_Report_Reader::norm( $h ) ] = $h;
		}
		$map = array();
		foreach ( self::COLS as $field => $cands ) {
			foreach ( $cands as $c ) {
				if ( isset( $norm[ $c ] ) ) {
					$map[ $field ][] = $norm[ $c ];
				}
			}
			foreach ( $cands as $c ) {
				foreach ( $norm as $n => $orig ) {
					if ( strlen( $c ) > 4 && str_starts_with( $n, $c ) && ! in_array( $orig, $map[ $field ] ?? array(), true ) ) {
						$map[ $field ][] = $orig;
					}
				}
			}
		}
		return $map;
	}

	private static function v( array $row, array $map, string $field ): string {
		foreach ( $map[ $field ] ?? array() as $col ) {
			$val = trim( (string) ( $row[ $col ] ?? '' ) );
			if ( '' !== $val ) {
				return $val;
			}
		}
		return '';
	}

	private static function n( array $row, array $map, string $field ): float {
		$s = self::v( $row, $map, $field );
		if ( '' === $s ) {
			return 0.0;
		}
		$s = str_replace( array( '$', '£', '€', ',', '%', ' ' ), '', $s );
		return is_numeric( $s ) ? (float) $s : 0.0;
	}

	private static function blank(): array {
		return array( 'impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'sales' => 0.0, 'orders' => 0.0 );
	}

	private static function add( array &$agg, array $row, array $map ): void {
		foreach ( array( 'impr', 'clicks', 'spend', 'sales', 'orders' ) as $k ) {
			$agg[ $k ] += self::n( $row, $map, $k );
		}
	}

	private function ingest( string $type, array $row, array $map, string $sheet ): void {
		$date = 'bulk' === $type ? '' : self::v( $row, $map, 'date' );
		if ( '' !== $date ) {
			$ts = is_numeric( $date ) ? (int) ( ( (float) $date - 25569 ) * 86400 ) : strtotime( $date );
			if ( $ts && $ts > 1420070400 && $ts < time() + 86400 ) {
				$this->dates[] = $ts;
			}
		}
		$campaign = self::v( $row, $map, 'campaign' );
		$adgroup  = self::v( $row, $map, 'adgroup' );

		switch ( $type ) {
			case 'search_terms':
			case 'sb_search_terms':
				$term = strtolower( self::v( $row, $map, 'term' ) );
				if ( '' === $term ) {
					return;
				}
				$key = $campaign . '|' . $adgroup . '|' . $term;
				if ( ! isset( $this->terms[ $key ] ) ) {
					$this->terms[ $key ] = self::blank() + array(
						'term'      => $term,
						'campaign'  => $campaign,
						'adgroup'   => $adgroup,
						'targeting' => self::v( $row, $map, 'targeting' ),
						'match'     => strtolower( self::v( $row, $map, 'match' ) ),
						'sb'        => 'sb_search_terms' === $type,
					);
				}
				self::add( $this->terms[ $key ], $row, $map );
				// Search term rows also tell us target-level performance.
				$this->add_target( $row, $map, $campaign, $adgroup );
				break;

			case 'targeting':
				$this->add_target( $row, $map, $campaign, $adgroup, true );
				break;

			case 'placement':
				$p = self::v( $row, $map, 'placement' );
				if ( '' === $p ) {
					return;
				}
				$this->places[ $p ] = $this->places[ $p ] ?? self::blank() + array( 'placement' => $p );
				self::add( $this->places[ $p ], $row, $map );
				break;

			case 'advertised_product':
				$id = self::v( $row, $map, 'asin' ) ?: self::v( $row, $map, 'sku' );
				if ( '' === $id ) {
					return;
				}
				$this->products[ $id ] = $this->products[ $id ] ?? self::blank() + array( 'asin' => self::v( $row, $map, 'asin' ), 'sku' => self::v( $row, $map, 'sku' ) );
				self::add( $this->products[ $id ], $row, $map );
				break;

			case 'business':
				$this->business_sales = ( $this->business_sales ?? 0 ) + self::n( $row, $map, 'bsales' );
				break;

			case 'bulk':
				$this->ingest_bulk( $row, $map, $sheet );
				break;
		}
	}

	private function add_target( array $row, array $map, string $campaign, string $adgroup, bool $authoritative = false ): void {
		$t = self::v( $row, $map, 'targeting' );
		if ( '' === $t ) {
			return;
		}
		$match = strtolower( self::v( $row, $map, 'match' ) );
		$key   = $campaign . '|' . $adgroup . '|' . strtolower( $t ) . '|' . $match;
		if ( ! isset( $this->targets[ $key ] ) ) {
			$this->targets[ $key ] = self::blank() + array( 'targeting' => $t, 'match' => $match, 'campaign' => $campaign, 'adgroup' => $adgroup, 'bid' => 0.0, 'src' => $authoritative ? 'targeting' : 'terms' );
		} elseif ( $authoritative && 'terms' === $this->targets[ $key ]['src'] ) {
			// A real targeting report wins over numbers rebuilt from search terms.
			$this->targets[ $key ] = self::blank() + $this->targets[ $key ];
			$this->targets[ $key ]['src'] = 'targeting';
		}
		if ( $authoritative || 'terms' === $this->targets[ $key ]['src'] ) {
			self::add( $this->targets[ $key ], $row, $map );
		}
	}

	private function ingest_bulk( array $row, array $map, string $sheet ): void {
		$entity = strtolower( self::v( $row, $map, 'entity' ) );
		$camp   = self::v( $row, $map, 'campaign' );
		$cid    = self::v( $row, $map, 'camp_id' );
		$agid   = self::v( $row, $map, 'ag_id' );
		$state  = strtolower( self::v( $row, $map, 'state' ) );
		$product = self::v( $row, $map, 'product' ) ?: $sheet;
		if ( 'campaign' === $entity ) {
			$this->bulk['campaigns'][ $cid ] = self::blank() + array(
				'name'    => $camp,
				'id'      => $cid,
				'state'   => $state,
				'product' => $product,
				'type'    => strtolower( self::v( $row, $map, 'targ_type' ) ),
				'budget'  => self::n( $row, $map, 'budget' ),
			);
			self::add( $this->bulk['campaigns'][ $cid ], $row, $map );
		} elseif ( 'ad group' === $entity ) {
			$this->bulk['adgroups'][ $agid ] = array( 'name' => self::v( $row, $map, 'adgroup' ), 'id' => $agid, 'campaign_id' => $cid, 'keywords' => 0 );
		} elseif ( in_array( $entity, array( 'keyword', 'product targeting' ), true ) ) {
			if ( isset( $this->bulk['adgroups'][ $agid ] ) ) {
				$this->bulk['adgroups'][ $agid ]['keywords']++;
			} else {
				$this->bulk['adgroups'][ $agid ] = array( 'name' => self::v( $row, $map, 'adgroup' ), 'id' => $agid, 'campaign_id' => $cid, 'keywords' => 1 );
			}
			$kw    = self::v( $row, $map, 'targeting' );
			$kwm   = strtolower( self::v( $row, $map, 'match' ) );
			$this->bulk['keywords'][] = array( 'campaign_id' => $cid, 'ad_group_id' => $agid, 'text' => $kw, 'match' => $kwm, 'bid' => self::n( $row, $map, 'bid' ), 'state' => $state );
			// Fill bids into target rows so bid changes start from the real current bid.
			foreach ( $this->targets as &$t ) {
				if ( strtolower( $t['targeting'] ) === strtolower( $kw ) && $t['match'] === $kwm && ( '' === $camp || $t['campaign'] === $camp ) && 0.0 === $t['bid'] ) {
					$t['bid'] = self::n( $row, $map, 'bid' );
				}
			}
			unset( $t );
		} elseif ( str_contains( $entity, 'negative' ) ) {
			$this->bulk['negatives'][ $cid ] = ( $this->bulk['negatives'][ $cid ] ?? 0 ) + 1;
		}
	}

	/* ---------------- Analysis ---------------- */

	public function files(): array {
		return $this->files;
	}

	private function period_days(): int {
		if ( $this->opt['period_days'] > 0 ) {
			return (int) $this->opt['period_days'];
		}
		if ( count( $this->dates ) >= 2 ) {
			return max( 1, (int) round( ( max( $this->dates ) - min( $this->dates ) ) / 86400 ) + 1 );
		}
		return 30;
	}

	private static function acos( array $a ): ?float {
		return $a['sales'] > 0 ? $a['spend'] / $a['sales'] * 100 : null;
	}

	private static function r2( float $x ): float {
		return round( $x, 2 );
	}

	public function run(): array {
		$target = (float) $this->opt['target_acos'];
		$days   = $this->period_days();
		$month  = 30 / $days;

		// Totals: prefer targeting/search-term level (complete), else campaigns from bulk.
		$source = $this->targets ?: ( $this->terms ?: ( $this->bulk['campaigns'] ?: $this->products ) );
		$tot    = self::blank();
		foreach ( $source as $r ) {
			foreach ( $tot as $k => $_ ) {
				$tot[ $k ] += $r[ $k ];
			}
		}
		$kpis = array(
			'spend'       => self::r2( $tot['spend'] ),
			'sales'       => self::r2( $tot['sales'] ),
			'orders'      => (int) $tot['orders'],
			'clicks'      => (int) $tot['clicks'],
			'impressions' => (int) $tot['impr'],
			'acos'        => $tot['sales'] > 0 ? self::r2( $tot['spend'] / $tot['sales'] * 100 ) : null,
			'roas'        => $tot['spend'] > 0 ? self::r2( $tot['sales'] / $tot['spend'] ) : null,
			'cpc'         => $tot['clicks'] > 0 ? self::r2( $tot['spend'] / $tot['clicks'] ) : null,
			'ctr'         => $tot['impr'] > 0 ? self::r2( $tot['clicks'] / $tot['impr'] * 100 ) : null,
			'cvr'         => $tot['clicks'] > 0 ? self::r2( $tot['orders'] / $tot['clicks'] * 100 ) : null,
			'tacos'       => $this->business_sales ? self::r2( $tot['spend'] / $this->business_sales * 100 ) : null,
			'period_days' => $days,
			'target_acos' => $target,
		);
		$cvr = $tot['clicks'] > 0 ? $tot['orders'] / $tot['clicks'] : 0.08;
		// A term with no orders is "proven waste" once it has had clicks worth ~1.5 expected orders.
		$clicks_needed = $cvr > 0 ? (int) ceil( 1.5 / $cvr ) : 15;

		// Negatives.
		$negatives = array();
		foreach ( $this->terms as $t ) {
			if ( $t['orders'] > 0 ) {
				continue;
			}
			if ( $t['spend'] >= $this->opt['min_spend'] || $t['clicks'] >= $clicks_needed ) {
				$is_asin     = (bool) preg_match( '/^b0[a-z0-9]{8}$/', $t['term'] );
				$negatives[] = array(
					'term'     => $t['term'],
					'campaign' => $t['campaign'],
					'adgroup'  => $t['adgroup'],
					'clicks'   => (int) $t['clicks'],
					'spend'    => self::r2( $t['spend'] ),
					'action'   => $is_asin ? 'Negative product target' : 'Negative exact',
				);
			}
		}
		usort( $negatives, fn( $a, $b ) => $b['spend'] <=> $a['spend'] );
		$waste = array_sum( array_column( $negatives, 'spend' ) );

		// Harvest winners into exact.
		$exact_terms = array();
		foreach ( $this->targets as $t ) {
			if ( 'exact' === $t['match'] ) {
				$exact_terms[ strtolower( $t['targeting'] ) ] = true;
			}
		}
		$harvest = array();
		foreach ( $this->terms as $t ) {
			$a = self::acos( $t );
			if ( $t['orders'] < $this->opt['min_orders'] || null === $a || $a > $target ) {
				continue;
			}
			if ( 'exact' === $t['match'] || isset( $exact_terms[ $t['term'] ] ) ) {
				continue;
			}
			$cpc       = $t['clicks'] > 0 ? $t['spend'] / $t['clicks'] : 0;
			$harvest[] = array(
				'term'          => $t['term'],
				'from_campaign' => $t['campaign'],
				'orders'        => (int) $t['orders'],
				'sales'         => self::r2( $t['sales'] ),
				'acos'          => self::r2( $a ),
				'suggested_bid' => self::r2( max( 0.2, $cpc * min( 1.3, $target / max( $a, 1 ) ) ) ),
			);
		}
		usort( $harvest, fn( $a, $b ) => $b['orders'] <=> $a['orders'] );

		// Bid changes at target level.
		$bids        = array();
		$bid_savings = 0.0;
		foreach ( $this->targets as $t ) {
			if ( $t['clicks'] < 5 ) {
				continue;
			}
			$a   = self::acos( $t );
			$cpc = $t['spend'] / $t['clicks'];
			$cur = $t['bid'] > 0 ? $t['bid'] : $cpc;
			if ( null === $a ) {
				if ( $t['spend'] >= 2 * $this->opt['min_spend'] ) {
					$bids[]       = array( 'target' => ( '*' === $t['targeting'] ? 'Auto targeting' : $t['targeting'] ), 'match' => $t['match'] ?: '-', 'campaign' => $t['campaign'], 'acos' => null, 'spend' => self::r2( $t['spend'] ), 'current_bid' => self::r2( $cur ), 'new_bid' => self::r2( max( 0.1, $cur * 0.6 ) ), 'reason' => 'No sales after ' . (int) $t['clicks'] . ' clicks' );
					$bid_savings += $t['spend'] * 0.4;
				}
			} elseif ( $a > $target * 1.2 ) {
				$new          = max( 0.1, $cur * $target / $a );
				$bids[]       = array( 'target' => ( '*' === $t['targeting'] ? 'Auto targeting' : $t['targeting'] ), 'match' => $t['match'] ?: '-', 'campaign' => $t['campaign'], 'acos' => self::r2( $a ), 'spend' => self::r2( $t['spend'] ), 'current_bid' => self::r2( $cur ), 'new_bid' => self::r2( $new ), 'reason' => 'ACoS above target' );
				$bid_savings += max( 0, $t['spend'] - $t['sales'] * $target / 100 ) * 0.5;
			} elseif ( $a < $target * 0.6 && $t['orders'] >= $this->opt['min_orders'] ) {
				$bids[] = array( 'target' => ( '*' === $t['targeting'] ? 'Auto targeting' : $t['targeting'] ), 'match' => $t['match'] ?: '-', 'campaign' => $t['campaign'], 'acos' => self::r2( $a ), 'spend' => self::r2( $t['spend'] ), 'current_bid' => self::r2( $cur ), 'new_bid' => self::r2( $cur * 1.15 ), 'reason' => 'Profitable: raise bid to win more traffic' );
			}
		}
		usort( $bids, fn( $a, $b ) => $b['spend'] <=> $a['spend'] );

		// Placements.
		$placements = array();
		foreach ( $this->places as $p ) {
			$a   = self::acos( $p );
			$sug = '';
			if ( null !== $a ) {
				if ( $a < $target * 0.8 && false !== stripos( $p['placement'], 'top' ) ) {
					$sug = 'Raise top-of-search placement adjustment by 20%';
				} elseif ( $a > $target * 1.3 ) {
					$sug = 'Weak placement: lower base bids or move these targets to their own campaign';
				}
			}
			$placements[] = array( 'placement' => $p['placement'], 'spend' => self::r2( $p['spend'] ), 'sales' => self::r2( $p['sales'] ), 'acos' => null === $a ? null : self::r2( $a ), 'cvr' => $p['clicks'] > 0 ? self::r2( $p['orders'] / $p['clicks'] * 100 ) : null, 'suggestion' => $sug );
		}

		// Products.
		$products = array();
		foreach ( $this->products as $p ) {
			$a          = self::acos( $p );
			$products[] = array( 'asin' => $p['asin'], 'sku' => $p['sku'], 'spend' => self::r2( $p['spend'] ), 'sales' => self::r2( $p['sales'] ), 'acos' => null === $a ? null : self::r2( $a ), 'orders' => (int) $p['orders'] );
		}
		usort( $products, fn( $a, $b ) => $b['spend'] <=> $a['spend'] );

		// Structure (needs bulk file).
		$structure = array();
		foreach ( $this->bulk['campaigns'] as $c ) {
			if ( 'enabled' !== $c['state'] && '' !== $c['state'] ) {
				continue;
			}
			if ( 'auto' === $c['type'] && empty( $this->bulk['negatives'][ $c['id'] ] ) ) {
				$structure[] = array( 'severity' => 'high', 'title' => 'Auto campaign has no negatives', 'detail' => '"' . $c['name'] . '" can pay for the same terms your manual campaigns already target.' );
			}
		}
		foreach ( $this->bulk['adgroups'] as $g ) {
			if ( $g['keywords'] > 30 ) {
				$structure[] = array( 'severity' => 'med', 'title' => 'Ad group with ' . $g['keywords'] . ' targets', 'detail' => '"' . $g['name'] . '" is too broad for good bid control. Split it into tighter ad groups.' );
			}
		}

		// Issues ranked by monthly $ impact.
		$issues = array();
		if ( $negatives ) {
			$issues[] = array( 'severity' => 'high', 'title' => 'Add ' . count( $negatives ) . ' negative keywords', 'detail' => 'These search terms spent $' . number_format( $waste, 2 ) . ' with zero orders.', 'monthly_impact' => round( $waste * $month ) );
		}
		if ( $bid_savings > 0 ) {
			$n        = count( array_filter( $bids, fn( $b ) => 'Profitable: raise bid to win more traffic' !== $b['reason'] ) );
			$issues[] = array( 'severity' => 'high', 'title' => 'Lower bids on ' . $n . ' targets', 'detail' => 'Targets above ' . $target . '% ACoS or with no sales. New bids are in Bid changes.', 'monthly_impact' => round( $bid_savings * $month ) );
		}
		if ( $harvest ) {
			$gain     = array_sum( array_column( $harvest, 'sales' ) ) * 0.1 * ( 1 - $target / 100 );
			$issues[] = array( 'severity' => 'med', 'title' => 'Move ' . count( $harvest ) . ' winning search terms to exact match', 'detail' => 'They convert under your target ACoS but have no exact-match bid control.', 'monthly_impact' => round( $gain * $month ) );
		}
		foreach ( $placements as $p ) {
			if ( $p['suggestion'] && null !== $p['acos'] && $p['acos'] > $target * 1.3 ) {
				$issues[] = array( 'severity' => 'med', 'title' => $p['placement'] . ' runs at ' . $p['acos'] . '% ACoS', 'detail' => $p['suggestion'], 'monthly_impact' => round( max( 0, $p['spend'] - $p['sales'] * $target / 100 ) * 0.3 * $month ) );
			}
		}
		foreach ( $structure as $s ) {
			$issues[] = array( 'severity' => $s['severity'], 'title' => $s['title'], 'detail' => $s['detail'], 'monthly_impact' => 0 );
		}
		usort( $issues, fn( $a, $b ) => $b['monthly_impact'] <=> $a['monthly_impact'] );

		return array(
			'files'      => $this->files,
			'kpis'       => $kpis,
			'issues'     => $issues,
			'negatives'  => array_slice( $negatives, 0, 300 ),
			'harvest'    => array_slice( $harvest, 0, 200 ),
			'bids'       => array_slice( $bids, 0, 300 ),
			'placements' => $placements,
			'products'   => array_slice( $products, 0, 100 ),
			'structure'  => $structure,
			'total_monthly_impact' => array_sum( array_column( $issues, 'monthly_impact' ) ),
			'can_build_bulk' => ! empty( $this->bulk['keywords'] ) || ! empty( $this->bulk['campaigns'] ),
		);
	}

	/**
	 * Rows for an Amazon Sponsored Products bulk upload that add the negatives.
	 * Needs campaign/ad group IDs, which only a bulk file provides.
	 */
	public function bulk_negative_rows( array $negatives ): array {
		$camp_ids = array();
		foreach ( $this->bulk['campaigns'] as $c ) {
			$camp_ids[ $c['name'] ] = $c['id'];
		}
		$ag_ids = array();
		foreach ( $this->bulk['adgroups'] as $g ) {
			$ag_ids[ $g['campaign_id'] . '|' . $g['name'] ] = $g['id'];
		}
		$rows = array( array( 'Product', 'Entity', 'Operation', 'Campaign ID', 'Ad Group ID', 'Keyword Text', 'Match Type', 'State', 'Product Targeting Expression' ) );
		foreach ( $negatives as $n ) {
			$cid = $camp_ids[ $n['campaign'] ] ?? '';
			$aid = $ag_ids[ $cid . '|' . $n['adgroup'] ] ?? '';
			if ( '' === $cid || '' === $aid ) {
				continue;
			}
			if ( 'Negative product target' === $n['action'] ) {
				$rows[] = array( 'Sponsored Products', 'Negative Product Targeting', 'Create', $cid, $aid, '', '', 'enabled', 'asin="' . strtoupper( $n['term'] ) . '"' );
			} else {
				$rows[] = array( 'Sponsored Products', 'Negative Keyword', 'Create', $cid, $aid, $n['term'], 'negativeExact', 'enabled', '' );
			}
		}
		return $rows;
	}
}
