<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Api\AICrawlersController;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Api\CacheAnalyticsController;
use Durabl\Plugin\Api\ClientLogsController;
use Durabl\Plugin\Api\DomainSettingsController;
use Durabl\Plugin\Api\InstallationStatusController;
use Durabl\Plugin\Api\LicenseController;
use Durabl\Plugin\Api\PasskeysController;
use Durabl\Plugin\Api\TwoFactorController;
use Durabl\Plugin\Api\PerformanceController;
use Durabl\Plugin\Api\SecurityAnalyticsController;
use Durabl\Plugin\Api\TrafficAnalyticsController;
use Durabl\Plugin\Api\WebAnalyticsController;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * How much of the plugin a **subsite** administrator gets, chosen once by the
 * network administrator: nothing, Analytics alone, or the full set of subsite
 * screens.
 *
 * The third axis of the same decision {@see Scope} and {@see AccessGate} answer —
 * reach ("may this user act beyond their own blog?") and entitlement ("has the
 * account paid for this?") — and, like both, it is static and container-less
 * because {@see \Durabl\Plugin\Admin\Admin::register_menu()} consults it while
 * the admin menu is being built and
 * {@see \Durabl\Plugin\Api\RestController::require_all()} from a route's
 * `permission_callback`.
 *
 * Three things it deliberately does **not** do: it does not stop the blog's data
 * being collected (the WAF, the recorder and the aggregates run on the request
 * path, where no admin screen exists), it does not touch cron, and it does not
 * change what the installation reports to the panel. It withholds screens and
 * refuses routes, nothing else — and it never refuses the two self-service
 * controllers while the front-end customer surface is on
 * ({@see self::customer_surface_allows()}).
 *
 * Two halves, and they must stay in step:
 *
 *  - **Pages.** {@see self::page_allowed()} filters `Admin::visible_pages()`.
 *    Withholding registration is what closes a page — WordPress resolves an
 *    unregistered `?page=` slug as a plugin file path and `wp_die()`s on it.
 *  - **Routes, which are the actual access control.** A hidden page hides no data:
 *    the blog administrator still holds a valid AJAX nonce and every site-scoped
 *    route would still answer them over `admin-ajax.php` and REST. So
 *    {@see self::denied()} refuses a caller without network reach any controller the
 *    policy's visible pages do not need. `tests/Unit/RoutePermissionMatrixTest.php`
 *    ties the two lists together, so "page hidden ⇒ its routes closed" breaks the
 *    build rather than shipping.
 *
 * Both halves are inert unless the plugin is really being asked for a subsite
 * surface: the menu half asks {@see Scope::served_here()} (multisite **and** not the
 * network admin) and the route half asks {@see Scope::permitted()}, since
 * `is_network_admin()` is false inside every REST/`admin-ajax.php` request whoever
 * is calling. Single-site therefore resolves both to "unfiltered" without a single
 * `is_multisite()` branch: there, {@see Scope::capability()} maps network reach onto
 * `manage_options`, which the caller already had to hold to get past the baseline.
 *
 * A super administrator browsing a subsite's admin gets the same reduced *menu* as
 * that blog's own administrator (`served_here()` reads the screen, not the user) —
 * the principle already in {@see Scope::manages_network_here()}. Their *routes* stay
 * open, because they genuinely hold `manage_network_options` and a REST request
 * carries no admin context to narrow it by.
 */
final class SubsiteAccessPolicy {

	/** No plugin surface at all: no menu entry, and nothing but public routes. */
	public const NONE = 'none';

	/** Analytics alone — the blog's own traffic, plus the installation status every page mounts on. */
	public const ANALYTICS = 'analytics';

	/** Every subsite screen: Analytics, Crawl Control, Performance and Login Security. The default, and it filters nothing. */
	public const FULL = 'full';

	/**
	 * **Network-scoped** ({@see NetworkOptions}): one network, one answer to what its
	 * subsites are offered, set on a page only the network administrator gets. Kept
	 * per blog it would be a setting each blog wrote for itself, which is the opposite
	 * of the decision.
	 *
	 * Listed in {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} so
	 * the request's bulk `sitemeta` prime covers it — every admin page build reads it.
	 */
	public const OPTION_ACCESS = DURABL_PREFIX . 'subsite_access';

	/**
	 * Which of `Admin::pages()` a policy leaves on a subsite, keyed by policy value.
	 *
	 * {@see self::FULL} is **absent on purpose**: it is the pre-policy behaviour and
	 * must filter nothing whatsoever — neither a page nor a route — so a network that
	 * never touches this setting is byte-for-byte the install it was before. An absent
	 * key reads as "unfiltered" throughout ({@see self::pages_for()} answers `null`).
	 */
	private const PAGES = array(
		self::NONE      => array(),
		self::ANALYTICS => array( 'analytics' ),
	);

	/**
	 * The controllers each subsite-eligible page reads through — the map that makes
	 * "page hidden ⇒ its routes closed" checkable.
	 *
	 * Only controllers a *site*-scoped caller can reach at all are worth listing: a
	 * network-scoped one (the WAF's, the scanner's, the edge's) is already refused by
	 * reach, whatever this policy says. `DomainSettingsController` appears twice
	 * because both Analytics and Performance read the bound domain
	 * (`hooks/useCurrentDomain.js`); its writes carry the network reach regardless.
	 *
	 * Granularity is the controller, not the route — that is what lets the check sit in
	 * the one place every route already funnels through.
	 */
	private const PAGE_CONTROLLERS = array(
		'analytics'      => array(
			TrafficAnalyticsController::class,
			CacheAnalyticsController::class,
			SecurityAnalyticsController::class,
			WebAnalyticsController::class,
			DomainSettingsController::class,
		),
		'crawl-control'  => array(
			AICrawlersController::class,
		),
		'performance'    => array(
			PerformanceController::class,
			DomainSettingsController::class,
		),
		// The one page here whose subject is the visitor's own account rather than the
		// blog's data. It is filtered like the rest all the same: the network
		// administrator chooses how much of the plugin a subsite is offered, and an
		// account that cannot reach the screen must not reach its routes either.
		'login-security' => array(
			PasskeysController::class,
			TwoFactorController::class,
		),
	);

	/**
	 * The controllers {@see self::customer_surface_allows()} exempts: every route serves
	 * `wp_get_current_user()` and takes no account id.
	 */
	private const CUSTOMER_SURFACE = array(
		PasskeysController::class,
		TwoFactorController::class,
	);

	/**
	 * Mounted by every page there is: the license snapshot and installation status the
	 * app seeds itself from, and the channel a crashed screen reports through. Allowed
	 * alongside whatever pages a policy leaves — and *not* under {@see self::NONE},
	 * where there is no screen to mount them.
	 */
	private const ALWAYS = array(
		LicenseController::class,
		InstallationStatusController::class,
		ClientLogsController::class,
	);

	/**
	 * The accepted option values, in increasing order of surface.
	 *
	 * @return string[]
	 */
	public static function values(): array {
		return array( self::NONE, self::ANALYTICS, self::FULL );
	}

	/** The network's current policy. */
	public static function current(): string {
		return self::normalize( NetworkOptions::get( self::OPTION_ACCESS, self::FULL ) );
	}

	/** Persist a policy value. Validation belongs at the route; this is the backstop. */
	public static function save( string $value ): bool {
		return NetworkOptions::update( self::OPTION_ACCESS, self::normalize( $value ), false );
	}

	/**
	 * An unset, malformed or unrecognised value reads as {@see self::FULL}, i.e. the
	 * behaviour of every install that has never set this option. Failing *open* is the
	 * deliberate choice here: the only thing a corrupt row could otherwise do is lock
	 * every subsite administrator out of screens they have used all along, and this
	 * policy is a product decision, not a security boundary — the reach and entitlement
	 * checks that are one stay closed either way.
	 *
	 * @param mixed $value
	 */
	public static function normalize( $value ): string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';

		return in_array( $value, self::values(), true ) ? $value : self::FULL;
	}

	/**
	 * Whether this installation has subsites for the policy to describe, and therefore
	 * whether the Settings card is worth rendering at all. Read by the admin bootstrap
	 * through {@see Scope::network_installation()} — a page never asks `is_multisite()`
	 * itself.
	 */
	public static function configurable(): bool {
		return Scope::network_installation();
	}

	/**
	 * Whether a page of `Admin::pages()` survives the policy on the admin being
	 * rendered. Composed with the entitlement predicate, so a page needs both.
	 *
	 * @param string $suffix Page suffix as declared in `Admin::pages()`.
	 */
	public static function page_allowed( string $suffix ): bool {
		// The network admin (and single-site, which answers the same way) is never
		// filtered: this is where the setting itself is changed.
		if ( Scope::served_here( Scope::NETWORK ) ) {
			return true;
		}

		$pages = self::pages_for( self::current() );

		return null === $pages || in_array( $suffix, $pages, true );
	}

	/**
	 * The refusal for a controller this policy does not offer the caller, `null` when
	 * it does — the one check {@see \Durabl\Plugin\Api\RestController::require_all()}
	 * applies to every route in the plugin.
	 *
	 * @param class-string $controller Controller class handling the route.
	 */
	public static function denied( string $controller ): ?\WP_Error {
		// Network reach is the whole exemption, and it is what makes this a no-op on
		// single-site (see the class docblock).
		if ( Scope::permitted( Scope::NETWORK ) ) {
			return null;
		}

		if ( self::customer_surface_allows( $controller ) ) {
			return null;
		}

		$allowed = self::controllers_for( self::current() );

		if ( null === $allowed || in_array( $controller, $allowed, true ) ) {
			return null;
		}

		return ApiError::permission(
			'rest_forbidden',
			__( 'The network administrator has not made this part of Durabl available to this site', 'durabl' )
		);
	}

	/**
	 * Whether a controller stays open whatever the policy, because the network
	 * administrator has put account self-service on the front end
	 * ({@see IntegrationPolicy::customer_surface()}).
	 *
	 * The policy decides what a subsite *administrator* is offered in wp-admin; a
	 * customer managing their own passkeys or second factor from My Account or a
	 * shortcode page is not that, and refusing them would break a surface the same
	 * network administrator switched on. Only the two controllers that serve the
	 * requesting account itself are exempt ({@see self::CUSTOMER_SURFACE}).
	 *
	 * @param class-string $controller Controller class handling the route.
	 */
	public static function customer_surface_allows( string $controller ): bool {
		return in_array( $controller, self::CUSTOMER_SURFACE, true ) && IntegrationPolicy::customer_surface();
	}

	/**
	 * Page suffixes a policy leaves visible on a subsite, `null` when it filters
	 * nothing.
	 *
	 * @return string[]|null
	 */
	public static function pages_for( string $policy ): ?array {
		return self::PAGES[ self::normalize( $policy ) ] ?? null;
	}

	/**
	 * Controllers a policy leaves reachable for a caller without network reach, `null`
	 * when it filters nothing.
	 *
	 * Derived from {@see self::PAGES} rather than declared, so the route half cannot
	 * drift from the menu half: adding a page to a policy opens exactly the controllers
	 * that page reads.
	 *
	 * @return class-string[]|null
	 */
	public static function controllers_for( string $policy ): ?array {
		$pages = self::pages_for( $policy );

		if ( null === $pages ) {
			return null;
		}

		if ( array() === $pages ) {
			return array();
		}

		$allowed = self::ALWAYS;
		foreach ( $pages as $page ) {
			$allowed = array_merge( $allowed, self::controllers_of_page( $page ) );
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * The site-reachable controllers one subsite page reads through.
	 *
	 * @return class-string[]
	 */
	public static function controllers_of_page( string $suffix ): array {
		return self::PAGE_CONTROLLERS[ $suffix ] ?? array();
	}

	/**
	 * The page suffixes {@see self::PAGE_CONTROLLERS} describes — every page a subsite
	 * can be offered.
	 *
	 * @return string[]
	 */
	public static function described_pages(): array {
		return array_keys( self::PAGE_CONTROLLERS );
	}

	/**
	 * Controllers every page mounts on, whatever the policy leaves visible.
	 *
	 * @return class-string[]
	 */
	public static function always_allowed(): array {
		return self::ALWAYS;
	}
}
