<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\ActionLog\SettingsEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\Repository\CspSourcesRepository;
use Durabl\Plugin\Scanner\IncrementalScanCron;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Settings\Defaults;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → General's "Reset Durabl settings": the settings back to the values of a
 * fresh installation ({@see Defaults}).
 *
 * Plain options are removed and seeded again by the installation's own seeding
 * ({@see Defaults::seed()}), so the result is the fresh install's by construction. A
 * setting whose write does more than store a value goes through its owner's writer:
 * OWASP (upstream on a bound zone), the scan options (the schedule re-booked, the
 * blocklist installer armed), Site hardening (the `.htaccess` rules removed; a deleted
 * `readme.html` is not brought back, as switching that switch off never does),
 * the backup schedule (its cron event) and the shop integrations (the My Account
 * endpoints re-generated). The security headers option is restored on its save lock
 * ({@see SecurityHeadersService::restore_defaults()}), which ends CSP learning mode, and
 * what learning collected for this network is removed under the same lock.
 *
 * Not reset: the consents and data collection, the connection, the domain, the CDN,
 * the zone's settings other than OWASP, the reCAPTCHA keys, the passkey relying party,
 * the visitor IP source, Under Attack Mode, and lists and texts — the trusted
 * addresses, blocked usernames, Live Traffic ignore rules, notification recipients,
 * block and lockout messages, scan exclusions and signatures.
 *
 * No restored value blocks an address or requires a factor of an account that has none
 * on file. Two-factor and passkeys are switched back on, so an account that set one up
 * is asked for it again.
 */
class SettingsResetService {

	/** @var OWASPSettingsService */
	private $owasp;

	/** @var ScanSettingsService */
	private $scan_settings;

	/** @var SiteHardeningService */
	private $hardening;

	/** @var DatabaseBackupService */
	private $backups;

	/** @var ActionLogsService */
	private $audit;

	/** @var SecurityHeadersService */
	private $security_headers;

	/** @var CspSourcesRepository */
	private $csp_sources;

	public function __construct(
		OWASPSettingsService $owasp,
		ScanSettingsService $scan_settings,
		SiteHardeningService $hardening,
		DatabaseBackupService $backups,
		ActionLogsService $audit,
		SecurityHeadersService $security_headers,
		CspSourcesRepository $csp_sources
	) {
		$this->owasp            = $owasp;
		$this->scan_settings    = $scan_settings;
		$this->hardening        = $hardening;
		$this->backups          = $backups;
		$this->audit            = $audit;
		$this->security_headers = $security_headers;
		$this->csp_sources      = $csp_sources;
	}

	/**
	 * Refused while a scan runs: its options cannot be written then, and the reset would
	 * land without them. Every part is attempted even after one fails; OWASP goes last,
	 * since only it can be refused by the panel. The reset is recorded in the audit log
	 * whatever the outcome.
	 *
	 * @return \WP_Error|null The refusal, `settings_reset_incomplete` when a part failed,
	 *                        or null once everything is reset.
	 */
	public function reset(): ?\WP_Error {
		$locked = $this->scan_settings->scan_running();
		if ( null !== $locked ) {
			return $locked;
		}

		foreach ( array_keys( Defaults::network_settings() ) as $option ) {
			// Restored below on its own save lock.
			if ( SecurityHeaderSettings::OPTION !== $option ) {
				NetworkOptions::purge( $option );
			}
		}
		foreach ( array_keys( Defaults::blog_settings() ) as $option ) {
			delete_option( $option );
		}
		Defaults::seed();

		/** @var array<string, \WP_Error> $failed Part => its error, in the order attempted. */
		$failed = array();

		// The restored option holds no learning session, so its rows go too, on the same lock.
		$security_headers = $this->security_headers->restore_defaults(
			function () {
				return $this->csp_sources->delete_all() ? true : ApiError::internal( 'settings_reset_csp_learning_failed' );
			}
		);
		if ( $security_headers instanceof \WP_Error ) {
			$failed['security_headers'] = $security_headers;
		}

		if ( ! IntegrationPolicy::save( Defaults::integrations() ) ) {
			$failed['integrations'] = ApiError::internal( 'settings_reset_integrations_failed' );
		}

		$this->backups->update_schedule( array() );

		// The exclusions and the signatures are lists, kept like the others; the remote
		// analysis option follows its consent, which the reset leaves as it is.
		$advanced = ScanAdvanced::get();
		$scan     = $this->scan_settings->restore_defaults();
		if ( $scan instanceof \WP_Error ) {
			$failed['scan'] = $scan;
		} else {
			ScanAdvanced::update(
				array(
					'exclude_patterns'       => $advanced['exclude_patterns'],
					'signatures'             => $advanced['signatures'],
					'incremental_monitoring' => ScanAdvanced::FRESH_INSTALL_INCREMENTAL_MONITORING,
				)
			);
			ScanGeneral::set_enabled(
				ScanGeneral::OPTION_REMOTE_MALWARE_ANALYSIS,
				ConsentService::granted( ConsentService::AGREEMENT_FILE_AUDIT )
			);
			if ( ScanAdvanced::incremental_monitoring() ) {
				IncrementalScanCron::schedule();
			}
		}

		$hardening = $this->hardening->update( Defaults::hardening() );
		if ( $hardening instanceof \WP_Error ) {
			$failed['hardening'] = $hardening;
		}

		$owasp = $this->owasp->update( Defaults::owasp() );
		if ( null !== $owasp ) {
			$failed['owasp'] = $owasp;
		}

		$this->audit->add( ActionLogsService::CATEGORY_SETTINGS, SettingsEvents::DURABL_SETTINGS_RESET, 'Durabl settings', array( 'complete' => array() === $failed ) );

		return array() === $failed ? null : self::incomplete( $failed );
	}

	/**
	 * One answer for the parts that failed: the first one's status and message. The
	 * reset is idempotent, so the operator runs it again.
	 *
	 * @param non-empty-array<string, \WP_Error> $failed Part => its error, in the order attempted.
	 */
	private static function incomplete( array $failed ): \WP_Error {
		$codes = array();
		foreach ( $failed as $part => $error ) {
			$codes[ $part ] = $error->get_error_code();
		}
		Logger::log_error( '[settings-reset] Some settings could not be reset', array( 'failed' => $codes ) );

		$first = reset( $failed );

		return ApiError::partial(
			'settings_reset_incomplete',
			sprintf(
				/* translators: %s: why the first setting that failed could not be reset. */
				__( 'Some settings could not be reset; the others are reset to defaults. %s', 'durabl' ),
				$first->get_error_message()
			),
			$first
		);
	}
}
