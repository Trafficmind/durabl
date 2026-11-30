<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * The breakdowns `traffic_crawlers` materialises.
 *
 * Not interchangeable with {@see TrafficDimensions}: there the dimension is the only
 * axis, here every row already carries a `crawler_code` column and a "dimension" is
 * the **second** axis crossed with it — the reason this table exists. The overlap in
 * names (`path`, `host`) is incidental.
 *
 * `__all__` is a dimension rather than a special case, so the un-broken-down reports
 * read one row per (bucket, crawler_code) and stay on one code path and index prefix.
 *
 * Status is stored as the exact code (one report wants the single most common one);
 * the 2xx/3xx/… classing happens on read. Status **class** is a separate column that
 * splits `path` rows only, because the paths table has a class filter beside it —
 * everything else stores {@see self::STATUS_CLASS_ALL} and is read without it.
 */
class CrawlerDimensions {

	/** No breakdown: one row per (bucket, crawler_code). */
	public const DIM_ALL = '__all__';

	/** Requested path — high cardinality, top-K truncated, split by status class. */
	public const DIM_PATH = 'path';

	public const DIM_HOST      = 'host';
	public const DIM_MIME_TYPE = 'mime_type';

	/** Exact response status code, as a string label. */
	public const DIM_STATUS = 'status';

	/** Same sentinel and meaning as on `traffic_dimensions`. */
	public const LABEL_OTHER      = TrafficDimensions::LABEL_OTHER;
	public const LABEL_MAX_LENGTH = TrafficDimensions::LABEL_MAX_LENGTH;

	/**
	 * Stored `status_class` for a row not split by class, and the read-side value
	 * meaning "every class". Also where a request with no response status lands,
	 * which is right for both uses: it belongs to no class, and the unfiltered view
	 * must still count it.
	 */
	public const STATUS_CLASS_ALL = 0;

	/** SQL expression producing the stored `status_class` from a raw row. */
	public const STATUS_CLASS_EXPR = 'FLOOR(`response_status` / 100)';

	/**
	 * Dimension => label expression over `request_logs`. Hardcoded, never user input.
	 *
	 * @var array<string,string>
	 */
	private const LABEL_EXPR = array(
		self::DIM_ALL       => "''",
		self::DIM_PATH      => '`path`',
		self::DIM_HOST      => '`host`',
		self::DIM_MIME_TYPE => '`mime_type`',
		self::DIM_STATUS    => 'CAST(`response_status` AS CHAR)',
	);

	/**
	 * Only `path` qualifies for top-K, class splitting and representative values:
	 * hosts and content types are naturally few, status codes fewer still.
	 */
	private const HIGH_CARDINALITY     = array( self::DIM_PATH );
	private const CLASSED              = array( self::DIM_PATH );
	private const WITH_REPRESENTATIVES = array( self::DIM_PATH );

	/**
	 * Map the UI's status filter (0 / 200 / 300 / 400 / 500) onto a stored
	 * `status_class`. Anything outside 1xx..5xx — including the 0 that means "All" —
	 * yields {@see self::STATUS_CLASS_ALL}, which the reader treats as "no predicate".
	 */
	public static function status_class_of( int $status ): int {
		if ( $status < 100 || $status > 599 ) {
			return self::STATUS_CLASS_ALL;
		}

		return (int) floor( $status / 100 );
	}

	/** Status-class label the reports render ("2xx"), or '' for the unclassed 0. */
	public static function status_class_label( int $status_class ): string {
		return $status_class >= 1 && $status_class <= 5 ? $status_class . 'xx' : '';
	}

	/**
	 * Every dimension the crawler rollup writes.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array_keys( self::LABEL_EXPR );
	}

	public static function is_dimension( string $dimension ): bool {
		return isset( self::LABEL_EXPR[ $dimension ] );
	}

	/**
	 * Hardcoded SQL label expression, or null for an unknown dimension.
	 *
	 * @phpstan-return literal-string|null
	 */
	public static function label_expr( string $dimension ): ?string {
		return self::LABEL_EXPR[ $dimension ] ?? null;
	}

	public static function is_high_cardinality( string $dimension ): bool {
		return in_array( $dimension, self::HIGH_CARDINALITY, true );
	}

	/**
	 * Breakdowns truncated to top-K, so a fold has to rank them in PHP — see
	 * {@see TrafficDimensions::high_cardinality_dimensions()}.
	 *
	 * @return string[]
	 */
	public static function high_cardinality_dimensions(): array {
		return self::HIGH_CARDINALITY;
	}

	/**
	 * The complement, as a positive list for the same index reason as
	 * {@see TrafficDimensions::low_cardinality_dimensions()}.
	 *
	 * @return string[]
	 */
	public static function low_cardinality_dimensions(): array {
		return array_values( array_diff( self::all(), self::HIGH_CARDINALITY ) );
	}

	/** True when the dimension's rows are split by response class. */
	public static function is_classed( string $dimension ): bool {
		return in_array( $dimension, self::CLASSED, true );
	}

	/** True when the dimension carries representative `host` / `mime_type` values. */
	public static function has_representatives( string $dimension ): bool {
		return in_array( $dimension, self::WITH_REPRESENTATIVES, true );
	}

	/**
	 * Physical dimension for a report's `source` key, or null when unknown.
	 *
	 * `crawler_code` maps onto `__all__` because the crawler axis is a column here:
	 * breaking traffic down *by crawler* is a `GROUP BY crawler_code` over the
	 * un-broken-down rows, not a dimension. The virtual sources (crawler / category /
	 * operator) resolve to the same rows and are regrouped in PHP by the service.
	 */
	public static function source_dimension( string $source ): ?string {
		switch ( $source ) {
			case 'crawler_code':
			case 'crawler':
			case 'category':
			case 'operator':
				return self::DIM_ALL;
			case 'host':
				return self::DIM_HOST;
			case 'http_content_type':
				return self::DIM_MIME_TYPE;
			default:
				return null;
		}
	}

	/** Trim a label to the stored width, preserving multibyte boundaries. */
	public static function normalize_label( string $label ): string {
		return TrafficDimensions::normalize_label( $label );
	}

	/** Compact unique key for a label — see {@see TrafficDimensions::label_hash()}. */
	public static function label_hash( string $label ): string {
		return TrafficDimensions::label_hash( $label );
	}
}
