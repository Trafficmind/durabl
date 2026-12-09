<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * How the security reports describe a blocked request: the rule that refused it, the
 * facts of a blocked request and the request cell of their "Recent blocked requests"
 * tables. No raw request text: a path, never its query (spec D8).
 *
 * Reads the rows {@see \Durabl\Plugin\Service\FirewallEventPresenter::present_events()}
 * answers, which carry the resolved custom-rule and rate-limit names and the OWASP
 * match details.
 */
final class SecurityReportRows {

	/** The separator between the parts of one line of a cell. */
	private const SEPARATOR = ' · ';

	/** The event contract's bounds (the panel refuses a longer value, and with it the report). */
	private const MAX_DETAIL_BYTES = 500;
	private const MAX_PATH_BYTES   = 2048;

	/**
	 * Words of a CRS description that keep their case in the reports (platforms, products,
	 * vendors). The admin panel's `wpReportOWASPProperNouns` keeps the same list; change both together.
	 */
	private const OWASP_PROPER_NOUNS = array(
		'Windows',
		'Unix',
		'Linux',
		'Java',
		'Python',
		'Ruby',
		'Perl',
		'Oracle',
		'Apache',
		'Nginx',
		'Microsoft',
		'Shellshock',
		'Spring',
		'Struts',
		'Drupal',
		'Joomla',
		'Magento',
		'Node',
		'Bash',
		'Unicode',
		'Google',
		'Amazon',
		'Azure',
	);

	/**
	 * The rule that blocked the request, as the event contract carries it: `reason`, the
	 * system type (each side words it, {@see ReportFormat::block_reason()}), and `detail`,
	 * the rule's own name or OWASP group, `''` without one. OWASP blocks are named by the
	 * group of their first rule, so the blocks of one attack class add up under one rule.
	 *
	 * @param array<string,mixed> $event A presented event row.
	 * @return array{reason:string,detail:string}
	 */
	public static function rule( array $event ): array {
		return array(
			'reason' => (string) ( $event['system_type'] ?? '' ),
			'detail' => Utf8::cut( self::detail( $event, false ), self::MAX_DETAIL_BYTES ),
		);
	}

	/**
	 * A rule as a report shows it: "OWASP · SQL injection", "Rate limiting · Crawler 404s",
	 * "IP blocklist" ({@see self::rule_text()}).
	 *
	 * @param array<string,mixed> $rule As {@see self::rule()} answers it.
	 */
	public static function rule_label( array $rule ): string {
		return self::rule_text( (string) ( $rule['reason'] ?? '' ), (string) ( $rule['detail'] ?? '' ) );
	}

	/**
	 * A block reason and its detail as the security reports name them, the two joined by " · ".
	 * Two layers have the reports' own short name ("OWASP", "IP blocklist"); every other layer
	 * keeps {@see ReportFormat::block_reason()}. An OWASP detail is a CRS description
	 * ("SQL Injection Attack"), so it loses a closing "Attack" and is set in sentence case
	 * ("SQL injection"); a custom-rule or rate-limit name is the administrator's own and stays
	 * as it is. The panel's copy names a rule the same way (`wpReportRuleText`).
	 */
	public static function rule_text( string $reason, string $detail ): string {
		switch ( $reason ) {
			case RequestLogType::SYSTEM_TYPE_CORAZA_WAF:
				$label  = __( 'OWASP', 'durabl' );
				$detail = self::owasp_detail( $detail );
				break;
			case RequestLogType::SYSTEM_TYPE_BLOCK_BY_IP:
				$label = __( 'IP blocklist', 'durabl' );
				break;
			default:
				$label = ReportFormat::block_reason( $reason );
		}
		if ( '' === $detail ) {
			return $label;
		}

		return '' === $label ? $detail : $label . self::SEPARATOR . $detail;
	}

