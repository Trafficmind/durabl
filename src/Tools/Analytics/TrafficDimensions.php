<?php

namespace Durabl\Plugin\Tools\Analytics;

use Durabl\Plugin\RequestLog\RequestLogType;

defined( 'ABSPATH' ) || exit;

/**
 * The dimensions the traffic rollup materialises, and how each is derived from a
 * `request_logs` row.
 *
 * Every analytics report is one-dimensional — the "All / Source IP / Country /
 * Path …" buttons pick *which* dimension to break down by, they do not stack into a
 * filter — so one row per (bucket, dimension, label) suffices instead of a cube.
 * **That is load-bearing**: a report crossing two dimensions needs a physical column
 * (as `traffic_crawlers` makes `crawler_code` one) or a composite dimension. See
 * Tools/Analytics/CLAUDE.md.
 *
 * Rows with an '' value aggregate like any other label — whether that is meaningful
 * is the reader's decision. For every dimension except {@see self::DIM_RULE_OWASP},
 * `SUM(requests)` over a bucket equals its total (what {@see self::LABEL_OTHER} is
 * for); OWASP rules are multi-valued, so that one is never a traffic total.
 */
class TrafficDimensions {

	/**
	 * Holds the truncated tail of a high-cardinality dimension. Underscore-wrapped
	 * to avoid colliding with a real path/IP/referer value.
	 */
	public const LABEL_OTHER = '__other__';

	/** Maximum stored label length — matches the widest source column. */
	public const LABEL_MAX_LENGTH = 500;

	// ── Column-backed dimensions ──────────────────────────────────────────────────

	public const DIM_SYSTEM_TYPE      = 'system_type';
	public const DIM_COUNTRY          = 'country';
	public const DIM_ASN              = 'asn';
	public const DIM_IP               = 'ip';
	public const DIM_PATH             = 'path';
	public const DIM_HOST             = 'host';
	public const DIM_METHOD           = 'method';
	public const DIM_REFERER          = 'referer';
	public const DIM_REFERER_HOST     = 'referer_host';
	public const DIM_HTTP_VERSION     = 'http_version';
	public const DIM_RESPONSE_STATUS  = 'response_status';
	public const DIM_BROWSER          = 'browser';
	public const DIM_OS               = 'os';
	public const DIM_DEVICE_TYPE      = 'device_type';
	public const DIM_SSL_PROTOCOL     = 'ssl_protocol';
	public const DIM_X_REQUESTED_WITH = 'x_requested_with';
	public const DIM_USER_AGENT       = 'user_agent';
	public const DIM_CRAWLER_CODE     = 'crawler_code';
	public const DIM_MIME_TYPE        = 'mime_type';

	// ── details-JSON dimensions ───────────────────────────────────────────────────

	public const DIM_RULE_OWASP      = 'rule_owasp';
	public const DIM_RULE_CUSTOM     = 'rule_custom';
	public const DIM_RULE_RATE_LIMIT = 'rule_rate_limit';

	/**
	 * Dimension => label expression over `request_logs`. Hardcoded fragments, never
	 * user input. `referer_host` is kept byte-identical to the expression the
	 * Real-time HTTP page used on raw rows, so aggregated labels match.
	 *
	 * @var array<string,string>
	 */
	private const COLUMN_EXPR = array(
		self::DIM_SYSTEM_TYPE      => '`system_type`',
		self::DIM_COUNTRY          => '`country`',
		self::DIM_ASN              => 'CAST(`asn` AS CHAR)',
		self::DIM_IP               => '`ip`',
		self::DIM_PATH             => '`path`',
		self::DIM_HOST             => '`host`',
		self::DIM_METHOD           => '`method`',
		self::DIM_REFERER          => '`referer`',
		self::DIM_REFERER_HOST     => "SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(REPLACE(`referer`, 'https://', ''), 'http://', ''), '/', 1), '?', 1)",
		self::DIM_HTTP_VERSION     => '`http_version`',
		self::DIM_RESPONSE_STATUS  => 'CAST(`response_status` AS CHAR)',
		self::DIM_BROWSER          => '`browser`',
		self::DIM_OS               => '`os`',
		self::DIM_DEVICE_TYPE      => '`device_type`',
		self::DIM_SSL_PROTOCOL     => '`ssl_protocol`',
		self::DIM_X_REQUESTED_WITH => '`x_requested_with`',
		self::DIM_USER_AGENT       => '`user_agent`',
		self::DIM_CRAWLER_CODE     => '`crawler_code`',
		self::DIM_MIME_TYPE        => '`mime_type`',
	);

	/**
	 * Dimensions whose label space is effectively unbounded, so a bucket keeps only
	 * the top {@see AnalyticsTier::top_k()} labels plus a {@see self::LABEL_OTHER}
	 * row. Everything else has a naturally small label set and is stored in full.
	 */
	private const HIGH_CARDINALITY = array(
		self::DIM_IP,
		self::DIM_ASN,
		self::DIM_PATH,
		self::DIM_REFERER,
		self::DIM_REFERER_HOST,
		self::DIM_USER_AGENT,
	);

