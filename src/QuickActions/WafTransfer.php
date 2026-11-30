<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The WAF rules half of a settings file: custom rules, rate limits, access rules and the
 * blocked AI crawlers.
 *
 * An import only adds. A rule the site already has (same expression and action, or the
 * same address for an access rule) is left alone, and nothing is deleted, so importing a
 * file twice changes nothing the second time and a file cannot take protection away.
 *
 * What is not a rule someone wrote is never exported: automatic blocks (rate limits, the
 * IP blacklist), rules with an expiry, and rules the local engine refused. Allow rules
 * travel only when asked for — an allow outranks every other layer. An access rule that
 * would block the importing administrator's own address or country is skipped; a custom
 * rule or rate limit is not evaluated against them.
 *
 * Reads and writes go through the WAF routes ({@see RestRoutes}), so on a site bound to a
 * zone the rules land in the zone, exactly as when created on the WAF page.
 *
 * @phpstan-type WafPlan array{
 *     sections: array<string, array{add: list<string>, existing: int}>,
 *     skipped: list<array<string, string>>,
 *     warnings: list<array<string, string>>,
 *     create: array<key-of<self::SECTIONS>|self::BLOCKED_CRAWLERS, list<array{label: string, count: int, body: array<string, mixed>}>>
 * }
 */
class WafTransfer {

	public const BLOCKED_CRAWLERS = 'blocked_crawlers';

	/** Most rules per section in one file. */
	public const MAX_ITEMS = 1000;

	/** Seconds one import may spend creating rules; the rest is added by importing again. */
	private const BUDGET_SECONDS = 20;

	private const PAGE = 100;

	private const SECTIONS = array(
		'custom_rules' => array(
			'path'     => '/custom-rules',
			'fields'   => array( 'name', 'action', 'expression', 'enabled' ),
			'required' => array( 'name', 'action', 'expression' ),
		),
		'rate_limits'  => array(
			'path'     => '/rate-limits',
			'fields'   => array( 'name', 'scope_type', 'threshold', 'threshold_interval', 'threshold_action', 'action_duration', 'content_types', 'expression', 'enabled' ),
			'required' => array( 'name', 'threshold', 'threshold_action' ),
		),
		'access_rules' => array(
			'path'     => '/waf-access-rules',
			'fields'   => array( 'action', 'configuration_type', 'configuration_value', 'notes' ),
			'required' => array( 'action', 'configuration_type', 'configuration_value' ),
		),
	);

	/** Access-rule sources a person creates, locally and in a zone. */
	private const MANUAL_SOURCES = array( 'manual', 'manual_custom' );

	/** @var RestRoutes */
	private $routes;

	public function __construct( RestRoutes $routes ) {
		$this->routes = $routes;
	}