	/**
	 * A CRS description as the reports show it: without a closing "Attack", in sentence case.
	 * Only a word in title case ("Injection", also with trailing punctuation: "Execution:") is lowered; an acronym ("SQL", "XSS"), any
	 * other spelling ("libinjection") and a word of {@see self::OWASP_PROPER_NOUNS} ("Windows")
	 * stay as they are.
	 */
	private static function owasp_detail( string $detail ): string {
		$detail = trim( (string) preg_replace( '/\s+Attack$/', '', trim( $detail ) ) );
		$words  = explode( ' ', $detail );
		foreach ( $words as $index => $word ) {
			if ( $index > 0 && 1 === preg_match( '/^([A-Z][a-z]+)([.,:;!?)]*)$/', $word, $parts ) && ! in_array( $parts[1], self::OWASP_PROPER_NOUNS, true ) ) {
				$words[ $index ] = strtolower( $parts[1] ) . $parts[2];
			}
		}

		return implode( ' ', $words );
	}

	/**
	 * A blocked request as the event contract carries it (spec D8: the rule, where it came
	 * from and the path — never the request itself): when, the address and its country code,
	 * the rule (`reason` and `detail`, the OWASP rule's own description where there is one)
	 * and the path without its query, led by the host on a network. Empty values are left out.
	 *
	 * @param array<string,mixed> $row   A hydrated request-log row.
	 * @param array<string,mixed> $event The same row, presented.
	 * @return array<string,string>
	 */
	public static function blocked_request( array $row, array $event ): array {
		$path = (string) wp_parse_url( (string) ( $event['uri'] ?? '' ), PHP_URL_PATH );

		return array_filter(
			array(
				'at'      => ReportFacts::mysql( ReportFormat::utc_timestamp( (string) ( $row['created_at'] ?? '' ) ) ),
				'ip'      => (string) ( $event['remote_addr'] ?? '' ),
				'country' => strtoupper( (string) ( $event['country'] ?? '' ) ),
				'reason'  => (string) ( $event['system_type'] ?? '' ),
				'detail'  => Utf8::cut( self::detail( $event, true ), self::MAX_DETAIL_BYTES ),
				'path'    => '' === $path ? '' : Utf8::cut( self::url( (string) ( $event['host'] ?? '' ), $path ), self::MAX_PATH_BYTES ),
			),
			static function ( string $value ): bool {
				return '' !== $value;
			}
		);
	}

	/**
	 * The two-line request cell of a blocked request, as the design draws it: "203.0.113.7 · Germany"
	 * over the rule and the path ("OWASP · SQL injection: /checkout/", {@see self::rule_text()}); the
	 * rule alone without a path. The panel's firewall and attack-rate templates word it the same way.
	 *
	 * @param array<string,mixed> $request As {@see self::blocked_request()} answers it.
	 */
	public static function request_cell( array $request ): string {
		$ip      = (string) ( $request['ip'] ?? '' );
		$country = ReportFormat::country( (string) ( $request['country'] ?? '' ) );
		$path    = (string) ( $request['path'] ?? '' );

		return ( '' === $country ? $ip : $ip . self::SEPARATOR . $country )
			. "\n" . self::rule_text( (string) ( $request['reason'] ?? '' ), (string) ( $request['detail'] ?? '' ) )
			. ( '' === $path ? '' : ': ' . $path );
	}

	/**
	 * A requested URL as the reports show it: the path, led by the host on a network,
	 * where several sites share the log.
	 */
	public static function url( string $host, string $path ): string {
		return is_multisite() ? $host . $path : $path;
	}

	/**
	 * What names the rule: the custom-rule or rate-limit name, or for OWASP the rule's
	 * description (`$specific`) or its group.
	 *
	 * @param array<string,mixed> $event
	 */
	private static function detail( array $event, bool $specific ): string {
		$type = (string) ( $event['system_type'] ?? '' );
		if ( RequestLogType::SYSTEM_TYPE_CORAZA_WAF !== $type ) {
			return trim( (string) ( $event['rule_name'] ?? '' ) );
		}

		$details = json_decode( (string) ( $event['coraza_details'] ?? '' ), true );
		$first   = is_array( $details ) && isset( $details[0] ) && is_array( $details[0] ) ? $details[0] : array();
		$group   = trim( (string) ( $first['group_description'] ?? '' ) );
		$rule    = trim( (string) ( $first['rule_description'] ?? '' ) );

		if ( ! $specific && '' !== $group && 'OWASP' !== $group ) {
			return $group;
		}

		return '' !== $rule ? $rule : ( 'OWASP' === $group ? '' : $group );
	}
}
