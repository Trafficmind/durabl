<?php

namespace Durabl\Plugin\Settings;

use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\CacheHeaders\CacheHeaderSettings;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginSettings;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\LoginSecurity\LoginSecurityMenu;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallWatch;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\CrawlerBlockResponse;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\LoginFailuresReporter;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Service\UploadValidationService;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\VisitorLockout\LockoutSettings;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;
use Durabl\Plugin\Waf\OriginLock;

defined( 'ABSPATH' ) || exit;

/**
 * The index of Durabl's defaults: every setting a fresh installation has, with its
 * value, and the one list of seeders that stores them. Settings → General's "Reset
 * Durabl settings" ({@see \Durabl\Plugin\Service\SettingsResetService}) restores
 * exactly what is listed here.
 *
 * The values belong to the classes that own the settings — beside the getter that
 * falls back to them and the rules that validate them — and are only referenced
 * here, so this class depends on the owners and never the other way round. To change
 * a default, change the owner's constant.
 *
 * The scan options keep their tables in their own sections
 * ({@see \Durabl\Plugin\Scanner\Settings\ScanSettings::restore_defaults()}), and the
 * backup schedule in {@see \Durabl\Plugin\Tools\Database\BackupSchedule::defaults()}.
 */
final class Defaults {

	/**
	 * Store what a fresh install stores: each owner's seeder, which never overwrites a
	 * stored value. Run on provisioning, and by the reset once it removed what it
	 * restores, so both end in the same state.
	 */
	public static function seed(): void {
		OWASPSettingsService::create_defaults();
		ChallengeService::create_defaults();
		LiveTrafficSettingsService::create_defaults();
		NotificationSettingsService::create_defaults();
		ConsentService::create_defaults();
		TrafficmindService::create_defaults();
		CdnSettingsService::create_defaults();
		LoginHardening::create_defaults();
		BlockMessage::create_defaults();
		CrawlerBlockResponse::create_defaults();
		RecaptchaPolicy::create_defaults();
		CacheHeaderSettings::create_defaults();
		HardeningSettings::create_defaults();
		LockoutSettings::create_defaults();
		SecurityHeaderSettings::create_defaults();
		OriginLock::create_defaults();
	}

