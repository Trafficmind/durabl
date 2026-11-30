<?php
namespace Durabl\Plugin\Waf;

defined( 'ABSPATH' ) || exit;

/**
 * A style registry for the WAF pages served before `init`.
 *
 * Core's constructor fires `wp_default_styles`, which from WordPress 5.8 asks
 * `is_feed()` and raises a notice while the main query does not exist yet. The
 * pages' stylesheets depend on no core handle, so this registry skips it.
 */
class PageStyles extends \WP_Styles {

	// @phpstan-ignore constructor.missingParentCall (skipping core's constructor, and the wp_default_styles it fires, is the point of this class.)
	public function __construct() {
	}
}
