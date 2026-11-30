<?php
namespace Durabl\Plugin\Scanner\Reputation;

defined( 'ABSPATH' ) || exit;

/**
 * Reputation score (0-100, higher = cleaner) for the IP Spam Check card.
 * Domain-reputation scoring belongs to the Go service, which owns provider
 * availability and provider/list policy; PHP only validates and stores it.
 */
class ReputationScore {

	/**
	 * Spam-check (IP blacklist) score: share of consulted IP-reputation sources
	 * that did not list the site's addresses.
	 */
	public static function spam_check( int $clean_sources, int $total_sources ): int {
		return self::clean_ratio( $clean_sources, $total_sources );
	}

	/**
	 * Clean / total as a 0-100 integer. No sources consulted yields 0 — the
	 * caller decides whether that case is worth recording (an unreachable or
	 * empty result usually is not). `clean` is clamped into [0, total] so a
	 * miscount can never produce a score above 100 or below 0.
	 */
	private static function clean_ratio( int $clean, int $total ): int {
		if ( $total <= 0 ) {
			return 0;
		}
		$clean = max( 0, min( $clean, $total ) );
		return (int) round( 100 * $clean / $total );
	}
}
