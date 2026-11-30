<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The policies on Settings → Security headers, stored together in one network option
 * keyed by policy, in the order of the cards: `essential`, `hsts`, `permissions`, `csp`,
 * `cross_origin` and `cors`. CSP learning mode keeps its state beside them, under
 * {@see self::LEARNING}.
 *
 * One answer for the installation: the Settings page is served in the network admin
 * only, and every blog sends the same headers.
 */
final class SecurityHeaderSettings {

	public const POLICY_ESSENTIAL    = 'essential';
	public const POLICY_HSTS         = 'hsts';
	public const POLICY_PERMISSIONS  = 'permissions';
	public const POLICY_CSP          = 'csp';
	public const POLICY_CROSS_ORIGIN = 'cross_origin';
	public const POLICY_CORS         = 'cors';

	/** Each policy and the class holding its rows and rules, in the order of the cards. */
	public const MODELS = array(
		self::POLICY_ESSENTIAL    => EssentialHeadersPolicy::class,
		self::POLICY_HSTS         => HstsPolicy::class,
		self::POLICY_PERMISSIONS  => PermissionsPolicy::class,
		self::POLICY_CSP          => ContentSecurityPolicy::class,
		self::POLICY_CROSS_ORIGIN => CrossOriginPolicy::class,
		self::POLICY_CORS         => CorsPolicy::class,
	);

	public const POLICIES = array(
		self::POLICY_ESSENTIAL,
		self::POLICY_HSTS,
		self::POLICY_PERMISSIONS,
		self::POLICY_CSP,
		self::POLICY_CROSS_ORIGIN,
		self::POLICY_CORS,
	);

	/**
	 * The key the earlier single standard headers policy was stored under. Never read,
	 * and dropped by the next write.
	 */
	private const LEGACY_STANDARD = 'standard';

	/** The key CSP learning mode's state is stored under ({@see CspLearning}). */
	public const LEARNING = 'csp_learning';

	/**
	 * Read on every request by {@see CorsHeaders::register_hooks()},
	 * {@see CspHeaders::register_hooks()} and {@see StandardHeaders::register_hooks()}:
	 * autoloaded on single-site, primed on multisite.
	 * A request reads it several times, so {@see self::all()} normalises it once.
	 */
	public const OPTION = DURABL_PREFIX . 'security_headers';

	/**
	 * The last {@see self::all()} answer and the stored row it was built from. Reused
	 * only while the row is unchanged, so a write by any path, a blog switch or a test
	 * that changes the option is read afresh.
	 *
	 * @var array{stored: array<mixed>, all: array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>}|null
	 */
	private static $memo = null;

	/**
	 * Every policy as stored, in the order of the cards. A policy the row does not hold
	 * as an array (seeded before the policy existed) reads as its defaults, ticks
	 * included ({@see HeaderPolicy::normalize()}); any other key of the row is not read.
	 *
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>
	 */
	public static function all(): array {
		$stored = self::stored();

		if ( null !== self::$memo && self::$memo['stored'] === $stored ) {
			return self::$memo['all'];
		}

		$all = array();
		foreach ( self::MODELS as $name => $model ) {
			$all[ $name ] = $model::normalize( $stored[ $name ] ?? null );
		}

		self::$memo = array(
			'stored' => $stored,
			'all'    => $all,
		);

		return $all;
	}

	/**
	 * Whether a policy is switched on, read off the stored row without normalising it:
	 * the same answer as `all()[ $name ]['enabled']`, for the request-path check that
	 * decides whether any hook registers.
	 */
	public static function enabled( string $name ): bool {
		$stored = self::stored();

		return isset( $stored[ $name ] ) && is_array( $stored[ $name ] )
			&& HeaderPolicy::boolean( $stored[ $name ]['enabled'] ?? false );
	}

	/**
	 * Every policy as a new installation starts with it.
	 *
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>
	 */
	public static function defaults(): array {
		$defaults = array();
		foreach ( self::MODELS as $name => $model ) {
			$defaults[ $name ] = $model::defaults();
		}

		return $defaults;
	}

	/**
	 * The stored essential security headers policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function essential(): array {
		return self::all()[ self::POLICY_ESSENTIAL ];
	}

	/**
	 * The stored HSTS (HTTP Strict Transport Security) policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function hsts(): array {
		return self::all()[ self::POLICY_HSTS ];
	}

	/**
	 * The stored Permissions Policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function permissions(): array {
		return self::all()[ self::POLICY_PERMISSIONS ];
	}

	/**
	 * The stored cross-origin policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function cross_origin(): array {
		return self::all()[ self::POLICY_CROSS_ORIGIN ];
	}

	/**
	 * The stored CORS policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function cors(): array {
		return self::all()[ self::POLICY_CORS ];
	}

	/**
	 * The stored Content Security Policy.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function csp(): array {
		return self::all()[ self::POLICY_CSP ];
	}

	/**
	 * CSP learning mode's stored state, or null when no session is kept
	 * ({@see CspLearning::normalize()}).
	 *
	 * @return array{started_at: int, ends_at: int, collector: string}|null
	 */
	public static function learning(): ?array {
		return CspLearning::normalize( self::stored()[ self::LEARNING ] ?? null );
	}

	/**
	 * Replace one policy, leaving the others as they are. A read-modify-write of the
	 * whole option over the row as stored now: every policy is written as it reads, and
	 * any other key the row holds (the learning state) is kept as stored, except the
	 * retired `standard` policy, which is dropped.
	 * {@see \Durabl\Plugin\Service\SecurityHeadersService::update()} serialises it and
	 * flushes this request's cached copy of the row first.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 */
	public static function put( string $name, array $policy ): bool {
		if ( ! in_array( $name, self::POLICIES, true ) ) {
			return false;
		}

		$settings          = self::all();
		$settings[ $name ] = $policy;

		return self::write( self::with_kept_keys( $settings ) );
	}

	/**
	 * Store CSP learning mode's state, or remove it with null, leaving every policy as it
	 * reads. The same read-modify-write as {@see self::put()};
	 * {@see \Durabl\Plugin\Service\SecurityHeadersService::change_learning()} serialises it.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string}|null $learning
	 */
	public static function put_learning( ?array $learning ): bool {
		$settings = self::with_kept_keys( self::all() );
		unset( $settings[ self::LEARNING ] );
		if ( null !== $learning ) {
			$settings[ self::LEARNING ] = $learning;
		}

		return self::write( $settings );
	}

	/**
	 * `$settings` plus every other key of the stored row as stored, except the retired
	 * `standard` policy.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	private static function with_kept_keys( array $settings ): array {
		foreach ( self::stored() as $key => $value ) {
			if ( ! isset( $settings[ $key ] ) && self::LEGACY_STANDARD !== $key ) {
				$settings[ $key ] = $value;
			}
		}

		return $settings;
	}

	/**
	 * Store the whole row and drop the normalised copy of the previous one.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function write( array $settings ): bool {
		self::$memo = null;

		return NetworkOptions::put( self::OPTION, $settings, true );
	}

	/**
	 * The stored row, anything but an array read as empty.
	 *
	 * @return array<mixed>
	 */
	private static function stored(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Seed the row autoloaded, so single-site does not pay a SELECT per request for an
	 * option that was never saved. Never overwrites a stored value.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, self::defaults(), true );
	}
}