	/**
	 * The network-scoped settings stored as plain options: option => default.
	 *
	 * @return array<string, mixed>
	 */
	public static function network_settings(): array {
		return array(
			LiveTrafficSettingsService::OPTION_CRAWL_COLLECTION => LiveTrafficSettingsService::CRAWL_COLLECTION_DEFAULT,
			LiveTrafficSettingsService::OPTION_LOGGING_MODE => LiveTrafficSettingsService::LOGGING_MODE_DEFAULT,
			LiveTrafficSettingsService::OPTION_MAX_ROWS   => LiveTrafficSettingsService::MAX_ROWS_DEFAULT,
			LiveTrafficSettingsService::OPTION_MAX_AGE_DAYS => LiveTrafficSettingsService::MAX_AGE_DAYS_DEFAULT,
			LiveTrafficSettingsService::OPTION_ANONYMIZE_IP => LiveTrafficSettingsService::ANONYMIZE_IP_DEFAULT,
			LiveTrafficSettingsService::OPTION_EXCLUDE_PERSONAL => LiveTrafficSettingsService::EXCLUDE_PERSONAL_DEFAULT,
			LiveTrafficSettingsService::OPTION_LOG_ADMIN  => LiveTrafficSettingsService::LOG_ADMIN_DEFAULT,
			LiveTrafficSettingsService::OPTION_IGNORE_LOCAL_CRON => LiveTrafficSettingsService::IGNORE_LOCAL_CRON_DEFAULT,
			LiveTrafficSettingsService::OPTION_IGNORE_PUBLISHERS => LiveTrafficSettingsService::IGNORE_PUBLISHERS_DEFAULT,
			StaticAssetProxy::OPTION_ENABLED              => StaticAssetProxy::DEFAULT_ENABLED,
			StaticAssetProxy::OPTION_ADMIN_ENABLED        => StaticAssetProxy::DEFAULT_ADMIN_ENABLED,

			LoginLimiter::OPTION_ENABLED                  => LoginLimiter::DEFAULT_ENABLED,
			LoginLimiter::OPTION_MAX_ATTEMPTS             => LoginLimiter::DEFAULT_MAX_ATTEMPTS,
			LoginLimiter::OPTION_MAX_RESETS               => LoginLimiter::DEFAULT_MAX_RESETS,
			LoginLimiter::OPTION_COUNT_WINDOW_MINUTES     => LoginLimiter::DEFAULT_COUNT_WINDOW_MINUTES,
			LoginLimiter::OPTION_LOCKOUT_MINUTES          => LoginLimiter::DEFAULT_LOCKOUT_MINUTES,
			LoginLimiter::OPTION_LOCK_INVALID_USERNAMES   => LoginLimiter::DEFAULT_LOCK_INVALID_USERNAMES,
			LoginHardening::OPTION_MASK_LOGIN_ERRORS      => LoginHardening::DEFAULT_MASK_LOGIN_ERRORS,
			LoginHardening::OPTION_PREVENT_USER_ENUMERATION => LoginHardening::DEFAULT_PREVENT_USER_ENUMERATION,
			LoginHardening::OPTION_DISABLE_APPLICATION_PASSWORDS => LoginHardening::DEFAULT_DISABLE_APPLICATION_PASSWORDS,
			LoginHardening::OPTION_RESERVE_ADMIN_USERNAME => LoginHardening::DEFAULT_RESERVE_ADMIN_USERNAME,
			LoginHardening::OPTION_BLOCK_MISSING_HEADERS  => LoginHardening::DEFAULT_BLOCK_MISSING_HEADERS,
			LoginHardening::OPTION_CHECK_PASSWORDS_ON_UPDATE => LoginHardening::DEFAULT_CHECK_PASSWORDS_ON_UPDATE,
			LoginHardening::OPTION_BLOCK_COMPROMISED_PASSWORDS => LoginHardening::DEFAULT_BLOCK_COMPROMISED_PASSWORDS,
			LoginHardening::OPTION_ENFORCE_STRONG_PASSWORDS => LoginHardening::DEFAULT_ENFORCE_STRONG_PASSWORDS,
			LoginHardening::OPTION_CHECK_COMPROMISED_ON_LOGIN => LoginHardening::DEFAULT_CHECK_COMPROMISED_ON_LOGIN,

			// No role entry: every role takes MethodPolicy::FALLBACK.
			TwoFactorPolicy::OPTION_ENABLED               => TwoFactorPolicy::DEFAULT_ENABLED,
			TwoFactorPolicy::OPTION_ROLES                 => array(),
			TwoFactorPolicy::OPTION_REMEMBER_DEVICE       => TwoFactorPolicy::DEFAULT_REMEMBER_DEVICE,
			TwoFactorPolicy::OPTION_XMLRPC_REQUIRED       => TwoFactorPolicy::DEFAULT_XMLRPC_REQUIRED,
			PasskeyPolicy::OPTION_ENABLED                 => PasskeyPolicy::DEFAULT_ENABLED,
			PasskeyPolicy::OPTION_ROLES                   => array(),
			PasskeyPolicy::OPTION_SIGN_COUNT_MODE         => PasskeyPolicy::DEFAULT_SIGN_COUNT_MODE,
			GeneralPolicy::OPTION_GRACE_DAYS              => GeneralPolicy::DEFAULT_GRACE_DAYS,
			GeneralPolicy::OPTION_XMLRPC_AUTH_DISABLED    => GeneralPolicy::DEFAULT_XMLRPC_AUTH_DISABLED,
			GeneralPolicy::OPTION_LAST_LOGIN_COLUMN       => GeneralPolicy::DEFAULT_LAST_LOGIN_COLUMN,
			GeneralPolicy::OPTION_NEW_DEVICE_ALERT        => GeneralPolicy::DEFAULT_NEW_DEVICE_ALERT,
			LoginSecurityMenu::OPTION_ALWAYS_SHOW         => LoginSecurityMenu::DEFAULT_ALWAYS_SHOW,
			// The paths and the redirect target are kept, like the other texts: the move
			// goes off, so the sign-in page is back at its default address.
			CustomLoginSettings::OPTION_ENABLED           => CustomLoginSettings::DEFAULT_ENABLED,
			CustomLoginSettings::OPTION_OLD_ADDRESS       => CustomLoginSettings::DEFAULT_OLD_ADDRESS,
			RecaptchaPolicy::OPTION_ENABLED               => RecaptchaPolicy::DEFAULT_ENABLED,
			RecaptchaPolicy::OPTION_THRESHOLD             => RecaptchaPolicy::DEFAULT_THRESHOLD,
			RecaptchaPolicy::OPTION_TEST_MODE             => RecaptchaPolicy::DEFAULT_TEST_MODE,
			LoginFailuresReporter::OPTION_ENABLED         => LoginFailuresReporter::DEFAULT_ENABLED,

			SubsiteAccessPolicy::OPTION_ACCESS            => SubsiteAccessPolicy::FULL,
			ActionLogsService::OPTION_MODE                => ActionLogsService::MODE_DEFAULT,
			ActionLogsService::OPTION_RETENTION_DAYS      => ActionLogsService::RETENTION_DEFAULT,
			UploadValidationService::OPTION_ENABLED       => UploadValidationService::DEFAULT_ENABLED,
			LockoutSettings::OPTION_ENABLED               => LockoutSettings::DEFAULT_ENABLED,
			OriginLock::OPTION_ENABLED                    => OriginLock::DEFAULT_ENABLED,
			SecurityHeaderSettings::OPTION                => SecurityHeaderSettings::defaults(),
			CacheHeaderSettings::OPTION                   => CacheHeaderSettings::defaults(),

			EventSettings::OPTION                         => EventSettings::defaults(),
			FirewallWatch::OPTION                         => FirewallWatch::defaults(),
		);
	}

