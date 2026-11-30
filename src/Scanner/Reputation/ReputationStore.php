<?php
namespace Durabl\Plugin\Scanner\Reputation;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Persists the latest reputation snapshot for the spam / spamvertising scan
 * cards, one option per check. Written on every run of the check (including a
 * clean result) so the cards always reflect the last scan, and so the previous
 * run's `score` can be carried forward as `last_score` — the one value the
 * redesign needs kept across runs.
 *
 * The store is shape-agnostic: the check owns the snapshot payload (score,
 * sources, counts, …); the store only namespaces it by check, injects
 * `last_score` + `checked_at`, and writes with autoload=false (read only in
 * admin / REST, never per front-end request — matches the ScanNotify discipline).
 *
 * Network-scoped: both checks report on the one domain the panel binds, so there is one
 * reputation per network.
 */
class ReputationStore {

	const CHECKS = array(
		ScanSettings::CHECK_SPAMVERTISING,
		ScanSettings::CHECK_SPAM_CHECK,
	);

	private static function option_key( string $check_id ): string {
		return DURABL_PREFIX . 'scan_reputation_' . $check_id;
	}

	/**
	 * Every stored snapshot name, for the network-key inventory.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array_map( array( self::class, 'option_key' ), self::CHECKS );
	}

	/**
	 * Store the newest snapshot for a check. The previous snapshot's `score`
	 * becomes this one's `last_score` (null when the check has never run), and
	 * `checked_at` is stamped in UTC. Unknown check ids are ignored so a caller
	 * can never write an arbitrary option key.
	 *
	 * `run_id` identifies which scan run produced this snapshot, so a reader can
	 * tell it apart from a stale one left over from a prior run (the option is
	 * never cleared on scan start — only overwritten once the check completes).
	 * {@see \Durabl\Plugin\Service\ScanResultsService::get_reputation()} is
	 * where that staleness check actually happens.
	 *
	 * @param array<string,mixed> $snapshot Check-owned payload; expected to carry `score`.
	 * @param int                 $run_id   Scan run that produced this snapshot; 0 outside a scan context (e.g. unit tests).
	 */
	public static function record( string $check_id, array $snapshot, int $run_id = 0 ): void {
		if ( ! in_array( $check_id, self::CHECKS, true ) ) {
			return;
		}

		$previous               = self::get( $check_id );
		$snapshot['last_score'] = ( null !== $previous && isset( $previous['score'] ) )
			? (int) $previous['score']
			: null;
		$snapshot['checked_at'] = current_time( 'mysql', true );
		$snapshot['run_id']     = $run_id;

		NetworkOptions::update( self::option_key( $check_id ), $snapshot, false );
	}

	/**
	 * Latest snapshot for a check, or null when it has never run / the id is
	 * unknown.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get( string $check_id ): ?array {
		if ( ! in_array( $check_id, self::CHECKS, true ) ) {
			return null;
		}
		$value = NetworkOptions::get( self::option_key( $check_id ), null );
		return is_array( $value ) ? $value : null;
	}
}
