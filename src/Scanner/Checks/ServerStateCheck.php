<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\DetectProxyService;

defined( 'ABSPATH' ) || exit;

class ServerStateCheck extends AbstractCheck {

	/** WordPress.org's generator of fresh keys and salts for wp-config.php. */
	private const SALT_GENERATOR_URL = 'https://api.wordpress.org/secret-key/1.1/salt/';

	/** @var DetectProxyService */
	private $detect_proxy;

	/** @var mixed[] */
	private static $auth_keys = array(
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
	);

	public function __construct( DetectProxyService $detect_proxy ) {
		$this->detect_proxy = $detect_proxy;
	}

	public function id(): string {
		return ScanSettings::CHECK_SERVER_STATE;
	}

	public function label(): string {
		return __( 'Checking server and WordPress configuration', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$findings = array_merge(
			$this->check_ip_detection(),
			$this->check_debug_mode(),
			$this->check_file_editor(),
			$this->check_security_keys()
		);
		return $this->complete( $findings );
	}

	/**
	 * Probe how the server sees visitor IPs. The panel's `POST /plugin/v1/detect-proxy`
	 * route is public, so the round-trip needs neither an installation token nor a
	 * subscription. It runs with the "Automatic proxy detection" consent; otherwise
	 * {@see DetectProxyService::run_detection()} answers `skipped`
	 * and this part reports nothing.
	 *
	 * @return CheckFinding[]
	 */
	private function check_ip_detection(): array {
		try {
			$detection = $this->detect_proxy->run_detection();
		} catch ( ApiException $e ) {
			$this->log_api_error(
				'ip_detection_unavailable',
				__( 'Visitor IP detection could not be verified', 'durabl' ),
				$e
			);
			return array();
		}

		if ( ! empty( $detection['skipped'] ) ) {
			return array();
		}

		if ( empty( $detection['delivered'] ) ) {
			return array(
				$this->low(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'Could not verify how the server sees visitor IP addresses', 'durabl' ),
					__( 'Trafficmind could not reach this site from the outside to verify IP detection (the test request did not arrive). IP-based WAF rules may be inaccurate. This is common on sites that are not publicly reachable.', 'durabl' ),
					array()
				),
			);
		}

		$recommendation = (string) $detection['recommendation'];

		if ( '' === $recommendation || 'UNKNOWN' === $recommendation ) {
			return array(
				$this->medium(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'Server appears to be behind a proxy without IP forwarding', 'durabl' ),
					__( 'A test request to this site did not arrive with the real client IP in any recognised header (X-Forwarded-For, X-Real-IP, CF-Connecting-IP) or in REMOTE_ADDR. IP and country rules, rate limits and live traffic may be inaccurate. If the site is behind a CDN, load balancer or reverse proxy, configure it to forward the real client IP.', 'durabl' ),
					array( 'recommendation' => $recommendation )
				),
			);
		}

		return array();
	}

	/**
	 * Reports WP_DEBUG enabled, more severely when its errors are displayed.
	 *
	 * @return CheckFinding[]
	 */
	private function check_debug_mode(): array {
		$debug_on = defined( 'WP_DEBUG' ) && constant( 'WP_DEBUG' );
		if ( ! $debug_on ) {
			return array();
		}

		// WP_DEBUG_DISPLAY defaults to true when WP_DEBUG is on.
		$display_on = ! defined( 'WP_DEBUG_DISPLAY' ) || constant( 'WP_DEBUG_DISPLAY' );

		if ( $display_on ) {
			return array(
				$this->high(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'WP_DEBUG is enabled and errors are shown to visitors', 'durabl' ),
					__( 'WP_DEBUG and WP_DEBUG_DISPLAY are both active. PHP errors, file paths, and database details may be visible to site visitors. Disable WP_DEBUG in wp-config.php on production sites.', 'durabl' ),
					array()
				),
			);
		}

		return array(
			$this->medium(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'WP_DEBUG is enabled (errors are logged, not displayed)', 'durabl' ),
				__( 'WP_DEBUG is active but WP_DEBUG_DISPLAY is off. Errors are written to the debug log. Disable WP_DEBUG on production sites to avoid accidentally exposing debug information.', 'durabl' ),
				array()
			),
		);
	}

	/**
	 * Reports the built-in file editor when the admin can still turn it on.
	 *
	 * @return CheckFinding[]
	 */
	private function check_file_editor(): array {
		if ( $this->file_edit_disallowed() ) {
			return array();
		}

		// The switch withholds the editors, but any administrator can turn it off again,
		// so it is no barrier to an attacker who already holds an administrator account.
		if ( HardeningSettings::enabled( HardeningSettings::DISABLE_FILE_EDITOR ) ) {
			return array(
				$this->low(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'The file editor can be turned back on from the WordPress admin', 'durabl' ),
					__( 'The built-in theme and plugin file editor is off through "Disable theme and plugin editor" under Settings → Site hardening. Any administrator can turn that switch off again, so it does not stop an attacker who has gained administrator access. To lock the editor for good, add define(\'DISALLOW_FILE_EDIT\', true) to wp-config.php.', 'durabl' ),
					array()
				),
			);
		}

		return array(
			$this->medium(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'File editing is enabled in WordPress admin', 'durabl' ),
				__( 'The built-in theme and plugin file editor is active. If an attacker gains admin access they can execute arbitrary PHP code directly from the dashboard. Turn on "Disable theme and plugin editor" under Settings → Site hardening, or add define(\'DISALLOW_FILE_EDIT\', true) to wp-config.php.', 'durabl' ),
				array()
			),
		);
	}

	/** Whether wp-config.php defines `DISALLOW_FILE_EDIT` as true. */
	protected function file_edit_disallowed(): bool {
		return defined( 'DISALLOW_FILE_EDIT' ) && constant( 'DISALLOW_FILE_EDIT' );
	}

	/**
	 * Reports missing or placeholder security keys and salts.
	 *
	 * @return CheckFinding[]
	 */
	private function check_security_keys(): array {
		$missing      = array();
		$placeholders = array();

		foreach ( self::$auth_keys as $key ) {
			if ( ! defined( $key ) ) {
				$missing[] = $key;
				continue;
			}
			// Default placeholder from wp-config-sample.php.
			if ( false !== strpos( (string) constant( $key ), 'put your unique phrase here' ) ) {
				$placeholders[] = $key;
			}
		}

		if ( ! empty( $missing ) ) {
			return array(
				$this->high(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'WordPress security keys and salts are missing', 'durabl' ),
					sprintf(
						/* translators: %s: URL of the WordPress.org secret-key generator. */
						__( 'One or more authentication keys or salts are missing from wp-config.php. These values protect user sessions and cookies. Generate a fresh set at %s and add them to wp-config.php.', 'durabl' ),
						self::SALT_GENERATOR_URL
					),
					array( 'missing' => $missing )
				),
			);
		}

		if ( ! empty( $placeholders ) ) {
			return array(
				$this->high(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'WordPress security keys contain default values', 'durabl' ),
					sprintf(
						/* translators: %s: URL of the WordPress.org secret-key generator. */
						__( 'One or more authentication keys or salts still use the sample placeholder text. Replace them with unique random values generated at %s.', 'durabl' ),
						self::SALT_GENERATOR_URL
					),
					array( 'keys' => $placeholders )
				),
			);
		}

		return array();
	}
}
