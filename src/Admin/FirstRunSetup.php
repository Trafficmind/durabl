<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Lifecycle\Activator;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Service\ConsentAcceptAllService;

defined( 'ABSPATH' ) || exit;

class FirstRunSetup {

	public const PAGE_SLUG = 'durabl-setup';
	public const ACTION    = 'durabl_accept_all';
	public const CANCEL    = 'durabl_cancel_setup';

	/** @var ConsentAcceptAllService */
	private $consents;

	/** @var string|false */
	private $page_hook = '';

	public function __construct( ConsentAcceptAllService $consents ) {
		$this->consents = $consents;
	}

	public function register(): void {
		add_action( 'admin_init', array( $this, 'redirect_to_setup' ), 0 );
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'network_admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'accept_all' ) );
		add_action( 'admin_post_' . self::CANCEL, array( $this, 'cancel' ) );
	}

	/**
	 * `admin_init`: send the administrator to the first-run setup, once after activation
	 * and on every plugin screen while the setup is required.
	 *
	 * Only an interactive admin screen is redirected: a request that no browser follows
	 * neither redirects nor consumes the one-time activation flag. Those are WP-CLI, whose
	 * 3.x runs the `plugin` and `theme` commands in an admin context that fires
	 * `admin_init` (the redirect's `exit` ended `wp plugin deactivate` with status 0 before
	 * it deactivated anything), and AJAX requests, which fire `admin_init` from
	 * `admin-ajax.php`. A form post (POST or `admin-post.php`) keeps the flag
	 * ({@see self::activation_redirect_allowed()}).
	 */
	public function redirect_to_setup(): void {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_ajax() ) {
			return;
		}

		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		$activation_redirect = (bool) NetworkOptions::get( Activator::OPTION_SETUP_REDIRECT, false )
			&& self::activation_redirect_allowed();
		if ( $activation_redirect ) {
			NetworkOptions::delete( Activator::OPTION_SETUP_REDIRECT );
		}

		$setup_required = (bool) NetworkOptions::get( Activator::OPTION_SETUP_REQUIRED, false );
		if ( self::is_setup_screen() && ! $setup_required ) {
			wp_safe_redirect( self::page_url( 'durabl-dashboard' ) );
			exit;
		}

		if (
			( ! $activation_redirect && ! Admin::is_plugin_screen() )
			|| self::is_setup_screen()
			|| ! $setup_required
		) {
			return;
		}

