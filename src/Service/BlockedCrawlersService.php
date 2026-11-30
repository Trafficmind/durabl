<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;

defined( 'ABSPATH' ) || exit;

/**
 * Local store of blocked AI/LLM crawler codes, persisted in the
 * `durabl_blocked_crawlers` option as a list of catalogue `code`s
 * (see {@see UserAgentParser::listed_crawlers()}). Grouped crawlers are blocked
 * only through their group's code ({@see CrawlerSignatures::OTHER_CRAWLERS_CODE}).
 *
 * The catalogue's last entry is {@see UserAgentParser::UNKNOWN_CRAWLER_CODE},
 * so blocking every automated client no signature names is stored, validated
 * and enforced as one more code rather than as a flag of its own.
 *
 * This is the unbound counterpart to the remote
 * {@see AICrawlersService::update_crawler_status()} (which persists status
 * upstream by integer id): the {@see \Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall}
 * reads this list on each request and serves a 403 when the request's crawler
 * code is listed, on every plan. Codes are validated against the catalogue on
 * write, so the WAF read path only has to test list membership.
 *
 * On a bound site the panel holds the statuses and the list is their mirror
 * ({@see self::mirror()}): the edge enforces them for proxied hosts, and this
 * list is what the firewall enforces on a host the edge does not serve.
 *
 * The list is **network-scoped** ({@see NetworkOptions}), like the rest of the WAF
 * rule set: the only writers are the two `/ai-crawlers/status*` routes, which demand
 * `manage_network_options` and are served from the network admin — i.e. the main
 * site's context — while {@see \Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall}
 * runs in whichever blog answers the request. Per blog, a network administrator
 * blocking `gptbot` wrote the main site's row and every other blog read an empty
 * list, with no subsite page or route able to correct it — and the subsite-readable
 * `GET /ai-crawlers` showed every crawler allowed while the network screen showed it
 * blocked.
 */
class BlockedCrawlersService {

	public const OPTION = 'durabl_blocked_crawlers';

	/**
	 * `{ zone, codes }` — the list the bound zone last agreed on ({@see self::synced_codes()}).
	 * Born network-scoped and read only by the mirror and the WAF move, so in neither
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} nor its prime.
	 */
	public const OPTION_SYNCED = 'durabl_blocked_crawlers_synced';

	/**
	 * The stored list as written, unfolded: one option read, for the firewall's early exit.
	 *
	 * @return string[]
	 */
	public function stored_codes(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );

		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * The currently-blocked listed codes: the stored list folded by {@see self::fold()}.
	 *
	 * @return string[]
	 */
	public function blocked_codes(): array {
		return self::fold( $this->stored_codes() );
	}

	/**
	 * Fold stored codes onto listed ones: a legacy code takes its new name; grouped,
	 * exempt and unknown codes are dropped, so an old single-crawler block never widens
	 * into a block of its whole group.
	 *
	 * @param string[] $codes
	 * @return string[]
	 */
	public static function fold( array $codes ): array {
		$listed = array();
		foreach ( $codes as $code ) {
			$code       = (string) $code;
			$listed_one = UserAgentParser::listed_code( $code );
			if ( null === $listed_one ) {
				continue;
			}
			if ( CrawlerSignatures::OTHER_CRAWLERS_CODE === $listed_one && CrawlerSignatures::OTHER_CRAWLERS_CODE !== $code ) {
				continue;
			}
			$listed[] = $listed_one;
		}

		return array_values( array_unique( $listed ) );
	}

	/**
	 * Whether a request with this crawler code is blocked — the firewall's answer. A
	 * null/empty code (no crawler recognised) and an exempt one never are.
	 */
	public function is_blocked( ?string $code ): bool {
		if ( null === $code || '' === $code ) {
			return false;
		}

		$listed = UserAgentParser::listed_code( $code );

		return null !== $listed && in_array( $listed, $this->blocked_codes(), true );
	}

	/**
	 * Add or remove a crawler code from the blocked list. The code is
	 * validated against the known-crawler catalogue server-side; an unknown
	 * code is rejected rather than silently stored.
	 *
	 * @param string $code    Catalogue crawler code (e.g. `gptbot`).
	 * @param bool   $blocked True to block, false to allow (unblock).
	 * @return string[]|\WP_Error The updated blocked-code list, a 422 error when
	 *                            the code is not a known crawler, or a 500 error
	 *                            when the option write failed.
	 */
	public function set_status( string $code, bool $blocked ) {
		return $this->set_status_batch( array( $code ), $blocked );
	}

