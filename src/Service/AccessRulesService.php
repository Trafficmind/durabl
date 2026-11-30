<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\AccessRulesConnection;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * IP/country access rules. Local by default; when the site is connected the list
 * is read from the platform and mutations are written there (the panel owns
 * the rules and enforces them at the edge). No local↔remote sync: reads fall
 * back to local on upstream failure, writes surface an error rather than a
 * phantom local rule. There is deliberately no by-id read: the SPA edits a rule
 * from the row it already holds in the list ({@see \Durabl\Plugin\Api\AccessRulesController}
 * exposes no GET on the id route), so a single-rule seam would be a second source
 * of truth with no caller. `is_ip_whitelisted()` stays local. `create()` is
 * shared with the Live-Traffic manual-block flow, so that write also goes remote
 * when connected. See {@see CustomRulesService} for the shared rationale.
 */
class AccessRulesService {

	use ResolvesRemoteOrLocal;

	/** @var AccessRulesRepository */
	private $repository;
	/** @var AccessRulesConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var WafLocalMirror */
	private $mirror;

	public function __construct(
		AccessRulesRepository $repository,
		AccessRulesConnection $platform,
		RemoteZoneService $remote,
		WafLocalMirror $mirror
	) {
		$this->repository = $repository;
		$this->platform   = $platform;
		$this->remote     = $remote;
		$this->mirror     = $mirror;
	}

	/**
	 * List one page of access rules from the panel or the local rule set.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<string, mixed>|\WP_Error
	 */
	public function list( array $filters, int $page, int $per_page ) {
		return $this->remote_or_local(
			'access-rules:list',
			function ( string $zone ) use ( $filters, $page, $per_page ) {
				$result         = $this->platform->list_access_rules( $zone, $filters, $page, $per_page );
				$result['data'] = $this->mirror->flag_edge_only( $result['data'] );

				return $result;
			},
			function () use ( $filters, $page, $per_page ) {
				return $this->list_local( $filters, $page, $per_page );
			}
		);
	}

