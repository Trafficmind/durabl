<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\IgnoreRule;
use Durabl\Plugin\Repository\IgnoreRulesRepository;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\RequestLog\IgnoreRules;
use Durabl\Plugin\Tools\Expression\LogRuleCompiler;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Live Traffic's ignore rules: what the request recorder leaves out of the log. One set
 * for the installation, like the WAF rules: on several networks every network
 * administrator sees and edits it.
 */
class IgnoreRulesService {

	public const MAX_RULES = 50;

	/** In characters: the `name` column is `varchar(100)`. */
	public const MAX_NAME_LENGTH = 100;

	// Every enabled rule is compiled on every logged request, so the total stays small.
	public const MAX_EXPRESSION_LENGTH = 1024;

	/** Hit counters are read over 24 hours and kept a day longer. */
	private const HITS_KEPT_HOURS = 48;

	/** @var IgnoreRulesRepository */
	private $repository;

	public function __construct( IgnoreRulesRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * One page of the rules, each with its hits over the last 24 hours.
	 *
	 * @return array{items: IgnoreRule[], total: int}
	 */
	public function list( string $search, int $page, int $per_page ): array {
		$found = $this->repository->find_all( $search, $page, $per_page );
		$hits  = $this->repository->hits_since(
			array_map(
				static function ( IgnoreRule $rule ): int {
					return $rule->id;
				},
				$found['data']
			),
			gmdate( 'Y-m-d H:00:00', time() - 23 * HOUR_IN_SECONDS )
		);

		foreach ( $found['data'] as $rule ) {
			$rule->hits_24h = $hits[ $rule->id ] ?? 0;
		}

		return array(
			'items' => $found['data'],
			'total' => $found['total'],
		);
	}

	/**
	 * Create a rule.
	 *
	 * @return IgnoreRule|\WP_Error
	 */
	public function create( string $name, string $expression, bool $enabled ) {
		$invalid = $this->validate( $name, $expression );
		if ( null !== $invalid ) {
			return $invalid;
		}
		if ( $this->repository->count() >= self::MAX_RULES ) {
			return ApiError::unprocessable(
				'ignore_rules_limit',
				/* translators: %d: the maximum number of rules. */
				sprintf( __( 'You can have up to %d exclusion rules', 'durabl' ), self::MAX_RULES )
			);
		}

		$rule = $this->repository->create( $name, $expression, $enabled );
		if ( null === $rule ) {
			Logger::log_error( 'Ignore rule could not be created.' );
			return ApiError::internal( 'ignore_rule_save_failed' );
		}

		$this->publish();
		return $rule;
	}

	/**
	 * Change the fields sent: `name`, `expression`, `enabled`.
	 *
	 * @param array<string, mixed> $fields
	 * @return IgnoreRule|\WP_Error
	 */
	public function update( int $id, array $fields ) {
		$rule = $this->repository->find( $id );
		if ( null === $rule ) {
			return self::not_found();
		}

		$name       = array_key_exists( 'name', $fields ) ? (string) $fields['name'] : $rule->name;
		$expression = array_key_exists( 'expression', $fields ) ? (string) $fields['expression'] : $rule->expression;

		$invalid = $this->validate( $name, $expression );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$changes = array(
			'name'       => $name,
			'expression' => $expression,
		);
		if ( array_key_exists( 'enabled', $fields ) ) {
			$changes['enabled'] = (bool) $fields['enabled'];
		}

		$updated = $this->repository->update( $id, $changes );
		if ( null === $updated ) {
			Logger::log_error( 'Ignore rule could not be updated.', array( 'id' => $id ) );
			return ApiError::internal( 'ignore_rule_save_failed' );
		}

		$this->publish();
		return $updated;
	}

	/**
	 * Delete a rule and its hit counters.
	 *
	 * @return true|\WP_Error
	 */
	public function delete( int $id ) {
		$rule = $this->repository->find( $id );
		if ( null === $rule ) {
			return self::not_found();
		}

		if ( ! $this->repository->delete( $id ) ) {
			Logger::log_error( 'Ignore rule could not be deleted.', array( 'id' => $id ) );
			return ApiError::internal( 'ignore_rule_delete_failed' );
		}

		$this->publish();
		return true;
	}

	/**
	 * Rewrite the request path's copy of the enabled rules. A failed read leaves the
	 * copy as it was.
	 */
	public function publish(): void {
		$rules = $this->repository->enabled();
		if ( null === $rules ) {
			Logger::log_error( 'Ignore rules could not be read for the request path.' );
			return;
		}

		$snapshot = array_map(
			static function ( IgnoreRule $rule ): array {
				return array(
					'id'         => $rule->id,
					'expression' => $rule->expression,
				);
			},
			$rules
		);
		NetworkOptions::update( IgnoreRules::OPTION, $snapshot, true );

		// The rules are the installation's, like the WAF rules, so every network reads the same set.
		if ( BlogScope::multi_network() ) {
			foreach ( (array) get_networks(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $network_id ) {
				update_network_option( (int) $network_id, IgnoreRules::OPTION, $snapshot );
			}
		}
	}

	/**
	 * The rules for an ignore list Live Traffic kept before its rules, in 1.0.0's release
	 * candidates (`ips`, `users` or `user_agents`, comma-separated): addresses matched
	 * exactly, user names and User-Agents as text ignoring case. A list too long for one
	 * expression is split over several rules; an entry no rule can hold is dropped.
	 *
	 * @return array<int, array{name: string, expression: string}>
	 */
	public static function legacy_rules( string $kind, string $entries ): array {
		$kinds = array(
			'ips'         => array( 'Excluded IP addresses', 'ip.src' ),
			'users'       => array( 'Excluded users', 'wp.user.name' ),
			'user_agents' => array( 'Ignored User-Agents', 'http.user_agent' ),
		);
		if ( ! isset( $kinds[ $kind ] ) ) {
			return array();
		}
		list( $name, $field ) = $kinds[ $kind ];

		$parts = array();
		foreach ( explode( ',', $entries ) as $entry ) {
			$entry = trim( $entry );
			// The lists skipped an empty entry and "0".
			if ( '' === $entry || '0' === $entry ) {
				continue;
			}
			if ( 'ip.src' !== $field ) {
				$parts[] = $field . ' contains "' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $entry ) . '"';
			} elseif ( IpUtil::is_valid( $entry ) ) {
				$parts[] = '"' . $entry . '"';
			}
		}

		$chunks  = array();
		$current = array();
		foreach ( array_unique( $parts ) as $part ) {
			if ( strlen( self::legacy_expression( $field, array_merge( $current, array( $part ) ) ) ) <= self::MAX_EXPRESSION_LENGTH ) {
				$current[] = $part;
				continue;
			}
			if ( ! empty( $current ) ) {
				$chunks[] = $current;
			}
			$current = strlen( self::legacy_expression( $field, array( $part ) ) ) <= self::MAX_EXPRESSION_LENGTH ? array( $part ) : array();
		}
		if ( ! empty( $current ) ) {
			$chunks[] = $current;
		}

		$rules = array();
		foreach ( $chunks as $i => $chunk ) {
			$rules[] = array(
				'name'       => count( $chunks ) > 1 ? sprintf( '%s (%d)', $name, $i + 1 ) : $name,
				'expression' => self::legacy_expression( $field, $chunk ),
			);
		}

		return $rules;
	}

	/**
	 * One rule's expression over `$parts`.
	 *
	 * @param string[] $parts
	 */
	private static function legacy_expression( string $field, array $parts ): string {
		return 'ip.src' === $field ? 'ip.src in {' . implode( ' ', $parts ) . '}' : implode( ' or ', $parts );
	}

	public function purge_hits(): void {
		$this->repository->delete_hits_before( gmdate( 'Y-m-d H:00:00', time() - self::HITS_KEPT_HOURS * HOUR_IN_SECONDS ) );
	}

	private function validate( string $name, string $expression ): ?\WP_Error {
		if ( '' === trim( $name ) ) {
			return ApiError::validation( 'ignore_rule_name', __( 'Enter a rule name', 'durabl' ) );
		}
		if ( strlen( $expression ) > self::MAX_EXPRESSION_LENGTH || null === ( new LogRuleCompiler() )->compile( $expression ) ) {
			return ApiError::validation( 'invalid_expression', __( 'The rule expression is not valid', 'durabl' ) );
		}

		return null;
	}

	private static function not_found(): \WP_Error {
		return ApiError::not_found( 'ignore_rule_not_found', __( 'The selected Live Traffic exclusion rule could not be found', 'durabl' ) );
	}
}
