<?php
/**
 * Reads Amazon Seller Central / Amazon Ads report files (CSV, TSV/TXT, XLSX)
 * into rows keyed by header, and detects which report each file is.
 *
 * Pure PHP (needs ext-zip and ext-xmlreader for XLSX). No WordPress dependency.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

class Ecomify_Report_Reader {

	const MAX_ROWS = 200000;

	/**
	 * @return array{sheets: array<string, array{headers: string[], rows: array<int, array<string,string>>}>}
	 */
	public static function read( string $path, string $original_name ): array {
		$ext = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );
		if ( 'xlsx' === $ext || self::looks_like_zip( $path ) ) {
			return array( 'sheets' => self::read_xlsx( $path ) );
		}
		return array( 'sheets' => array( 'Sheet1' => self::read_delimited( $path ) ) );
	}

	private static function looks_like_zip( string $path ): bool {
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$sig = fread( $fh, 4 );
		fclose( $fh );
		return "PK\x03\x04" === $sig;
	}

	/* ---------------- CSV / TSV ---------------- */

	private static function read_delimited( string $path ): array {
		$raw = file_get_contents( $path );
		if ( false === $raw ) {
			throw new RuntimeException( 'Could not read the file.' );
		}
		// Strip UTF-8 BOM; convert UTF-16 (some Amazon exports) to UTF-8.
		if ( "\xFF\xFE" === substr( $raw, 0, 2 ) || "\xFE\xFF" === substr( $raw, 0, 2 ) ) {
			$raw = mb_convert_encoding( $raw, 'UTF-8', 'UTF-16' );
		}
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );

		$first_line = strtok( $raw, "\n" );
		$delims     = array( "\t" => substr_count( $first_line, "\t" ), ',' => substr_count( $first_line, ',' ), ';' => substr_count( $first_line, ';' ) );
		arsort( $delims );
		$delim = (string) array_key_first( $delims );

		$fh = fopen( 'php://memory', 'r+' );
		fwrite( $fh, $raw );
		rewind( $fh );

		$headers = null;
		$rows    = array();
		while ( ( $cols = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) !== false ) {
			if ( null === $headers ) {
				if ( count( array_filter( $cols, 'strlen' ) ) < 2 ) {
					continue; // skip title lines above the header
				}
				$headers = array_map( array( __CLASS__, 'clean_header' ), $cols );
				continue;
			}
			if ( 1 === count( $cols ) && '' === trim( (string) $cols[0] ) ) {
				continue;
			}
			$rows[] = self::combine( $headers, $cols );
			if ( count( $rows ) >= self::MAX_ROWS ) {
				break;
			}
		}
		fclose( $fh );
		return array( 'headers' => $headers ?? array(), 'rows' => $rows );
	}

	/* ---------------- XLSX ---------------- */

	private static function read_xlsx( string $path ): array {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'XLSX support needs the PHP zip extension. Please upload a CSV instead.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new RuntimeException( 'Could not open the XLSX file.' );
		}

		$shared = array();
		$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( false !== $ss ) {
			$r = new XMLReader();
			$r->XML( $ss, null, LIBXML_NONET | LIBXML_COMPACT );
			$cur = null;
			while ( $r->read() ) {
				if ( XMLReader::ELEMENT === $r->nodeType && 'si' === $r->localName ) {
					$cur = '';
				} elseif ( XMLReader::ELEMENT === $r->nodeType && 't' === $r->localName && null !== $cur ) {
					$cur .= $r->readString();
				} elseif ( XMLReader::END_ELEMENT === $r->nodeType && 'si' === $r->localName ) {
					$shared[] = $cur;
					$cur      = null;
				}
			}
			$r->close();
		}

		// Map sheet names to files via workbook + rels.
		$names = array();
		$wb    = $zip->getFromName( 'xl/workbook.xml' );
		$rels  = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
		$targets = array();
		if ( $rels ) {
			$rx = simplexml_load_string( $rels, 'SimpleXMLElement', LIBXML_NONET );
			foreach ( $rx->Relationship as $rel ) {
				$targets[ (string) $rel['Id'] ] = ltrim( preg_replace( '#^/?xl/#', '', (string) $rel['Target'] ), '/' );
			}
		}
		if ( $wb ) {
			$wx = simplexml_load_string( $wb, 'SimpleXMLElement', LIBXML_NONET );
			$wx->registerXPathNamespace( 'm', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main' );
			foreach ( $wx->xpath( '//m:sheets/m:sheet' ) as $sheet ) {
				$rid  = (string) $sheet->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
				$file = $targets[ $rid ] ?? '';
				if ( $file ) {
					$names[ (string) $sheet['name'] ] = 'xl/' . $file;
				}
			}
		}
		if ( ! $names ) {
			$names = array( 'Sheet1' => 'xl/worksheets/sheet1.xml' );
		}

		$out = array();
		foreach ( $names as $name => $file ) {
			$xml = $zip->getFromName( $file );
			if ( false === $xml ) {
				continue;
			}
			$out[ $name ] = self::parse_sheet( $xml, $shared );
		}
		$zip->close();
		return $out;
	}

	private static function parse_sheet( string $xml, array $shared ): array {
		$r       = new XMLReader();
		$r->XML( $xml, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		$headers = null;
		$rows    = array();
		$row     = array();
		$col     = 0;
		$type    = '';
		$in_v    = false;
		while ( $r->read() ) {
			if ( XMLReader::ELEMENT === $r->nodeType ) {
				if ( 'row' === $r->localName ) {
					$row = array();
				} elseif ( 'c' === $r->localName ) {
					$col  = self::col_index( (string) $r->getAttribute( 'r' ), count( $row ) );
					$type = (string) $r->getAttribute( 't' );
					$row[ $col ] = '';
				} elseif ( 'v' === $r->localName || ( 't' === $r->localName && 'inlineStr' === $type ) ) {
					$val = $r->readString();
					if ( 's' === $type ) {
						$val = $shared[ (int) $val ] ?? '';
					}
					$row[ $col ] = ( $row[ $col ] ?? '' ) . $val;
				}
			} elseif ( XMLReader::END_ELEMENT === $r->nodeType && 'row' === $r->localName ) {
				if ( ! $row ) {
					continue;
				}
				$max   = max( array_keys( $row ) );
				$dense = array();
				for ( $i = 0; $i <= $max; $i++ ) {
					$dense[] = $row[ $i ] ?? '';
				}
				if ( null === $headers ) {
					if ( count( array_filter( $dense, 'strlen' ) ) >= 2 ) {
						$headers = array_map( array( __CLASS__, 'clean_header' ), $dense );
					}
					continue;
				}
				$rows[] = self::combine( $headers, $dense );
				if ( count( $rows ) >= self::MAX_ROWS ) {
					break;
				}
			}
		}
		$r->close();
		return array( 'headers' => $headers ?? array(), 'rows' => $rows );
	}

	private static function col_index( string $ref, int $fallback ): int {
		if ( ! preg_match( '/^([A-Z]+)/', $ref, $m ) ) {
			return $fallback;
		}
		$n = 0;
		foreach ( str_split( $m[1] ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return $n - 1;
	}

	private static function clean_header( $h ): string {
		return trim( preg_replace( '/\s+/', ' ', (string) $h ) );
	}

	private static function combine( array $headers, array $cols ): array {
		$out = array();
		foreach ( $headers as $i => $h ) {
			if ( '' === $h ) {
				continue;
			}
			$out[ $h ] = isset( $cols[ $i ] ) ? trim( (string) $cols[ $i ] ) : '';
		}
		return $out;
	}

	/* ---------------- Detection ---------------- */

	/** Lower-cased, punctuation-free header for matching. */
	public static function norm( string $h ): string {
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $h ) ) );
	}

	public static function has( array $headers, array $needles ): bool {
		$norm = array_map( array( __CLASS__, 'norm' ), $headers );
		foreach ( $needles as $n ) {
			foreach ( $norm as $h ) {
				if ( $h === $n || str_contains( $h, $n ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @return string one of: search_terms, targeting, placement, advertised_product,
	 *                bulk, business, sb_search_terms, unknown
	 */
	public static function detect( string $sheet_name, array $headers ): string {
		$sheet = self::norm( $sheet_name );
		if ( self::has( $headers, array( 'entity' ) ) && self::has( $headers, array( 'operation' ) ) ) {
			return 'bulk';
		}
		if ( str_contains( $sheet, 'sponsored products campaigns' ) || str_contains( $sheet, 'sponsored brands campaigns' ) || str_contains( $sheet, 'sponsored display campaigns' ) ) {
			return 'bulk';
		}
		if ( self::has( $headers, array( 'customer search term' ) ) ) {
			return self::has( $headers, array( 'cost type', 'attributed sales 14d', '14 day total sales' ) ) ? 'sb_search_terms' : 'search_terms';
		}
		if ( self::has( $headers, array( 'placement' ) ) ) {
			return 'placement';
		}
		if ( self::has( $headers, array( 'advertised asin', 'advertised sku' ) ) ) {
			return 'advertised_product';
		}
		if ( self::has( $headers, array( 'targeting' ) ) && self::has( $headers, array( 'spend', 'cost' ) ) ) {
			return 'targeting';
		}
		if ( self::has( $headers, array( 'sessions', 'unit session percentage' ) ) ) {
			return 'business';
		}
		return 'unknown';
	}

	public static function label( string $type ): string {
		$labels = array(
			'search_terms'       => 'Search term report',
			'sb_search_terms'    => 'Sponsored Brands search term report',
			'targeting'          => 'Targeting report',
			'placement'          => 'Placement report',
			'advertised_product' => 'Advertised product report',
			'bulk'               => 'Bulk file',
			'business'           => 'Business report',
			'unknown'            => 'Unrecognised file',
		);
		return $labels[ $type ] ?? 'Unrecognised file';
	}
}
