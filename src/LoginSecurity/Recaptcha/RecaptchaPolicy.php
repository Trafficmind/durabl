<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The installation's reCAPTCHA v3 settings: the switch, the key pair, the score
 * threshold and test mode.
 *
 * **Network-scoped**, like `passkeys_enabled` and the login-limit options: one
 * `wp_users`, one login form policy, configured on a tab only the network administrator
 * is served. Statics, so the request path reads them without building a service graph.
 *
 * Only the switch and the site key are read when a protected form renders
 * ({@see self::renders()}), so only those two are autoloaded on single-site and primed on
 * a network. The secret is read when a submission is verified ({@see self::is_active()}),
 * and leaves the server only towards Google's `siteverify`.
 */
final class RecaptchaPolicy {

	public const OPTION_ENABLED    = DURABL_PREFIX . 'recaptcha_enabled';
	public const OPTION_SITE_KEY   = DURABL_PREFIX . 'recaptcha_site_key';
	public const OPTION_SECRET_KEY = DURABL_PREFIX . 'recaptcha_secret_key';
	public const OPTION_THRESHOLD  = DURABL_PREFIX . 'recaptcha_threshold';
	public const OPTION_TEST_MODE  = DURABL_PREFIX . 'recaptcha_test_mode';

	public const DEFAULT_THRESHOLD = 0.5;
	public const DEFAULT_ENABLED   = false;
	public const DEFAULT_TEST_MODE = false;
	public const MIN_THRESHOLD     = 0.1;
	public const MAX_THRESHOLD     = 1.0;

	/** Google's site and secret keys: 40 characters of the URL-safe base64 alphabet. */
	public const KEY_PATTERN = '^[A-Za-z0-9_-]{40}$';

	public static function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	public static function site_key(): string {
		return trim( (string) NetworkOptions::get( self::OPTION_SITE_KEY, '' ) );
	}

	public static function secret_key(): string {
		return trim( (string) NetworkOptions::get( self::OPTION_SECRET_KEY, '' ) );
	}

	public static function secret_key_set(): bool {
		return '' !== self::secret_key();
	}

	/**
	 * The stored threshold on the 0.1 grid, never below {@see self::MIN_THRESHOLD}: a
	 * threshold of 0 would pass every score, which is the switch being off by another name.
	 */
	public static function threshold(): float {
		$stored = NetworkOptions::get( self::OPTION_THRESHOLD, self::DEFAULT_THRESHOLD );

		return self::clamp_threshold( is_numeric( $stored ) ? (float) $stored : self::DEFAULT_THRESHOLD );
	}

	public static function test_mode(): bool {
		return (bool) NetworkOptions::get( self::OPTION_TEST_MODE, self::DEFAULT_TEST_MODE );
	}

	/**
	 * Whether submissions are checked at all: switched on **and** both keys stored.
	 *
	 * The switch is read first, so an installation with the feature off reads nothing else.
	 */
	public static function is_active(): bool {
		return self::is_enabled() && '' !== self::site_key() && self::secret_key_set();
	}

	/**
	 * Whether a protected form gets the field and the scripts: switched on with a site key.
	 * The secret is not read, so a render costs no query beyond the primed pair; the
	 * settings route never stores the switch on without both keys.
	 */
	public static function renders(): bool {
		return self::is_enabled() && '' !== self::site_key();
	}

	/**
	 * The thresholds the settings screen offers, 0.1 to 1.0.
	 *
	 * @return float[]
	 */
	public static function thresholds(): array {
		$values = array();
		for ( $tenths = 1; $tenths <= 10; $tenths++ ) {
			$values[] = round( $tenths / 10, 1 );
		}

		return $values;
	}

	public static function is_key( string $value ): bool {
		return 1 === preg_match( '/' . self::KEY_PATTERN . '/D', $value );
	}

	/**
	 * Seed the two keys a protected form reads on render, autoloaded: until the screen is
	 * first saved the rows do not exist, and a missing row is in neither `alloptions` nor
	 * the network prime. Claim-shaped, so a saved value is never overwritten.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_ENABLED, (int) self::DEFAULT_ENABLED, true );
		NetworkOptions::claim( self::OPTION_SITE_KEY, '', true );
	}

	/**
	 * Store the settings. `secret_key` is written only when a new one is given.
	 *
	 * @param array{enabled: bool, site_key: string, secret_key?: string|null, threshold: float, test_mode: bool} $settings Validated by the caller.
	 */
	public static function save_settings( array $settings ): void {
		$before          = array(
			'enabled'   => self::is_enabled(),
			'threshold' => self::threshold(),
			'test_mode' => self::test_mode(),
		);
		$site_key_before = self::site_key();
		$secret_before   = self::secret_key();

		$enabled   = (bool) $settings['enabled'];
		$threshold = self::clamp_threshold( (float) $settings['threshold'] );
		$test_mode = (bool) $settings['test_mode'];
		$site_key  = trim( (string) $settings['site_key'] );
		$secret    = isset( $settings['secret_key'] ) ? trim( (string) $settings['secret_key'] ) : '';

		NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, true );
		NetworkOptions::update( self::OPTION_SITE_KEY, $site_key, true );
		if ( '' !== $secret ) {
			NetworkOptions::update( self::OPTION_SECRET_KEY, $secret, false );
		}
		NetworkOptions::update( self::OPTION_THRESHOLD, $threshold, false );
		NetworkOptions::update( self::OPTION_TEST_MODE, $test_mode ? 1 : 0, false );

		$after = array(
			'enabled'   => $enabled,
			'threshold' => $threshold,
			'test_mode' => $test_mode,
		);
		foreach ( $after as $setting => $value ) {
			if ( $before[ $setting ] !== $value ) {
				self::log_change( $setting . ' changed', array( 'value' => $value ) );
			}
		}

		// The keys are named, never their values.
		if ( $site_key_before !== $site_key ) {
			self::log_change( 'site_key changed' );
		}
		if ( '' !== $secret && $secret_before !== $secret ) {
			self::log_change( 'secret_key replaced' );
		}
	}

	/**
	 * Record a change of the login policy. A warning, so it is kept on a production site,
	 * where info lines are not.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function log_change( string $what, array $data = array() ): void {
		Logger::log_warning( '[recaptcha] ' . $what, $data + array( 'source' => 'settings' ) );
	}

	private static function clamp_threshold( float $value ): float {
		return round( max( self::MIN_THRESHOLD, min( self::MAX_THRESHOLD, $value ) ), 1 );
	}
}
