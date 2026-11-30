<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Container;

defined( 'ABSPATH' ) || exit;

class RestRouter {

	/** @var Container */
	private $container;

	public function __construct( Container $container ) {
		$this->container = $container;
	}

	public function register(): void {
		RestThrottle::register();
		ApiClient::register();

		// Below WordPress 5.6 the routes registered here are validated by the ported schema
		// validator instead of core's, which ignores most of what they declare.
		RestSchemaFallback::register(
			function (): void {
				foreach ( self::controllers() as $class_name ) {
					try {
						$this->container->make( $class_name )->register_routes();
					} catch ( \RuntimeException $e ) {
						_doing_it_wrong( __CLASS__ . '::register', esc_html( $e->getMessage() ), '1.0.0' );
					}
				}
			}
		);
	}

	/**
	 * Every controller the plugin exposes — the authoritative list.
	 *
	 * Public and static so the authorization-matrix guard
	 * (`tests/Unit/RoutePermissionMatrixTest.php`) can walk the same list this
	 * method feeds `register()`: a controller added here enters the matrix
	 * automatically and fails that test until its routes' reach is declared.
	 *
	 * @return array<int, class-string<RestController>>
	 */
	public static function controllers(): array {
		return array(
			RumBeaconController::class,
			TrafficAnalyticsController::class,
			SiteLatencyController::class,
			WhoisController::class,
			VisitorLockoutController::class,
			SiteInformationController::class,
			CacheAnalyticsController::class,
			SecurityAnalyticsController::class,
			WebAnalyticsController::class,
			OWASPRulesController::class,
			OWASPLogsController::class,
			CustomRulesController::class,
			AccessRulesController::class,
			OWASPSettingsController::class,
			RateLimitsController::class,
			WafHandoverController::class,
			WafEnforcementController::class,
			FirewallStatusController::class,
			OnboardingController::class,
			SecurityTasksController::class,
			InstallationStatusController::class,
			AltchaController::class,
			ChallengeSettingsController::class,
			LoginLimitController::class,
			LoginAttemptsController::class,
			LoginSessionsController::class,
			ScannerController::class,
			PerformanceController::class,
			TrafficmindController::class,
			RequestLogsController::class,
			LiveTrafficSettingsController::class,
			ActionLogController::class,
			NotificationSettingsController::class,
			ConsentController::class,
			DetectProxyController::class,
			SslController::class,
			DomainSettingsController::class,
			NetworkSitesController::class,
			DomainVerifyController::class,
			ConnectVerifyController::class,
			PerformanceHostProofController::class,
			AICrawlersController::class,
			LicenseController::class,
			CachingController::class,
			CacheHeadersController::class,
			AiBotDetectionController::class,
			CdnController::class,
			DnsController::class,
			ClientLogsController::class,
			WebhookController::class,
			SubsiteAccessController::class,
			SiteHardeningController::class,
			SecurityHeadersController::class,
			CspLearningReportController::class,
			CspLearningController::class,
			SettingsSetupController::class,
			SettingsResetController::class,
			PasskeysController::class,
			LoginSecuritySettingsController::class,
			RecaptchaController::class,
			CustomLoginController::class,
			PasskeyLoginController::class,
			ShopLoginController::class,
			TwoFactorController::class,
			LoginSecurityController::class,
			VpnPromoCodesController::class,
			DatabaseController::class,
			QuickActionsController::class,
			SettingsTransferController::class,
			DiagnosticsController::class,
		);
	}
}
