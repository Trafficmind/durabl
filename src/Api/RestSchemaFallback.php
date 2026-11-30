<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Compat\RestSchema;
use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * Runs WordPress 6.8's REST schema validation on the plugin's routes where core's
 * is older than 5.6.
 *
 * Before 5.6 core's `rest_validate_value_from_schema()` ignores most of what the
 * routes declare (`maxLength`, `minItems`/`maxItems`, `pattern`, the `uuid`
 * format, multiple types, a validated `object`), so the input reaches the
 * controller unchecked. Rather than touching every `'args'` block, this swaps the
 * one thing that decides which validator runs: the argument's schema callbacks.
 * Core runs `rest_parse_request_arg()` for every argument that declares a `type`
 * and no `sanitize_callback` (`WP_REST_Request::sanitize_params()`, the same rule
 * from 4.7 to 6.8); here that default — and any route naming one of core's three
 * schema callbacks itself — becomes its port in {@see RestSchema}.
 *
 * That is exactly the set of arguments core 6.8 validates, no more: an argument
 * with its own `sanitize_callback` and no `validate_callback` is not checked
 * against its schema on a current WordPress either, so it is left alone here
 * rather than made stricter on old releases than on new ones.
 *
 * On 5.6 and later nothing is registered and core's validator runs unchanged, so
 * there are never two validators that could disagree. The one difference left
 * below 5.6 is the shape of the 400 around the error: core before 5.6 reports
 * `rest_invalid_param` with each parameter's message but without the per-parameter
 * `details` (the inner error code) that 5.6+ adds.
 */
final class RestSchemaFallback {

	/** Core's schema callbacks, each mapped to its port in RestSchema. */
	private const PORTS = array(
		'rest_validate_request_arg' => 'validate_request_arg',
		'rest_sanitize_request_arg' => 'sanitize_request_arg',
		'rest_parse_request_arg'    => 'parse_request_arg',
	);

	/**
	 * The routes the plugin registered, as route patterns (`/durabl/v1/...`).
	 *
	 * @var array<string, true>
	 */
	private static $routes = array();

	/**
	 * Runs `$register_routes` and, below WordPress 5.6, points the schema callbacks
	 * of every route it registered at RestSchema.
	 *
	 * The routes are told apart by what the call added to the server rather than by
	 * namespace, since the plugin registers under several (`durabl/v1`,
	 * `altcha/v1`, `detect-proxy/v1`, the OAuth and webhook ones) and a route of
	 * another plugin must never be touched.
	 *
	 * @param callable(): void $register_routes Registers the plugin's routes.
	 */
	public static function register( callable $register_routes ): void {
		if ( WpVersion::at_least( '5.6' ) ) {
			$register_routes();
			return;
		}

		$server = rest_get_server();
		$before = $server->get_routes();

		$register_routes();

		foreach ( array_keys( array_diff_key( $server->get_routes(), $before ) ) as $route ) {
			self::$routes[ $route ] = true;
		}

		add_filter( 'rest_endpoints', array( self::class, 'filter_endpoints' ) );
	}

	/**
	 * The `rest_endpoints` filter: applied by the server before it matches a
	 * request, so the handler a request is dispatched with carries the swapped
	 * callbacks.
	 *
	 * @param mixed $endpoints Route pattern => handlers.
	 * @return mixed
	 */
	public static function filter_endpoints( $endpoints ) {
		if ( ! is_array( $endpoints ) ) {
			return $endpoints;
		}

		return self::adopt( $endpoints, array_keys( self::$routes ) );
	}

	/**
	 * Swaps the schema callbacks of every argument of `$routes` in `$endpoints`.
	 *
	 * @param array<string, mixed> $endpoints Route pattern => handlers, as the server holds them.
	 * @param string[]             $routes    The plugin's route patterns.
	 * @return array<string, mixed>
	 */
	public static function adopt( array $endpoints, array $routes ): array {
		foreach ( $routes as $route ) {
			if ( ! isset( $endpoints[ $route ] ) || ! is_array( $endpoints[ $route ] ) ) {
				continue;
			}

			foreach ( $endpoints[ $route ] as $key => $handler ) {
				// A non-numeric key is a route option (`schema`), not a handler.
				if ( ! is_int( $key ) || ! is_array( $handler ) || empty( $handler['args'] ) || ! is_array( $handler['args'] ) ) {
					continue;
				}

				foreach ( $handler['args'] as $name => $arg ) {
					if ( is_array( $arg ) ) {
						$endpoints[ $route ][ $key ]['args'][ $name ] = self::adopt_arg( $arg );
					}
				}
			}
		}

		return $endpoints;
	}

	/**
	 * Validates one request argument against its schema with the validator the plugin's
	 * routes run on this release: core's from 5.6, its port in {@see RestSchema} below.
	 *
	 * For a `validate_callback` of the plugin's own that checks one constraint itself
	 * and leaves the rest of the schema to the validator. The swap in
	 * {@see self::adopt_arg()} reaches only core's callbacks named as strings, so a
	 * callback of the plugin's own delegates here instead of to core's directly.
	 *
	 * @param mixed            $value   The argument's value.
	 * @param \WP_REST_Request $request The request being validated.
	 * @param string           $param   The argument's name.
	 * @return true|\WP_Error
	 */
	public static function validate_request_arg( $value, $request, string $param ) {
		if ( WpVersion::at_least( '5.6' ) ) {
			return rest_validate_request_arg( $value, $request, $param );
		}

		return RestSchema::validate_request_arg( $value, $request, $param );
	}

	/** Forgets the recorded routes; for tests, which register on a fresh server each time. */
	public static function reset(): void {
		self::$routes = array();
	}

	/**
	 * Points one argument's core schema callbacks, stated or defaulted, at their ports.
	 *
	 * @param array<string, mixed> $arg One argument's registration.
	 * @return array<string, mixed>
	 */
	private static function adopt_arg( array $arg ): array {
		// Core's default, spelled out so it can be swapped (WP_REST_Request::sanitize_params()).
		if ( ! array_key_exists( 'sanitize_callback', $arg ) && ! empty( $arg['type'] ) ) {
			$arg['sanitize_callback'] = 'rest_parse_request_arg';
		}

		foreach ( array( 'sanitize_callback', 'validate_callback' ) as $callback ) {
			if ( isset( $arg[ $callback ] ) && is_string( $arg[ $callback ] ) && array_key_exists( $arg[ $callback ], self::PORTS ) ) {
				$arg[ $callback ] = array( RestSchema::class, self::PORTS[ $arg[ $callback ] ] );
			}
		}

		return $arg;
	}
}
