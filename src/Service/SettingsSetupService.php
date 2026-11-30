<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Hardening\EssentialHeadersPolicy;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → General's Getting started steps that the onboarding status
 * ({@see OnboardingService::status()}) does not report, and the steps the block
 * can finish with one click.
 *
 * Every flag is derived from the signal its own control writes, never stored:
 * the requesting administrator's own second factor while two-factor
 * authentication is on installation-wide, the Brute Force Protection master
 * switch, scan report emails that are on and reach someone
 * ({@see OnboardingService::scan_reports_active()}), and the
 * recommended essential security headers sent
 * ({@see EssentialHeadersPolicy::recommended_on()}).
 *
 * The one-click actions reuse the code the other screens run, so a step finished
 * here is exactly the state its own page would have written.
 */
class SettingsSetupService {

	public const ACTION_BRUTE_FORCE      = 'brute_force';
	public const ACTION_FIREWALL         = 'firewall';
	public const ACTION_IP_DETECTION     = 'ip_detection';
	public const ACTION_SECURITY_HEADERS = 'security_headers';

	/** The steps that need no input from the operator. */
	public const ACTIONS = array(
		self::ACTION_BRUTE_FORCE,
		self::ACTION_FIREWALL,
		self::ACTION_IP_DETECTION,
		self::ACTION_SECURITY_HEADERS,
	);

	/** @var OnboardingService */
	private $onboarding;

	/** @var TwoFactorService */
	private $two_factor;

	/** @var LoginLimitSettingsService */
	private $login_limit;

	/** @var SecurityHeadersService */
	private $security_headers;

	public function __construct(
		OnboardingService $onboarding,
		TwoFactorService $two_factor,
		LoginLimitSettingsService $login_limit,
		SecurityHeadersService $security_headers
	) {
		$this->onboarding       = $onboarding;
		$this->two_factor       = $two_factor;
		$this->login_limit      = $login_limit;
		$this->security_headers = $security_headers;
	}

	/**
	 * Each step's done flag, for the administrator making the request.
	 *
	 * `two_factor` is done only while two-factor authentication is on
	 * installation-wide ({@see TwoFactorPolicy::two_factor_enabled()}): a factor
	 * the sign-in form does not ask for protects nothing. `two_factor_available`
	 * says whether this account can set one up at all — the switch is on and its
	 * roles do not close the method ({@see MethodPolicy}), the two checks
	 * {@see TwoFactorService::begin_setup()} applies. `security_headers` is done
	 * while the essential headers policy is on with X-Content-Type-Options,
	 * X-Frame-Options and Referrer-Policy ticked and valid, i.e. sent.
	 *
	 * @return array{two_factor: bool, two_factor_available: bool, brute_force: bool, scan_reports: bool, security_headers: bool}
	 */
	public function status(): array {
		$user_id   = get_current_user_id();
		$switch_on = $user_id > 0 && TwoFactorPolicy::two_factor_enabled();

		return array(
			'two_factor'           => $switch_on && $this->two_factor->is_enabled( $user_id ),
			'two_factor_available' => $switch_on
				&& MethodPolicy::DISABLED !== MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, wp_get_current_user() ),
			'brute_force'          => LoginLimiter::is_enabled(),
			'scan_reports'         => $this->onboarding->scan_reports_active(),
			'security_headers'     => EssentialHeadersPolicy::recommended_on(
				$this->security_headers->get()[ SecurityHeaderSettings::POLICY_ESSENTIAL ]
			),
		);
	}

	/**
	 * Run one step's action and answer the refreshed flags beside its outcome.
	 *
	 * - `brute_force`: the master switch on ({@see LoginLimitSettingsService::enable()}),
	 *   every other limiter setting kept.
	 * - `firewall`: OWASP to Block ({@see OnboardingService::block_owasp()}); a
	 *   refusing or unreachable panel is the error answer.
	 * - `ip_detection`: a fresh detection round-trip
	 *   ({@see OnboardingService::detect_ip_source()}). A header not found, or a
	 *   round-trip that could not run, is an outcome and not an error: the step
	 *   stays open and its page explains why.
	 * - `security_headers`: the essential security headers policy on, with
	 *   X-Content-Type-Options, X-Frame-Options and Referrer-Policy ticked
	 *   ({@see EssentialHeadersPolicy::with_recommended()}): a valid stored value is
	 *   kept and a refused one takes its default. A policy that was off has its
	 *   X-XSS-Protection row unticked, value kept; a policy already on keeps it as
	 *   stored. Every other policy stays as stored. It is saved through
	 *   {@see SecurityHeadersService::change()}, so its refusals (a busy save lock,
	 *   or, on a policy already on, a ticked X-XSS-Protection row the rules refuse)
	 *   are the error answer.
	 *
	 * The panel's callback (`detect-proxy/v1/callback`) passes every WAF layer while it
	 * carries the nonce of the detection in flight
	 * ({@see \Durabl\Plugin\Waf\WafExemptions::is_proxy_detection_callback()}), so
	 * Block mode does not refuse it.
	 *
	 * The caller validates `$action` against {@see self::ACTIONS}.
	 *
	 * @return array{two_factor: bool, two_factor_available: bool, brute_force: bool, scan_reports: bool, security_headers: bool, outcome: array{ip_detection: ?string}}|\WP_Error
	 */
	public function apply( string $action ) {
		$ip_detection = null;

		if ( self::ACTION_BRUTE_FORCE === $action ) {
			$this->login_limit->enable();
		} elseif ( self::ACTION_FIREWALL === $action ) {
			$error = $this->onboarding->block_owasp();
			if ( null !== $error ) {
				return $error;
			}
		} elseif ( self::ACTION_IP_DETECTION === $action ) {
			$ip_detection = $this->onboarding->detect_ip_source();
		} elseif ( self::ACTION_SECURITY_HEADERS === $action ) {
			$saved = $this->security_headers->change(
				SecurityHeaderSettings::POLICY_ESSENTIAL,
				array( EssentialHeadersPolicy::class, 'with_recommended' )
			);
			if ( $saved instanceof \WP_Error ) {
				return $saved;
			}
		}

		return $this->status() + array(
			'outcome' => array( 'ip_detection' => $ip_detection ),
		);
	}
}
