<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Compat\Locales;
use Durabl\Plugin\Scanner\ScanSites;

defined( 'ABSPATH' ) || exit;

/**
 * Composes an installation's email in the site's language — the main site's on a
 * network — whoever's request or cron tick sends it. Mail to one account holder is
 * composed in that account's locale instead ({@see AccountMail}).
 *
 * Before WordPress has created its locale switcher nothing is switched ({@see Locales::switch_to()}).
 */
class InstallationLocale {

	/**
	 * Run `$compose` switched to the installation's locale.
	 *
	 * @template T
	 * @param callable(): T $compose
	 * @return T
	 */
	public static function run( callable $compose ) {
		$switched = Locales::switch_to( self::locale() );
		try {
			return $compose();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * The site language as `get_locale()` resolves it, read from the main site's
	 * options: `get_locale()` itself answers for the blog the request started on.
	 */
	public static function locale(): string {
		if ( is_multisite() ) {
			$stored = get_blog_option( ScanSites::main_site_id(), 'WPLANG' );
			if ( false === $stored ) {
				$stored = get_site_option( 'WPLANG' );
			}
		} else {
			$stored = get_option( 'WPLANG' );
		}

		$locale = false !== $stored ? $stored : ( defined( 'WPLANG' ) ? WPLANG : '' );

		return is_string( $locale ) && '' !== $locale ? $locale : 'en_US';
	}
}
