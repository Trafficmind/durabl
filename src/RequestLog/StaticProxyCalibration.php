<?php
namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Compat\Cron;

defined( 'ABSPATH' ) || exit;

/**
 * Cron booking for {@see \Durabl\Plugin\Tools\StaticProxyProbe::calibrate()}, which
 * keeps {@see StaticAssetProxy::OPTION_COMPAT_SUFFIX} matching the server the site runs on.
 *
 * It recurs because the answer expires without anybody touching this plugin — an operator
 * adds a `location ^~ /tm-assets/` block, a host rolls out a new nginx template, a site
 * moves server — and both directions are silent, so asking daily is the only way to
 * notice. Booked unconditionally on activation so it is in place if the feature is
 * switched on later; the first answer comes from the switch-on itself
 * ({@see \Durabl\Plugin\Service\LiveTrafficSettingsService::update()}), and
 * {@see \Durabl\Plugin\Plugin::handle_static_proxy_calibration()} skips the run while
 * no surface emits a prefixed URL.
 */
class StaticProxyCalibration {

	/** Daily recalibration. No args — there is one answer per site. */
	public const CRON_HOOK = DURABL_PREFIX . 'static_proxy_calibrate';

	/** Offset for the first daily run, so activation does not fire it inline. */
	private const FIRST_RUN_DELAY = 30;

	/**
	 * Book the daily job. Idempotent — a pending event is left where it is, so
	 * reactivation does not drag the run time around.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + self::FIRST_RUN_DELAY, 'daily', self::CRON_HOOK );
		}
	}

	/** Clear it. Teardown goes by hook name, so the recurring booking goes with it. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}
}
