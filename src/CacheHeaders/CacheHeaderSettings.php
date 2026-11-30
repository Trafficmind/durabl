<?php

namespace Durabl\Plugin\CacheHeaders;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Caching → Configuration → Page caching: the switch, the one page lifetime for the
 * whole site and the two stale windows, stored together in one network option.
 *
 * One answer for the installation: the Caching page is served in the network admin
 * only, and every blog sends the same headers. The header is sent only with the
 * `caching` add-on and a linked zone ({@see CacheHeaders::register_hooks()}).
 */
final class CacheHeaderSettings {

	/**
	 * Read on every front-end request by {@see CacheHeaders::register_hooks()}:
	 * autoloaded on single-site, primed on multisite.
	 */
	public const OPTION = DURABL_PREFIX . 'cache_headers';

	public const FIELD_ENABLED                = 'enabled';
	public const FIELD_TTL                    = 'ttl';
	public const FIELD_STALE_IF_ERROR         = 'stale_if_error';
	public const FIELD_STALE_WHILE_REVALIDATE = 'stale_while_revalidate';

	/** The switches: every field but the lifetime. */
	public const SWITCHES = array(
		self::FIELD_ENABLED,
		self::FIELD_STALE_IF_ERROR,
		self::FIELD_STALE_WHILE_REVALIDATE,
	);

	/** One day: the page lifetime a new installation starts with. */
	public const DEFAULT_TTL = 86400;

	/**
	 * Fourteen days: the edge stores nothing longer (`MaxEdgeTTL` in go-web-server). The
	 * limit of the lifetime.
	 */
	public const TTL_MAX_SECONDS = 1209600;

	/** How long a stored page may still be served while the site answers with an error. */
	public const STALE_IF_ERROR_SECONDS = 86400;

	/**
	 * How long a stored feed or permanent redirect may be served while a fresh copy is
	 * fetched. HTML pages never carry the directive. Browsers may therefore reuse one of
	 * these public responses during this window, but cannot show a stale anonymous page
	 * after a sign-in or comment.
	 */
	public const STALE_WHILE_REVALIDATE_SECONDS = 300;

	/** Fixed pagination factors (seconds added per page past the first). Not editable. */
	public const PAGINATION_FACTORS = array(
		'index'      => 5,
		'categories' => 8,
		'tags'       => 10,
		'authors'    => 10,
	);

	/** The page types whose lifetime grows with the age of their content. Not editable. */
	public const OLD_AGE_TYPES = array( 'posts' );

	public const ERROR_UNKNOWN_FIELD = 'unknown_field';
	public const ERROR_INTEGER       = 'integer';
	public const ERROR_BOOLEAN       = 'boolean';
	public const ERROR_RANGE         = 'range';

	/**
	 * The last {@see self::get()} answer and the stored row it was built from. Reused
	 * only while the row is unchanged, so a write by any path is read afresh.
	 *
	 * @var array{stored: mixed, settings: array{enabled: bool, ttl: int, stale_if_error: bool, stale_while_revalidate: bool}}|null
	 */
	private static $memo = null;

	/**
	 * The settings as a new installation starts with them: switched off, a one-day
	 * lifetime and both stale windows on. Only feeds and permanent redirects use
	 * `stale-while-revalidate` ({@see self::STALE_WHILE_REVALIDATE_SECONDS}).
	 *
	 * @return array{enabled: bool, ttl: int, stale_if_error: bool, stale_while_revalidate: bool}
	 */
	public static function defaults(): array {
		return array(
			self::FIELD_ENABLED                => false,
			self::FIELD_TTL                    => self::DEFAULT_TTL,
			self::FIELD_STALE_IF_ERROR         => true,
			self::FIELD_STALE_WHILE_REVALIDATE => true,
		);
	}

	/**
	 * The stored settings, normalised. Never fails — a missing or malformed value
	 * reads as its default.
	 *
	 * @return array{enabled: bool, ttl: int, stale_if_error: bool, stale_while_revalidate: bool}
	 */
	public static function get(): array {
		$stored = NetworkOptions::get( self::OPTION, null );

		if ( null !== self::$memo && self::$memo['stored'] === $stored ) {
			return self::$memo['settings'];
		}

		$settings   = self::normalize( $stored );
		self::$memo = array(
			'stored'   => $stored,
			'settings' => $settings,
		);

		return $settings;
	}

	/** Whether the Cache-Control emission and redirect hooks register. */
	public static function enabled(): bool {
		return self::get()[ self::FIELD_ENABLED ];
	}

	/**
	 * Store the settings as given, after normalising them.
	 *
	 * @param array<mixed> $settings
	 */
	public static function put( array $settings ): bool {
		self::$memo = null;

		return NetworkOptions::put( self::OPTION, self::normalize( $settings ), true );
	}

	/**
	 * Seed the row autoloaded, so single-site does not pay a SELECT per request for an
	 * option that was never saved. Never overwrites a stored value.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, self::defaults(), true );
	}

	/**
	 * Any stored shape as complete, valid settings.
	 *
	 * @param mixed $stored
	 * @return array{enabled: bool, ttl: int, stale_if_error: bool, stale_while_revalidate: bool}
	 */
	public static function normalize( $stored ): array {
		$settings = self::defaults();

		if ( ! is_array( $stored ) ) {
			return $settings;
		}

		foreach ( array_keys( $settings ) as $field ) {
			if ( array_key_exists( $field, $stored ) && null === self::value_error( $field, $stored[ $field ] ) ) {
				$settings[ $field ] = $stored[ $field ];
			}
		}

		return $settings;
	}

	/**
	 * Why a partial update cannot be stored, keyed by field. Empty when it can.
	 *
	 * @param array<mixed> $changes
	 * @return array<string, string>
	 */
	public static function errors( array $changes ): array {
		$errors = array();

		foreach ( $changes as $field => $value ) {
			$field = (string) $field;

			if ( ! array_key_exists( $field, self::defaults() ) ) {
				$errors[ $field ] = self::ERROR_UNKNOWN_FIELD;
				continue;
			}

			$error = self::value_error( $field, $value );
			if ( null !== $error ) {
				$errors[ $field ] = $error;
			}
		}

		return $errors;
	}

	/**
	 * Why a value cannot be stored in a field, or null when it can. Strict: only a
	 * real integer is a lifetime — a numeric string is how a header injection would
	 * arrive, so it is refused rather than cast.
	 *
	 * @param mixed $value
	 */
	private static function value_error( string $field, $value ): ?string {
		if ( in_array( $field, self::SWITCHES, true ) ) {
			return is_bool( $value ) ? null : self::ERROR_BOOLEAN;
		}

		if ( ! is_int( $value ) ) {
			return self::ERROR_INTEGER;
		}

		return $value < 1 || $value > self::TTL_MAX_SECONDS ? self::ERROR_RANGE : null;
	}
}