	/**
	 * Batch counterpart to {@see self::set_status()}: apply the same
	 * allow/block status to multiple catalogue codes in a single option
	 * write. Every code is validated against the catalogue up front, so a
	 * batch containing one unknown code is rejected entirely rather than
	 * silently applying the valid codes and dropping the rest.
	 *
	 * A write that does not commit is reported rather than swallowed: the caller
	 * is the `/ai-crawlers/status*` handler, which answers the returned list to a
	 * table whose toggle has already flipped optimistically, so a discarded
	 * failure would leave the screen showing a crawler as blocked while
	 * `AiCrawlerFirewall` never sees it.
	 *
	 * @param string[] $codes   Catalogue crawler codes (e.g. `gptbot`).
	 * @param bool     $blocked True to block, false to allow (unblock).
	 * @return string[]|\WP_Error The updated blocked-code list, a 422 error when
	 *                            any code is not a known crawler, or a 500 error
	 *                            when the option write failed.
	 */
	public function set_status_batch( array $codes, bool $blocked ) {
		if ( ! empty( array_diff( $codes, self::known_codes() ) ) ) {
			return ApiError::unprocessable(
				'ai_crawlers_unknown_code',
				__( 'The selected crawler is not recognized by Crawl Control', 'durabl' )
			);
		}

		$current = $this->blocked_codes();
		$updated = $blocked
			? array_values( array_unique( array_merge( $current, $codes ) ) )
			: array_values( array_diff( $current, $codes ) );

		// Only touch the option when the list actually changes so an idempotent
		// call doesn't churn autoloaded options.
		if ( $updated !== $current ) {
			// Autoload stated explicitly: the firewall reads this list at
			// `plugins_loaded` on every front-end request, and the single-site
			// fall-through of `update_site_option()` would force `autoload = false`
			// and buy that read a dedicated SELECT. Ignored on multisite, where
			// `sitemeta` has no such column.
			//
			// The guard above is what makes `false` unambiguous here. Both
			// `update_option()` and `update_network_option()` answer false for an
			// unchanged value, but `$updated` is always a normalised list of unique
			// strings — the same shape {@see self::blocked_codes()} returns — so a
			// stored value identical to it would have made `$current === $updated`
			// and skipped this branch. What is left is a genuine write failure, and
			// on multisite that is now a `wp_sitemeta` write rather than a
			// `wp_options` one. Reporting `$updated` anyway would answer 200 with a
			// list the table shows as blocked while `AiCrawlerFirewall` keeps waving
			// the crawler through.
			if ( ! NetworkOptions::update( self::OPTION, $updated, true ) ) {
				// `value` carries the codes because they are a fixed catalogue
				// vocabulary — validated against `known_codes()` above, so nothing
				// caller-supplied reaches the line. Keys are `LogSanitizer`'s, which
				// drops anything it does not list.
				Logger::log_warning(
					'BlockedCrawlers: could not persist the AI-crawler block list (' . self::OPTION . ').',
					array(
						'action' => $blocked ? 'block' : 'allow',
						'value'  => implode( ',', $codes ),
						'count'  => count( $codes ),
					)
				);

				return new \WP_Error(
					'ai_crawlers_store_failed',
					__( 'Could not save the crawler block list', 'durabl' ),
					array( 'status' => 500 )
				);
			}
		}

		return $updated;
	}

	/**
	 * Mirror the panel's statuses into the list (TM-2942). Merge, not replace:
	 * a code the answer names as `blocked` is added, one it names as `allowed`
	 * is removed, and a code it does not name keeps its local state — so a
	 * partial answer can never lift a block. Only listed codes are taken; the
	 * rest of the answer never reaches the option.
	 *
	 * Called only once the zone owns the list
	 * ({@see WafHandoverService::zone_owns_crawler_section()}): before the move has
	 * pushed the local list, the zone's answer is its default, and mirroring it would
	 * lift every local block. The result is recorded as the list this zone last agreed
	 * on ({@see self::synced_codes()}).
	 *
	 * @param array<string, string> $statuses code => `blocked`|`allowed`.
	 * @param string                $zone     The zone the answer came from; '' records nothing.
	 * @return bool False when the write did not commit (logged); true otherwise.
	 */
	public function mirror( array $statuses, string $zone = '' ): bool {
		$updated = self::merged( $this->blocked_codes(), $statuses );
		if ( ! $this->store_mirrored( $updated ) ) {
			return false;
		}
		if ( '' !== $zone ) {
			$this->record_synced( $zone, $updated );
		}

		return true;
	}

