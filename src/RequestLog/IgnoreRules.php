<?php

namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Repository\IgnoreRulesRepository;
use Durabl\Plugin\Tools\Expression\LogRuleCompiler;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Live Traffic's ignore rules on the request path.
 *
 * The enabled rules are read from a network option the service rewrites on every change
 * ({@see \Durabl\Plugin\Service\IgnoreRulesService::publish()}), never from their table:
 * the option rides the request path's bulk prime, so a request costs no query until a
 * rule matches.
 */
class IgnoreRules {

	/** The enabled rules in evaluation order, as `[{id, expression}]`. */
	public const OPTION = DURABL_PREFIX . 'live_traffic_ignore_rules';

	/**
	 * The enabled rules, in evaluation order.
	 *
	 * @return array<int, array{id: int, expression: string}>
	 */
	public static function enabled(): array {
		$rules = NetworkOptions::get( self::OPTION, array() );
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * The id of the first rule matching `$context`, or null. A rule its matcher cannot
	 * decide does not match: the request is logged.
	 *
	 * The path is the request's as sent, percent-encoded, which is also how Live Traffic
	 * lists it; a rule matches the decoded path too, so a path typed as it reads
	 * (`/a"b`) excludes the request that sent `/a%22b`.
	 *
	 * @param array<int, array{id: int, expression: string}> $rules
	 * @param array<string, mixed>                           $context
	 */
	public static function first_match( array $rules, array $context ): ?int {
		$path    = (string) ( $context['uri_path'] ?? '' );
		$decoded = false !== strpos( $path, '%' ) ? array_merge( $context, array( 'uri_path' => rawurldecode( $path ) ) ) : null;

		$compiler = new LogRuleCompiler();
		foreach ( $rules as $rule ) {
			$matcher = $compiler->compile( (string) ( $rule['expression'] ?? '' ) );
			if ( null !== $matcher && ( true === $matcher( $context ) || ( null !== $decoded && true === $matcher( $decoded ) ) ) ) {
				return (int) $rule['id'];
			}
		}

		return null;
	}

	/**
	 * What a rule reads, for {@see LogRuleCompiler}.
	 *
	 * @return array<string, mixed>
	 */
	public static function context( Request $request, \WP_User $user, bool $loopback ): array {
		$roles = $user->ID > 0 ? (array) $user->roles : array();
		// A super administrator browsing a blog may hold no role there.
		if ( $user->ID > 0 && is_super_admin( $user->ID ) ) {
			$roles[] = 'administrator';
		}

		return array(
			'ip'               => IpUtil::normalize( $request->get_ip() ),
			'country'          => $request->get_country(),
			'user_agent'       => $request->get_user_agent(),
			'referer'          => $request->get_referer(),
			'uri_path'         => $request->get_path(),
			'uri_query_string' => $request->get_uri_query_string(),
			'host'             => $request->get_host(),
			'method'           => $request->get_method(),
			'username'         => $user->ID > 0 ? $user->user_login : '',
			'roles'            => $roles,
			'signed_in'        => $user->ID > 0,
			'loopback'         => $loopback,
		);
	}

	public static function count_hit( int $rule_id ): void {
		try {
			( new IgnoreRulesRepository() )->add_hit( $rule_id, gmdate( 'Y-m-d H:00:00' ) );
		} catch ( \Throwable $e ) {
			// A lost counter must never break the response.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: ignore rule hit not counted: ' . $e->getMessage() );
		}
	}
}
