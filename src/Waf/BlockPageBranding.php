<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the visitor pages the plugin serves itself carry the Durabl branding: the
 * Durabl logo and "Protected by Intelligence" under the card, "| Durabl" at the end of
 * the title and the plugin's name in the challenge page's text
 * ({@see WafErrorPage::compose()}, the one place those pages are built).
 *
 * **Off by default.** These pages are part of the public site, and the WordPress.org
 * guidelines (guideline 10) allow a credit there only when the site owner chooses it.
 * A fresh installation and "Reset Durabl settings" both leave it off. Without it a page
 * keeps its card, its styles and its text for the visitor. The edge serves its own block
 * pages on a proxied domain; this setting does not change them.
 *
 * **Its own class beside {@see BlockMessage}, and for the same reasons.** It is saved
 * from the Brute Force form next to the block message, but it describes every block page
 * the plugin serves, so no layer's switch gates it. Network-scoped like the firewalls
 * that serve the pages.
 *
 * **Free on the request path.** Read only while a page is composed, which can happen at
 * flood rate: autoloaded on single-site, seeded by {@see self::create_defaults()} so an
 * unsaved install has a row in `alloptions`, and listed in
 * `NetworkOptionsMigrator::prime_keys()` on multisite.
 */
final class BlockPageBranding {

	public const OPTION = DURABL_PREFIX . 'block_page_branding';

	public const DEFAULT_ENABLED = false;

	public static function enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION, self::DEFAULT_ENABLED );
	}

	/**
	 * Autoloaded — see the class docblock.
	 */
	public static function save( bool $enabled ): void {
		NetworkOptions::update( self::OPTION, $enabled ? 1 : 0, true );
	}

	/**
	 * Seed the default, autoloaded, so single-site never pays a SELECT for an absent
	 * row on a block page. Claim-shaped: a saved value is never overwritten.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, (int) self::DEFAULT_ENABLED, true );
	}
}
