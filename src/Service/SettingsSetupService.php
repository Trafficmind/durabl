<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Hardening\EssentialHeadersPolicy;
use Durabl\Plugin\Hardening\HardeningSettings;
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
 * ({@see OnboardingService::scan_reports_active()}), the
 * recommended essential security headers sent
 * ({@see EssentialHeadersPolicy::recommended_on()}), the administrator
 * role's 2FA policy set to Required, and the recommended Site hardening
 * switches on ({@see HardeningSettings::recommended_off()}).
 *
 * The one-click actions reuse the code the other screens run, so a step finished
 * here is exactly the state its own page would have written.
 */
class SettingsSetupService {

	public const ACTION_BRUTE_FORCE      = 'brute_force';
	public const ACTION_FIREWALL         = 'firewall';
	public const ACTION_IP_DETECTION     = 'ip_detection';
	public const ACTION_SECURITY_HEADERS = 'security_headers';
	public const ACTION_ADMIN_TWO_FACTOR = 'admin_two_factor';
	public const ACTION_SITE_HARDENING   = 'site_hardening';

	private const ADMINISTRATOR = 'administrator';

	/** The steps that need no input from the operator. */
	public const ACTIONS = array(
		self::ACTION_BRUTE_FORCE,
		self::ACTION_FIREWALL,
		self::ACTION_IP_DETECTION,
		self::ACTION_SECURITY_HEADERS,
		self::ACTION_ADMIN_TWO_FACTOR,
		self::ACTION_SITE_HARDENING,
	);

	/** @var OnboardingService */
	private $onboarding;

	/** @var TwoFactorService */
	private $two_factor;

	/** @var LoginLimitSettingsService */
	private $login_limit;

	/** @var SecurityHeadersService */
	private $security_headers;

	/** @var LoginSecurityTodoService */
	private $login_todo;

	/** @var SiteHardeningService */
	private $hardening;

	public function __construct(
		OnboardingService $onboarding,
		TwoFactorService $two_factor,
		LoginLimitSettingsService $login_limit,
		SecurityHeadersService $security_headers,
		LoginSecurityTodoService $login_todo,
		SiteHardeningService $hardening
	) {
		$this->onboarding       = $onboarding;
		$this->two_factor       = $two_factor;
		$this->login_limit      = $login_limit;
		$this->security_headers = $security_headers;
		$this->login_todo       = $login_todo;
		$this->hardening        = $hardening;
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
	 * `two_factor_enabled` is the installation-wide 2FA switch.
	 * `admin_two_factor` is done while that switch is on and the administrator
	 * role's 2FA policy is Required — with the switch off the policy demands
	 * nothing — and `admins_without_two_factor` counts the administrators
	 * without a second factor ({@see LoginSecurityTodoService::administrators_without_two_factor()},
	 * null where the figures are not read). `site_hardening` is done once no
	 * recommended switch this server can turn on is off, and `hardening_to_enable` lists
	 * those still off.
	 *
	 * @return array{two_factor: bool, two_factor_available: bool, brute_force: bool, scan_reports: bool, security_headers: bool, two_factor_enabled: bool, admin_two_factor: bool, admins_without_two_factor: array{missing: int, total: int}|null, site_hardening: bool, hardening_to_enable: string[]}
	 */
	public function status(): array {
		$enabled   = TwoFactorPolicy::two_factor_enabled();
		$user_id   = get_current_user_id();
		$switch_on = $user_id > 0 && $enabled;
		$off       = HardeningSettings::recommended_off();

		return array(
			'two_factor'                => $switch_on && $this->two_factor->is_enabled( $user_id ),
			'two_factor_available'      => $switch_on
				&& MethodPolicy::DISABLED !== MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, wp_get_current_user() ),
			'brute_force'               => LoginLimiter::is_enabled(),
			'scan_reports'              => $this->onboarding->scan_reports_active(),
			'security_headers'          => EssentialHeadersPolicy::recommended_on(
				$this->security_headers->get()[ SecurityHeaderSettings::POLICY_ESSENTIAL ]
			),
			'two_factor_enabled'        => $enabled,
			'admin_two_factor'          => $enabled && MethodPolicy::REQUIRED === MethodPolicy::policy_for_role( TwoFactorPolicy::OPTION_ROLES, self::ADMINISTRATOR ),
			'admins_without_two_factor' => $this->login_todo->administrators_without_two_factor(),
			'site_hardening'            => array() === $off,
			'hardening_to_enable'       => $off,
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
	 * - `admin_two_factor`: the administrator role's 2FA policy set to Required,
	 *   every other role's kept. 2FA itself is not switched on: with it off the
	 *   policy is stored and waits for the switch on Login Security, and the step
	 *   stays open.
	 * - `site_hardening`: the recommended switches still off turned on through
	 *   {@see SiteHardeningService::update()}, the save Settings → Site hardening
	 *   makes. They apply in order and stop at the first that fails; the ones before
	 *   it stay on and the failure is the error answer.
	 *
	 * The panel's callback (`detect-proxy/v1/callback`) passes every WAF layer while it
	 * carries the nonce of the detection in flight
	 * ({@see \Durabl\Plugin\Waf\WafExemptions::is_proxy_detection_callback()}), so
	 * Block mode does not refuse it.
	 *
	 * The caller validates `$action` against {@see self::ACTIONS}.
	 *
	 * @return array{two_factor: bool, two_factor_available: bool, brute_force: bool, scan_reports: bool, security_headers: bool, two_factor_enabled: bool, admin_two_factor: bool, admins_without_two_factor: array{missing: int, total: int}|null, site_hardening: bool, hardening_to_enable: string[], outcome: array{ip_detection: ?string}}|\WP_Error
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
		} elseif ( self::ACTION_ADMIN_TWO_FACTOR === $action ) {
			$roles                        = MethodPolicy::for_roles( TwoFactorPolicy::OPTION_ROLES );
			$roles[ self::ADMINISTRATOR ] = MethodPolicy::REQUIRED;
			if ( ! MethodPolicy::store( TwoFactorPolicy::OPTION_ROLES, $roles ) ) {
				return ApiError::internal( 'admin_two_factor_not_saved' );
			}
		} elseif ( self::ACTION_SITE_HARDENING === $action ) {
			$off = HardeningSettings::recommended_off();
			if ( array() !== $off ) {
				$saved = $this->hardening->update( array_fill_keys( $off, true ) );
				if ( $saved instanceof \WP_Error ) {
					return $saved;
				}
			}
		}

		return $this->status() + array(
			'outcome' => array( 'ip_detection' => $ip_detection ),
		);
	}
}
