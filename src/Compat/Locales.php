<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Locale switching that holds before WordPress has created its locale switcher.
 */
final class Locales {

	/**
	 * Switch to a locale, as core's switch_to_locale() (4.7) does, once core can.
	 *
	 * Core's function calls a method on `$wp_locale_switcher`, which wp-settings.php
	 * creates after `plugins_loaded`. A request ended earlier (the firewall's block)
	 * still runs its `shutdown` callbacks, and there the call is on null: a fatal error
	 * on every release. Nothing is switched then, and the caller composes in the locale
	 * in force.
	 *
	 * @param string $locale Locale.
	 * @return bool Whether the locale was switched; false also when it is already in force.
	 */
	public static function switch_to( $locale ) {
		global $wp_locale_switcher;

		if ( ! $wp_locale_switcher ) {
			return false;
		}

		return switch_to_locale( $locale );
	}
}
