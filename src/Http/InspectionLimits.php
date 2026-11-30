<?php
namespace Durabl\Plugin\Http;

defined( 'ABSPATH' ) || exit;

/**
 * How much of a request the WAF inspects: the raw body of a parameter-bearing request,
 * the number of arguments and their combined size.
 *
 * The body limit has two tiers. The default tier (`body_bytes`) applies to everyone; the
 * trusted tier (`body_bytes_trusted`) applies to a signed-in user who holds the capability
 * of a known editor route, whose legitimate payloads (block-editor posts, templates) can be
 * larger. The trusted tier is never below the default one, and there is no way to turn
 * either off.
 *
 * The time limit bounds the rule evaluation itself: PCRE backtracks where the edge's RE2 does
 * not, and some CRS patterns take time quadratic in a crafted value, with no PCRE limit
 * stopping a JIT match. A request whose evaluation runs past it is uninspectable too.
 *
 * A request over any of them is not inspected in part: the OWASP engine refuses it in
 * block mode ({@see \Durabl\Plugin\Waf\OWASP\OWASPFirewall}). The values can be raised or
 * lowered through the `durabl_owasp_inspection_limits` filter — read when the request model
 * is built, at `plugins_loaded`, so only a must-use plugin can add it — and are clamped to
 * a fixed range: no value turns the limits off.
 */
final class InspectionLimits {

	const FILTER = 'durabl_owasp_inspection_limits';

	const BODY_BYTES         = 1048576;
	const BODY_BYTES_TRUSTED = 4194304;
	const ARGS               = 10000;
	const TIME_MS            = 3000;

	const MIN_BODY_BYTES = 65536;
	const MAX_BODY_BYTES = 16777216;
	const MIN_ARGS       = 1000;
	const MAX_ARGS       = 100000;
	const MIN_TIME_MS    = 500;
	const MAX_TIME_MS    = 10000;

	/** @var array{body_bytes:int, body_bytes_trusted:int, args:int, args_bytes:int, time_ms:int}|null */
	private static $limits;

	/**
	 * The clamped limits, resolved once per request.
	 *
	 * @return array{body_bytes:int, body_bytes_trusted:int, args:int, args_bytes:int, time_ms:int}
	 */
	public static function get(): array {
		if ( null !== self::$limits ) {
			return self::$limits;
		}

		$limits = array(
			'body_bytes'         => self::BODY_BYTES,
			'body_bytes_trusted' => self::BODY_BYTES_TRUSTED,
			'args'               => self::ARGS,
			'args_bytes'         => self::BODY_BYTES,
			'time_ms'            => self::TIME_MS,
		);

		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
			$filtered = apply_filters( self::FILTER, $limits );
			if ( is_array( $filtered ) ) {
				$limits = array_merge( $limits, array_intersect_key( $filtered, $limits ) );
			}
		}

		$body_bytes = self::clamp( $limits['body_bytes'], self::MIN_BODY_BYTES, self::MAX_BODY_BYTES, self::BODY_BYTES );

		self::$limits = array(
			'body_bytes'         => $body_bytes,
			// Never below the default tier: the trusted tier only ever widens the limit.
			'body_bytes_trusted' => self::clamp( $limits['body_bytes_trusted'], $body_bytes, self::MAX_BODY_BYTES, max( $body_bytes, self::BODY_BYTES_TRUSTED ) ),
			'args'               => self::clamp( $limits['args'], self::MIN_ARGS, self::MAX_ARGS, self::ARGS ),
			'args_bytes'         => self::clamp( $limits['args_bytes'], self::MIN_BODY_BYTES, self::MAX_BODY_BYTES, self::BODY_BYTES ),
			'time_ms'            => self::clamp( $limits['time_ms'], self::MIN_TIME_MS, self::MAX_TIME_MS, self::TIME_MS ),
		);

		return self::$limits;
	}

	/**
	 * The body and argument-size limits of a tier. The trusted tier (a signed-in user holding
	 * the capability of an editor route) may send a larger body; its argument limit is raised
	 * with it, so a body inside the tier is never refused for its argument size alone.
	 *
	 * @return array{body_bytes:int, args_bytes:int}
	 */
	public static function for_tier( bool $trusted ): array {
		$limits = self::get();

		if ( ! $trusted ) {
			return array(
				'body_bytes' => $limits['body_bytes'],
				'args_bytes' => $limits['args_bytes'],
			);
		}

		return array(
			'body_bytes' => $limits['body_bytes_trusted'],
			'args_bytes' => max( $limits['args_bytes'], $limits['body_bytes_trusted'] ),
		);
	}

	/**
	 * Forget the resolved limits (tests).
	 */
	public static function reset(): void {
		self::$limits = null;
	}

	/**
	 * An integer within `[min, max]`; anything that is not an integer reads as the default.
	 *
	 * @param mixed $value
	 */
	private static function clamp( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $fallback;
		}

		return max( $min, min( $max, (int) $value ) );
	}
}