	/**
	 * The email settings, stored per blog — the network admin's request reads the main
	 * site's: option => default.
	 *
	 * @return array<string, mixed>
	 */
	public static function blog_settings(): array {
		return array(
			NotificationSettingsService::OPTION_SEND_THROUGH_WP => NotificationSettingsService::DEFAULT_SEND_THROUGH_WP,
			NotificationSettingsService::OPTION_ALLOW_FALLBACK => NotificationSettingsService::DEFAULT_ALLOW_FALLBACK,
			NotificationSettingsService::OPTION_ALERT_LIMIT_ENABLED => NotificationSettingsService::DEFAULT_ALERT_LIMIT_ENABLED,
			NotificationSettingsService::OPTION_ALERT_LIMIT_PER_HOUR => NotificationSettingsService::DEFAULT_ALERT_LIMIT_PER_HOUR,
		);
	}

	/**
	 * WAF → OWASP, in {@see OWASPSettingsService::update()}'s shape: upstream on a
	 * bound zone.
	 *
	 * @return array{mode: string, paranoia_level: int, anomaly_threshold: int}
	 */
	public static function owasp(): array {
		return array(
			'mode'              => OWASPSettingsService::DEFAULT_MODE,
			'paranoia_level'    => OWASPSettingsService::DEFAULT_PARANOIA_LEVEL,
			'anomaly_threshold' => OWASPSettingsService::DEFAULT_ANOMALY_THRESHOLD,
		);
	}

	/**
	 * Settings → Site hardening: every switch off. Written through the hardening
	 * service, which restores the files a switch changed.
	 *
	 * @return array<string, bool>
	 */
	public static function hardening(): array {
		return array_fill_keys( HardeningSettings::SWITCHES, false );
	}

	/**
	 * Login Security → WooCommerce & custom pages, in {@see IntegrationPolicy::save()}'s
	 * shape: a change there re-generates the My Account endpoints.
	 *
	 * @return array<string, bool>
	 */
	public static function integrations(): array {
		return array(
			'woocommerce'    => IntegrationPolicy::DEFAULT_WOOCOMMERCE,
			'account_menus'  => IntegrationPolicy::DEFAULT_ACCOUNT_MENUS,
			'stacked_layout' => IntegrationPolicy::DEFAULT_STACKED_LAYOUT,
			'shortcodes'     => IntegrationPolicy::DEFAULT_SHORTCODES,
		);
	}
}