	/**
	 * One page of access rules from the local table.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{data: array<int, AccessRule>, total: int, pages: int, page: int, per_page: int}
	 */
	private function list_local( array $filters, int $page, int $per_page ): array {
		$result = $this->repository->find_all( $filters, $page, $per_page );

		return array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * GeoIP country (ISO 3166-1 alpha-2) for an `ips` rule's address, resolved
	 * once at creation time and stored so reads never recompute it. Returns null
	 * for a `countries` rule — its value already is the code, so nothing extra is
	 * stored — and when the GeoIP database is unavailable or geo-IP consent is
	 * not granted.
	 */
	private function country_for_ip( string $config_type, string $value ): ?string {
		if ( AccessRulesFirewall::CONFIG_IPS !== $config_type ) {
			return null;
		}
		$country = GeoIpResolver::country_for( $value );
		return '' !== $country ? $country : null;
	}

	/**
	 * True when an `allow` rule in force covers the IP — the address itself or a
	 * subnet it belongs to, neither soft-deleted nor past its expiry, i.e. it sits
	 * on the whitelist right now. Used by the Live-Traffic Block-IP flow to refuse
	 * blocking a whitelisted address.
	 */
	public function is_ip_whitelisted( string $ip ): bool {
		$canonical = IpUtil::normalize( $ip );

		return IpUtil::in_ranges( '' !== $canonical ? $canonical : $ip, $this->repository->active_allow_values() );
	}

	/**
	 * Validate and create an access rule upstream or locally.
	 *
	 * @param array<string, mixed> $data
	 * @return AccessRule|\WP_Error
	 */
	public function create( array $data ) {
		if ( AccessRulesFirewall::CONFIG_IPS === $data['config_type'] ) {
			if ( ! IpUtil::is_valid( (string) $data['value'] ) ) {
				return ApiError::validation(
					'invalid_ip',
					__( 'Enter a valid IP address for this firewall access rule', 'durabl' )
				);
			}

			// Stored canonical, so the duplicate check, the allow-list lookup and the
			// firewall all compare one spelling of the address.
			$data['value'] = IpUtil::normalize( (string) $data['value'] );
		}

		if ( AccessRulesFirewall::CONFIG_SUBNETS === $data['config_type'] ) {
			// Stored as the network address, so 10.1.2.3/8 and 10.0.0.0/8 are one rule.
			$subnet = IpUtil::normalize_subnet( (string) $data['value'] );
			if ( '' === $subnet ) {
				return ApiError::validation(
					'invalid_subnet',
					__( 'Enter a subnet in CIDR notation, such as 203.0.113.0/24', 'durabl' )
				);
			}
			if ( IpUtil::is_subnet_too_wide( $subnet ) ) {
				return ApiError::validation(
					'subnet_too_wide',
					sprintf(
						/* translators: 1: smallest IPv4 prefix length, 2: smallest IPv6 prefix length. */
						__( 'Subnet is too wide. Use at most /%1$d for IPv4 and /%2$d for IPv6.', 'durabl' ),
						IpUtil::MIN_SUBNET_BITS_V4,
						IpUtil::MIN_SUBNET_BITS_V6
					)
				);
			}

			$data['value'] = $subnet;
		}

		// The panel's create endpoint has no expiry field, so on a connected site
		// an expiring rule would be silently made permanent. Reject it rather than
		// mislead — remote expiry is a follow-up.
		if ( ! empty( $data['expires_at'] ) && null !== $this->remote->zone_id() ) {
			return ApiError::validation(
				'expiry_unsupported_remote',
				__( 'Expiring access rules are not supported for connected sites yet', 'durabl' )
			);
		}

		return $this->remote_write_or_local(
			'access-rules:create',
			function ( string $zone ) use ( $data ) {
				$rule = AccessRule::from_row( $this->platform->create_access_rule( $zone, $data ) );
				// The answer is the request echoed back, without the stored id: the copy
				// reads the zone's section again rather than storing it.
				$this->mirror->access_rule_created();

				return $rule;
			},
			function () use ( $data ) {
				return $this->create_local( $data );
			}
		);
	}

	/**
	 * Create an access rule in the local table, refusing duplicates.
	 *
	 * @param array<string, mixed> $data
	 * @return AccessRule|\WP_Error
	 */
	private function create_local( array $data ) {
		$duplicates = $this->repository->find_duplicates( $data );
		if ( count( $duplicates ) > 0 ) {
			return ApiError::precondition(
				'duplicate_rule',
				__( 'An access rule with these values already exists', 'durabl' )
			);
		}

		$data['country_code'] = $this->country_for_ip( (string) ( $data['config_type'] ?? '' ), (string) ( $data['value'] ?? '' ) );

		$result = $this->repository->create( $data );
		if ( is_wp_error( $result ) ) {
			Logger::log_error( 'Failed to create access rule.', array( 'error' => $result->get_error_message() ) );
		} else {
			Logger::log_info(
				'Access rule created',
				array(
					'config_type' => $data['config_type'] ?? '',
					'action'      => $data['action'] ?? '',
					'value'       => $data['value'] ?? '',
				)
			);
		}
		return $result;
	}

	public function delete( string $hex ): ?\WP_Error {
		return $this->remote_write_or_local(
			'access-rules:delete',
			function ( string $zone ) use ( $hex ) {
				$this->platform->delete_access_rule( $zone, $hex );
				$this->mirror->forget_access_rule( $hex );
				return null;
			},
			function () use ( $hex ) {
				return $this->delete_local( $hex );
			}
		);
	}

	private function delete_local( string $hex ): ?\WP_Error {
		if ( null === $this->repository->find( $hex ) ) {
			return $this->not_found_error();
		}

		if ( ! $this->repository->soft_delete( $hex ) ) {
			Logger::log_error( 'Failed to delete access rule.', array( 'id' => $hex ) );
			return $this->db_error();
		}

		Logger::log_info( 'Access rule deleted', array( 'id' => $hex ) );
		return null;
	}

	/**
	 * Return the latest actions recorded for an access rule.
	 *
	 * @return array{data: array<int, array<string, mixed>>}|\WP_Error
	 */
	public function last_actions( string $hex ) {
		$zone = $this->remote->zone_id();
		if ( null !== $zone ) {
			$actions = $this->remote->read(
				'access-rules:last-actions',
				function () use ( $zone, $hex ) {
					return $this->platform->get_last_rule_actions( $zone, $hex );
				}
			);

			return is_wp_error( $actions ) ? $actions : array( 'data' => $actions );
		}

		$rule = $this->repository->find( $hex );
		if ( null === $rule ) {
			return $this->not_found_error();
		}

		$history = $this->repository->find_history_by_value(
			$rule->configuration_type,
			$rule->configuration_value
		);

		$events = array();
		foreach ( $history as $record ) {
			$period        = null;
			$released_time = null;

			if ( ! empty( $record['expires_at'] ) ) {
				$period        = max( 0, (int) strtotime( $record['expires_at'] ) - (int) strtotime( $record['created_at'] ) );
				$released_time = $record['expires_at'];
			}
			if ( ! empty( $record['deleted_at'] ) ) {
				$released_time = $record['deleted_at'];
			}

			$events[] = array(
				'id'             => $record['id'] . '_create',
				'event_action'   => 'create',
				'rule_action'    => $record['action'],
				'action_time'    => $record['created_at'],
				'source_value'   => $record['value'],
				'action_details' => $this->encode_action_details(
					array(
						'period'        => $period,
						'released_time' => $released_time,
					)
				),
			);

			if ( ! empty( $record['deleted_at'] ) ) {
				$events[] = array(
					'id'             => $record['id'] . '_delete',
					'event_action'   => 'delete',
					'rule_action'    => $record['action'],
					'action_time'    => $record['deleted_at'],
					'source_value'   => $record['value'],
					'action_details' => '',
				);
			}
		}

		StableSort::usort(
			$events,
			function ( $a, $b ) {
				return strcmp( $b['action_time'], $a['action_time'] );
			}
		);

		return array( 'data' => $events );
	}

	/**
	 * Encode a local action-details map to the JSON **string** the panel emits
	 * and the SPA `JSON.parse`s ({@see AccessRulesConnection::get_last_rule_actions()}
	 * and the Advanced tab's LastActionsTable). Falsy values are dropped and
	 * empty details collapse to `''`, so the frontend renders blank columns
	 * rather than treating an object as invalid JSON.
	 *
	 * @param array<string, mixed> $details
	 */
	private function encode_action_details( array $details ): string {
		$details = array_filter(
			$details,
			static function ( $value ): bool {
				return ! empty( $value );
			}
		);
		return array() === $details ? '' : (string) wp_json_encode( $details );
	}

	private function not_found_error(): \WP_Error {
		return ApiError::not_found(
			'not_found',
			__( 'The selected firewall access rule could not be found', 'durabl' )
		);
	}

	private function db_error(): \WP_Error {
		return ApiError::internal( 'db_error', __( 'The firewall access rule could not be saved to the database', 'durabl' ) );
	}
}
