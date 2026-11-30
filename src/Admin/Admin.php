<?php
namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\Ajax\AjaxDispatcher;
use Durabl\Plugin\Api\InstallationStatusController;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Client\SiteTimeZone;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Cron\EdgeCoverageBackfill;
use Durabl\Plugin\LoginSecurity\LoginSecurityMenu;
use Durabl\Plugin\Service\LicenseService;
use Durabl\Plugin\Service\LocalPipelineSites;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Service\VpnPromoBannerService;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileExportPolicy;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileKind;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileRestorePolicy;
use Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter;

defined( 'ABSPATH' ) || exit;

class Admin {

	/** @var self|null */
	private static $instance;

	/**
	 * Hook strings returned by add_submenu_page, keyed by menu slug.
	 *
	 * @var array<string, string|false>
	 */
	private $hooks = array();

	/**
	 * The page the container's own URL (`?page=durabl`) is sent to: the first page the
	 * menu offers on this admin. Null until {@see self::register_menu()} has registered
	 * one. The URL is built when the redirect runs, not when the menu is.
	 *
	 * @var array{suffix: string, access: string}|null
	 */
	private $landing_page;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Exactly one of these fires per request, so the admin context decides
		// what gets registered — see Scope::served_here().
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'network_admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_page_access_denied', array( self::class, 'deny_plugin_page' ) );
	}

	private const SLUG_PREFIX = 'durabl-';

	/**
	 * What a subsite administrator gets for a page on multisite. Single-site is
	 * unaffected: there is one site, and it gets everything.
	 */
	private const FULL      = 'full';
	private const READ_ONLY = 'read-only';
	private const NETWORK   = 'network';

	/**
	 * The left-nav sections, keys of {@see self::sections()}. A key is also the
	 * suffix of the class its heading hangs on (`tm-submenu-section-{key}`).
	 */
	private const SECTION_OVERVIEW       = 'overview';
	private const SECTION_SECURITY       = 'security';
	private const SECTION_DELIVERY       = 'delivery';
	private const SECTION_INFRASTRUCTURE = 'infrastructure';
	private const SECTION_ADMINISTRATION = 'administration';

	/** Class of a section's first entry, which carries the section heading. */
	private const SECTION_CLASS = 'tm-submenu-section';

	/**
	 * All submenu pages in registration order.
	 *
	 * Suffix:  unique part of the WP menu slug (full slug = SLUG_PREFIX + suffix).
	 * title:   Translatable menu label.
	 * build:   Webpack entry name under frontend/build/ (without extension).
	 * access:  {@see self::FULL}, {@see self::READ_ONLY} or {@see self::NETWORK} —
	 *          the knob that decides which admin registers the page and under which
	 *          capability; for READ_ONLY the page is registered on subsites while
	 *          its controllers keep writes on `Scope::requires( Scope::NETWORK )`.
	 * feature: optional {@see FeaturesState} key. A subsite screen registers the
	 *          page only while the installation holds that entitlement — see
	 *          {@see self::entitled_here()} for why the network admin and
	 *          single-site keep it either way. No page declares one today:
	 *          Performance dropped it when the benchmark became free, and only its
	 *          tracked URLs, a section of the page, stay paid.
	 * capability: optional override of the capability this page's menu entries
	 *          register under — {@see self::page_capability()}. Only Login
	 *          Security declares one today (`read`, held by every role): its
	 *          Passkeys and My 2FA tabs are a signed-in account's own, open to
	 *          whichever role {@see \Durabl\Plugin\LoginSecurity\MethodPolicy}
	 *          can require a factor from, never only `manage_options`. The page's
	 *          other tabs (Activity, Settings) gate themselves client-side on the
	 *          `canManageSite` bootstrap flag, and their REST routes keep the
	 *          ordinary `manage_options` baseline regardless of this override.
	 * section: the left-nav section the page is listed under, a key of
	 *          {@see self::sections()}. The pages of one section are contiguous and
	 *          the sections follow the order of {@see self::sections()}.
	 *
	 * To add a new page: add one entry here, at its place in its section. Nothing
	 * else needs to change.
	 *
	 * @return array<array{suffix: string, title: string, build: string, access: string, section: string, feature?: string, capability?: string}>
	 */
	private function pages(): array {
		return array(
			array(
				'suffix'  => 'dashboard',
				'title'   => __( 'Dashboard', 'durabl' ),
				'build'   => 'dashboard',
				'access'  => self::NETWORK,
				'section' => self::SECTION_OVERVIEW,
			),
			array(
				'suffix'  => 'analytics',
				'title'   => __( 'HTTP Traffic', 'durabl' ),
				'build'   => 'analytics',
				'access'  => self::FULL,
				'section' => self::SECTION_OVERVIEW,
			),
			array(
				'suffix'  => 'waf',
				'title'   => __( 'Web Firewall', 'durabl' ),
				'build'   => 'waf',
				'access'  => self::NETWORK,
				'section' => self::SECTION_SECURITY,
			),
			array(
				'suffix'  => 'ddos-protection',
				'title'   => __( 'DDoS Protection', 'durabl' ),
				'build'   => 'ddos-protection',
				'access'  => self::NETWORK,
				'section' => self::SECTION_SECURITY,
			),
			array(
				'suffix'  => 'scan',
				'title'   => __( 'Vulnerability Scanner', 'durabl' ),
				'build'   => 'scan',
				'access'  => self::NETWORK,
				'section' => self::SECTION_SECURITY,
			),
			array(
				'suffix'     => 'login-security',
				'title'      => __( 'Login Security', 'durabl' ),
				'build'      => 'login-security',
				'access'     => self::FULL,
				'capability' => 'read',
				'section'    => self::SECTION_SECURITY,
			),
			array(
				'suffix'  => 'ai-bot-detection',
				'title'   => __( 'AI Bot Detection', 'durabl' ),
				'build'   => 'ai-bot-detection',
				'access'  => self::NETWORK,
				'section' => self::SECTION_SECURITY,
			),
			array(
				'suffix'  => 'crawl-control',
				'title'   => __( 'Crawl Control', 'durabl' ),
				'build'   => 'crawl-control',
				'access'  => self::READ_ONLY,
				'section' => self::SECTION_SECURITY,
			),
			array(
				'suffix'  => 'cdn',
				'title'   => __( 'CDN', 'durabl' ),
				'build'   => 'cdn',
				'access'  => self::NETWORK,
				'section' => self::SECTION_DELIVERY,
			),
			array(
				'suffix'  => 'caching',
				'title'   => __( 'Caching', 'durabl' ),
				'build'   => 'caching',
				'access'  => self::NETWORK,
				'section' => self::SECTION_DELIVERY,
			),
			array(
				'suffix'  => 'performance',
				'title'   => __( 'Performance', 'durabl' ),
				'build'   => 'performance',
				'access'  => self::READ_ONLY,
				'section' => self::SECTION_DELIVERY,
			),
			array(
				'suffix'  => 'ssl-tls',
				'title'   => __( 'SSL/TLS', 'durabl' ),
				'build'   => 'ssl-tls',
				'access'  => self::NETWORK,
				'section' => self::SECTION_INFRASTRUCTURE,
			),
			array(
				'suffix'  => 'dns',
				'title'   => __( 'DNS', 'durabl' ),
				'build'   => 'dns',
				'access'  => self::NETWORK,
				'section' => self::SECTION_INFRASTRUCTURE,
			),
			array(
				'suffix'  => 'vpn-security',
				'title'   => __( 'VPN Security', 'durabl' ),
				'build'   => 'vpn-security',
				'access'  => self::NETWORK,
				'section' => self::SECTION_INFRASTRUCTURE,
			),
			array(
				'suffix'  => 'tools',
				'title'   => __( 'Tools', 'durabl' ),
				'build'   => 'tools',
				'access'  => self::NETWORK,
				'section' => self::SECTION_ADMINISTRATION,
			),
			array(
				'suffix'  => 'settings',
				'title'   => __( 'Settings', 'durabl' ),
				'build'   => 'settings',
				'access'  => self::NETWORK,
				'section' => self::SECTION_ADMINISTRATION,
			),
			array(
				'suffix'  => 'plans',
				'title'   => __( 'Plans', 'durabl' ),
				'build'   => 'plans',
				'access'  => self::NETWORK,
				'section' => self::SECTION_ADMINISTRATION,
			),
		);
	}

	/**
	 * The pages the admin being rendered serves: the ones whose scope it serves
	 * ({@see Scope::served_here()}), the ones this installation has paid for where an
	 * entitlement gates them ({@see self::entitled_here()}), and — on a subsite — the
	 * ones the network administrator chose to offer it
	 * ({@see SubsiteAccessPolicy::page_allowed()}). All three, AND-ed: a page needs
	 * every one of them.
	 *
	 * Login Security carries a fourth condition, presentation only: a subsite screen,
	 * or a single-site account without `manage_options`, withholds it when it has
	 * nothing to show ({@see LoginSecurityMenu::shown_here()}).
	 * It is deliberately not part of the policy, so it closes no route.
	 *
	 * @return array<array{suffix: string, title: string, build: string, access: string, section: string, feature?: string, capability?: string}>
	 */
	private function visible_pages(): array {
		return array_values(
			array_filter(
				$this->pages(),
				static function ( array $page ): bool {
					return Scope::served_here( self::page_scope( $page ) )
					&& self::entitled_here( $page )
					&& SubsiteAccessPolicy::page_allowed( $page['suffix'] )
					&& ( 'login-security' !== $page['suffix'] || LoginSecurityMenu::shown_here() );
				}
			)
		);
	}

	/**
	 * Whether an entitlement-gated page is offered on the admin being rendered.
	 *
	 * Only a **subsite** screen withholds it. The network admin (and single-site,
	 * which `served_here()` answers the same way) keeps every page whatever the
	 * plan, because that is where the upsell lives: the page renders locked, with
	 * `UpgradePremiumButton` and an inert body, and hiding it would leave the
	 * operator who could actually buy the add-on no way to reach it. A subsite
	 * administrator has no such path — Settings is network-admin-only — so an
	 * unentitled page there is a locked screen nobody can unlock.
	 *
	 * A page with no `feature` key is unconditional.
	 *
	 * @param array{access: string, feature?: string} $page
	 */
	private static function entitled_here( array $page ): bool {
		$feature = (string) ( $page['feature'] ?? '' );

		if ( '' === $feature || Scope::served_here( Scope::NETWORK ) ) {
			return true;
		}

		return AccessGate::feature( $feature );
	}

	/**
	 * Where a page lives: only {@see self::NETWORK} is confined to the network
	 * admin — a read-only page is still registered on the subsite, its writes are
	 * refused by the routes.
	 *
	 * @param array{access: string} $page
	 */
	private static function page_scope( array $page ): string {
		return self::NETWORK === $page['access'] ? Scope::NETWORK : Scope::SITE;
	}

	/**
	 * The capability a page's menu entries register under: the page's own
	 * override if it declares one, else the scope's ordinary capability.
	 *
	 * @param array{access: string, capability?: string} $page
	 */
	private static function page_capability( array $page ): string {
		return $page['capability'] ?? Scope::menu_capability( self::page_scope( $page ) );
	}

	/**
	 * `load-` hook of the container page: sends `?page=durabl` to {@see self::$landing_page}.
	 */
	public function redirect_to_landing(): void {
		if ( null === $this->landing_page ) {
			return;
		}

		wp_safe_redirect(
			Scope::admin_url(
				self::page_scope( $this->landing_page ),
				'admin.php?page=' . self::SLUG_PREFIX . $this->landing_page['suffix']
			)
		);
		exit;
	}

	/**
	 * Whether the screen being served is one of the plugin's own pages — the container
	 * (`durabl`) or any `durabl-*` page. Notices that point the administrator at those
	 * pages ({@see CriticalFindingsNotice}) stay off them: the page already says it.
	 */
	public static function is_plugin_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only comparison with a fixed slug.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? $_GET['page'] : '';

		return 'durabl' === $page || 0 === strpos( $page, self::SLUG_PREFIX );
	}

	/**
	 * `admin_page_access_denied`, which core fires right before its own refusal of an
	 * admin page the account may not open: on one of the plugin's own pages
	 * ({@see self::is_plugin_screen()}) the refusal is the plugin's sentence, with the
	 * same 403. Any other page keeps core's.
	 */
	public static function deny_plugin_page(): void {
		if ( ! self::is_plugin_screen() ) {
			return;
		}

		wp_die(
			esc_html__( 'You do not have permission to access this page', 'durabl' ),
			'',
			array( 'response' => 403 )
		);
	}

	public function register_menu(): void {
		$pages = $this->visible_pages();

		// Nothing to hang off the parent — a subsite the network administrator offers
		// nothing to ({@see SubsiteAccessPolicy::NONE}), or one whose only remaining
		// page was withheld for having nothing to show. The container has to go with
		// its children: registered alone it leaves an empty "Durabl" entry in the
		// left nav whose own `durabl` slug is a live, clickable page.
		if ( array() === $pages ) {
			return;
		}

		// The container has to admit whatever its weakest child demands: WordPress
		// hides a whole top-level branch from anyone who fails the *parent's* own
		// capability check, whatever a child's own capability says — so a child
		// registered under a lower capability (Login Security's `read`, open to
		// every signed-in account) would never be reachable behind a stricter
		// parent. Each child still enforces its own capability independently;
		// this only decides whether the branch is offered at all.
		$parent_capability = Scope::menu_capability( Scope::SITE );
		foreach ( $pages as $page ) {
			if ( 'read' === self::page_capability( $page ) ) {
				$parent_capability = 'read';
				break;
			}
		}

		$parent_hook = add_menu_page(
			__( 'Durabl', 'durabl' ),
			__( 'Durabl', 'durabl' ),
			$parent_capability,
			'durabl',
			'__return_null',
			// Versioned like every other static asset. WordPress renders this
			// straight into an <img src> without going near wp_enqueue_*, so
			// nothing else would ever append one — and this icon is on every
			// admin screen, which makes it the most cached file the plugin has.
			DURABL_PLUGIN_URL . 'assets/durabl-mini.svg'
				. '?ver=' . rawurlencode( self::asset_version( 'assets/durabl-mini.svg' ) ),
			80
		);

		// `?page=durabl` names the container, which has no screen of its own: left alone it
		// renders an empty page. It lands on the first page the menu offers to this account —
		// the Dashboard wherever that is served. A page the account lacks the capability for
		// is skipped (an Editor sees Login Security only); with none left there is no redirect.
		if ( is_string( $parent_hook ) && '' !== $parent_hook ) {
			foreach ( $pages as $page ) {
				if ( current_user_can( self::page_capability( $page ) ) ) {
					$this->landing_page = $page;
					add_action( 'load-' . $parent_hook, array( $this, 'redirect_to_landing' ) );
					break;
				}
			}
		}

		$icons = $this->submenu_icon_paths();
		$logos = $this->submenu_logo_icons();

		foreach ( $pages as $page ) {
			$slug  = self::SLUG_PREFIX . $page['suffix'];
			$title = $page['title'];

			$icon = isset( $icons[ $page['suffix'] ] )
				? $this->menu_icon_svg( $icons[ $page['suffix'] ] )
				: ( $logos[ $page['suffix'] ] ?? '' );

			// Prepend the nav icon (HTML is allowed in admin menu titles); the
			// clean $title stays the page (document) title.
			$menu_title = '' !== $icon
				? $icon . '<span class="tm-submenu-label">' . esc_html( $title ) . '</span>'
				: $title;

			$this->hooks[ $slug ] = add_submenu_page(
				'durabl',
				$title,
				$menu_title,
				self::page_capability( $page ),
				$slug,
				function () use ( $slug ) {
					$this->render_page( $slug );
				}
			);
		}

		remove_submenu_page( 'durabl', 'durabl' );

		$this->mark_section_starts( $pages );
	}

	/**
	 * The left-nav sections in menu order: key => translated heading. The menu
	 * sheet sets the heading in capitals, so the label stays in title case for
	 * the translators.
	 *
	 * @return array<string, string>
	 */
	private static function sections(): array {
		return array(
			self::SECTION_OVERVIEW       => __( 'Overview', 'durabl' ),
			self::SECTION_SECURITY       => __( 'Security', 'durabl' ),
			self::SECTION_DELIVERY       => __( 'Performance & Delivery', 'durabl' ),
			self::SECTION_INFRASTRUCTURE => __( 'Infrastructure', 'durabl' ),
			self::SECTION_ADMINISTRATION => __( 'Administration', 'durabl' ),
		);
	}

	/**
	 * Tags the first entry of each section the menu shows this account with the
	 * classes its heading hangs on: `tm-submenu-section` and
	 * `tm-submenu-section-{key}`.
	 *
	 * Core has no API for a submenu entry that is not a link, but it prints the
	 * fifth field of a `$submenu` item as classes of the entry (WordPress 4.7
	 * included), so the heading is drawn by the menu sheet before that entry and
	 * stays out of the link: its text is not part of the link's name, and a click
	 * on it opens nothing. The heading text comes from {@see self::section_heading_css()}.
	 *
	 * The first entry is taken among the pages the account can open, because core
	 * skips an entry whose capability the account lacks: a section whose pages are
	 * all hidden from it gets no heading, and the next shown entry of a section
	 * carries it instead.
	 *
	 * @param array<array{suffix: string, access: string, section: string, capability?: string}> $pages The pages registered in menu order.
	 */
	private function mark_section_starts( array $pages ): void {
		global $submenu;

		if ( ! is_array( $submenu ) || ! isset( $submenu['durabl'] ) || ! is_array( $submenu['durabl'] ) ) {
			return;
		}

		$starts  = array();
		$section = '';
		foreach ( $pages as $page ) {
			if ( $page['section'] === $section || ! current_user_can( self::page_capability( $page ) ) ) {
				continue;
			}
			$section = $page['section'];

			$starts[ self::SLUG_PREFIX . $page['suffix'] ] = $section;
		}

		foreach ( $submenu['durabl'] as $index => $item ) {
			if ( ! is_array( $item ) || ! isset( $item[2] ) || ! is_string( $item[2] ) || ! isset( $starts[ $item[2] ] ) ) {
				continue;
			}
			$classes = isset( $item[4] ) && is_string( $item[4] ) ? $item[4] . ' ' : '';

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- adds the classes field to the plugin's own entries; core has no API for it.
			$submenu['durabl'][ $index ][4] = $classes . self::SECTION_CLASS . ' ' . self::SECTION_CLASS . '-' . $starts[ $item[2] ];
		}
	}

	/**
	 * The section headings' text, for the menu sheet: one `content` rule per
	 * section, keyed by the class {@see self::mark_section_starts()} puts on the
	 * section's first entry. Printed after the sheet on every admin screen, like
	 * the menu itself, so the headings are translated with the plugin.
	 */
	private static function section_heading_css(): string {
		$css = '';
		foreach ( self::sections() as $key => $label ) {
			$css .= '#adminmenu #toplevel_page_durabl .wp-submenu li.' . self::SECTION_CLASS . '-' . $key
				. '::before{content:"' . self::css_string( $label ) . '";}';
		}
		return $css;
	}

	/**
	 * A text as the body of a double-quoted CSS string.
	 *
	 * Escaped, each as a hex escape followed by a space (`\22 `):
	 * - every C0 control character (U+0000–U+001F) and DEL (U+007F) — the line
	 *   breaks LF, CR and FF among them, any of which ends a CSS string;
	 * - the backslash and the double quote, which end or open an escape and the string;
	 * - `<` and `>`, so the text cannot end the `<style>` element it is printed in.
	 *
	 * Every other character is literal, the stylesheet being UTF-8 like the page:
	 * a multibyte character has no byte below 0x80, so none of its bytes matches.
	 */
	private static function css_string( string $text ): string {
		return (string) preg_replace_callback(
			'/[\x00-\x1F\x7F\\\\"<>]/',
			static function ( array $character ): string {
				return '\\' . dechex( ord( $character[0] ) ) . ' ';
			},
			$text
		);
	}

	/**
	 * Cache-busting version for a static plugin asset: its mtime when readable,
	 * else the plugin version. Keeps edits to hand-written CSS from being served
	 * stale (unlike the build files, these aren't content-hashed).
	 */
	public static function asset_version( string $relative_path ): string {
		$path  = DURABL_PLUGIN_DIR . $relative_path;
		$mtime = file_exists( $path ) ? filemtime( $path ) : false;
		return false !== $mtime ? (string) $mtime : DURABL_PLUGIN_VERSION;
	}

	/**
	 * Wrap an SVG path in the shared 18×18 nav-icon markup. `currentColor` lets
	 * the glyph inherit the submenu link colour (incl. hover/active states).
	 */
	private function menu_icon_svg( string $path ): string {
		return '<svg class="tm-submenu-icon" width="18" height="18" viewBox="0 0 18 18" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><path d="' . $path . '"/></svg>';
	}

	/**
	 * Left-nav icons that are a filled mark rather than one stroked path, as
	 * complete SVG markup keyed by page suffix. Same class and `currentColor`
	 * as {@see self::menu_icon_svg()}, so they follow the link colour and the
	 * hover/active opacity like every other entry.
	 *
	 * @return array<string, string>
	 */
	private function submenu_logo_icons(): array {
		return array(
			// The ApexGuard mark.
			'vpn-security' => '<svg class="tm-submenu-icon" width="18" height="18" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">'
				. '<path d="M11.9082 11.3555V11.3564L12.8955 12.2871L13.3564 12.7217L13.8174 12.2871L14.2334 11.8945L16.707 14.2266V14.2275L17.1367 14.6318L17.4658 14.2822L18.1846 14.4668C18.1327 14.5613 18.0794 14.6555 18.0244 14.748C16.9386 16.5768 15.2471 18.0035 13.2295 18.751C12.2229 19.1236 11.1355 19.3281 10 19.3281C8.86452 19.3281 7.7761 19.1236 6.76953 18.751C4.91464 18.0638 3.33755 16.8005 2.25098 15.1807L2.85156 14.6152L3.27539 14.2148L5.73535 11.8936L6.16602 12.3008L6.62695 12.7354L7.08789 12.3008L8.12305 11.3242L9.99902 9.55469L11.9082 11.3555ZM18.835 12.9893C18.8211 13.03 18.8074 13.0708 18.793 13.1113C18.8073 13.0708 18.8211 13.03 18.835 12.9893ZM18.9316 12.6885C18.9151 12.7431 18.8974 12.7973 18.8799 12.8516C18.8973 12.7973 18.9152 12.7431 18.9316 12.6885ZM19.0244 12.3604C19.0048 12.435 18.9833 12.5091 18.9619 12.583C18.9833 12.509 19.0049 12.435 19.0244 12.3604ZM19.0879 12.0977C19.0718 12.1672 19.0557 12.2367 19.0381 12.3057C19.0557 12.2367 19.0718 12.1672 19.0879 12.0977ZM0.9375 12.2129C0.933369 12.196 0.92982 12.179 0.925781 12.1621C0.929809 12.179 0.93338 12.196 0.9375 12.2129ZM19.1504 11.8037C19.1377 11.868 19.1253 11.9323 19.1113 11.9961C19.1253 11.9323 19.1377 11.868 19.1504 11.8037ZM0.866211 11.8965C0.863976 11.8857 0.861573 11.875 0.859375 11.8643C0.861567 11.875 0.863981 11.8857 0.866211 11.8965ZM10 0.671875C15.1434 0.671875 19.3281 4.85661 19.3281 10C19.3281 10.4917 19.2887 10.9742 19.2148 11.4453C19.2884 10.9747 19.3271 10.4927 19.3271 10.002C19.3271 4.85875 15.1429 0.674805 9.99902 0.674805C6.65894 0.674876 3.72404 2.43865 2.07617 5.08398C3.72423 2.43737 6.65955 0.671875 10 0.671875ZM0.768555 11.3438C0.762701 11.3035 0.757287 11.2631 0.751953 11.2227C0.757272 11.2631 0.762717 11.3035 0.768555 11.3438ZM0.727539 11.0176C0.724904 10.9935 0.7212 10.9695 0.71875 10.9453C0.721192 10.9695 0.724912 10.9935 0.727539 11.0176ZM0.697266 10.6885C0.695758 10.668 0.693756 10.6475 0.692383 10.627C0.693752 10.6475 0.695763 10.668 0.697266 10.6885ZM1.9834 5.2373C1.15097 6.63255 0.671875 8.26221 0.671875 10.002V10C0.671875 8.26104 1.15132 6.63248 1.9834 5.2373ZM19.2041 11.5088C19.1903 11.5932 19.1753 11.6771 19.1592 11.7607C19.1752 11.6771 19.1903 11.5932 19.2041 11.5088Z" fill="currentColor" stroke="currentColor" stroke-width="1.34299"/>'
				. '<path d="M9.99577 2.5L1.93273 10.6297C1.95441 10.9147 1.99159 11.1959 2.04193 11.4724C2.08995 11.7341 2.15113 11.992 2.22393 12.2437L2.22548 12.2492L5.71758 8.9592L6.55014 9.7391L10.0004 6.50412L13.484 9.77008L14.3011 8.97856L17.7637 12.2515C17.7637 12.2515 17.7653 12.2461 17.7661 12.243C17.8396 11.9882 17.9008 11.7287 17.9488 11.4638C17.9992 11.1874 18.0356 10.907 18.0573 10.6212L9.99577 2.5Z" fill="currentColor"/>'
				. '</svg>',
		);
	}

	/**
	 * Left-nav icon path data, keyed by page suffix (Settings has none).
	 *
	 * @return array<string, string>
	 */
	private function submenu_icon_paths(): array {
		return array(
			'dashboard'        => 'M6.75 2.25H3a.75.75 0 0 0-.75.75v5.25c0 .414.336.75.75.75h3.75a.75.75 0 0 0 .75-.75V3a.75.75 0 0 0-.75-.75M15 2.25h-3.75a.75.75 0 0 0-.75.75v2.25c0 .414.336.75.75.75H15a.75.75 0 0 0 .75-.75V3a.75.75 0 0 0-.75-.75M15 9h-3.75a.75.75 0 0 0-.75.75V15c0 .414.336.75.75.75H15a.75.75 0 0 0 .75-.75V9.75A.75.75 0 0 0 15 9M6.75 12H3a.75.75 0 0 0-.75.75V15c0 .414.336.75.75.75h3.75A.75.75 0 0 0 7.5 15v-2.25a.75.75 0 0 0-.75-.75',
			'analytics'        => 'M2.25 2.25v12a1.5 1.5 0 0 0 1.5 1.5h12M5.25 8.405c0-.099.04-.194.11-.264l1.5-1.5a.375.375 0 0 1 .53 0L9.86 9.11a.375.375 0 0 0 .53 0l3.22-3.22a.375.375 0 0 1 .64.265V12a.75.75 0 0 1-.75.75H6a.75.75 0 0 1-.75-.75z',
			'crawl-control'    => 'M9 6V3H6m-4.5 7.5H3m12 0h1.5m-5.25-.75v1.5m-4.5-1.5v1.5M4.5 6h9A1.5 1.5 0 0 1 15 7.5v6a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 3 13.5v-6A1.5 1.5 0 0 1 4.5 6',
			'ai-bot-detection' => 'M9.48 16.329a.75.75 0 0 0 .257-.44 7.5 7.5 0 0 1 6.153-6.152.75.75 0 0 0 0-1.474A7.5 7.5 0 0 1 9.737 2.11a.75.75 0 0 0-1.474 0A7.5 7.5 0 0 1 2.11 8.263a.75.75 0 0 0 0 1.474 7.5 7.5 0 0 1 6.152 6.153.75.75 0 0 0 1.216.439',
			'scan'             => 'm15.75 15.75-3.255-3.255M14.25 8.25a6 6 0 1 1-12 0 6 6 0 0 1 12 0',
			'waf'              => 'M9 1.5a.88.88 0 0 0-.57.21C7.125 2.85 5.25 3.75 3.75 3.75A.75.75 0 0 0 3 4.5v5.25c0 3.75 2.625 5.625 5.752 6.705a.75.75 0 0 0 .503.008C12.375 15.374 15 13.5 15 9.75V4.5a.75.75 0 0 0-.75-.75c-1.5 0-3.367-.893-4.68-2.04A.88.88 0 0 0 9 1.5m0 0v15',
			'ssl-tls'          => 'M7.5 15H3a1.5 1.5 0 0 1-1.5-1.5V3.75A1.5 1.5 0 0 1 3 2.25h2.925a1.5 1.5 0 0 1 1.268.675l.607.9a1.5 1.5 0 0 0 1.253.675H15A1.5 1.5 0 0 1 16.5 6v1.875M15 12.75v-1.5a1.5 1.5 0 1 0-3 0v1.5m-.75 0h4.5a.75.75 0 0 1 .75.75v2.25a.75.75 0 0 1-.75.75h-4.5a.75.75 0 0 1-.75-.75V13.5a.75.75 0 0 1 .75-.75',
			'caching'          => 'M15.75 3.75C15.75 4.993 12.728 6 9 6S2.25 4.993 2.25 3.75m13.5 0c0-1.243-3.022-2.25-6.75-2.25S2.25 2.507 2.25 3.75m13.5 0V6M2.25 3.75v10.5c-.004.36.252.716.747 1.037.494.321 1.213.597 2.095.806s1.903.344 2.974.394 2.164.013 3.184-.107M15.75 9l-2.25 3.75h3l-2.25 3.75M2.25 9c.001.35.248.696.721 1.01.473.313 1.16.585 2.004.794s1.824.35 2.86.41 2.1.04 3.108-.062',
			'cdn'              => 'M6 15a3.75 3.75 0 0 1-.53-7.462 5.25 5.25 0 0 1 10.302-1.048A4.125 4.125 0 0 1 14.25 15H6m3-6v6m0-6-2.25 2.25M9 9l2.25 2.25',
			'performance'      => 'm9 10.5 3-3m-9.495 6.75a7.5 7.5 0 1 1 12.99 0',
			'tools'            => 'M11.025 4.725a.75.75 0 0 0 0 1.05l1.2 1.2a.75.75 0 0 0 1.05 0l2.33-2.329c.24-.241.647-.165.737.164a4.5 4.5 0 0 1-6.194 5.292l-5.933 5.933a1.59 1.59 0 1 1-2.25-2.25l5.933-5.933a4.5 4.5 0 0 1 5.293-6.194c.329.09.405.497.164.738z',
			'login-security'   => 'M9 1.5a.88.88 0 0 0-.57.21C7.125 2.85 5.25 3.75 3.75 3.75A.75.75 0 0 0 3 4.5v5.25c0 3.75 2.625 5.625 5.752 6.705a.75.75 0 0 0 .503.008C12.375 15.374 15 13.5 15 9.75V4.5a.75.75 0 0 0-.75-.75c-1.5 0-3.367-.893-4.68-2.04A.88.88 0 0 0 9 1.5m-2.25 7.5 1.5 1.5 3-3',
			'dns'              => 'M16.5 9A7.5 7.5 0 0 1 9 16.5M16.5 9A7.5 7.5 0 0 0 9 1.5M16.5 9h-15M9 16.5A7.5 7.5 0 0 1 1.5 9M9 16.5a10.875 10.875 0 0 1 0-15m0 15a10.875 10.875 0 0 0 0-15M1.5 9A7.5 7.5 0 0 1 9 1.5',
			'settings'         => 'M7.253 3.102a1.755 1.755 0 0 1 3.495 0 1.755 1.755 0 0 0 2.489 1.436 1.755 1.755 0 0 1 1.747 3.025 1.754 1.754 0 0 0 0 2.873 1.756 1.756 0 0 1-1.747 3.025 1.754 1.754 0 0 0-2.49 1.436 1.755 1.755 0 0 1-3.494 0 1.755 1.755 0 0 0-2.49-1.436 1.755 1.755 0 0 1-1.747-3.025 1.754 1.754 0 0 0 0-2.873 1.755 1.755 0 0 1 1.747-3.025 1.755 1.755 0 0 0 2.489-1.436M11.25 9a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0',
			'plans'            => 'M1.5 7.5h15M4.5 11.25h3M3.75 3.75h10.5a1.5 1.5 0 0 1 1.5 1.5v7.5a1.5 1.5 0 0 1-1.5 1.5H3.75a1.5 1.5 0 0 1-1.5-1.5v-7.5a1.5 1.5 0 0 1 1.5-1.5',
			'ddos-protection'  => 'M15 9.75c0 3.75-2.625 5.625-5.745 6.713a.75.75 0 0 1-.503-.008C5.625 15.375 3 13.5 3 9.75V4.5a.75.75 0 0 1 .75-.75c1.5 0 3.375-.9 4.68-2.04a.878.878 0 0 1 1.14 0c1.313 1.148 3.18 2.04 4.68 2.04a.75.75 0 0 1 .75.75zM3.182 3.908l10.793 9.354',
		);
	}

	public function enqueue_assets( string $hook ): void {
		// Inter @font-face — enqueued on every admin page (not just Durabl
		// pages) so the left-nav menu labels render in the brand font.
		wp_enqueue_style(
			self::SLUG_PREFIX . 'fonts',
			DURABL_PLUGIN_URL . 'assets/fonts.css',
			array(),
			self::asset_version( 'assets/fonts.css' )
		);

		wp_enqueue_style(
			self::SLUG_PREFIX . 'admin-menu',
			DURABL_PLUGIN_URL . 'assets/admin-menu.css',
			array( self::SLUG_PREFIX . 'fonts' ),
			self::asset_version( 'assets/admin-menu.css' )
		);
		wp_add_inline_style( self::SLUG_PREFIX . 'admin-menu', self::section_heading_css() );

		// Everything past this point is for our own screens only. The bootstrap
		// below reads a dozen options (and on multisite primes `sitemeta`), so
		// leaving the check until after it would put that on every wp-admin
		// request — the post list, the media library, the plugins screen.
		if ( ! in_array( $hook, $this->hooks, true ) ) {
			return;
		}

		foreach ( $this->visible_pages() as $page ) {
			$slug = self::SLUG_PREFIX . $page['suffix'];
			if ( ( $this->hooks[ $slug ] ?? false ) === $hook ) {
				$this->enqueue_page_assets( $slug, $page['build'], $this->bootstrap_data() );
				return;
			}
		}
	}

	/**
	 * The signed-in account's email address, '' when there is no user object.
	 *
	 * @return string
	 */
	private function current_user_email(): string {
		$user = wp_get_current_user();

		return is_object( $user ) ? (string) $user->user_email : '';
	}

	/**
	 * The `window.durabl` payload every page build is localized with: the
	 * AJAX credentials, the in-app links, and the first-paint seed for license and
	 * installation status so the React app renders before its first request.
	 *
	 * @return array<string, mixed>
	 */
	private function bootstrap_data(): array {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		// Login Security is registered under `read` (see `page_capability()`), so this
		// payload can reach any signed-in account. Its two personal tabs read none of
		// the installation's state, so an account that cannot administer the site is
		// not handed the licence, the connection status or the network's edge coverage.
		$site_admin = current_user_can( 'manage_options' );

		// Where this plugin's own assets are served from. The React app assembles some of
		// those URLs itself (flags, logos), so no output filter can reach them — the base
		// can, which puts the whole family behind the static proxy when it is on for
		// wp-admin. Unfiltered this is the plain plugin URL: nothing attaches the filter
		// unless StaticProxyUrlRewriter registered.
		$assets = apply_filters(
			StaticProxyUrlRewriter::RUNTIME_ASSET_SHAPE_FILTER, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
			array(
				'base'   => DURABL_PLUGIN_URL . 'assets/',
				'suffix' => '',
			)
		);

		return array(
			'nonce'              => wp_create_nonce( AjaxDispatcher::NONCE ),
			'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
			'siteHost'           => $host,
			'siteDomain'         => $host,
			// Lets the UI leave out controls this screen does not offer;
			// presentation only — the routes are what refuse the write. Reads the
			// admin being rendered as well as the capability
			// ({@see Scope::manages_network_here()}), so a subsite screen shows the
			// same reduced surface to a super administrator as to the blog's own:
			// the network's pages are not registered there for anyone. Sent in the
			// form it arrives in: wp_localize_script() casts a top-level scalar to
			// a string, so a bool would reach the browser as '1'/'' and read as
			// truthy either way.
			'canManageNetwork'   => Scope::manages_network_here() ? '1' : '',
			// The signed-in administrator's address, which prefills the Site Information
			// support request's "Reply to". Network screens only: no other screen needs
			// it, so an account's address is not handed to every page build.
			'currentUserEmail'   => Scope::manages_network_here() ? $this->current_user_email() : '',
			// Whether this account may administer this *site* at all
			// (`manage_options`), as opposed to merely being signed in. Unlike
			// `canManageNetwork` this is not about reach beyond one's own blog:
			// Login Security's Passkeys/My 2FA tabs are registered under `read`
			// (see `page_capability()`) so every signed-in account can reach its
			// own credentials, and the app needs this to keep that page's
			// site-admin tabs (Activity, Settings) off a non-admin's screen. Same
			// '1'/'' encoding.
			'canManageSite'      => $site_admin ? '1' : '',
			// Why the Import/Export tab must not offer the .htaccess and wp-config.php
			// export, as one fixed token, or '' when it may: the same policy the download
			// handler enforces, minus the request's Origin. Only a reason to show; the
			// server decides again on every request.
			'exportBlockedBy'    => ConfigFileExportPolicy::unavailable_reason(),
			// The same for the restore of those files: the export's reasons plus `file_mods`
			// and `process_owner`, and `server` for an .htaccess on a server that never reads
			// it, per kind. Only a reason to show; the handlers decide again.
			'importBlockedBy'    => array(
				'htaccess'  => ConfigFileRestorePolicy::unavailable_reason_for( ConfigFileKind::HTACCESS ),
				'wp-config' => ConfigFileRestorePolicy::unavailable_reason_for( ConfigFileKind::WP_CONFIG ),
			),
			// Whether there are other blogs at all, which no reach question can answer
			// (the network admin and single-site agree on every one of them). Only a
			// control describing what the *other* blogs get needs it — the Settings
			// card for {@see SubsiteAccessPolicy}. Same '1'/'' encoding, same reason.
			'isMultisite'        => Scope::network_installation() ? '1' : '',
			// The zone the panel was told to cut daily buckets by, so chart labels
			// read the same clock; '' when none was sent, which both sides read as
			// UTC. See lib/dates.js.
			'siteTimeZone'       => SiteTimeZone::name(),
			// Which admin this screen is in, not which capability the user holds
			// (that's canManageNetwork above) — forwarded on every API call as
			// X-TM-Scope so the backend, which cannot ask is_network_admin() from
			// an admin-ajax.php request, knows which scope to act at. See
			// api/http.js.
			'scope'              => is_multisite() ? ( is_network_admin() ? Scope::NETWORK : Scope::SITE ) : '',
			// Resolved per destination scope, so a link lands in the admin that
			// registers that page.
			'adminUrls'          => array(
				// Every one of these is registered in the network admin only, so a
				// site-admin URL would be a slug WordPress resolves as a plugin file
				// path and wp_die()s on.
				'scan'               => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'scan' ),
				'scanSettings'       => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'scan&subpage=settings' ),
				'waf'                => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'waf' ),
				// The Quick actions menu's "Block an IP address": the tab holding the access rules.
				'wafAccessRules'     => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'waf&subpage=advanced' ),
				'caching'            => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'caching' ),
				'cdn'                => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'cdn' ),
				'dns'                => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'dns' ),
				'settings'           => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'settings' ),
				'settingsDomain'     => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'settings&subpage=domain' ),
				// Where every paywall leads: the plan list, then checkout.
				'plans'              => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'plans' ),
				// Where the VPN promo banner's call to action leads.
				'vpnSecurity'        => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'vpn-security' ),
				// The Dashboard's first-run step links here. Tools is registered in both
				// admins, but its IP Detection tab is offered in the network admin only,
				// and the Dashboard linking to it is network-admin-only too.
				'ipDetection'        => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'tools&subpage=ip-detection' ),
				// The Quick actions menu's "Export or import settings": a tab of the network admin's Tools.
				'importExport'       => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'tools&subpage=import-export' ),
				// The checklist's "already working" column. Live Traffic is Tools' default tab.
				'liveTraffic'        => Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::SLUG_PREFIX . 'tools' ),
				// Core's Users screen — Login Security's "Manage Users" — held to the
				// same admin as the page linking to it.
				'users'              => Scope::admin_url( Scope::NETWORK, 'users.php' ),
				// The native form where a copy of the connected site is told from a
				// site that moved (Admin\ConnectionAddressHealthCheck); it works
				// without Site Health and without the React bundle.
				'connectionRecovery' => ConnectionAddressHealthCheck::recovery_url(),
			),
			// `null` (not omitted) for an account that is not a site administrator:
			// react-query takes a non-undefined seed as data, so the licence query
			// never fetches a route that would only answer 403.
			'license'            => $site_admin ? LicenseService::state() : null,
			// Merged the way InstallationStatusController does, so the first paint
			// seeds from the same shape the endpoint returns.
			'installationStatus' => $site_admin ? array_merge(
				TrafficmindService::status(),
				DomainState::installation_fields(),
				// A page render carries no X-TM-Scope, so a blog's own screen states
				// its label here, the way api/http.js does on every call after it.
				! is_multisite()
					? InstallationStatusController::source_flags()
					: ( is_network_admin()
						? InstallationStatusController::source_flags( true )
						: PanelScope::acting_as( Scope::SITE, array( InstallationStatusController::class, 'source_flags' ) ) )
			) : null,
			// How many of the network's blogs the edge serves. Only for a screen that
			// manages the network: its one reader, the status strip, renders nowhere
			// else, so a subsite screen gets `null` and nothing about its neighbours.
			'edgeCoverage'       => $site_admin ? $this->edge_coverage() : null,
			// Nested so wp_localize_script() preserves the boolean.
			'vpnPromoBanner'     => Scope::manages_network_here()
				? VpnPromoBannerService::state()
				: array( 'show' => false ),
			'logoUrl'            => $this->asset_url( $assets, 'durabl.svg' ),
			'logoMiniUrl'        => $this->asset_url( $assets, 'durabl-mini.svg' ),
			'assetsUrl'          => $assets['base'],
			// Applied by the app *after* the filename — see `lib/assets.js`.
			'assetSuffix'        => $assets['suffix'],
			// And `?ver=` after that. These files never pass through webpack or
			// wp_enqueue_*, so nothing else versions them: the bundles get a
			// content hash from their .asset.php and WordPress appends it, but a
			// URL the app assembles at runtime is outside both mechanisms and
			// shipped with no version at all. Combined with a static-asset proxy
			// that sends no Cache-Control, that left a replaced logo or flag to
			// heuristic freshness — servable for days without revalidating.
			//
			// The plugin version, not a per-file mtime: the app builds these URLs
			// client-side from a base plus a path, so the server never sees which
			// file is wanted and cannot answer per file the way asset_version()
			// does everywhere it does resolve the path itself. One consequence,
			// accepted: editing an SVG in place does not bust it during
			// development, where the version does not move.
			'assetVersion'       => DURABL_PLUGIN_VERSION,
		);
	}

	/**
	 * Where protection runs, as {@see LocalPipelineSites::known()} answers it — the
	 * one model the dashboard score, the WAF page and the first-run checklist read,
	 * taken without a walk — for a screen that manages a network, else null. Books
	 * the one-off fill of {@see EdgeCoverage} here too: the index is what spares
	 * every network screen the walk, and the operator waiting for the answer is on
	 * this screen.
	 *
	 * @return array{edge:int,total:int}|null
	 */
	private function edge_coverage(): ?array {
		if ( ! is_multisite() || ! Scope::manages_network_here() ) {
			return null;
		}

		EdgeCoverageBackfill::schedule_if_needed();

		return LocalPipelineSites::known();
	}

	/**
	 * URL of a file under `assets/`, in the shape {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter}
	 * may have rewritten: base, path, proxy suffix, then the cache-busting query.
	 *
	 * The JS mirror is `assetUrl()` in `lib/assets.js`; the order of the four
	 * parts is the contract between them, and the query has to come last or the
	 * proxy suffix would land inside it.
	 *
	 * Versioned through {@see self::asset_version()} rather than with the bootstrap's
	 * `assetVersion`: here the server knows which file is being linked, so it can
	 * use that file's own mtime and an edited logo busts immediately. The rule is
	 * the finest-grained version available — per file where the server resolves
	 * the path, the plugin version where only the app does.
	 *
	 * @param array{base:string,suffix:string} $assets Filtered runtime asset shape.
	 * @param string                           $path   Path relative to `assets/`.
	 */
	private function asset_url( array $assets, string $path ): string {
		return $assets['base'] . $path . $assets['suffix']
			. '?ver=' . rawurlencode( self::asset_version( 'assets/' . $path ) );
	}

	/**
	 * Every webpack chunk an entry may share, in load order.
	 *
	 * Keep in sync with the `cacheGroups` names in frontend/webpack.config.js.
	 * A chunk that is configured there but missing here simply never loads and
	 * the page dies on a missing module, so the two lists are one contract —
	 * `frontend/tools/shared-chunk-manifest-plugin.test.js` fails the build on drift.
	 *
	 * *Which* of them a given page needs is {@see self::SHARED_CHUNK_MANIFEST}'s
	 * answer, not this list's: enqueuing all of them everywhere made `settings`
	 * and `tools` download ~890KB of shadow-root stylesheet text they never
	 * inject. This stays the allow-list (a generated file may not name a path of
	 * its own choosing) and the load order.
	 */
	private const SHARED_CHUNKS = array( 'vendor', 'shared-styles', 'geo', 'brand', 'common' );

	/**
	 * The shared chunks that hold translatable strings, and so get a catalogue of
	 * their own ({@see self::set_script_translations()}).
	 *
	 * `common` is the plugin's own code that two or more admin pages import
	 * (frontend/webpack.config.js), `__()` calls included. bin/i18n.sh extracts its
	 * strings under frontend/build/common.js and fails the build on a string
	 * extracted under any other shared chunk, since nothing loads a catalogue for those.
	 * `frontend/tools/shared-chunk-manifest-plugin.test.js` checks that the two lists agree.
	 */
	private const TRANSLATED_SHARED_CHUNKS = array( 'common' );

	/**
	 * Webpack's per-entry map of the shared chunks that entry's runtime requires.
	 * Emitted by `SharedChunkManifestPlugin` in frontend/webpack.config.js.
	 */
	private const SHARED_CHUNK_MANIFEST = 'frontend/build/shared-chunks.php';

	/**
	 * The manifest, or null when this build directory predates it.
	 *
	 * @return array<string, string[]>|null
	 */
	private static function shared_chunk_manifest(): ?array {
		$path = DURABL_PLUGIN_DIR . self::SHARED_CHUNK_MANIFEST;

		if ( ! file_exists( $path ) ) {
			return null;
		}

		$manifest = include $path; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable

		return is_array( $manifest ) ? $manifest : null;
	}

	/**
	 * Which shared chunks this entry's runtime will require, in load order.
	 *
	 * No manifest means an older build directory, where the safe answer is every
	 * chunk: a page handed one it does not need pays bytes, a page missing one it
	 * does need dies on an unresolved module. An entry absent *from* a manifest
	 * that exists shares nothing, which is a real answer rather than a gap.
	 *
	 * Intersected with {@see self::SHARED_CHUNKS} so the generated file can only
	 * ever select from names this class knows, and so load order stays ours.
	 *
	 * @param string                        $build    Entry name (frontend/build/<build>.js).
	 * @param array<string, string[]>|null  $manifest {@see self::shared_chunk_manifest()}.
	 * @return string[]
	 */
	private static function shared_chunks_for( string $build, ?array $manifest ): array {
		$needed = null === $manifest
			? self::SHARED_CHUNKS
			: (array) ( $manifest[ $build ] ?? array() );

		return array_values( array_intersect( self::SHARED_CHUNKS, $needed ) );
	}

	/**
	 * Enqueue the shared webpack chunks and return their script handles.
	 *
	 * Absent files are skipped rather than fatal: a chunk only exists while some
	 * module qualifies for it (webpack's `minChunks`), so a build where nothing
	 * is shared legitimately emits neither, and an older build directory must not
	 * take the admin down.
	 *
	 * A chunk in {@see self::TRANSLATED_SHARED_CHUNKS} (`common`, the plugin's own
	 * shared code) gets its translations like an entry: the catalogue is keyed to
	 * the chunk's own path, frontend/build/<chunk>.js. On WordPress 5.0+ core prints
	 * it into `wp.i18n` before the chunk, and `setLocaleData()` merges it with the
	 * entry's catalogue for the same domain. Below 5.0 it is queued on
	 * `window.durablL10n` before the chunk, and lib/i18n.js drains that queue on
	 * every call. The first call comes after both catalogues are queued: the entry,
	 * whose inline script queues the second, starts only once all its chunks have loaded.
	 *
	 * The other chunks get none. `vendor` is node_modules, which the i18n babel
	 * transform never touches, `shared-styles` is stylesheet text and `geo` is map
	 * data, so none can hold a string by construction; `brand` is our own logo and
	 * icon JSX and is held to it by bin/i18n.sh, which fails the build on a string
	 * extracted under any of the four. See the rule at the top of the webpack config.
	 *
	 * Public for the one build enqueued outside wp-admin
	 * ({@see \Durabl\Plugin\LoginSecurity\CustomerSurface}), which must load its
	 * chunks the same way.
	 *
	 * @param string   $build        Entry name, used to look the chunks up.
	 * @param non-empty-string[] $dependencies Entry dependencies, reused for the chunks.
	 * @param string             $version      Entry version, used when a chunk has none.
	 * @return non-empty-string[] Handles of the chunks that were enqueued.
	 */
	public static function enqueue_shared_chunks( string $build, array $dependencies, string $version ): array {
		$handles = array();

		foreach ( self::shared_chunks_for( $build, self::shared_chunk_manifest() ) as $chunk ) {
			$path = DURABL_PLUGIN_DIR . 'frontend/build/' . $chunk . '.js';

			if ( ! file_exists( $path ) ) {
				continue;
			}

			$asset = file_exists( DURABL_PLUGIN_DIR . 'frontend/build/' . $chunk . '.asset.php' )
				? include DURABL_PLUGIN_DIR . 'frontend/build/' . $chunk . '.asset.php'
				: array( 'version' => $version );

			$handle = self::SLUG_PREFIX . $chunk;

			wp_enqueue_script(
				$handle,
				DURABL_PLUGIN_URL . 'frontend/build/' . $chunk . '.js',
				$dependencies,
				$asset['version'] ?? $version,
				true
			);

			if ( in_array( $chunk, self::TRANSLATED_SHARED_CHUNKS, true ) ) {
				self::set_script_translations( $handle, $chunk );
			}

			$handles[] = $handle;
		}

		return $handles;
	}

	/**
	 * The first WordPress whose own React the page builds run on: 6.2 registers
	 * React 18 under `react`/`react-dom`. Before it core has none (below 5.0) or
	 * React 16/17, which has no `createRoot`.
	 */
	private const CORE_REACT_SINCE = '6.2';

	/**
	 * The React major the bundles are built against (frontend/package.json). Their
	 * bundled `react/jsx-runtime` reads that major's internals the moment it loads,
	 * so core's React is used only while core registers this major — a later one,
	 * from core or from a plugin re-registering `react`, gets the fallback.
	 */
	private const REACT_MAJOR = '18';

	/**
	 * Core's React handle → the fallback registered in its place wherever core's
	 * React does not fit ({@see self::core_react_fits()}): React's own browser build, copied into
	 * frontend/build/react/ by frontend/webpack.config.js, and its dependencies.
	 * Own handles rather than core's names, which 5.0–6.1 already register for
	 * their older React.
	 */
	private const REACT_FALLBACKS = array(
		'react'     => array(
			'handle' => self::SLUG_PREFIX . 'react',
			'file'   => 'frontend/build/react/react.production.min.js',
			'deps'   => array(),
		),
		'react-dom' => array(
			'handle' => self::SLUG_PREFIX . 'react-dom',
			'file'   => 'frontend/build/react/react-dom.production.min.js',
			'deps'   => array( self::SLUG_PREFIX . 'react' ),
		),
	);

	/**
	 * A build's `.asset.php` — the script dependencies and the content-hash version
	 * webpack wrote for it — or the defaults an older build directory falls back to.
	 *
	 * The bundles read React and ReactDOM from the page (frontend/webpack.config.js)
	 * and name core's `react`/`react-dom` handles; where core's React does not fit
	 * (below WordPress 6.2, or another major) those are swapped for the bundled
	 * fallback ({@see self::react_dependencies()}).
	 *
	 * @param string $build Entry name (frontend/build/<build>.js).
	 * @return array{dependencies: non-empty-string[], version: string}
	 */
	public static function build_asset( string $build ): array {
		$path  = DURABL_PLUGIN_DIR . 'frontend/build/' . $build . '.asset.php';
		$asset = file_exists( $path )
			? include $path // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
			: null;

		return array(
			'dependencies' => self::react_dependencies(
				is_array( $asset ) && isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : array()
			),
			'version'      => is_array( $asset ) && isset( $asset['version'] ) ? (string) $asset['version'] : DURABL_PLUGIN_VERSION,
		);
	}

	/**
	 * Core's React handles as they are while core's React fits
	 * ({@see self::core_react_fits()}), and otherwise the fallback copies in their
	 * place, registered on first use.
	 *
	 * @param non-empty-string[] $dependencies A build's script dependencies.
	 * @return non-empty-string[]
	 */
	private static function react_dependencies( array $dependencies ): array {
		if ( self::core_react_fits() ) {
			return $dependencies;
		}

		return array_map(
			/**
			 * The dependency, or the fallback handle registered in its place.
			 *
			 * @param non-empty-string $dependency
			 * @return non-empty-string
			 */
			static function ( string $dependency ): string {
				if ( ! isset( self::REACT_FALLBACKS[ $dependency ] ) ) {
					return $dependency;
				}

				$fallback = self::REACT_FALLBACKS[ $dependency ];
				wp_register_script(
					$fallback['handle'],
					DURABL_PLUGIN_URL . $fallback['file'],
					$fallback['deps'],
					self::asset_version( $fallback['file'] ),
					true
				);

				return $fallback['handle'];
			},
			$dependencies
		);
	}

	/**
	 * Whether core's `react` is the React the bundles run on: WordPress 6.2 or later
	 * (asked first, so an older release never reaches the registry), with `react`
	 * registered at {@see self::REACT_MAJOR}.
	 */
	private static function core_react_fits(): bool {
		if ( ! WpVersion::at_least( self::CORE_REACT_SINCE ) ) {
			return false;
		}

		$react = wp_scripts()->query( 'react', 'registered' );

		return is_object( $react ) && 0 === strpos( (string) $react->ver, self::REACT_MAJOR . '.' );
	}

	/**
	 * Enqueue a page build: its stylesheet, its script with the shared chunks, and its bootstrap data.
	 *
	 * @param non-empty-string     $slug
	 * @param array<string, mixed> $shared_data
	 */
	private function enqueue_page_assets( string $slug, string $build, array $shared_data ): void {
		$base = DURABL_PLUGIN_DIR . 'frontend/build/' . $build;
		$url  = DURABL_PLUGIN_URL . 'frontend/build/' . $build;

		// Self-hosted Inter @font-face, loaded only on Durabl
		// pages (where the React UI renders). Enqueued at the document level
		// so the font set also resolves for text inside Shadow DOM pages —
		// a @font-face declared inside a shadow tree does not apply.
		wp_enqueue_style(
			self::SLUG_PREFIX . 'fonts',
			DURABL_PLUGIN_URL . 'assets/fonts.css',
			array(),
			DURABL_PLUGIN_VERSION
		);

		$asset_file = self::build_asset( $build );

		// Builds that use Shadow DOM pass their CSS URL to JS for injection inside
		// the shadow root. All other builds enqueue CSS normally in <head>.
		$shadow_dom_css_keys = array(
			'analytics'        => 'analyticsCssUrl',
			'crawl-control'    => 'crawlControlCssUrl',
			'caching'          => 'cachingCssUrl',
			'cdn'              => 'cdnCssUrl',
			'dns'              => 'dnsCssUrl',
			'waf'              => 'wafCssUrl',
			'ssl-tls'          => 'sslTlsCssUrl',
			'performance'      => 'performanceCssUrl',
			'ai-bot-detection' => 'aiBotDetectionCssUrl',
			'dashboard'        => 'dashboardCssUrl',
			'scan'             => 'scanCssUrl',
			'ddos-protection'  => 'ddosProtectionCssUrl',
			'login-security'   => 'loginSecurityCssUrl',
			'vpn-security'     => 'vpnSecurityCssUrl',
		);

		if ( file_exists( $base . '.css' ) ) {
			// Versioned off the stylesheet's own mtime, NOT `$asset_file['version']`.
			// That version is webpack's hash of the *JS* entry, so a CSS-only change
			// (a rule edited in a `*.module.css`) re-emits the stylesheet while the
			// hash stays put — the browser then serves the previous file from cache
			// at the same `?ver=` and the edit appears not to have shipped.
			$css_version = self::asset_version( 'frontend/build/' . $build . '.css' );

			if ( isset( $shadow_dom_css_keys[ $build ] ) ) {
				// Shadow DOM builds pass their CSS URL to JS so it can create a
				// <link> inside the shadow root directly (no <head> enqueue needed).
				$shared_data[ $shadow_dom_css_keys[ $build ] ] = $url . '.css?ver=' . rawurlencode( $css_version );
			} else {
				wp_enqueue_style(
					$slug,
					$url . '.css',
					array(),
					$css_version
				);
			}
		}

		if ( file_exists( $base . '.js' ) ) {
			// No `heartbeat` dependency: optimizers deregister it, and WordPress then
			// skips a script whose dependency is missing — a blank screen. The bundle
			// keeps its nonce fresh on its own and uses Heartbeat only when another
			// script has loaded it (lib/nonce.js, AjaxDispatcher::add_nonce()).
			$dependencies = $asset_file['dependencies'];

			// Webpack splits the code pages share into chunks of its own (see
			// frontend/webpack.config.js): `vendor` for node_modules,
			// `shared-styles` for the raw-loaded stylesheet text that the shadow
			// pages inject, `geo` for the world map, `brand` for the logos and
			// icons and `common` for the plugin's own shared code, which brings
			// its own translations. Whichever of them are in *this* entry's chunk graph,
			// the entry cannot run without — enqueue those first and hang the
			// entry off them, which is what fixes the order. Only those: a page
			// that never opens a shadow root has no use for the stylesheet text.
			//
			// The chunks take the entry's dependencies too (React and ReactDOM:
			// `vendor` holds the libraries that import React), so
			// those load ahead of every chunk.
			$dependencies = array_merge(
				self::enqueue_shared_chunks( $build, $dependencies, $asset_file['version'] ),
				$dependencies
			);

			wp_enqueue_script(
				$slug,
				$url . '.js',
				$dependencies,
				$asset_file['version'],
				true
			);
			self::set_script_translations( $slug, $build );
		}

		wp_localize_script( $slug, 'durabl', $shared_data );
	}

	/**
	 * Hand a page build, or a shared chunk that holds strings, its JS translations.
	 *
	 * Loads languages/durabl-<locale>-<md5>.json, where the md5 is over the
	 * script's path relative to the plugin directory ('frontend/build/<build>.js').
	 * That is core's naming, not ours, and it is why the catalogue is extracted from
	 * the built bundles rather than from frontend/src — see bin/i18n.sh.
	 *
	 * On 5.0+ core does it: wp_set_script_translations() prints the catalogue into
	 * `wp.i18n` and makes the script depend on `wp-i18n`, and lib/i18n.js reads it
	 * there. WordPress before 5.0 has neither the function nor the handle, so the
	 * same file is read here and its locale data queued on `window.durablL10n`
	 * ahead of the script, where lib/i18n.js loads it into the bundled copy of
	 * `@wordpress/i18n`. Public for the one build enqueued outside wp-admin
	 * ({@see \Durabl\Plugin\LoginSecurity\CustomerSurface}).
	 *
	 * @param string $handle Script handle of the entry or the shared chunk.
	 * @param string $build  Entry or chunk name (frontend/build/<build>.js).
	 */
	public static function set_script_translations( string $handle, string $build ): void {
		if ( WpVersion::at_least( '5.0' ) && function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( $handle, 'durabl', DURABL_PLUGIN_DIR . 'languages' );
			return;
		}

		$locale_data = self::script_locale_data( $build );

		if ( null === $locale_data ) {
			return;
		}

		// Re-encoded rather than inlined as read: wp_json_encode() escapes `/`, so a
		// translation containing `</script>` cannot close the tag it is printed in.
		wp_add_inline_script(
			$handle,
			'( window.durablL10n = window.durablL10n || [] ).push( ' . wp_json_encode( $locale_data ) . ' );',
			'before'
		);
	}

	/**
	 * The Jed locale data of a build's JSON catalogue, as core's
	 * load_script_textdomain() would find it below WordPress 5.0, or null when
	 * there is none.
	 *
	 * Same file, same order as core: the plugin's own `languages/` first, then a
	 * language pack in `WP_LANG_DIR/plugins/`. The locale is determine_locale()'s
	 * answer below 5.0 (which lacks that function): the account's own in the admin, the
	 * site's on the front end.
	 *
	 * @param string $build Entry name (frontend/build/<build>.js).
	 * @return array<string, mixed>|null
	 */
	private static function script_locale_data( string $build ): ?array {
		$locale = is_admin() ? get_user_locale() : get_locale();
		$file   = 'durabl-' . $locale . '-' . md5( 'frontend/build/' . $build . '.js' ) . '.json';

		foreach ( array( DURABL_PLUGIN_DIR . 'languages/', WP_LANG_DIR . '/plugins/' ) as $dir ) {
			if ( ! is_readable( $dir . $file ) ) {
				continue;
			}

			$json = json_decode( (string) file_get_contents( $dir . $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the plugin or language directory.

			$locale_data = $json['locale_data']['durabl'] ?? $json['locale_data']['messages'] ?? null;

			if ( ! is_array( $locale_data ) ) {
				return null;
			}

			$locale_data['']           = (array) ( $locale_data[''] ?? array() );
			$locale_data['']['domain'] = 'durabl';

			return $locale_data;
		}

		return null;
	}

	private function render_page( string $slug ): void {
		?>
		<div class="wrap">
			<?php // Anchor WordPress admin notices here (core common.js inserts them after .wp-header-end) so they land above the React UI instead of inside it on light-DOM pages (settings, scan, tools). ?>
			<hr class="wp-header-end">
			<div id="<?php echo esc_attr( $slug ); ?>-root"></div>
		</div>
		<?php
	}
}
