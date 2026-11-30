<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * The last argument of wp_register_script()/wp_enqueue_script() for a script that
 * loads deferred in the footer.
 *
 * WordPress 6.3 turned that argument from `$in_footer` into an `$args` array with a
 * loading `strategy`. Before it the array is still accepted and read as `$in_footer`
 * — a non-empty array is truthy — so the script lands in the footer and `defer` is
 * simply dropped. That is what older releases get, spelled out here as `true` rather
 * than left to a cast: every caller's script is written to run from the footer, where
 * the forms it reads are already parsed, and its dependency order (the reCAPTCHA
 * script after Google's `api.js`) holds without `defer` too.
 */
final class DeferredScript {

	/**
	 * The `$args` array on 6.3+, plain `$in_footer = true` below it.
	 *
	 * @return array{strategy: 'defer', in_footer: true}|true
	 */
	public static function args() {
		if ( WpVersion::at_least( '6.3' ) ) {
			return array(
				'strategy'  => 'defer',
				'in_footer' => true,
			);
		}

		return true;
	}
}