	/**
	 * This site's rules for a file. A section that cannot be read is left out and named in
	 * `skipped`; one holding more than {@see self::MAX_ITEMS} is cut and named in `truncated`.
	 *
	 * @param bool          $allow_rules Whether allow rules travel.
	 * @param string[]|null $sections    The sections to read (`blocked_crawlers` among them), or null for all.
	 * @return array{waf: array<string, array<int, mixed>>, skipped: string[], truncated: string[]}
	 */
	public function export( bool $allow_rules, ?array $sections = null ): array {
		$waf       = array();
		$skipped   = array();
		$truncated = array();

		foreach ( array_keys( self::SECTIONS ) as $section ) {
			if ( null !== $sections && ! in_array( $section, $sections, true ) ) {
				continue;
			}
			$rows = $this->read_section( $section );
			if ( is_wp_error( $rows ) ) {
				$skipped[] = $section;
				continue;
			}

			$items = array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && $this->exportable( $section, $row, $allow_rules ) ) {
					$items[] = $this->project( $section, $row );
				}
			}
			if ( count( $items ) > self::MAX_ITEMS ) {
				$truncated[] = $section;
				$items       = array_slice( $items, 0, self::MAX_ITEMS );
			}
			$waf[ $section ] = $items;
		}

		if ( null === $sections || in_array( self::BLOCKED_CRAWLERS, $sections, true ) ) {
			$crawlers = $this->crawlers();
			if ( is_wp_error( $crawlers ) ) {
				$skipped[] = self::BLOCKED_CRAWLERS;
			} else {
				$waf[ self::BLOCKED_CRAWLERS ] = array_keys( array_filter( $crawlers['blocked'] ) );
			}
		}

		return array(
			'waf'       => $waf,
			'skipped'   => $skipped,
			'truncated' => $truncated,
		);
	}

	/**
	 * Add what the site does not have yet, until the time budget runs out.
	 *
	 * @param WafPlan $plan    {@see self::plan()}, made for the same request's preview.
	 * @param float   $started When the request's work began: the budget is the
	 *                         whole import's, reads and settings writes included.
	 * @return array{added: array<string, int>, failed: array<int, array<string, string>>, remaining: int}
	 */
	public function import( array $plan, float $started ): array {
		$added  = array();
		$failed = array();
		$left   = 0;

		foreach ( $plan['create'] as $section => $requests ) {
			foreach ( $requests as $request ) {
				// At least one request per run, or reads that spent the budget would defer
				// every rule on every import of the file.
				if ( ( array() !== $added || array() !== $failed ) && $this->out_of_time( $started ) ) {
					$left += $request['count'];
					continue;
				}

				$result = self::BLOCKED_CRAWLERS === $section
					? $this->routes->call( 'PUT', '/ai-crawlers/status/batch', $request['body'] + array( 'status' => 'blocked' ) )
					: $this->routes->call( 'POST', self::SECTIONS[ $section ]['path'], $request['body'] );

				if ( is_wp_error( $result ) ) {
					$failed[] = array(
						'group'   => $section,
						'item'    => $request['label'],
						'error'   => (string) $result->get_error_code(),
						'message' => $result->get_error_message(),
					);
					continue;
				}
				$added[ $section ] = ( $added[ $section ] ?? 0 ) + $request['count'];
			}
		}

		return array(
			'added'     => $added,
			'failed'    => $failed,
			'remaining' => $left,
		);
	}

	/**
	 * The address of the administrator importing the file, '' when unknown: behind a
	 * proxy not declared here the resolved address is the proxy's.
	 */
	protected function own_ip(): string {
		$request = Request::instance();

		return $request->is_ip_forwarding_peer() ? '' : $request->get_ip();
	}

	/** The country of the administrator importing the file, '' when unknown. */
	protected function own_country(): string {
		return Request::instance()->get_country();
	}

	protected function out_of_time( float $started ): bool {
		return microtime( true ) - $started >= self::BUDGET_SECONDS;
	}

	/**
	 * What importing the rules would add, without adding anything — `sections`,
	 * `skipped`, `warnings` — plus the requests that would add them (`create`): per
	 * section, each with the rules it names (`label`) and adds (`count`).
	 *
	 * @param mixed $waf The file's `waf` object.
	 * @return WafPlan
	 */
	public function plan( $waf ): array {
		$plan = array(
			'sections' => array(),
			'skipped'  => array(),
			'warnings' => array(),
			'create'   => array(),
		);
		if ( ! is_array( $waf ) ) {
			return $plan;
		}

		foreach ( $waf as $section => $items ) {
			$section = (string) $section;
			if ( ! isset( self::SECTIONS[ $section ] ) && self::BLOCKED_CRAWLERS !== $section ) {
				$plan['skipped'][] = $this->skip( $section, '', 'unknown' );
				continue;
			}
			if ( ! is_array( $items ) ) {
				$plan['skipped'][] = $this->skip( $section, '', 'invalid' );
				continue;
			}
			if ( count( $items ) > self::MAX_ITEMS ) {
				$plan['skipped'][] = $this->skip( $section, '', 'too_many' );
				$items             = array_slice( $items, 0, self::MAX_ITEMS );
			}

			if ( self::BLOCKED_CRAWLERS === $section ) {
				$this->plan_crawlers( $items, $plan );
			} else {
				$this->plan_rules( $section, $items, $plan );
			}
		}

		return $plan;
	}

	/**
	 * Add one section of rules to the plan.
	 *
	 * @param key-of<self::SECTIONS> $section The section.
	 * @param array<int, mixed>      $items   The file's rules.
	 * @param WafPlan                $plan    The plan, extended in place.
	 */
	private function plan_rules( string $section, array $items, array &$plan ): void {
		$spec = self::SECTIONS[ $section ];
		$rows = $this->read_section( $section );
		if ( is_wp_error( $rows ) ) {
			$plan['skipped'][] = $this->skip( $section, '', 'unreadable' );
			return;
		}

		$have = array();
		foreach ( $rows as $row ) {
			// A rule with an expiry does not stand for the permanent one in the file.
			if ( is_array( $row ) && empty( $row['expires_at'] ) ) {
				$have[ $this->key( $section, $row ) ] = true;
			}
		}

		$add      = array();
		$existing = 0;
		$own_ip   = $this->own_ip();
		$country  = $this->own_country();

		foreach ( $items as $item ) {
			if ( ! $this->valid( $spec, $item ) ) {
				$plan['skipped'][] = $this->skip( $section, '', 'invalid' );
				continue;
			}

			$label = $this->label( $section, $item );
			$key   = $this->key( $section, $item );
			if ( isset( $have[ $key ] ) ) {
				++$existing;
				continue;
			}
			$have[ $key ] = true;

			if ( 'access_rules' === $section && 'allow' !== $item['action'] && $this->covers_own( $item, $own_ip, $country ) ) {
				$plan['skipped'][] = $this->skip( $section, $label, 'own_address' );
				continue;
			}
			if ( 'allow' === ( $item['action'] ?? '' ) ) {
				$plan['warnings'][] = $this->skip( $section, $label, 'allow' );
			}
			if ( false !== stripos( (string) ( $item['expression'] ?? '' ), 'http.host' ) ) {
				$plan['warnings'][] = $this->skip( $section, $label, 'host' );
			}

			$add[]                        = $label;
			$plan['create'][ $section ][] = array(
				'label' => $label,
				'count' => 1,
				'body'  => $this->project( $section, $item ) + ( 'access_rules' === $section ? array( 'source' => 'manual' ) : array() ),
			);
		}

		$plan['sections'][ $section ] = array(
			'add'      => $add,
			'existing' => $existing,
		);
	}

	/**
	 * Whether an access rule matches the importing administrator, as the firewall would.
	 * An address or country that cannot be told counts as matching.
	 *
	 * @param array<string, mixed> $rule The file's access rule.
	 */
	private function covers_own( array $rule, string $own_ip, string $country ): bool {
		$value = (string) $rule['configuration_value'];
		if ( 'countries' === $rule['configuration_type'] ) {
			return '' === $country || 0 === strcasecmp( $value, $country );
		}

		return '' === $own_ip || IpUtil::in_ranges( $own_ip, array( $value ) );
	}

	/**
	 * Add the crawlers to block to the plan.
	 *
	 * @param array<int, mixed> $codes The file's crawler codes.
	 * @param WafPlan           $plan  The plan, extended in place.
	 */
	private function plan_crawlers( array $codes, array &$plan ): void {
		$crawlers = $this->crawlers();
		if ( is_wp_error( $crawlers ) ) {
			$plan['skipped'][] = $this->skip( self::BLOCKED_CRAWLERS, '', 'unreadable' );
			return;
		}

		$add      = array();
		$existing = 0;
		foreach ( array_unique( array_filter( $codes, 'is_string' ) ) as $code ) {
			if ( ! array_key_exists( $code, $crawlers['blocked'] ) ) {
				$plan['skipped'][] = $this->skip( self::BLOCKED_CRAWLERS, $code, 'unknown' );
			} elseif ( $crawlers['blocked'][ $code ] ) {
				++$existing;
			} else {
				$add[] = $code;
			}
		}

		$plan['sections'][ self::BLOCKED_CRAWLERS ] = array(
			'add'      => $add,
			'existing' => $existing,
		);
		if ( array() === $add ) {
			return;
		}

		// A bound site addresses a crawler by the zone's id, an unbound one by its code.
		foreach ( array_chunk( $add, 100 ) as $chunk ) {
			$ids = array_values(
				array_filter(
					array_intersect_key( $crawlers['ids'], array_flip( $chunk ) ),
					static function ( int $id ): bool {
						return 0 !== $id;
					}
				)
			);

			$plan['create'][ self::BLOCKED_CRAWLERS ][] = array(
				'label' => implode( ', ', $chunk ),
				'count' => count( $chunk ),
				'body'  => array() !== $ids ? array( 'crawler_ids' => $ids ) : array( 'codes' => $chunk ),
			);
		}
	}

	/**
	 * A section's rows. Access rules are read by source, so the automatic blocks a site
	 * under attack piles up cannot push the manual ones past the page cap.
	 *
	 * @param key-of<self::SECTIONS> $section The section.
	 * @return array<int, mixed>|\WP_Error
	 */
	private function read_section( string $section ) {
		$path = self::SECTIONS[ $section ]['path'];
		if ( 'access_rules' !== $section ) {
			return $this->read_all( $path );
		}

		$rows = array();
		foreach ( self::MANUAL_SOURCES as $source ) {
			$part = $this->read_all( $path, array( 'source' => $source ) );
			if ( is_wp_error( $part ) ) {
				return $part;
			}
			$rows = array_merge( $rows, $part );
		}

		return $rows;
	}

	/**
	 * Every row of a listing, page by page. A listing longer than the page cap is an
	 * error: a partial one would drop rules from an export and duplicate them on import.
	 *
	 * @param array<string, string> $filters
	 * @return array<int, mixed>|\WP_Error
	 */
	private function read_all( string $path, array $filters = array() ) {
		$rows = array();
		// Twice the file's cap: the site's own rules are compared, not exported.
		$pages = (int) ceil( self::MAX_ITEMS * 2 / self::PAGE );
		for ( $page = 1; $page <= $pages; $page++ ) {
			$answer = $this->routes->call(
				'GET',
				$path,
				$filters + array(
					'page'     => $page,
					'per_page' => self::PAGE,
				)
			);
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}

			$data = is_array( $answer['data'] ?? null ) ? $answer['data'] : array();
			$rows = array_merge( $rows, $data );
			if ( count( $data ) < self::PAGE || count( $rows ) >= (int) ( $answer['total'] ?? 0 ) ) {
				return $rows;
			}
		}

		return ApiError::too_large( 'waf_transfer_too_many_rules', __( 'This site has more rules than one settings file can compare', 'durabl' ) );
	}

	/**
	 * The crawler catalogue: code => blocked, and code => the zone's id where there is one.
	 *
	 * @return array{blocked: array<string, bool>, ids: array<string, int>}|\WP_Error
	 */
	private function crawlers() {
		$rows = $this->routes->call( 'GET', '/ai-crawlers' );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$blocked = array();
		$ids     = array();
		foreach ( $rows as $row ) {
			$code = is_array( $row ) ? (string) ( $row['code'] ?? '' ) : '';
			if ( '' === $code ) {
				continue;
			}
			$blocked[ $code ] = 'blocked' === ( $row['status'] ?? '' );
			$ids[ $code ]     = (int) ( $row['id'] ?? 0 );
		}

		return array(
			'blocked' => $blocked,
			'ids'     => $ids,
		);
	}

	/**
	 * Whether a rule of this site belongs in a file.
	 *
	 * @param array<string, mixed> $row
	 */
	private function exportable( string $section, array $row, bool $allow_rules ): bool {
		if ( ! empty( $row['unsupported'] ) ) {
			return false;
		}
		// Custom rules take `allow` too.
		if ( ! $allow_rules && 'allow' === ( $row['action'] ?? '' ) ) {
			return false;
		}

		return 'access_rules' !== $section
			|| ( in_array( $row['source'] ?? '', self::MANUAL_SOURCES, true ) && empty( $row['expires_at'] ) );
	}

	/**
	 * A rule's fields that travel.
	 *
	 * @param key-of<self::SECTIONS> $section
	 * @param array<string, mixed>   $row
	 * @return array<string, mixed>
	 */
	private function project( string $section, array $row ): array {
		$item = array_intersect_key( $row, array_flip( self::SECTIONS[ $section ]['fields'] ) );

		return array_filter(
			$item,
			static function ( $value ): bool {
				return null !== $value;
			}
		);
	}

	/**
	 * Whether a rule from a file has what its create route requires.
	 *
	 * @param array<string, mixed> $spec
	 * @param mixed                $item
	 */
	private function valid( array $spec, $item ): bool {
		if ( ! is_array( $item ) ) {
			return false;
		}
		foreach ( $spec['required'] as $field ) {
			if ( ! isset( $item[ $field ] ) || ! is_scalar( $item[ $field ] ) || '' === (string) $item[ $field ] ) {
				return false;
			}
		}
		// The fields that make a rule's key and its label are read as strings.
		foreach ( array( 'expression', 'scope_type', 'threshold', 'threshold_interval' ) as $field ) {
			if ( isset( $item[ $field ] ) && ! is_scalar( $item[ $field ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What makes two rules the same rule, whatever their names and ids.
	 *
	 * @param array<string, mixed> $rule
	 */
	private function key( string $section, array $rule ): string {
		$expression = trim( (string) ( $rule['expression'] ?? '' ) );

		switch ( $section ) {
			case 'access_rules':
				return implode( '|', array( $rule['action'] ?? '', $rule['configuration_type'] ?? '', strtolower( trim( (string) ( $rule['configuration_value'] ?? '' ) ) ) ) );
			case 'rate_limits':
				return implode( '|', array( $rule['scope_type'] ?? 'domain', $rule['threshold'] ?? '', $rule['threshold_interval'] ?? '', $rule['threshold_action'] ?? '', $expression ) );
			default:
				return implode( '|', array( $rule['action'] ?? '', $expression ) );
		}
	}

	/**
	 * How the preview names a rule.
	 *
	 * @param array<string, mixed> $rule
	 */
	private function label( string $section, array $rule ): string {
		switch ( $section ) {
			case 'access_rules':
				return $rule['action'] . ' ' . $rule['configuration_value'];
			case 'custom_rules':
				// The action beside the name: a name can say "block" over an allow.
				return $rule['action'] . ': ' . $rule['name'];
			default:
				return (string) $rule['name'];
		}
	}

	/**
	 * One skipped or flagged entry.
	 *
	 * @return array<string, string>
	 */
	private function skip( string $group, string $item, string $reason ): array {
		return array(
			'group'  => $group,
			'field'  => $item,
			'reason' => $reason,
		);
	}
}
