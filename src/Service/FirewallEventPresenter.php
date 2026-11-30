<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\OWASPRulesRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Waf\OWASP\OWASPSeverity;

defined( 'ABSPATH' ) || exit;

/**
 * Presents stored firewall decisions (`request_logs` rows) for the screens that
 * show them: resolves rule ids to names, one batched look-up per kind per page,
 * and shapes the OWASP match evidence the rule-group accordion renders.
 */
class FirewallEventPresenter {

	/** Verdicts whose details.rule_id resolves against the custom-rules table. */
	public const CUSTOM_RULE_TYPES = array(
		RequestLogType::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE,
		RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE,
	);

	/** Verdicts whose details.rule_id resolves against the rate-limits table. */
	public const RATE_LIMIT_TYPES = array(
		RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT,
		RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT,
	);

	/** @var CustomRulesRepository */
	private $custom_rules;
	/** @var RateLimitsRepository */
	private $rate_limits;
	/** @var OWASPRulesRepository */
	private $owasp_rules;

	/**
	 * Crawler catalogue code => name, built on first use.
	 *
	 * @var array<string, string>|null
	 */
	private static $crawler_names;

	public function __construct(
		CustomRulesRepository $custom_rules,
		RateLimitsRepository $rate_limits,
		OWASPRulesRepository $owasp_rules
	) {
		$this->custom_rules = $custom_rules;
		$this->rate_limits  = $rate_limits;
		$this->owasp_rules  = $owasp_rules;
	}

