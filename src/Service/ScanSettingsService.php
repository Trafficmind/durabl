<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Scanner\IncrementalScanCron;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\ScanScheduler;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Scan-settings CRUD orchestration: wraps the static {@see ScanSettings}
 * option gateway, enforces the scan-in-progress write-guard, and re-books
 * WP-Cron scheduling when the schedule slice changes.
 */
class ScanSettingsService {

	/** @var ScanLockGuard */
	private $lock_guard;

	public function __construct(
		ScanLockGuard $lock_guard
	) {
		$this->lock_guard = $lock_guard;
	}

	/**
	 * The scan settings with the installation token status.
	 *
	 * @return array<string,mixed>
	 */
	public function get_settings(): array {
		return $this->with_installation_token_status( ScanSettings::get() );
	}

	/**
	 * Apply a partial settings update and return the full updated payload.
	 *
	 * @param array{general?:array<string,bool>,intent?:array<string,bool>,schedule?:array<string,mixed>,performance?:array<string,mixed>,advanced?:array<string,mixed>} $data
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update_settings( array $data ) {
		$locked = $this->scan_running();
		if ( null !== $locked ) {
			return $locked;
		}

		$domain_requested   = $this->requests_option( $data, 'general', ScanGeneral::OPTION_DOMAIN_BLOCKLIST )
			|| $this->requests_option( $data, 'intent', ScanGeneral::OPTION_DOMAIN_BLOCKLIST );
		$domain_was_enabled = ScanGeneral::is_enabled( ScanGeneral::OPTION_DOMAIN_BLOCKLIST );

		$updated = ScanSettings::update( $data );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		// Re-book WP-Cron events whenever the schedule slice was touched so
		// the next slot reflects the new settings without waiting for the
		// rolling re-book that handle_scheduled_scan() does after each run.
		// Across every blog: cron lives in each blog's own options, so a subsite
		// would otherwise keep firing the schedule this save just replaced.
		if ( isset( $data['schedule'] ) && is_array( $data['schedule'] ) ) {
			ScanScheduler::reschedule_network();
		}

		// Enabling this engine must not wait for tomorrow's refresh tick. Also
		// re-arm it when a full settings save explicitly keeps it enabled while
		// the snapshot is still absent after an earlier transport/filesystem error.
		// The is_enabled() check gates on the post-update effective state, so a
		// request the subscription gate refused never books a doomed install.
		if ( $domain_requested
			&& ScanGeneral::is_enabled( ScanGeneral::OPTION_DOMAIN_BLOCKLIST )
			&& ( ! $domain_was_enabled || ! DomainBlocklistInstaller::is_installed() ) ) {
			DomainBlocklistInstaller::schedule_install_now();
		}

		// Switching background monitoring on starts its chains on this blog now;
		// the hourly watchdog brings them up on every other blog.
		if ( ScanAdvanced::incremental_monitoring() ) {
			IncrementalScanCron::schedule();
		}

		return $this->with_installation_token_status( $updated );
	}

	/**
	 * Restore the default scan settings unless a scan is in progress.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function restore_defaults() {
		$locked = $this->scan_running();
		if ( null !== $locked ) {
			return $locked;
		}

		ScanSettings::restore_defaults();
		ScanScheduler::reschedule_network();
		if ( ScanGeneral::is_enabled( ScanGeneral::OPTION_DOMAIN_BLOCKLIST ) && ! DomainBlocklistInstaller::is_installed() ) {
			DomainBlocklistInstaller::schedule_install_now();
		}
		return $this->with_installation_token_status( ScanSettings::get() );
	}

	/**
	 * The refusal while a scan is active, or null. A stopped run whose last step still
	 * runs is told apart: the advice to stop the scan would be wrong there.
	 */
	public function scan_running(): ?\WP_Error {
		if ( ! $this->lock_guard->is_in_progress() ) {
			return null;
		}
		if ( $this->lock_guard->stopped_step_running() ) {
			return ApiError::precondition( 'scan_running', __( 'The scan is still stopping. Try again in a moment.', 'durabl' ) );
		}

		return ApiError::precondition( 'scan_running', __( 'Scan settings cannot be changed while a scan is in progress. Stop the scan first.', 'durabl' ) );
	}

	/**
	 * Whether a scan-option section of the request turns an option on.
	 *
	 * @param array<string,mixed> $data    Update payload.
	 * @param string              $section `general` or `intent`.
	 * @param string              $id      Option id.
	 */
	private function requests_option( array $data, string $section, string $id ): bool {
		return isset( $data[ $section ][ $id ] ) && (bool) $data[ $section ][ $id ];
	}

	/**
	 * Add capability metadata needed by the scanner settings UI.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private function with_installation_token_status( array $settings ): array {
		$settings['has_installation_token'] = AccessGate::connected();
		return $settings;
	}
}
