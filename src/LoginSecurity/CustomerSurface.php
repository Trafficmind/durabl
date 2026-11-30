<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Admin\Admin;
use Durabl\Plugin\Ajax\AjaxDispatcher;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Renders self-service Passkeys and 2FA outside wp-admin through the account-security bundle.
 *
 * Each section has its own shadow root and uses the existing authenticated account routes.
 * Availability follows installation and role policy, preserving removal of existing methods.
 * Registered only while IntegrationPolicy enables a customer surface.
 */
class CustomerSurface {

	public const SECTION_PASSKEYS = 'passkeys';

	public const SECTION_TWO_FACTOR = 'two_factor';

	/** The account's own details: password and email. Linked, never rendered here. */
	public const SECTION_PROFILE = 'profile';

	public const ENDPOINT_PASSKEYS = 'durabl-passkeys';

	public const ENDPOINT_TWO_FACTOR = 'durabl-2fa';

	/**
	 * The sections this surface renders, mapped to their My Account endpoint — in the
	 * order the menu lists them.
	 */
	public const ENDPOINTS = array(
		self::SECTION_PASSKEYS   => self::ENDPOINT_PASSKEYS,
		self::SECTION_TWO_FACTOR => self::ENDPOINT_TWO_FACTOR,
	);

	public const HANDLE = 'durabl-account-security';

	/** Webpack entry under `frontend/build/`. */
	public const BUILD = 'account-security';

	/** WooCommerce's own "Account details" endpoint key. */
	private const ENDPOINT_PROFILE = 'edit-account';

	/** The admin tab each section is managed on otherwise. */
	private const ADMIN_TABS = array(
		self::SECTION_PASSKEYS   => 'passkeys',
		self::SECTION_TWO_FACTOR => 'my-2fa',
	);

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorService */
	private $two_factor;

	/**
	 * {@see self::available()}'s answers for this request.
	 *
	 * @var array<string, bool> `user:section` => offered
	 */
	private $available = array();

	/** @var bool */
	private $enqueued = false;

	public function __construct(
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	/**
	 * The section for the signed-in account: an empty mount point the bundle fills, a
	 * sign-in link for a visitor, `''` where the section is not offered to this account.
	 *
	 * @param string    $section {@see self::SECTION_PASSKEYS} or {@see self::SECTION_TWO_FACTOR}.
	 * @param bool|null $stacked One column; null takes {@see IntegrationPolicy::stacked_layout()}.
	 */
	public function render( string $section, ?bool $stacked = null ): string {
		if ( ! isset( self::ENDPOINTS[ $section ] ) ) {
			return '';
		}

		if ( ! is_user_logged_in() ) {
			return self::sign_in_link();
		}

		if ( ! $this->available( wp_get_current_user(), $section ) ) {
			return '';
		}

		$this->enqueue();

		return sprintf(
			'<div class="durabl-account" data-durabl-account data-section="%1$s" data-stacked="%2$s"></div>',
			esc_attr( $section ),
			( $stacked ?? IntegrationPolicy::stacked_layout() ) ? '1' : '0'
		);
	}

	/**
	 * Whether `$section` is offered to `$user`: global and role policy allow it, or
	 * existing credentials remain manageable, as on the admin tabs.
	 */
	public function available( \WP_User $user, string $section ): bool {
		$key = $user->ID . ':' . $section;

		if ( ! isset( $this->available[ $key ] ) ) {
			$this->available[ $key ] = $this->decide( $user, $section );
		}

		return $this->available[ $key ];
	}

	private function decide( \WP_User $user, string $section ): bool {
		if ( self::SECTION_PASSKEYS === $section ) {
			return ( PasskeyPolicy::passkeys_enabled()
				&& MethodPolicy::DISABLED !== MethodPolicy::for_user( PasskeyPolicy::OPTION_ROLES, $user ) )
				|| $this->passkeys->count_for_user( $user->ID ) > 0;
		}

		if ( self::SECTION_TWO_FACTOR === $section ) {
			return ( TwoFactorPolicy::two_factor_enabled()
				&& MethodPolicy::DISABLED !== MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, $user ) )
				|| $this->two_factor->is_enabled( $user->ID );
		}

		return false;
	}

	/**
	 * Whether `$user` manages its methods from My Account: the entries are effective on
	 * this blog and the account does not administer it.
	 */
	public static function uses_account_page( \WP_User $user ): bool {
		return IntegrationPolicy::woocommerce_active()
			&& IntegrationPolicy::account_menus()
			&& ! user_can( $user, 'manage_options' );
	}

