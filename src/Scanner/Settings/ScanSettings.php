<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical check IDs and top-level settings gateway.
 *
 * All option storage is delegated to the respective settings classes:
 *  ScanGeneral, ScanPerformance, ScanAdvanced, ScanSchedule.
 *
 * All of them are network-scoped ({@see NetworkOptions}), like the scan they configure:
 * one filesystem, one run, one network-admin-only page.
 *
 * Check instantiation and enabled-check resolution live in CheckRegistry.
 */
class ScanSettings {

	const CHECK_SPAM_CHECK              = 'spam_check';
	const CHECK_SERVER_STATE            = 'server_state';
	const CHECK_DISK_SPACE              = 'disk_space';
	const CHECK_WAF_STATUS              = 'waf_status';
	const CHECK_FILE_INDEX              = 'file_index';
	const CHECK_OUTDATED_VERSIONS       = 'outdated_versions';
	const CHECK_SUSPICIOUS_ADMINS       = 'suspicious_admins';
	const CHECK_DATABASE_CONTENT        = 'database_content';
	const CHECK_PUBLIC_CONFIG           = 'public_config';
	const CHECK_WEAK_PASSWORDS          = 'weak_passwords';
	const CHECK_CORE_FILE_HASH          = 'core_file_hash';
	const CHECK_PLUGIN_FILE_HASH        = 'plugin_file_hash';
	const CHECK_THEME_FILE_HASH         = 'theme_file_hash';
	const CHECK_FILE_CONTENT_MALWARE    = 'file_content_malware';
	const CHECK_REMOTE_MALWARE_ANALYSIS = 'remote_malware_analysis';
	const CHECK_SUSPICIOUS_OPTIONS      = 'suspicious_options';
	const CHECK_SUSPECTED_FILES         = 'suspected_files';
	const CHECK_KNOWN_VULNERABILITIES   = 'known_vulnerabilities';
	const CHECK_SPAMVERTISING           = 'spamvertising';
	const CHECK_SITE_HARDENING          = 'site_hardening';
	// Silent post-processing check (no user option of its own): confirms the
	// content checks' local-prefix domain-blocklist candidates against the
	// authoritative platform list. Auto-included by CheckRegistry::enabled()
	// whenever ScanGeneral::OPTION_DOMAIN_BLOCKLIST is on.
	const CHECK_DOMAIN_BLOCKLIST_CONFIRM = 'domain_blocklist_confirm';

	/**
	 * Every stored scan-settings option name, across all four sections. Each one
	 * derives its own list through ScanOptionSection.
	 *
	 * Two consumers: the prime below and the network-key inventory
	 * ({@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}).
	 *
	 * Settings only: the run's own state (status, checkpoints, step locks, tokens)
	 * is written by one request and read by the next, so it must never be primed.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array_merge(
			ScanGeneral::option_names(),
			ScanSchedule::option_names(),
			ScanPerformance::option_names(),
			ScanAdvanced::option_names()
		);
	}

	/**
	 * Loads every scan-settings option into the cache its reads consult with one query.
	 * All are stored with autoload off, so each name otherwise costs its own SELECT —
	 * on the write path too, since a write reads the old value first.
	 */
	public static function prime(): void {
		NetworkOptions::prime_names( self::option_names() );
	}

	/**
	 * Returns the full settings payload for the frontend.
	 *
	 * @return array{general:array<string,array<string,mixed>>,schedule:array<string,mixed>,performance:array<string,mixed>,advanced:array<string,mixed>}
	 */
	public static function get(): array {
		self::prime();

		return array(
			'general'     => ScanGeneral::all_states(),
			'schedule'    => ScanSchedule::get(),
			'performance' => ScanPerformance::get(),
			'advanced'    => ScanAdvanced::get(),
		);
	}

	/**
	 * Apply a partial settings update. Each section is optional; unknown keys are ignored.
	 * Returns the full updated settings payload, or a WP_Error if any section fails
	 * validation. Validation happens for every section before any option is persisted,
	 * so a bad value in one slice cannot leave another slice partially saved.
	 *
	 * The scan options arrive in two sections. `general` carries the values the
	 * page shows, which for a locked option is the gate's mask, so it is applied
	 * to unlocked options only. `intent` carries stored intent explicitly, the
	 * `intent` key of {@see ScanGeneral::all_states()}, and is applied whatever
	 * the gate; it is the only way to change a locked option's stored value.
	 *
	 * @param array{general?:array<string,bool>,intent?:array<string,bool>,schedule?:array<string,mixed>,performance?:array<string,mixed>,advanced?:array<string,mixed>} $data
	 * @return array{general:array<string,array<string,mixed>>,schedule:array<string,mixed>,performance:array<string,mixed>,advanced:array<string,mixed>}|\WP_Error
	 */
	public static function update( array $data ) {
		$general     = self::sanitize_option_map( $data['general'] ?? null );
		$intent      = self::sanitize_option_map( $data['intent'] ?? null );
		$performance = null;
		$advanced    = null;
		$schedule    = null;

		if ( isset( $data['performance'] ) && is_array( $data['performance'] ) ) {
			$performance = ScanPerformance::sanitize( $data['performance'] );
		}

		if ( isset( $data['advanced'] ) && is_array( $data['advanced'] ) ) {
			$advanced = ScanAdvanced::sanitize( $data['advanced'] );
			if ( is_wp_error( $advanced ) ) {
				return $advanced;
			}
		}

		if ( isset( $data['schedule'] ) && is_array( $data['schedule'] ) ) {
			$schedule = ScanSchedule::sanitize( $data['schedule'] );
		}

		// Writers pay for reads too: the write reads the old value to decide
		// whether to write at all. Primed after validation so a rejected payload
		// costs no query.
		self::prime();

		if ( ! empty( $general ) || ! empty( $intent ) ) {
			foreach ( ScanGeneral::all() as $option ) {
				// Explicit intent wins over the shown value for the same option.
				if ( array_key_exists( $option->id, $intent ) ) {
					ScanGeneral::set_enabled( $option->id, $intent[ $option->id ] );
					continue;
				}
				// `all_states()` reports a locked option's `enabled` gate-masked,
				// so `general` carries no intent for one: skip it in either
				// direction rather than persist the mask.
				if ( $option->is_locked() || ! array_key_exists( $option->id, $general ) ) {
					continue;
				}
				ScanGeneral::set_enabled( $option->id, $general[ $option->id ] );
			}
		}
		if ( null !== $performance ) {
			ScanPerformance::update( $performance );
		}
		if ( null !== $advanced ) {
			ScanAdvanced::update( $advanced );
		}
		if ( null !== $schedule ) {
			ScanSchedule::update( $schedule );
		}

		return self::get();
	}

	/**
	 * Reduces a scan-option map from a request to the known option ids, each
	 * cast to a boolean. Anything that is not an array yields an empty map.
	 *
	 * @param mixed $map Raw `general` or `intent` section.
	 * @return array<string,bool>
	 */
	private static function sanitize_option_map( $map ): array {
		if ( ! is_array( $map ) ) {
			return array();
		}
		$valid_ids = ScanGeneral::option_ids();
		$result    = array();
		foreach ( $map as $option_id => $enabled ) {
			if ( in_array( $option_id, $valid_ids, true ) ) {
				$result[ $option_id ] = (bool) $enabled;
			}
		}
		return $result;
	}

	public static function restore_defaults(): void {
		self::prime();

		ScanGeneral::restore_defaults();
		ScanPerformance::restore_defaults();
		ScanAdvanced::restore_defaults();
		ScanSchedule::restore_defaults();
	}
}
