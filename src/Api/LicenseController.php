<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\AddonCatalogService;
use Durabl\Plugin\Service\LicenseService;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /durabl/v1/license — connection flags + the local per-installation
 *                                license snapshot (`is_premium`, feature keys
 *                                and subscription lifecycle), read from options.
 * POST /durabl/v1/license/activate — activate a subscription from a license
 *                                key: the service forwards it to the platform
 *                                and, on a confirmed key, refreshes the snapshot.
 * GET  /durabl/v1/license/subscriptions — the account's subscription
 *                                inventory (owned + held-by-key) for the
 *                                management screen; `{ subscriptions: [...],
 *                                active_licenses: [...] }`.
 * POST /durabl/v1/license/subscriptions/activate — bind a free seat of an
 *                                owned subscription to this site (keyless
 *                                self-service) by `subscription_uuid`.
 * POST /durabl/v1/license/subscriptions/switch — atomically replace this
 *                                site's current binding with a free seat of
 *                                another owned subscription.
 * POST /durabl/v1/license/sync — re-read this installation's snapshot from
 *                                the panel and return it; the checkout return,
 *                                where the seat was bound by a webhook and no
 *                                local action can refresh it. Once per return.
 * POST /durabl/v1/license/deactivate — release this site's seat, clearing
 *                                the local license snapshot.
 * GET  /durabl/v1/license/addons — the panel's add-on catalog (cached), which
 *                                names the add-on behind a locked screen.
 *
 * There is no local tier — "paid" is a non-empty resolved capability set. The snapshot is populated elsewhere (see {@see LicenseService}), so
 * GET remains a cheap local read — `sync` is the deliberate exception, throttled
 * service-side and only called on a checkout return. The frontend seeds GET from
 * the per-page bootstrap and treats that value as fresh for 60 seconds. The
 * subscription reads/writes proxy the account-scoped panel lifecycle endpoints —
 * only `subscription_uuid` travels back for lifecycle operations.
 */
class LicenseController extends RestController {

	/** The most add-ons an order names; the panel refuses more. */
	private const MAX_FEATURE_IDS = 20;

	/** @var LicenseService */
	private $service;

	/** @var AddonCatalogService */
	private $catalog;

	public function __construct( LicenseService $service, AddonCatalogService $catalog ) {
		$this->service = $service;
		$this->catalog = $catalog;
		parent::__construct();
		$this->rest_base = 'license';
	}

