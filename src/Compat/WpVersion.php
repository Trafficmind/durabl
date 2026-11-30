<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * The one place the plugin compares the running WordPress release.
 *
 * A code path that differs by core version — a hook that gained arguments, an
 * event that did not exist yet — asks `at_least()` and keeps the current
 * implementation on the branch it answers true for, so a site on a current
 * WordPress runs exactly the code it ran before the fallback was added. Never
 * write a `version_compare( $wp_version, … )` beside it: a second comparison is a
 * second rule for what "old" means. A missing *function* is not a version
 * question at all — it is a wrapper in this namespace ({@see Str}, {@see Cron}, …)
 * that calls the function behind `function_exists()`.
 *
 * The answer is read from `$GLOBALS['wp_version']` on every call rather than
 * cached, which is what lets a unit test simulate another release
 * (Tests\Support\SimulatesWpVersion).
 */
final class WpVersion {

	/**
	 * Whether the running WordPress is `$version` or newer.
	 *
	 * `$version` is a release as WordPress spells it (`'5.1'`, `'6.2.1'`). A
	 * pre-release of that version (`6.2-RC1`) counts as older, the same reading
	 * `version_compare()` and core's own requirement checks give it. An unknown
	 * running version answers true, so an unexpected bootstrap keeps the current
	 * code path rather than a fallback.
	 *
	 * @param string $version Minimum release.
	 */
	public static function at_least( string $version ): bool {
		$running = self::running();

		return '' === $running || version_compare( $running, $version, '>=' );
	}

	/**
	 * The running release, or '' when WordPress has not declared one.
	 */
	public static function running(): string {
		$running = $GLOBALS['wp_version'] ?? '';

		return is_string( $running ) ? $running : '';
	}
}
