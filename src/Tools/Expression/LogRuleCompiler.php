<?php

namespace Durabl\Plugin\Tools\Expression;

use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The expression grammar of Live Traffic's ignore rules: the WAF's, over the fields a
 * log row is decided on, with what the WAF grammar leaves out because the edge has to
 * run it too — CIDR ranges in an IP set, the account's roles, standalone flags
 * (`wp.user.signed_in`, `http.request.loopback`) — and text compared ignoring case.
 * `regex`/`matches` are not offered: the rules are built from a form that has no use
 * for them.
 *
 * The context is built by {@see \Durabl\Plugin\RequestLog\IgnoreRules::context()}.
 */
class LogRuleCompiler extends ExpressionCompiler {

	private const FIELDS = array(
		'ip.src'                 => 'ip',
		'ip.geoip.country'       => 'country',
		'http.user_agent'        => 'user_agent',
		'http.referer'           => 'referer',
		'http.request.uri.path'  => 'uri_path',
		'http.request.uri.query' => 'uri_query_string',
		'http.host'              => 'host',
		'http.request.method'    => 'method',
		'wp.user.name'           => 'username',
		'wp.user.role'           => 'roles',
	);

	private const FLAGS = array(
		'wp.user.signed_in'     => 'signed_in',
		'http.request.loopback' => 'loopback',
	);

	public function __construct() {
		parent::__construct( self::FIELDS );
	}

	protected function flag( string $field ): ?callable {
		if ( ! isset( self::FLAGS[ $field ] ) ) {
			return null;
		}

		$key = self::FLAGS[ $field ];
		return static function ( array $ctx ) use ( $key ): bool {
			return ! empty( $ctx[ $key ] );
		};
	}

	protected function compile_leaf( string $field, string $op, $value ): ?callable {
		if ( 'regex' === $op || 'matches' === $op ) {
			return null;
		}
		if ( 'ip.src' === $field ) {
			return self::ip_leaf( $op, $value );
		}
		if ( 'wp.user.role' === $field ) {
			return self::role_leaf( $op, $value );
		}

		return parent::compile_leaf( $field, $op, self::lower( $value ) );
	}

	protected function field_extractor( string $field ): ?callable {
		$extractor = parent::field_extractor( $field );
		if ( null === $extractor ) {
			return null;
		}

		return static function ( array $ctx ) use ( $extractor ): string {
			return strtolower( $extractor( $ctx ) );
		};
	}

	/**
	 * `eq`/`ne` take one address, `in`/`not in` addresses and CIDR ranges. Any spelling
	 * of an address matches.
	 *
	 * @param mixed $value
	 * @return (callable(array<string, mixed>): bool)|null
	 */
	private static function ip_leaf( string $op, $value ): ?callable {
		if ( 'eq' === $op || 'ne' === $op ) {
			if ( ! is_string( $value ) || ! IpUtil::is_valid( $value ) ) {
				return null;
			}
			$ranges = array( $value );
		} elseif ( 'in' === $op || 'not in' === $op ) {
			if ( ! is_array( $value ) || empty( $value ) ) {
				return null;
			}
			$ranges = array_map( 'strval', $value );
			foreach ( $ranges as $range ) {
				if ( ! IpUtil::is_valid_range( $range ) ) {
					return null;
				}
			}
		} else {
			return null;
		}

		$negate = 'ne' === $op || 'not in' === $op;
		return static function ( array $ctx ) use ( $ranges, $negate ): bool {
			$ip     = (string) ( $ctx['ip'] ?? '' );
			$inside = '' !== $ip && IpUtil::in_ranges( $ip, $ranges );
			return $negate ? ! $inside : $inside;
		};
	}

	/**
	 * An account holds several roles; `in` matches when any of them is listed.
	 *
	 * @param mixed $value
	 * @return (callable(array<string, mixed>): bool)|null
	 */
	private static function role_leaf( string $op, $value ): ?callable {
		if ( ( 'in' !== $op && 'not in' !== $op ) || ! is_array( $value ) || empty( $value ) ) {
			return null;
		}

		$set    = array_flip( array_map( 'strtolower', array_map( 'strval', $value ) ) );
		$negate = 'not in' === $op;
		return static function ( array $ctx ) use ( $set, $negate ): bool {
			foreach ( (array) ( $ctx['roles'] ?? array() ) as $role ) {
				if ( isset( $set[ strtolower( (string) $role ) ] ) ) {
					return ! $negate;
				}
			}
			return $negate;
		};
	}

	/**
	 * A literal or a set of literals in lower case.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function lower( $value ) {
		if ( is_array( $value ) ) {
			return array_map(
				static function ( $v ): string {
					return strtolower( (string) $v );
				},
				$value
			);
		}

		return is_string( $value ) ? strtolower( $value ) : $value;
	}
}