	/**
	 * Label expressions for the scalar rule dimensions. Kept out of
	 * {@see self::COLUMN_EXPR} so {@see self::column_dimensions()} does not enumerate
	 * them: they must only ever be aggregated together with their verdict scope.
	 *
	 * `->`/`->>` are avoided — MySQL-only, and the plugin supports MariaDB.
	 *
	 * @var array<string,string>
	 */
	private const RULE_EXPR = array(
		self::DIM_RULE_CUSTOM     => "JSON_UNQUOTE(JSON_EXTRACT(`details`, '$.rule_id'))",
		self::DIM_RULE_RATE_LIMIT => "JSON_UNQUOTE(JSON_EXTRACT(`details`, '$.rule_id'))",
	);

	/**
	 * Rule dimensions keyed by the verdicts whose `details.rule_id` resolves against
	 * that rule table. Pre-computed per scope because the aggregate cannot intersect
	 * `system_type` with a rule id after the fact.
	 *
	 * @var array<string,string[]>
	 */
	private const RULE_SCOPES = array(
		self::DIM_RULE_CUSTOM     => array(
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE,
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE,
		),
		self::DIM_RULE_RATE_LIMIT => array(
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT,
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT,
		),
	);

	// ── API ───────────────────────────────────────────────────────────────────────

	/**
	 * Dimensions derived from a plain column expression.
	 *
	 * @return list<string>
	 */
	public static function column_dimensions(): array {
		return array_keys( self::COLUMN_EXPR );
	}

	/**
	 * Rule dimensions read out of the `details` JSON. The two scalar ones are still
	 * aggregated in SQL (scoped by verdict); only {@see self::DIM_RULE_OWASP} needs
	 * PHP, because its label set is an array.
	 *
	 * @return list<string>
	 */
	public static function rule_dimensions(): array {
		return array( self::DIM_RULE_OWASP, self::DIM_RULE_CUSTOM, self::DIM_RULE_RATE_LIMIT );
	}

	/**
	 * Rule dimensions whose label is a single JSON scalar, aggregated in SQL.
	 *
	 * @return list<string>
	 */
	public static function scalar_rule_dimensions(): array {
		return array_keys( self::RULE_EXPR );
	}

	/**
	 * Every dimension the rollup writes.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array_merge( self::column_dimensions(), self::rule_dimensions() );
	}

	/**
	 * Hardcoded SQL label expression, or null when the dimension has none
	 * ({@see self::DIM_RULE_OWASP}, aggregated in PHP) or is unknown.
	 *
	 * @phpstan-return literal-string|null
	 */
	public static function label_expr( string $dimension ): ?string {
		return self::COLUMN_EXPR[ $dimension ] ?? self::RULE_EXPR[ $dimension ] ?? null;
	}

	public static function is_high_cardinality( string $dimension ): bool {
		return in_array( $dimension, self::HIGH_CARDINALITY, true );
	}

	/**
	 * Dimensions truncated to top-K, so a fold has to rank them in PHP.
	 *
	 * @return string[]
	 */
	public static function high_cardinality_dimensions(): array {
		return self::HIGH_CARDINALITY;
	}

	/**
	 * The complement: dimensions a fold can sum in the server, never materialising a row.
	 *
	 * Returned as a positive list rather than left to `NOT IN`, because `dimension` is the
	 * second column of the aggregate primary key — an `IN` list seeks once per dimension,
	 * a negation cannot seek at all and has to walk the whole resolution.
	 *
	 * @return string[]
	 */
	public static function low_cardinality_dimensions(): array {
		return array_values( array_diff( self::all(), self::HIGH_CARDINALITY ) );
	}

	/**
	 * `system_type` values scoping a rule dimension, or an empty array when it is not
	 * scoped by verdict (OWASP rules are scoped by `anomaly_score > 0` instead).
	 *
	 * @return string[]
	 */
	public static function rule_scope( string $dimension ): array {
		return self::RULE_SCOPES[ $dimension ] ?? array();
	}

	/** Trim a label to the stored width, preserving multibyte boundaries. */
	public static function normalize_label( string $label ): string {
		if ( strlen( $label ) <= self::LABEL_MAX_LENGTH ) {
			return $label;
		}
		return mb_strcut( $label, 0, self::LABEL_MAX_LENGTH );
	}

	/**
	 * Compact unique key for a label: the first 8 bytes of its MD5. Stored as
	 * `label_hash binary(8)` and used in the primary key, so the clustered index
	 * stays narrow instead of carrying a varchar(500) path.
	 */
	public static function label_hash( string $label ): string {
		return substr( md5( $label, true ), 0, 8 );
	}

	/**
	 * SQL twin of {@see self::label_hash()}, for the writes that hash in the server
	 * instead of materialising every row in PHP. `LEFT(MD5(…), 16)` is the digest's
	 * first 8 bytes in hex, so `UNHEX()` of it is byte-identical: both hash the value's
	 * stored bytes, and the connection hands PHP those same bytes.
	 *
	 * Kept beside its PHP counterpart because the two must never drift — one label
	 * would land under two primary keys depending on which path wrote it.
	 *
	 * @param string $expr Hardcoded SQL expression yielding the value to hash.
	 * @phpstan-param literal-string $expr
	 * @phpstan-return literal-string
	 */
	public static function label_hash_sql( string $expr ): string {
		return 'UNHEX(LEFT(MD5(' . $expr . '), 16))';
	}
}
