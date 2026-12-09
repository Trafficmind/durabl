<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\LoginLimitSettingsService;
use Durabl\Plugin\Service\LoginLockoutsService;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\BlockPageBranding;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

class LoginLimitController extends RestController {

	/** @var LoginLimitSettingsService */
	private $service;

	/** @var LoginLockoutsService */
	private $lockouts;

	public function __construct( LoginLimitSettingsService $service, LoginLockoutsService $lockouts ) {
		parent::__construct();
		$this->rest_base = 'login-limit';
		$this->service   = $service;
		$this->lockouts  = $lockouts;
	}

	public function register_routes(): void {
		// One limit for the network: every blog's wp-login.php checks the same
		// wp_users table, and a subsite is not served the Login Security Settings
		// tab the form sits on (`tabsForScope()`).
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => self::settings_args(),
				),
			)
		);

		// The active lockouts on Login Security → Activity. Network-scoped like the
		// limit itself: one lockout set for every blog's sign-in form.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lockouts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_lockouts' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lockouts/(?P<subject>[0-9a-f]{32})',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_lockout' ),
				'permission_callback' => $network,
				'args'                => array(
					'subject' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9a-f]{32}$',
					),
				),
			)
		);
	}

	/**
	 * Return the brute force protection settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return rest_ensure_response( $this->service->get() );
	}

	/**
	 * `GET /login-limit/lockouts`: `{ lockouts: [{ subject, ip, username, reason, until }] }`,
	 * bounded by {@see \Durabl\Plugin\Waf\LoginLimit\LockoutIndex::MAX_ENTRIES}.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_lockouts( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( array( 'lockouts' => $this->lockouts->active() ), 200 );
	}

	/**
	 * `DELETE /login-limit/lockouts/{subject}`: lift one lockout, so the next sign-in
	 * from that client is served. 404 when it has already ended or been lifted.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_lockout( $request ) {
		$result = $this->lockouts->unlock( (string) $request->get_param( 'subject' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array( 'lockouts' => $this->lockouts->active() ), 200 );
	}

	/**
	 * Every field is required and bounded by {@see self::settings_args()}, which
	 * WordPress enforces (and casts) before this runs — an out-of-range value is
	 * refused with `rest_invalid_param`, never clamped into a different limit.
	 * Each field is read as the type its schema declares, in the schema's order
	 * (LoginLimitControllerTest pins both lists to the same keys).
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function update_item( $request ) {
		$this->service->update(
			array(
				'enabled'                       => self::flag( $request, 'enabled' ),
				'max_attempts'                  => self::number( $request, 'max_attempts' ),
				'max_resets'                    => self::number( $request, 'max_resets' ),
				'count_window_minutes'          => self::number( $request, 'count_window_minutes' ),
				'lockout_minutes'               => self::number( $request, 'lockout_minutes' ),
				'lock_invalid_usernames'        => self::flag( $request, 'lock_invalid_usernames' ),
				'blocked_usernames'             => self::texts( $request, 'blocked_usernames' ),
				'mask_login_errors'             => self::flag( $request, 'mask_login_errors' ),
				'prevent_user_enumeration'      => self::flag( $request, 'prevent_user_enumeration' ),
				'reserve_admin_username'        => self::flag( $request, 'reserve_admin_username' ),
				'disable_application_passwords' => self::flag( $request, 'disable_application_passwords' ),
				'block_missing_headers'         => self::flag( $request, 'block_missing_headers' ),
				'check_passwords_on_update'     => self::flag( $request, 'check_passwords_on_update' ),
				'block_compromised_passwords'   => self::text( $request, 'block_compromised_passwords' ),
				'enforce_strong_passwords'      => self::text( $request, 'enforce_strong_passwords' ),
				'check_compromised_on_login'    => null === $request->get_param( 'check_compromised_on_login' )
					? LoginHardening::check_compromised_on_login()
					: self::text( $request, 'check_compromised_on_login' ),
				'share_login_failures'          => self::flag( $request, 'share_login_failures' ),
				'block_message'                 => self::text( $request, 'block_message' ),
				'block_page_branding'           => null === $request->get_param( 'block_page_branding' )
					? BlockPageBranding::enabled()
					: self::flag( $request, 'block_page_branding' ),
				'always_show_login_security'    => self::flag( $request, 'always_show_login_security' ),
			)
		);

		return rest_ensure_response( $this->service->get() );
	}

	/** A `boolean` field of settings_args(), which WordPress has already cast. */
	private static function flag( \WP_REST_Request $request, string $name ): bool {
		return (bool) $request->get_param( $name );
	}

	/** An `integer` field of settings_args(), which WordPress has already cast. */
	private static function number( \WP_REST_Request $request, string $name ): int {
		return (int) $request->get_param( $name );
	}

	/** A `string` field of settings_args(), which WordPress has already cast. */
	private static function text( \WP_REST_Request $request, string $name ): string {
		return (string) $request->get_param( $name );
	}

	/**
	 * An `array` of `string` field of settings_args(), which WordPress has already cast.
	 *
	 * @return string[]
	 */
	private static function texts( \WP_REST_Request $request, string $name ): array {
		return array_map( 'strval', (array) $request->get_param( $name ) );
	}

	/**
	 * The whole Brute Force Protection card, one entry per field.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function settings_args(): array {
		$flag   = array(
			'type'     => 'boolean',
			'required' => true,
		);
		$number = static function ( int $min, int $max ): array {
			return array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => $min,
				'maximum'  => $max,
			);
		};

		return array(
			'enabled'                       => $flag,
			'max_attempts'                  => $number( LoginLimiter::MIN_ATTEMPTS, LoginLimiter::MAX_ATTEMPTS ),
			'max_resets'                    => $number( LoginLimiter::MIN_ATTEMPTS, LoginLimiter::MAX_ATTEMPTS ),
			'count_window_minutes'          => $number( LoginLimiter::MIN_WINDOW_MINUTES, LoginLimiter::MAX_WINDOW_MINUTES ),
			'lockout_minutes'               => $number( LoginLimiter::MIN_LOCKOUT_MINUTES, LoginLimiter::MAX_LOCKOUT_MINUTES ),
			'lock_invalid_usernames'        => $flag,
			'blocked_usernames'             => array(
				'type'     => 'array',
				'required' => true,
				'maxItems' => LoginLimiter::MAX_BLOCKED_USERNAMES,
				'items'    => array(
					'type'      => 'string',
					'maxLength' => LoginLimiter::MAX_BLOCKED_USERNAME_CHARS,
				),
			),
			'mask_login_errors'             => $flag,
			'prevent_user_enumeration'      => $flag,
			'reserve_admin_username'        => $flag,
			'disable_application_passwords' => $flag,
			'block_missing_headers'         => $flag,
			'check_passwords_on_update'     => $flag,
			'block_compromised_passwords'   => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => LoginHardening::COMPROMISED_MODES,
			),
			'enforce_strong_passwords'      => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => LoginHardening::STRONG_MODES,
			),
			// Optional: a client that predates the field (a cached admin bundle) keeps the stored mode.
			'check_compromised_on_login'    => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => LoginHardening::COMPROMISED_MODES,
			),
			'share_login_failures'          => $flag,
			// Counted in characters (`mb_strlen()`); refused when longer, and stripped
			// to plain text by the service on save.
			'block_message'                 => array(
				'type'      => 'string',
				'required'  => true,
				'maxLength' => BlockMessage::MAX_CHARS,
			),
			// Optional, like `check_compromised_on_login`: a client that predates the field
			// keeps the stored value. Not gated by `enabled`: it decides what every block
			// page the plugin serves shows.
			'block_page_branding'           => array(
				'type'     => 'boolean',
				'required' => false,
			),
			// Not gated by `enabled` either: it decides the subsite menu entry.
			'always_show_login_security'    => $flag,
		);
	}
}