	/**
	 * Apply statuses the operator just wrote to the zone, and only those, while the
	 * zone does not own the list yet: the local list stays the one the move will push,
	 * with this change in it, so the move cannot revert it. The record of what the zone
	 * agreed on follows the same change.
	 *
	 * @param array<string, string> $statuses code => `blocked`|`allowed`.
	 * @return bool False when the write did not commit (logged); true otherwise.
	 */
	public function apply_confirmed( array $statuses, string $zone ): bool {
		if ( ! $this->store_mirrored( self::merged( $this->blocked_codes(), $statuses ) ) ) {
			return false;
		}
		$synced = $this->synced_codes( $zone );
		if ( null !== $synced ) {
			$this->record_synced( $zone, self::merged( $synced, $statuses ) );
		}

		return true;
	}

	/**
	 * The list this zone and this server last agreed on — written by a mirror of the
	 * zone's answer and by the move that pushed the local list — or null when nothing
	 * was agreed for this zone. A later move pushes only what changed locally since
	 * ({@see WafHandoverService}), so a block or unblock made while the subscription
	 * had lapsed reaches the zone instead of being reverted by the next mirror.
	 *
	 * @return string[]|null
	 */
	public function synced_codes( string $zone ): ?array {
		$synced = NetworkOptions::get( self::OPTION_SYNCED, array() );
		if ( ! is_array( $synced ) || ( $synced['zone'] ?? null ) !== $zone || ! is_array( $synced['codes'] ?? null ) ) {
			return null;
		}

		return array_values( array_map( 'strval', $synced['codes'] ) );
	}

	/**
	 * Record what this zone and this server agree on ({@see self::synced_codes()}).
	 *
	 * @param string[] $codes
	 */
	public function record_synced( string $zone, array $codes ): void {
		$codes = array_values( array_unique( array_map( 'strval', $codes ) ) );
		sort( $codes );
		$value = array(
			'zone'  => $zone,
			'codes' => $codes,
		);
		if ( NetworkOptions::get( self::OPTION_SYNCED, array() ) !== $value ) {
			NetworkOptions::update( self::OPTION_SYNCED, $value, false );
		}
	}

	/**
	 * $current with $statuses applied: listed codes only, `blocked` added, `allowed`
	 * removed, anything else left as it is.
	 *
	 * @param string[]              $current
	 * @param array<string, string> $statuses
	 * @return string[]
	 */
	private static function merged( array $current, array $statuses ): array {
		$known   = self::known_codes();
		$updated = $current;
		foreach ( $statuses as $code => $status ) {
			$code = (string) $code;
			if ( ! in_array( $code, $known, true ) ) {
				continue;
			}
			if ( 'blocked' === $status ) {
				$updated[] = $code;
			} elseif ( 'allowed' === $status ) {
				$updated = array_diff( $updated, array( $code ) );
			}
		}

		return array_values( array_unique( $updated ) );
	}

	/**
	 * Write $updated when it differs from the stored list.
	 *
	 * @param string[] $updated
	 */
	private function store_mirrored( array $updated ): bool {
		$sorted_current = $this->blocked_codes();
		$sorted_updated = $updated;
		sort( $sorted_current );
		sort( $sorted_updated );
		if ( $sorted_current === $sorted_updated ) {
			return true;
		}

		// Autoloaded for the same reason as in set_status_batch().
		if ( ! NetworkOptions::update( self::OPTION, $updated, true ) ) {
			Logger::log_warning(
				'BlockedCrawlers: could not mirror the panel\'s AI-crawler statuses (' . self::OPTION . ').',
				array( 'count' => count( $updated ) )
			);

			return false;
		}

		return true;
	}

	/**
	 * Upgrade cleanup: store the folded list. Idempotent, so it runs on every network
	 * upgrade; a failed write is only logged, since reads fold the same way.
	 */
	public static function migrate_stored_codes(): void {
		$stored = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return;
		}

		$stored  = array_map( 'strval', $stored );
		$updated = self::fold( $stored );
		if ( array_values( $stored ) === $updated ) {
			return;
		}

		// Blocks that no longer map to a listed row are lifted; record which, since the UI cannot show them.
		$dropped = array_values(
			array_filter(
				$stored,
				static function ( string $code ): bool {
					return array() === self::fold( array( $code ) );
				}
			)
		);
		if ( ! empty( $dropped ) ) {
			Logger::log_warning(
				'BlockedCrawlers: lifted AI-crawler blocks that are no longer listed individually.',
				array(
					'value' => implode( ',', $dropped ),
					'count' => count( $dropped ),
				)
			);
		}

		if ( ! NetworkOptions::update( self::OPTION, $updated, true ) ) {
			Logger::log_warning(
				'BlockedCrawlers: could not migrate the AI-crawler block list (' . self::OPTION . ').',
				array( 'count' => count( $updated ) )
			);
		}
	}

	/**
	 * Every crawler code the list may hold: the listed rows of the catalogue.
	 *
	 * @return string[]
	 */
	private static function known_codes(): array {
		return array_column( UserAgentParser::listed_crawlers(), 'code' );
	}
}
