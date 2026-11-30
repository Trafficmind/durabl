<?php

namespace Durabl\Plugin\Notifications\Events\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the push-driven sources of the Site group: Durabl deactivated, Durabl updated and a failed
 * scheduled backup. `site.ssl_expiring` is not here: it is a daily job ({@see SslExpiryWatch}).
 *
 * Every source tests its own cheap condition, then its event's switch, and only then queues the event
 * for the end of the request ({@see \Durabl\Plugin\Notifications\Events\DeferredDispatch}).
 */
final class SiteNotifications {

	public static function register(): void {
		PluginStatusNotifier::register();
		BackupFailureNotifier::register();
	}
}