	/**
	 * Request-log rows in the WAF Events list shape, rule names resolved.
	 *
	 * @param array<int,array<string,mixed>> $rows Hydrated `request_logs` rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function present_events( array $rows ): array {
		return $this->present_event_rows( $this->enrich_rule_names( $rows ) );
	}

	/**
	 * Add the firewall decision to Live Traffic rows: the Events list's rule and
	 * OWASP projection (`rule_name`, `matched_rules`, `coraza_matched_rule_ids`,
	 * `coraza_details`) plus the rule that allowed the request (`allow_rule_id`,
	 * `allow_rule_name`, the name resolved for a custom rule only) and the
	 * catalogue name of a blocked AI crawler (`crawler_name`). Existing keys
	 * are kept. A row no layer decided anything about — ordinary traffic with no
	 * score and no allow — is left as it is, so the page costs at most one
	 * look-up per kind however many rows it holds.
	 *
	 * @param array<int,array<string,mixed>> $rows Hydrated `request_logs` rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function decorate_log_rows( array $rows ): array {
		$decided = array_filter( $rows, array( self::class, 'has_decision' ) );
		if ( empty( $decided ) ) {
			return $rows;
		}

		$allow_ids = array();
		foreach ( $decided as $row ) {
			$id = self::allow_custom_rule_id( $row );
			if ( null !== $id ) {
				$allow_ids[] = $id;
			}
		}

		$names  = $this->rule_names( $decided, $allow_ids );
		$events = $this->present_event_rows( self::apply_rule_names( $decided, $names ) );

		foreach ( $events as $index => $event ) {
			$allow           = self::allow_match( $rows[ $index ] );
			$custom_id       = self::allow_custom_rule_id( $rows[ $index ] );
			$rows[ $index ] += array(
				'rule_name'               => $event['rule_name'],
				'matched_rules'           => $event['matched_rules'],
				'coraza_matched_rule_ids' => $event['coraza_matched_rule_ids'],
				'coraza_details'          => $event['coraza_details'],
				'allow_rule_id'           => is_scalar( $allow['rule_id'] ?? null ) ? (string) $allow['rule_id'] : '',
				'allow_rule_name'         => null === $custom_id ? '' : ( $names['custom_rule'][ $custom_id ] ?? self::deleted_rule_label( $custom_id ) ),
				'crawler_name'            => self::crawler_name( $rows[ $index ] ),
			);
		}

		return $rows;
	}

	/**
	 * Whether a layer decided anything about the row: a verdict, an OWASP score
	 * (log mode keeps the ordinary type) or an allow rule.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function has_decision( array $row ): bool {
		return RequestLogType::SYSTEM_TYPE_PROXY !== ( $row['system_type'] ?? '' )
			|| (int) ( $row['anomaly_score'] ?? 0 ) > 0
			|| ! empty( self::allow_match( $row ) );
	}

	/**
	 * The row's `details.allow`.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function allow_match( array $row ): array {
		$details = is_array( $row['details'] ?? null ) ? $row['details'] : array();
		return is_array( $details['allow'] ?? null ) ? $details['allow'] : array();
	}

	/**
	 * The catalogue name of the AI crawler an AI-crawler verdict blocked: the
	 * name {@see UserAgentParser::known_crawlers()} holds for
	 * `details.crawler_code` (a legacy code read as the code that replaced it).
	 * A grouped crawler is named itself, not by its group: Crawl Control lists
	 * the groups ({@see UserAgentParser::listed_crawlers()}), the verdict names
	 * the crawler that was blocked. Empty for any other row and for a code the
	 * catalogue does not list; the screen then names the code itself.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function crawler_name( array $row ): string {
		if ( RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER !== ( $row['system_type'] ?? '' ) ) {
			return '';
		}

		$details = is_array( $row['details'] ?? null ) ? $row['details'] : array();
		$code    = is_scalar( $details['crawler_code'] ?? null ) ? (string) $details['crawler_code'] : '';
		if ( '' === $code ) {
			return '';
		}

		if ( null === self::$crawler_names ) {
			self::$crawler_names = array_column( UserAgentParser::known_crawlers(), 'name', 'code' );
		}

		return self::$crawler_names[ CrawlerSignatures::LEGACY_CODES[ $code ] ?? $code ] ?? '';
	}

	/**
	 * The id of the custom rule that allowed the row, or null for another layer.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function allow_custom_rule_id( array $row ): ?string {
		$allow = self::allow_match( $row );
		if ( 'custom_rule' !== ( $allow['layer'] ?? null ) || ! is_scalar( $allow['rule_id'] ?? null ) ) {
			return null;
		}

		$id = strtolower( (string) $allow['rule_id'] );
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $id ) ? $id : null;
	}

	/**
	 * Present request-log rows in the event table shape expected by the WAF UI.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function present_event_rows( array $rows ): array {
		$owasp_rule_ids = array();
		foreach ( $rows as $row ) {
			$owasp_rule_ids = array_merge( $owasp_rule_ids, self::owasp_rule_ids_from_row( $row ) );
		}

		$rule_meta          = empty( $owasp_rule_ids ) ? array() : $this->owasp_rules->metadata_by_ids( $owasp_rule_ids );
		$group_descriptions = empty( $owasp_rule_ids ) ? array() : $this->owasp_rules->group_descriptions();

		return array_map(
			function ( array $row ) use ( $rule_meta, $group_descriptions ): array {
				$details        = is_array( $row['details'] ?? null ) ? $row['details'] : array();
				$owasp          = is_array( $details['owasp'] ?? null ) ? $details['owasp'] : array();
				$owasp_matches  = is_array( $owasp['matches'] ?? null ) ? $owasp['matches'] : array();
				$owasp_rule_ids = self::owasp_rule_ids_from_row( $row );

				// Project only the fields the WAF Events UI consumes — not the raw
				// request_logs row (avoids leaking internal `details` and bloating
				// the payload), mirroring the other analytics REST contracts.
				return array(
					'request_id'              => (string) ( $row['id'] ?? '' ),
					'time'                    => self::utc_iso_datetime( (string) ( $row['created_at'] ?? '' ) ),
					'system_type'             => (string) ( $row['system_type'] ?? '' ),
					'remote_addr'             => (string) ( $row['ip'] ?? '' ),
					'country'                 => (string) ( $row['country'] ?? '' ),
					'request_method'          => (string) ( $row['method'] ?? '' ),
					'server_protocol'         => (string) ( $row['http_version'] ?? '' ),
					'host'                    => (string) ( $row['host'] ?? '' ),
					'uri'                     => (string) ( $row['uri'] ?? '' ),
					'query_string'            => (string) ( $row['query_string'] ?? '' ),
					'user_agent'              => (string) ( $row['user_agent'] ?? '' ),
					'referer'                 => (string) ( $row['referer'] ?? '' ),
					'rule_name'               => (string) ( $details['rule_name'] ?? '' ),
					'matched_rules'           => (string) ( $details['rule_id'] ?? '' ),
					'coraza_matched_rule_ids' => $owasp_rule_ids,
					'coraza_details'          => is_array( $owasp['limit'] ?? null )
						? self::limit_details_json( $owasp['limit'], (int) ( $row['anomaly_score'] ?? 0 ) )
						: self::coraza_details_json( $owasp_rule_ids, $rule_meta, $group_descriptions, $owasp_matches, $owasp['inspection'] ?? null ),
				);
			},
			$rows
		);
	}

	/**
	 * The details line of a request the OWASP engine refused or logged without running a
	 * rule, because it was over an inspection limit (`details.owasp.limit`).
	 *
	 * @param array<mixed> $limit `reason`, `observed`, `limit`.
	 * @param int          $score The request's recorded anomaly score (the threshold).
	 */
	private static function limit_details_json( array $limit, int $score ): string {
		$reason   = (string) ( $limit['reason'] ?? '' );
		$observed = (int) ( $limit['observed'] ?? 0 );
		$allowed  = (int) ( $limit['limit'] ?? 0 );

		switch ( $reason ) {
			case 'encoded_body':
				$title = 'Compressed request body';
				$data  = 'The request body is content-encoded, so it could not be inspected';
				break;
			case 'inspection_time':
				$title = 'Request too complex to inspect';
				$data  = sprintf( 'Rule evaluation ran past %d ms and was stopped', $allowed );
				break;
			case 'args_count':
				$title = 'Request too large to inspect';
				$data  = sprintf( 'More than %d arguments and cookies', $allowed );
				break;
			case 'args_bytes':
				$title = 'Request too large to inspect';
				$data  = sprintf( 'Arguments of %d bytes (limit %d)', $observed, $allowed );
				break;
			default: // body_bytes; only the limit's worth of the body is read, so its size is not known.
				$title = 'Request too large to inspect';
				$data  = sprintf( 'Request body of more than %d bytes', $allowed );
		}

		$encoded = wp_json_encode(
			array(
				array(
					'group_description' => 'OWASP',
					'rule_id'           => 0,
					'rule_description'  => $title,
					'anomaly_score'     => $score,
					'match_count'       => 0,
					'match_details'     => array(
						array(
							'message' => $title,
							'key'     => '',
							'value'   => '',
							'data'    => $data,
						),
					),
				),
			)
		);

		return false === $encoded ? '[]' : $encoded;
	}