	public function register_routes(): void {
		$site = $this->require_all();

		// One subscription serves the whole network, so binding, switching,
		// cancelling and releasing it are scoped. `GET /license` and `/sync` are
		// not: they only read the snapshot, and every page mounts on them.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		// The subscription is addressed by the panel's UUID. Declared once so every
		// route uses the same grammar.
		$subscription_uuid_arg = static function (): array {
			return array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => static function ( $value ): bool {
					return is_string( $value ) && 1 === preg_match( '/' . LicenseService::UUID_PATTERN . '/', $value );
				},
			);
		};

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/activate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'activate_license' ),
					'permission_callback' => $network,
					'args'                => array(
						'key' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Site reach: the catalog is names and prices the account sees anyway, and
		// a locked screen on a subsite names the same add-on.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/addons',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_addons' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_subscriptions' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions/activate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'activate_subscription' ),
					'permission_callback' => $network,
					'args'                => array(
						'subscription_uuid' => $subscription_uuid_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions/switch',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'switch_subscription' ),
					'permission_callback' => $this->require_all(
						Scope::requires( Scope::NETWORK ),
						InstallationTokenState::require_connection_owner( 'subscription_switch_from_copy' )
					),
					'args'                => array(
						'subscription_uuid' => $subscription_uuid_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_subscription' ),
					'permission_callback' => $this->require_all(
						Scope::requires( Scope::NETWORK ),
						InstallationTokenState::require_connection_owner( 'subscription_cancel_from_copy' )
					),
					'args'                => array(
						'subscription_uuid' => $subscription_uuid_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/subscriptions/resume',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resume_subscription' ),
					'permission_callback' => $network,
					'args'                => array(
						'subscription_uuid' => $subscription_uuid_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sync',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'sync' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/deactivate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'deactivate_license' ),
					'permission_callback' => $this->require_all(
						Scope::requires( Scope::NETWORK ),
						InstallationTokenState::require_connection_owner( 'license_deactivation_from_copy' )
					),
				),
			)
		);

		$interval_arg = array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => static function ( $value ): bool {
				return in_array( $value, LicenseService::BILLING_INTERVALS, true );
			},
		);

		// Whole positive ids only ("1.9" or "1e2" are not ids), at most as many
		// as the panel takes, each once.
		$feature_ids_arg = array(
			'type'              => 'array',
			'required'          => true,
			'validate_callback' => static function ( $value ): bool {
				if ( ! is_array( $value ) || array() === $value || count( $value ) > self::MAX_FEATURE_IDS ) {
					return false;
				}
				foreach ( $value as $id ) {
					if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
						return false;
					}
				}
				return true;
			},
			'sanitize_callback' => static function ( $value ): array {
				return array_values( array_unique( array_map( 'intval', (array) $value ) ) );
			},
		);

		$text_arg = array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		);

		// The panel's own limit on the buyer's postal code and VAT ID. The argument
		// has its own sanitize_callback, so WordPress checks the schema only through
		// an explicit validate_callback.
		$tax_text_arg = $text_arg + array(
			'maxLength'         => 32,
			'validate_callback' => 'rest_validate_request_arg',
		);

		// A Stripe SetupIntent id; a trial confirmed without one sends none.
		$setup_intent_arg = static function ( bool $required ) use ( $text_arg ): array {
			return array(
				'type'              => 'string',
				'required'          => $required,
				'default'           => '',
				'validate_callback' => static function ( $value ) use ( $required ): bool {
					return is_string( $value )
						&& ( ( ! $required && '' === $value ) || 1 === preg_match( '/\Aseti_[A-Za-z0-9_]{1,250}\z/', $value ) );
				},
				'sanitize_callback' => $text_arg['sanitize_callback'],
			);
		};

		// The buyer's country, ISO 3166-1 alpha-2.
		$country_arg = static function ( bool $required ): array {
			return array(
				'type'              => 'string',
				'required'          => $required,
				'validate_callback' => static function ( $value ) use ( $required ): bool {
					return is_string( $value ) && ( ( ! $required && '' === $value ) || 1 === preg_match( '/\A[A-Za-z]{2}\z/', $value ) );
				},
				'sanitize_callback' => static function ( $value ): string {
					return strtoupper( (string) $value );
				},
			);
		};

		// Where the buyer is taxed; the panel checks the rest.
		$checkout_args = array(
			'feature_ids'      => $feature_ids_arg,
			'billing_interval' => $interval_arg,
			'country'          => $country_arg( true ),
			'postal_code'      => $tax_text_arg,
			'vat_id'           => $tax_text_arg,
		);

		$change_args = array(
			'subscription_uuid' => $subscription_uuid_arg(),
			'feature_ids'       => $feature_ids_arg,
			'billing_interval'  => $interval_arg,
		);

		$by_subscription = array( 'subscription_uuid' => $subscription_uuid_arg() );

		// The plan a held change asked for, so the panel can tell a change it no
		// longer holds: a comma-separated list of whole ids (a GET carries no array).
		$change_status_args = $by_subscription + array(
			'feature_ids'      => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => static function ( $value ): bool {
					return is_string( $value )
						&& ( '' === $value || 1 === preg_match( '/\A[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,' . ( self::MAX_FEATURE_IDS - 1 ) . '}\z/', $value ) );
				},
			),
			'billing_interval' => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => static function ( $value ): bool {
					return '' === $value || in_array( $value, LicenseService::BILLING_INTERVALS, true );
				},
			),
		);

		// A copy of the site shares the original's token: it may look, not buy or change.
		$purchase = $this->require_all(
			Scope::requires( Scope::NETWORK ),
			InstallationTokenState::require_connection_owner( 'subscription_purchase_from_copy' )
		);
		$change   = $this->require_all(
			Scope::requires( Scope::NETWORK ),
			InstallationTokenState::require_connection_owner( 'subscription_change_from_copy' )
		);

		// One registration for both verbs: the route permission matrix reads one config per path.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/checkout',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'checkout' ),
					'permission_callback' => $network,
					// The country prices a site with no account in its currency.
					'args'                => array(
						'billing_interval' => $interval_arg,
						'country'          => $country_arg( false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_checkout' ),
					'permission_callback' => $purchase,
					'args'                => $checkout_args,
				),
			)
		);
		$this->route( '/checkout/preview', \WP_REST_Server::CREATABLE, 'preview_checkout', $network, $checkout_args );
		$this->route(
			'/checkout/complete',
			\WP_REST_Server::CREATABLE,
			'complete_checkout',
			$purchase,
			array(
				'subscription_uuid' => $subscription_uuid_arg(),
				'setup_intent_id'   => $setup_intent_arg( false ),
			)
		);
		$this->route( '/checkout/status', \WP_REST_Server::READABLE, 'checkout_status', $network, $by_subscription );
		$this->route( '/checkout/receipt', \WP_REST_Server::READABLE, 'checkout_receipt', $network, $by_subscription );
		$this->route( '/subscriptions/change', \WP_REST_Server::CREATABLE, 'change_subscription', $change, $change_args );
		$this->route( '/subscriptions/change/preview', \WP_REST_Server::CREATABLE, 'preview_change', $network, $change_args );
		$this->route( '/subscriptions/change/status', \WP_REST_Server::READABLE, 'change_status', $network, $change_status_args );
		$this->route( '/subscriptions/change/cancel-scheduled', \WP_REST_Server::CREATABLE, 'cancel_scheduled_change', $change, $by_subscription );
		$this->route( '/subscriptions/card', \WP_REST_Server::CREATABLE, 'start_card_change', $change, $by_subscription );
		$this->route(
			'/subscriptions/card/complete',
			\WP_REST_Server::CREATABLE,
			'complete_card_change',
			$change,
			array(
				'subscription_uuid' => $subscription_uuid_arg(),
				'setup_intent_id'   => $setup_intent_arg( true ),
			)
		);
	}

	/**
	 * Register one route of this controller.
	 *
	 * @param callable(): (bool|\WP_Error) $permission Who may call it.
	 * @param array<string, mixed>          $args       Its arguments.
	 */
	private function route( string $path, string $methods, string $callback, callable $permission, array $args ): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . $path,
			array(
				array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $permission,
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * GET /license — the current cached state, no live panel call.
	 */
	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->shape(), 200 );
	}

	/**
	 * POST /license/activate — hand the entered key to the service, which
	 * forwards it to the platform and, on a confirmed key, refreshes
	 * entitlements. On failure the service's `WP_Error` (with its 400/422/upstream
	 * status) is returned verbatim; on success the refreshed license state is
	 * returned so the frontend can flip the premium indicator without a
	 * follow-up read.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function activate_license( $request ) {
		$result = $this->service->activate_license( (string) $request->get_param( 'key' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $this->shape(), 200 );
	}

	/**
	 * GET /license/addons — `{ addons: [...] }`, the cached panel catalog; an empty
	 * list when the site is not connected or the panel could not be read.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_addons( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( array( 'addons' => $this->catalog->catalog() ), 200 );
	}

	/**
	 * GET /license/subscriptions — the account screen payload, shaped by the panel.
	 * Returns `{ subscriptions: [...], active_licenses: [...] }` — empty lists when
	 * the site isn't connected, or the service's `WP_Error` (502/upstream status)
	 * when the panel is unreachable.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_subscriptions( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->service->subscriptions();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /license/subscriptions/activate — bind a free seat of an owned
	 * subscription to this site (keyless self-service). On failure the service's
	 * `WP_Error` (400/422/upstream status) is returned verbatim; on success the
	 * refreshed license state is returned so the frontend can flip the premium
	 * indicator without a follow-up read (subscriptions are re-fetched client-side).
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function activate_subscription( $request ) {
		$result = $this->service->activate_subscription( (string) $request->get_param( 'subscription_uuid' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $this->shape(), 200 );
	}

	/**
	 * POST /license/subscriptions/switch — atomically replace this site's
	 * current binding with another owned subscription. The service preserves
	 * local entitlements on failure; on success the refreshed license state is
	 * returned for the frontend cache.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function switch_subscription( $request ) {
		$result = $this->service->switch_subscription( (string) $request->get_param( 'subscription_uuid' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $this->shape(), 200 );
	}

	/**
	 * POST /license/subscriptions/cancel — schedule an owned subscription to end
	 * at the current period end. Entitlements don't change until then, so the
	 * license state isn't reshaped; the frontend re-fetches subscriptions to pick
	 * up the pending-cancellation flag. On failure the service's `WP_Error`
	 * (400/upstream status) is returned verbatim.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_subscription( $request ) {
		$result = $this->service->cancel_subscription( (string) $request->get_param( 'subscription_uuid' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array( 'cancel_at_period_end' => true ), 200 );
	}

	/**
	 * POST /license/subscriptions/resume — clear a pending end-of-period
	 * cancellation so the subscription renews. Mirrors {@see self::cancel_subscription()}.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resume_subscription( $request ) {
		$result = $this->service->resume_subscription( (string) $request->get_param( 'subscription_uuid' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array( 'cancel_at_period_end' => false ), 200 );
	}

	/**
	 * POST /license/sync — the one read that pulls the license live instead of
	 * serving the cached option, for state this site never mutated itself: after a
	 * checkout the panel binds the seat from a Stripe webhook, so nothing local
	 * knows to refresh — and the same is true of any plan change made on the panel.
	 * Two callers, both in the background: the returning Settings page, and every
	 * admin page load on a screen that manages the network — at most once a minute
	 * per browser, except a premium-gated page, which always syncs
	 * (`lib/licenseSync.js`) —
	 * the fallback for a webhook that did not arrive, which would otherwise leave
	 * the snapshot stale until the hourly heartbeat.
	 * Returns the same shape as `GET /license` (throttled service-side, so a burst
	 * can't turn into one panel call per request), and never errors — an unreachable
	 * panel just returns the last-known state.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function sync( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->sync(), 200 );
	}

	/**
	 * POST /license/deactivate — release this site's seat (frees it for reuse
	 * elsewhere; the key is preserved). On failure the service's `WP_Error`
	 * (502/upstream status) is returned verbatim; on success the refreshed
	 * license state is returned so the premium indicator drops immediately.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function deactivate_license( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->service->deactivate_license();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $this->shape(), 200 );
	}

	/**
	 * GET /license/checkout — the checkout catalog of an interval; on a site with
	 * no account, in the currency of the buyer's `country`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function checkout( $request ) {
		return self::answer(
			$this->service->checkout(
				(string) $request->get_param( 'billing_interval' ),
				(string) $request->get_param( 'country' )
			)
		);
	}

	/**
	 * POST /license/checkout/preview — the order summary of a purchase.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_checkout( $request ) {
		return self::answer(
			$this->service->preview_checkout(
				(array) $request->get_param( 'feature_ids' ),
				(string) $request->get_param( 'billing_interval' ),
				self::tax( $request )
			)
		);
	}

	/**
	 * POST /license/checkout — start a purchase.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_checkout( $request ) {
		return self::answer(
			$this->service->create_checkout(
				(array) $request->get_param( 'feature_ids' ),
				(string) $request->get_param( 'billing_interval' ),
				self::tax( $request )
			)
		);
	}

	/**
	 * POST /license/checkout/complete — finish a trial purchase.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_checkout( $request ) {
		return self::answer(
			$this->service->complete_checkout(
				(string) $request->get_param( 'subscription_uuid' ),
				(string) $request->get_param( 'setup_intent_id' )
			)
		);
	}

	/**
	 * GET /license/checkout/status — the state of a purchase after its payment.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function checkout_status( $request ) {
		return self::answer( $this->service->checkout_status( (string) $request->get_param( 'subscription_uuid' ) ) );
	}

	/**
	 * GET /license/checkout/receipt — what a purchase was paid with.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function checkout_receipt( $request ) {
		return self::answer( $this->service->checkout_receipt( (string) $request->get_param( 'subscription_uuid' ) ) );
	}

	/**
	 * POST /license/subscriptions/change/preview — what a change costs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_change( $request ) {
		return self::answer(
			$this->service->preview_change(
				(string) $request->get_param( 'subscription_uuid' ),
				(array) $request->get_param( 'feature_ids' ),
				(string) $request->get_param( 'billing_interval' )
			)
		);
	}

	/**
	 * POST /license/subscriptions/change — change a subscription's add-ons or interval.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function change_subscription( $request ) {
		return self::answer(
			$this->service->change(
				(string) $request->get_param( 'subscription_uuid' ),
				(array) $request->get_param( 'feature_ids' ),
				(string) $request->get_param( 'billing_interval' )
			)
		);
	}

	/**
	 * POST /license/subscriptions/change/cancel-scheduled — drop a switch of the
	 * billing period that waits for the end of the paid period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_scheduled_change( $request ) {
		return self::answer( $this->service->cancel_scheduled_change( (string) $request->get_param( 'subscription_uuid' ) ) );
	}

	/**
	 * GET /license/subscriptions/change/status — whether a held change is applied.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function change_status( $request ) {
		$feature_ids = (string) $request->get_param( 'feature_ids' );

		return self::answer(
			$this->service->change_status(
				(string) $request->get_param( 'subscription_uuid' ),
				'' === $feature_ids ? array() : array_map( 'intval', explode( ',', $feature_ids ) ),
				(string) $request->get_param( 'billing_interval' )
			)
		);
	}

	/**
	 * POST /license/subscriptions/card — open a card change.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_card_change( $request ) {
		return self::answer( $this->service->start_card_change( (string) $request->get_param( 'subscription_uuid' ) ) );
	}

	/**
	 * POST /license/subscriptions/card/complete — make the confirmed card the subscription's.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_card_change( $request ) {
		return self::answer(
			$this->service->complete_card_change(
				(string) $request->get_param( 'subscription_uuid' ),
				(string) $request->get_param( 'setup_intent_id' )
			)
		);
	}

	/**
	 * The buyer's tax details of a checkout request.
	 *
	 * @param \WP_REST_Request $request
	 * @return array<string, string>
	 */
	private static function tax( $request ): array {
		return array(
			'country'     => (string) $request->get_param( 'country' ),
			'postal_code' => (string) $request->get_param( 'postal_code' ),
			'vat_id'      => (string) $request->get_param( 'vat_id' ),
		);
	}

	/**
	 * A service result as the REST answer.
	 *
	 * @param array<string, mixed>|\WP_Error $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function answer( $result ) {
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Response shape shared by GET and activate — delegated to
	 * {@see LicenseService::state()} so the REST payload and the admin
	 * bootstrap (`window.durabl.license`) can never drift:
	 * `has_installation_token` whether an installation token is stored,
	 * `reconnect_required` whether that token was rejected and needs reconnect,
	 * `is_premium` whether the resolved feature set holds at least one capability,
	 * `features` and `feature_names` for the current binding, and `subscription`
	 * as the local `{status,is_live,trial_ends_at}` lifecycle snapshot
	 * (`trial_ends_at` is a canonical UTC RFC 3339 string on a `trialing` binding,
	 * `null` otherwise — never the paid-period end, see
	 * {@see \Durabl\Plugin\Access\SubscriptionState}).
	 *
	 * @return array{has_installation_token: bool, reconnect_required: bool, is_premium: bool, features: string[], feature_names: string[], subscription: array{status:string,is_live:bool,trial_ends_at:string|null}|null, held_by_another_account: bool}
	 */
	private function shape(): array {
		return LicenseService::state();
	}
}