	/**
	 * Where `$user` manages `$section`: the My Account endpoint while
	 * {@see self::uses_account_page()}, the admin screen otherwise. A shortcode page is
	 * never the answer — there is no way to know which page carries it.
	 *
	 * @param string $section A section constant.
	 */
	public static function manage_url( \WP_User $user, string $section ): string {
		if ( self::uses_account_page( $user ) && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$endpoint = self::SECTION_PROFILE === $section ? self::ENDPOINT_PROFILE : ( self::ENDPOINTS[ $section ] ?? '' );

			if ( '' !== $endpoint ) {
				return (string) wc_get_account_endpoint_url( $endpoint );
			}
		}

		if ( isset( self::ADMIN_TABS[ $section ] ) ) {
			return admin_url( 'admin.php?page=durabl-login-security&subpage=' . self::ADMIN_TABS[ $section ] );
		}

		return admin_url( 'profile.php' );
	}

	/** A link to the login form that comes back to this page. */
	public static function sign_in_link(): string {
		return sprintf(
			'<p class="durabl-account-sign-in"><a href="%1$s">%2$s</a></p>',
			esc_url( wp_login_url( self::current_url() ) ),
			esc_html__( 'Sign in to manage your account security', 'durabl' )
		);
	}

	/** The URL being served, or the home page when it does not belong to this site. */
	private static function current_url(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against this site's hosts below.
		$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against this site's hosts below.
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';

		return (string) wp_validate_redirect(
			esc_url_raw( ( is_ssl() ? 'https://' : 'http://' ) . $host . $path ),
			home_url( '/' )
		);
	}

	/**
	 * The bundle, once per request, in the footer — the way `Admin` enqueues a page build:
	 * its `.asset.php` dependencies and version, only the shared chunks its own graph
	 * carries, its stylesheet handed to the bundle for the shadow roots, its translations.
	 */
	private function enqueue(): void {
		if ( $this->enqueued ) {
			return;
		}

		$this->enqueued = true;

		if ( ! file_exists( DURABL_PLUGIN_DIR . 'frontend/build/' . self::BUILD . '.js' ) ) {
			return;
		}

		$asset        = Admin::build_asset( self::BUILD );
		$dependencies = $asset['dependencies'];

		// No `heartbeat` dependency, as on the admin screens (Admin::enqueue_page_assets()):
		// the bundle refreshes its nonce without it.
		$dependencies = array_merge(
			Admin::enqueue_shared_chunks( self::BUILD, $dependencies, $asset['version'] ),
			$dependencies
		);

		// The @font-face set has to be declared on the document to apply inside a shadow root.
		wp_enqueue_style( 'durabl-fonts', DURABL_PLUGIN_URL . 'assets/fonts.css', array(), DURABL_PLUGIN_VERSION );
		wp_enqueue_script( self::HANDLE, DURABL_PLUGIN_URL . 'frontend/build/' . self::BUILD . '.js', $dependencies, $asset['version'], true );
		Admin::set_script_translations( self::HANDLE, self::BUILD );
		wp_localize_script( self::HANDLE, 'durabl', self::bootstrap() );
	}

	/**
	 * The `window.durabl` payload: the AJAX credentials and what the two sections need
	 * to know about this page. Nothing the admin bootstrap carries beyond that.
	 *
	 * `scope` is the label every call states on `X-TM-Scope`: on a network the REST door
	 * refuses a call that states none ({@see \Durabl\Plugin\Client\PanelScope::denied()}),
	 * and a front-end page is one blog's, so it is `site` — the narrowest label, which no
	 * account can be refused.
	 *
	 * @return array<string, mixed>
	 */
	public static function bootstrap(): array {
		$css = DURABL_PLUGIN_DIR . 'frontend/build/' . self::BUILD . '.css';
		$url = file_exists( $css )
			? DURABL_PLUGIN_URL . 'frontend/build/' . self::BUILD . '.css?ver=' . rawurlencode( Admin::asset_version( 'frontend/build/' . self::BUILD . '.css' ) )
			: '';

		return array(
			// Relative for the reason `ShopLoginScript::config()`'s pre-check is: the page is
			// served on `home_url()`'s origin, which need not be `siteurl`'s.
			'ajaxUrl'               => admin_url( 'admin-ajax.php', 'relative' ),
			'nonce'                 => wp_create_nonce( AjaxDispatcher::NONCE ),
			'assetsUrl'             => DURABL_PLUGIN_URL . 'assets/',
			// Sent the way every bootstrap flag is: '1' or ''.
			'canManageSite'         => '',
			'scope'                 => is_multisite() ? Scope::SITE : '',
			'accountSecurityCssUrl' => $url,
			'accountSecurity'       => array(
				'stacked'             => IntegrationPolicy::stacked_layout(),
				// Whether this page's host can run a passkey ceremony at all.
				'passkeyRegistration' => PasskeyPolicy::host_is_ceremony_origin( self::page_host() ),
				// Only for someone who can act on it: the settings live in the network admin.
				'settingsUrl'         => Scope::permitted( Scope::NETWORK )
					? Scope::admin_url( Scope::NETWORK, 'admin.php?page=durabl-login-security&subpage=settings' )
					: '',
			),
		);
	}

	/** The host the front end is served on: the blog's `home_url()`. */
	private static function page_host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) ? $host : '';
	}
}
