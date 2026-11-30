<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\WooCommerce\AccountEndpoints;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Tools\BackgroundStep;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates plugin deactivation. Resolved once through the container at the
 * deactivation boundary ({@see \Durabl\Plugin\Plugin::deactivate()}).
 *
 * Local-only and reversible: the cron jobs are unbooked and the "Protect system
 * folders" `.htaccess` rules are taken out, since every other Site Hardening switch
 * stops with the plugin too (kept where several networks share the folders); the
 * stored switches are kept, and activation writes the rules back. The domain's
 * binding and enabled/disabled status live on the panel
 * (subscription-governed) and are deliberately never changed from here — the
 * site keeps serving through the edge while the plugin is inactive.
 *
 * On a network the cron array is per blog (`wp_{n}_options`), so a network-wide
 * deactivation has to visit every blog or their events keep firing against an
 * inactive plugin — WordPress fires the deactivation hook exactly once, in the
 * context of one blog.
 */
class Deactivator {

	/** @var CronRegistry */
	private $cron;

	public function __construct(
		CronRegistry $cron
	) {
		$this->cron = $cron;
	}

	/**
	 * Unbook the plugin's cron, across the whole network when WordPress says so.
	 *
	 * @param bool $network_wide As WordPress passes it to `deactivate_{$plugin}`.
	 */
	public function run( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			// An activation's per-blog pass still running stops with the plugin.
			ActivationSweep::stop();

			$last = NetworkSites::each_blog_until(
				microtime( true ) + BackgroundStep::budget(),
				function () {
					$this->teardown_blog();
				},
				'deactivation'
			);
			if ( 0 !== $last ) {
				Logger::log_warning(
					'Durabl: deactivation ran out of time; the blogs after this one keep inert cron events.',
					array( 'blog_id' => $last )
				);
			}
		} else {
			$this->teardown_blog();
		}

		// Once per installation, outside the walk: one `wp-includes`, one uploads tree.
		self::remove_folder_protection();

		// Sweep again at the very end of the request: RequestRecorder books the
		// deferred log trim from a shutdown function registered back on
		// `plugins_loaded`, i.e. after this hook. A `shutdown` action would fire
		// ahead of it; a shutdown function queues behind it. The current blog only —
		// that is the blog whose request is being recorded.
		$this->defer( array( CronRegistry::class, 'unschedule_by_prefix' ) );
	}

	/**
	 * Unbook everything the blog the request is switched to has scheduled, and drop its
	 * rewrite rules where they may carry the My Account endpoints — the filter adding
	 * them stops running with the plugin.
	 */
	private function teardown_blog(): void {
		$this->cron->unschedule_blog();
		AccountEndpoints::soft_flush();
	}

	/**
	 * Take the "Protect system folders" rules out while that switch is on. The switch is
	 * the gate because the rules are written only while it is on, so an install that
	 * never used it does no file work here. Not gated on
	 * {@see FolderProtection::supported()}: a WP-CLI deactivation has no `$is_apache`.
	 *
	 * Skipped on an installation running several networks: `wp-includes` and the main
	 * uploads tree are shared by all of them, while the switch and the activation are
	 * per network, so one network's deactivation would strip the rules another relies
	 * on. Uninstall, which is installation-wide, still removes them. A failure (e.g. a
	 * linked `.htaccess`) is logged and never stops the deactivation.
	 */
	private static function remove_folder_protection(): void {
		try {
			if ( ! HardeningSettings::enabled( HardeningSettings::PROTECT_SYSTEM_FOLDERS ) ) {
				return;
			}

			if ( BlogScope::multi_network() ) {
				Logger::log_warning(
					'The folder protection rules were kept on deactivation: the folders are shared by every network of this installation.',
					array( 'reason' => 'multi_network' )
				);

				return;
			}

			if ( FolderProtection::remove() ) {
				return;
			}

			$context = array( 'reason' => FolderProtection::has_linked_file() ? FolderProtection::LINKED_FILE : 'not_removed' );
		} catch ( \Throwable $e ) {
			$context = array(
				'reason'  => 'error',
				'message' => $e->getMessage(),
			);
		}

		Logger::log_warning(
			'The folder protection rules could not be removed on deactivation. A file that was not rewritten keeps the rules it had.',
			$context
		);
	}

	/**
	 * Queue a callback for the end of the request. Seam so tests do not leave a real
	 * shutdown function behind.
	 *
	 * @param callable(): void $callback
	 */
	protected function defer( callable $callback ): void {
		register_shutdown_function( $callback );
	}
}