		wp_safe_redirect( self::page_url( self::PAGE_SLUG ) );
		exit;
	}

	public function register_page(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! (bool) NetworkOptions::get( Activator::OPTION_SETUP_REQUIRED, false ) ) {
			return;
		}

		$this->page_hook = add_submenu_page(
			'',
			__( 'Welcome to Durabl', 'durabl' ),
			__( 'Welcome to Durabl', 'durabl' ),
			Scope::menu_capability( Scope::NETWORK ),
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		$this->require_capability();
		echo '<div id="durabl-setup-root"></div>';
	}

	public function enqueue_assets( string $hook ): void {
		if ( '' === $this->page_hook || $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style(
			'durabl-fonts',
			DURABL_PLUGIN_URL . 'assets/fonts.css',
			array(),
			Admin::asset_version( 'assets/fonts.css' )
		);

		if ( file_exists( DURABL_PLUGIN_DIR . 'frontend/build/setup.css' ) ) {
			wp_enqueue_style(
				self::PAGE_SLUG,
				DURABL_PLUGIN_URL . 'frontend/build/setup.css',
				array(),
				Admin::asset_version( 'frontend/build/setup.css' )
			);
		}

		if ( ! file_exists( DURABL_PLUGIN_DIR . 'frontend/build/setup.js' ) ) {
			return;
		}

		$asset        = Admin::build_asset( 'setup' );
		$dependencies = array_merge(
			Admin::enqueue_shared_chunks( 'setup', $asset['dependencies'], $asset['version'] ),
			$asset['dependencies']
		);

		wp_enqueue_script(
			self::PAGE_SLUG,
			DURABL_PLUGIN_URL . 'frontend/build/setup.js',
			$dependencies,
			$asset['version'],
			true
		);
		Admin::set_script_translations( self::PAGE_SLUG );
		wp_localize_script(
			self::PAGE_SLUG,
			'durablSetup',
			array(
				'action'       => self::ACTION,
				'nonce'        => wp_create_nonce( self::ACTION ),
				'cancelAction' => self::CANCEL,
				'cancelNonce'  => wp_create_nonce( self::CANCEL ),
				'adminPostUrl' => admin_url( 'admin-post.php' ),
			)
		);
	}

	public function accept_all(): void {
		$this->require_capability();
		check_admin_referer( self::ACTION );

		if ( ! (bool) NetworkOptions::get( Activator::OPTION_SETUP_REQUIRED, false ) ) {
			wp_safe_redirect( self::page_url( 'durabl-dashboard' ) );
			exit;
		}

		$terms   = isset( $_POST['terms_accepted'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['terms_accepted'] ) );
		$privacy = isset( $_POST['privacy_accepted'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['privacy_accepted'] ) );
		if ( ! $terms || ! $privacy ) {
			wp_die(
				esc_html__( 'Review and accept the Terms of Service and Privacy Policy to continue', 'durabl' ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}

		$result = $this->consents->accept_all();
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
			if ( $status < 400 || $status > 599 ) {
				$status = 500;
			}

			wp_die(
				esc_html( $result->get_error_message() ),
				'',
				array(
					'response'  => intval( $status ),
					'back_link' => true,
				)
			);
		}

		NetworkOptions::delete( Activator::OPTION_SETUP_REQUIRED );

		// After the marker is gone, so the jobs booked here find the acceptance when they run.
		SetupConsent::start_deferred_jobs();

		wp_safe_redirect( self::page_url( 'durabl-dashboard' ) );
		exit;
	}

	/**
	 * "Cancel installation": deactivates the plugin and returns to the Plugins screen.
	 * The setup marker stays and the one-time redirect is armed again, so the next
	 * activation, which is no fresh install any more, opens the setup at once. The
	 * marker also keeps the downloads that wait for the acceptance from running after a
	 * reactivation ({@see SetupConsent}).
	 */
	public function cancel(): void {
		$this->require_capability();
		$deactivate_capability = Scope::network_installation() ? 'manage_network_plugins' : 'activate_plugins';
		if ( ! current_user_can( $deactivate_capability ) ) {
			wp_die(
				esc_html__( 'You do not have permission to deactivate plugins', 'durabl' ),
				'',
				array( 'response' => 403 )
			);
		}
		check_admin_referer( self::CANCEL );

		if ( ! (bool) NetworkOptions::get( Activator::OPTION_SETUP_REQUIRED, false ) ) {
			wp_safe_redirect( self::page_url( 'durabl-dashboard' ) );
			exit;
		}

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		NetworkOptions::update( Activator::OPTION_SETUP_REDIRECT, true, true );
		deactivate_plugins( DURABL_PLUGIN_BASENAME, false, Scope::network_installation() );
		wp_safe_redirect( Scope::admin_url( Scope::NETWORK, 'plugins.php?deactivate=true' ) );
		exit;
	}

	private function require_capability(): void {
		if ( Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		wp_die(
			esc_html__( 'You do not have permission to access this page', 'durabl' ),
			'',
			array( 'response' => 403 )
		);
	}

	private static function activation_redirect_allowed(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: '';
		if ( 'GET' !== $method || 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only request gating; the activation flag remains untouched.
		$activate_multi = isset( $_GET['activate-multi'] ) && is_string( $_GET['activate-multi'] ) ? sanitize_text_field( wp_unslash( $_GET['activate-multi'] ) ) : '';

		return 'true' !== $activate_multi;
	}

	private static function is_setup_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only comparison with a fixed slug.
		return isset( $_GET['page'] ) && self::PAGE_SLUG === $_GET['page'];
	}

	private static function page_url( string $slug ): string {
		return Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . $slug );
	}
}