	/**
	 * Return unique OWASP rule IDs recorded in a request-log row.
	 *
	 * @param array<string,mixed> $row
	 * @return int[]
	 */
	private static function owasp_rule_ids_from_row( array $row ): array {
		$details = $row['details'] ?? null;
		$owasp   = is_array( $details ) ? ( $details['owasp'] ?? array() ) : array();

		if ( ! is_array( $owasp ) || empty( $owasp['rules'] ) || ! is_array( $owasp['rules'] ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $rule_id ): int {
							return (int) $rule_id;
						},
						$owasp['rules']
					),
					static function ( int $rule_id ): bool {
						return 0 !== $rule_id;
					}
				)
			)
		);
	}

	/**
	 * Build the JSON string consumed by the ported Coraza details component.
	 *
	 * @param int[]                                                               $rule_ids
	 * @param array<int,array{description:string,severity:string,owasp_group_id:int}> $rule_meta
	 * @param array<int,string>                                                   $group_descriptions
	 * @param array<int|string,array{var?:string,value?:string,matched?:string,key?:string}> $matches Per-rule match evidence from details.owasp.matches.
	 * @param mixed $inspection The stored `details.owasp.inspection`, if any.
	 */
	private static function coraza_details_json( array $rule_ids, array $rule_meta, array $group_descriptions, array $matches, $inspection = null ): string {
		$details = array();

		// The firewall charges all engine-error rules one shared contribution: the highest
		// severity among them, once. Show it on that rule only, so the rows sum to the
		// recorded score (OWASPFirewall::run).
		$error_owner = null;
		$error_score = 0;
		foreach ( $rule_ids as $rule_id ) {
			if ( is_array( $matches[ $rule_id ] ?? null ) && isset( $matches[ $rule_id ]['error'] ) ) {
				$candidate = OWASPSeverity::score( (string) ( $rule_meta[ $rule_id ]['severity'] ?? '' ) );
				if ( null === $error_owner || $candidate > $error_score ) {
					$error_owner = $rule_id;
					$error_score = $candidate;
				}
			}
		}

		foreach ( $rule_ids as $rule_id ) {
			$meta        = $rule_meta[ $rule_id ] ?? array();
			$group_id    = (int) ( $meta['owasp_group_id'] ?? 0 );
			$severity    = (string) ( $meta['severity'] ?? '' );
			$description = (string) ( $meta['description'] ?? '' );

			// The UI hides the whole Coraza block when the first rule's
			// group_description is falsy, so treat an empty description as missing.
			$group_description = (string) ( $group_descriptions[ $group_id ] ?? '' );
			if ( '' === $group_description ) {
				$group_description = 'OWASP';
			}

			$is_error = is_array( $matches[ $rule_id ] ?? null ) && isset( $matches[ $rule_id ]['error'] );

			$details[] = array(
				'group_description' => $group_description,
				'rule_id'           => $rule_id,
				'rule_description'  => $description,
				'anomaly_score'     => $is_error
					? ( $rule_id === $error_owner ? $error_score : 0 )
					: OWASPSeverity::score( $severity ) * max( 1, self::match_count( $matches[ $rule_id ] ?? null ) ),
				'match_count'       => self::match_count( $matches[ $rule_id ] ?? null ),
				'match_details'     => self::match_details( $matches[ $rule_id ] ?? null, $description ),
			);
		}

		$partial = self::partial_inspection_entry( $inspection );
		if ( null !== $partial ) {
			$details[] = $partial;
		}

		$encoded = wp_json_encode( $details );
		return false === $encoded ? '[]' : $encoded;
	}

	/**
	 * The details entry that says a request was inspected only in part
	 * (`details.owasp.inspection`), or null when the record has no such marker.
	 *
	 * @param mixed $inspection `partial`, `reasons`, `body_bytes`, `tier`.
	 * @return array<string,mixed>|null
	 */
	private static function partial_inspection_entry( $inspection ): ?array {
		if ( ! is_array( $inspection ) || empty( $inspection['partial'] ) ) {
			return null;
		}

		$labels  = array(
			'body_error'              => 'the body did not parse as its declared type',
			'binary_body'             => 'a file body is not scanned as text',
			'multipart_file_contents' => 'the contents of uploaded files are not scanned',
		);
		$reasons = array();
		foreach ( is_array( $inspection['reasons'] ?? null ) ? $inspection['reasons'] : array() as $reason ) {
			$reasons[] = $labels[ (string) $reason ] ?? (string) $reason;
		}

		$title = 'Request inspected in part';
		$data  = sprintf(
			'Body of %d bytes (%s limit tier): %s',
			(int) ( $inspection['body_bytes'] ?? 0 ),
			(string) ( $inspection['tier'] ?? 'default' ),
			implode( '; ', $reasons )
		);

		return array(
			'group_description' => 'OWASP',
			'rule_id'           => 0,
			'rule_description'  => $title,
			'anomaly_score'     => 0,
			'match_count'       => 0,
			'match_details'     => array(
				array(
					'message' => $title,
					'key'     => '',
					'value'   => '',
					'data'    => $data,
				),
			),
		);
	}

	/**
	 * Whether one rule's stored match evidence counts as a match.
	 *
	 * @param mixed $evidence One rule's stored match evidence.
	 */
	private static function match_count( $evidence ): int {
		if ( ! is_array( $evidence ) ) {
			return 0;
		}

		// How many request members matched; evidence stored before per-match scoring has none.
		return isset( $evidence['count'] ) && is_int( $evidence['count'] ) && $evidence['count'] > 0 ? $evidence['count'] : 1;
	}

	/**
	 * Shape one rule's stored match evidence into the UI match-details list.
	 *
	 * Evidence carrying an `error` key describes a rule the regex engine could
	 * not evaluate, not a payload that was found — it has no matched substring
	 * and stores no request bytes, so it gets its own line.
	 *
	 * @param mixed $evidence One rule's stored match evidence.
	 * @return array<int,array{message:string,key:string,value:string,data:string}>
	 */
	private static function match_details( $evidence, string $message ): array {
		if ( ! is_array( $evidence ) ) {
			return array();
		}

		$variable = (string) ( $evidence['var'] ?? '' );
		$value    = (string) ( $evidence['value'] ?? '' );
		$matched  = (string) ( $evidence['matched'] ?? '' );
		$error    = (string) ( $evidence['error'] ?? '' );

		if ( '' !== $error ) {
			// The regex engine could not evaluate this rule, so it was scored
			// rather than silently skipped (TM-2569). Say so instead of implying
			// a payload was found: there is no matched substring, and the
			// candidate is deliberately not stored.
			$data = sprintf( 'Rule evaluation failed (%s) while inspecting %s — scored, not skipped', $error, $variable );
		} elseif ( '' !== $matched ) {
			$data = sprintf( 'Matched Data: %s found within %s: %s', $matched, $variable, $value );
		} else {
			$data = sprintf( 'Found within %s: %s', $variable, $value );
		}

		return array(
			array(
				'message' => $message,
				'key'     => (string) ( $evidence['key'] ?? '' ),
				'value'   => $value,
				'data'    => $data,
			),
		);
	}

	/**
	 * Convert a UTC 'Y-m-d H:i:s' string to a 'Z'-suffixed ISO-8601 timestamp.
	 * The 'Z' form (not 'c' / '+00:00') keeps the presented `time` byte-identical
	 * to the panel's RFC3339 output and to TimeSeriesHelper's grid, so local and
	 * remote rows render on the same axis. Both forms are valid RFC3339, so the
	 * panel still accepts the value when this is reused for dateFrom/dateTo.
	 */
	public static function utc_iso_datetime( string $datetime ): string {
		if ( '' === $datetime ) {
			return '';
		}

		$timestamp = strtotime( $datetime . ' UTC' );
		if ( false === $timestamp ) {
			return $datetime;
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * Add rule_name into details for custom-rule and rate-limit event rows.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function enrich_rule_names( array $rows ): array {
		return self::apply_rule_names( $rows, $this->rule_names( $rows ) );
	}

	/**
	 * Resolve the rule names the rows need: one look-up per kind, whatever the
	 * row count.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string[]                       $custom_rule_ids Further custom-rule ids to resolve in the same look-up.
	 * @return array{custom_rule: array<string,string>, rate_limit: array<string,string>}
	 */
	private function rule_names( array $rows, array $custom_rule_ids = array() ): array {
		$ids_by_kind = array(
			'custom_rule' => $custom_rule_ids,
			'rate_limit'  => array(),
		);

		foreach ( $rows as $row ) {
			$id   = self::rule_id_from_row( $row );
			$kind = self::rule_kind( (string) ( $row['system_type'] ?? '' ) );
			if ( null !== $id && null !== $kind ) {
				$ids_by_kind[ $kind ][] = $id;
			}
		}

		return array(
			'custom_rule' => $this->custom_rules->names_by_ids( $ids_by_kind['custom_rule'] ),
			'rate_limit'  => $this->rate_limits->names_by_ids( $ids_by_kind['rate_limit'] ),
		);
	}

	/**
	 * Write each resolved name into its row's `details.rule_name`.
	 *
	 * @param array<int,array<string,mixed>>                                          $rows
	 * @param array{custom_rule: array<string,string>, rate_limit: array<string,string>} $names
	 * @return array<int,array<string,mixed>>
	 */
	private static function apply_rule_names( array $rows, array $names ): array {
		foreach ( $rows as &$row ) {
			$id   = self::rule_id_from_row( $row );
			$kind = self::rule_kind( (string) ( $row['system_type'] ?? '' ) );
			if ( null === $id || null === $kind ) {
				continue;
			}

			if ( ! is_array( $row['details'] ?? null ) ) {
				$row['details'] = array();
			}
			$row['details']['rule_name'] = $names[ $kind ][ $id ] ?? self::deleted_rule_label( $id );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Maps a verdict system_type to the rule-name source ('custom_rule' or 'rate_limit'),
	 * or null when the verdict is not backed by a named rule.
	 */
	private static function rule_kind( string $system_type ): ?string {
		if ( in_array( $system_type, self::CUSTOM_RULE_TYPES, true ) ) {
			return 'custom_rule';
		}
		if ( in_array( $system_type, self::RATE_LIMIT_TYPES, true ) ) {
			return 'rate_limit';
		}
		return null;
	}

	/**
	 * The id the row's rule name resolves from. An auto-block row was written by
	 * the access rule a rate limit created, so its `rule_id` names that access
	 * rule; the rate limit behind it travels as `rate_limit_rule_id`, and without
	 * it the row has no rate limit to name.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function rule_id_from_row( array $row ): ?string {
		$details = $row['details'] ?? null;
		if ( ! is_array( $details ) ) {
			return null;
		}

		$key = self::is_auto_block( (string) ( $row['system_type'] ?? '' ), $details ) ? 'rate_limit_rule_id' : 'rule_id';
		if ( empty( $details[ $key ] ) || ! is_scalar( $details[ $key ] ) ) {
			return null;
		}

		$id = strtolower( (string) $details[ $key ] );
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $id ) ? $id : null;
	}

	/**
	 * Whether a row is the block an access rule created by a rate limit applied
	 * ({@see \Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall::run()}).
	 *
	 * @param array<string,mixed> $details
	 */
	private static function is_auto_block( string $system_type, array $details ): bool {
		return RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT === $system_type
			&& ( 'auto' === ( $details['source'] ?? null ) || isset( $details['rate_limit_rule_id'] ) );
	}

	public static function deleted_rule_label( string $id ): string {
		return '#' . substr( $id, 0, 8 );
	}
}
