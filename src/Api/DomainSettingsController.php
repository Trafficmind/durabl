<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\DomainSettingsService;

defined( 'ABSPATH' ) || exit;

class DomainSettingsController extends RestController {

	/** @var DomainSettingsService */
	private $service;

	public function __construct( DomainSettingsService $service ) {
		parent::__construct();
		$this->rest_base = 'domain-settings';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$site = $this->require_all();
		// Binding and unlinking move the network's single domain. The GET stays
		// role-only — Analytics and WAF read the current domain off it.
		//
		// The `/cache` pair is the network's too: the flag it carries switches the
		// rewriter that emits the shared edge host on every blog, and the screen that
		// owns it is the network admin's ({@see \Durabl\Plugin\Admin\Admin::pages()}
		// declares Caching `NETWORK`). It takes the reach condition **without** the
		// entitlement, exactly like the CDN off-switches: gating the *off* direction on a
		// subscription would make a downgrade unrecoverable, with the site still rewriting
		// to an edge the account no longer pays for and the only control answering 402.
		// The enable direction re-checks the feature below the route, in
		// {@see \Durabl\Plugin\Service\DomainSettingsService::set_cache_enabled()}.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );
		// Registering a domain requires the edge capability (Edge Protection) —
		// matches the panel's gate on /connect-domain. DELETABLE stays
		// feature-ungated so a lapsed installation still reaches the service,
		// which asks the panel first (it serves /disconnect-domain to a lapsed
		// installation) and returns any refusal instead of unlinking locally.
		$core_gate = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::EDGE ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $site,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $core_gate,
					'args'                => array(
						'domain' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'force'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $this->require_all(
						Scope::requires( Scope::NETWORK ),
						InstallationTokenState::require_connection_owner( 'domain_unlink_from_copy' )
					),
				),
			)
		);

		// On-demand recompute of the domain-assignment status, so the operator
		// can re-check right after configuring nameservers / adding the DNS
		// proxy record instead of waiting for the next hourly heartbeat. The
		// status is *read* on GET /installation/status (a pure local read); this
		// is the only endpoint that performs the upstream recompute.
		//
		// **Network reach, despite recomputing "a status".** The recompute is not a
		// read: it refreshes the two network-wide zone caches and then hands the
		// verdict to every blog of the network
		// ({@see DomainSettingsService::propagate_to_network()}), whose
		// `domain_assignment_status` is what arms or stands down that blog's own local
		// pipeline ({@see AccessGate::domain_proxied()}). So a site-scoped caller here
		// writes its neighbours' options and spends the installation's upstream budget.
		// The one screen that presses it is Settings → Domain, which is `NETWORK`
		// already. No premium gate: refresh_assignment_status() re-gates on the site's
		// binding internally and returns STATUS_NOT_REGISTERED when unbound.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/assignment',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh_assignment' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/cache',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_cache' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_cache' ),
					'permission_callback' => $network,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Unlink the bound domain from this installation.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		// A lapsed installation's unlink is refused when the panel keeps the binding
		// (DomainSettingsService::unlink()); the refusal is the answer.
		$result = $this->service->unlink();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Recompute this blog's domain assignment status and answer it with its check fields.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function refresh_assignment( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response(
			array_merge(
				array( 'domain_assignment_status' => $this->service->refresh_assignment_status() ),
				DomainState::assignment_check_fields()
			),
			200
		);
	}

	/**
	 * Read the cache domain state.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_cache( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get_cache_state(), 200 );
	}

	/**
	 * Enable or disable the static-asset URL rewrite to the cache domain.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_cache( $request ) {
		$result = $this->service->set_cache_enabled( (bool) $request->get_param( 'enabled' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Register a domain with the platform and bind it to this installation.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		if ( AccessGate::domain_linked() ) {
			return ApiError::precondition(
				'domain_already_registered',
				__( 'This domain is already registered to an account', 'durabl' )
			);
		}

		$result = $this->service->create(
			(string) $request->get_param( 'domain' ),
			(bool) $request->get_param( 'force' )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}
}
