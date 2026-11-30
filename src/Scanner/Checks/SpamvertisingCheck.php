<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Scanner\Reputation\ReputationStore;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces whether the site appears on spam, malware, or abuse blacklists.
 *
 * The plugin POSTs the site URL to the Trafficmind api-gateway in one HTTP
 * call. The gateway returns one `listings` entry per provider sublist/tag,
 * each carrying a `listed` flag — `true` for a hit, `false` for a clean
 * verdict. The plugin rolls every entry into a single CheckFinding (one row
 * per domain) whose `data.listings` carries the full provider audit so
 * the UI can expand it. Cache / cron / blocklist polling lives on the
 * gateway — mirrors how [[KnownVulnerabilitiesCheck]] handles CVE data.
 *
 * Runs only with the "Site reputation checks" consent
 * ({@see ConsentService::AGREEMENT_SITE_REPUTATION}); otherwise it sends nothing,
 * stores no snapshot and completes unverified, without a finding.
 */
class SpamvertisingCheck extends AbstractCheck {

	/**
	 * Finding type for a site listed on at least one blacklist. Its ignore identity is
	 * the set of adverse `listings` source/list pairs
	 * ({@see \Durabl\Plugin\Service\ScanIgnoreRuleService}).
	 */
	const TYPE_LISTED = ScanSettings::CHECK_SPAMVERTISING . '.listed';

	/** Finding type for a lookup no provider answered conclusively. */
	const TYPE_INCONCLUSIVE = ScanSettings::CHECK_SPAMVERTISING . '.inconclusive';

	/** @var ScannerConnection */
	private $connection;

	public function __construct( ScannerConnection $connection ) {
		$this->connection = $connection;
	}

	public function id(): string {
		return ScanSettings::CHECK_SPAMVERTISING;
	}

	public function label(): string {
		return __( 'Checking if your site is listed on spam or abuse blacklists', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_SITE_REPUTATION ) ) {
			return $this->complete_unverified( array() );
		}

		try {
			$resource = $this->connection->domain_reputation( $this->build_payload() );
		} catch ( ApiException $e ) {
			$this->log_api_error(
				'spamvertising_unavailable',
				__( 'Spamvertising check could not be completed', 'durabl' ),
				$e
			);
			return $this->complete_unverified( array() );
		}

		$listings     = $this->sanitize_listings( (array) ( $resource['listings'] ?? array() ) );
		$adverse_hits = $this->adverse_hits( $listings );
		$count        = count( $adverse_hits );
		// A response that evaluated no provider (empty, or without `sources_checked`)
		// says nothing about the site, so it is inconclusive rather than clean.
		$checked      = $this->non_negative_integer( $resource['sources_checked'] ?? null );
		$inconclusive = ! empty( $resource['inconclusive'] ) || null === $checked || 0 === $checked;

		// A plan covering none of the providers checked nothing by design: the
		// card shows them padlocked, and a re-run would answer the same, so no
		// finding is raised, but the run has no verdict either.
		$locked_only = $this->record_reputation( $resource, $listings );

		if ( 0 === $count && ( ! $inconclusive || $locked_only ) ) {
			return $locked_only ? $this->complete_unverified( array() ) : $this->complete( array() );
		}

		$site_url = isset( $resource['site_url'] ) ? (string) $resource['site_url'] : (string) network_site_url();
		$severity = $count > 0
			? $this->severity_for_score( $resource['score'] ?? null )
			: CheckFinding::SEVERITY_LOW;
		$id       = $count > 0 ? self::TYPE_LISTED : self::TYPE_INCONCLUSIVE;

		$finding = new CheckFinding(
			$id,
			$severity,
			$this->compose_title( $count, $inconclusive ),
			$this->compose_description( $count, $inconclusive ),
			array(
				'site_url'      => $site_url,
				'listing_count' => $count,
				'listings'      => $listings,
			)
		);

		return $inconclusive && 0 === $count
			? $this->complete_unverified( array( $finding ) )
			: $this->complete( array( $finding ) );
	}

	/**
	 * Persist the gateway-owned weighted score and provider availability after
	 * validating the wire contract. The plugin deliberately does not derive a
	 * second score from raw listings. Invalid or empty-coverage results are
	 * skipped so they cannot clobber the last meaningful snapshot.
	 *
	 * Without a subscription the gateway checks the free providers alone and
	 * lists the others as `locked` rows with no verdict, outside the coverage
	 * counters and the score; they are stored so the card can name them.
	 *
	 * Each provider is stored with the `categories` of its adverse listings
	 * (see with_categories()), so the card can name what a listing is for.
	 *
	 * @param array<string,mixed>                                                 $payload  Gateway domain-reputation resource.
	 * @param array<int,array{source:string,category:string,listed:bool,penalty:int}> $listings Sanitised listings of that resource.
	 * @return bool Whether the answer was locked rows only (see is_locked_only()).
	 */
	private function record_reputation( array $payload, array $listings ): bool {
		$score           = $this->integer( $payload['score'] ?? null );
		$sources_total   = $this->non_negative_integer( $payload['sources_total'] ?? null );
		$sources_checked = $this->non_negative_integer( $payload['sources_checked'] ?? null );
		$inconclusive    = $payload['inconclusive'] ?? null;

		$providers = $this->with_categories(
			$this->sanitize_providers( (array) ( $payload['providers'] ?? array() ) ),
			$listings
		);

		if ( $this->is_locked_only( $providers, $score, $sources_total, $sources_checked ) ) {
			ReputationStore::record(
				$this->id(),
				array(
					'score'           => null,
					'sources_total'   => 0,
					'sources_checked' => 0,
					'providers'       => $providers,
					'inconclusive'    => false,
				),
				$this->run_id
			);
			return true;
		}

		if ( ! $this->is_storable_reputation( $score, $sources_total, $sources_checked, $inconclusive ) ) {
			return false;
		}

		$checked = array_filter(
			$providers,
			static function ( array $provider ): bool {
				return ! $provider['locked'];
			}
		);
		if ( count( $checked ) !== $sources_total ) {
			return false;
		}

		$evaluated = count(
			array_filter(
				$checked,
				static function ( array $provider ): bool {
					return $provider['evaluated'];
				}
			)
		);
		if ( $evaluated !== $sources_checked ) {
			return false;
		}

		ReputationStore::record(
			$this->id(),
			array(
				'score'           => $score,
				'sources_total'   => $sources_total,
				'sources_checked' => $sources_checked,
				'providers'       => $providers,
				'inconclusive'    => $inconclusive,
			),
			$this->run_id
		);
		return false;
	}

	/**
	 * Whether the plan covers none of the providers the gateway named: every row
	 * is locked, so nothing was looked up and there is no score. Stored so the
	 * card can still name the providers, each with a padlock.
	 *
	 * @param array<int,array{locked:bool}> $providers Sanitised provider rows.
	 */
	private function is_locked_only( array $providers, ?int $score, ?int $sources_total, ?int $sources_checked ): bool {
		if ( array() === $providers || null !== $score || 0 !== $sources_total || 0 !== $sources_checked ) {
			return false;
		}
		foreach ( $providers as $provider ) {
			if ( ! $provider['locked'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the gateway's aggregated reputation contract is safe to store.
	 *
	 * Grouped by concern so a rejection is easy to reason about: a whole
	 * `0..100` score, coverage counters that are present and internally
	 * consistent, and an `inconclusive` flag that mirrors partial coverage
	 * exactly.
	 *
	 * @param mixed $inconclusive Raw flag from the payload; must be a real bool.
	 */
	private function is_storable_reputation( ?int $score, ?int $sources_total, ?int $sources_checked, $inconclusive ): bool {
		if ( null === $score || $score < 0 || $score > 100 ) {
			return false;
		}
		if ( null === $sources_total || null === $sources_checked ) {
			return false;
		}
		if ( $sources_checked <= 0 || $sources_checked > $sources_total ) {
			return false;
		}
		if ( ! is_bool( $inconclusive ) || ( $sources_checked < $sources_total ) !== $inconclusive ) {
			return false;
		}
		return true;
	}

	/**
	 * Normalise provider summaries from the gateway response.
	 *
	 * A `locked` provider (one the plan does not cover) carries no verdict: it
	 * is kept only as never evaluated, with no penalty and no matched list.
	 *
	 * @param array<int|string,mixed> $raw
	 * @return array<int,array{id:string,name:string,evaluated:bool,penalty:int,matched_lists:array<int,string>,locked:bool}>
	 */
	private function sanitize_providers( array $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$id        = isset( $entry['id'] ) && is_string( $entry['id'] ) ? strtolower( trim( $entry['id'] ) ) : '';
			$name      = isset( $entry['name'] ) && is_string( $entry['name'] ) ? trim( $entry['name'] ) : '';
			$penalty   = $this->non_negative_integer( $entry['penalty'] ?? null );
			$evaluated = $entry['evaluated'] ?? null;
			$lists     = $entry['matched_lists'] ?? null;
			$locked    = $entry['locked'] ?? false;
			if ( '' === $id || '' === $name || isset( $seen[ $id ] ) ) {
				continue;
			}
			if ( ! is_bool( $evaluated ) || null === $penalty || ! is_array( $lists ) || ! is_bool( $locked ) ) {
				continue;
			}
			if ( $locked ) {
				$seen[ $id ] = true;
				$out[]       = array(
					'id'            => $id,
					'name'          => $name,
					'evaluated'     => false,
					'penalty'       => 0,
					'matched_lists' => array(),
					'locked'        => true,
				);
				continue;
			}

			$matched_lists = array();
			$matched_seen  = array();
			foreach ( $lists as $list ) {
				if ( ! is_string( $list ) ) {
					continue;
				}
				$list = trim( $list );
				if ( '' === $list || isset( $matched_seen[ $list ] ) ) {
					continue;
				}
				$matched_seen[ $list ] = true;
				$matched_lists[]       = $list;
			}

			$seen[ $id ] = true;
			$out[]       = array(
				'id'            => $id,
				'name'          => $name,
				'evaluated'     => $evaluated,
				'penalty'       => $penalty,
				'matched_lists' => $matched_lists,
				'locked'        => false,
			);
		}
		return $out;
	}

	/**
	 * Add to each provider the categories of its adverse listings — `listed`
	 * with a penalty, the rule that makes a finding (adverse_hits()) — in the
	 * gateway's order, de-duplicated case-insensitively, blanks dropped.
	 *
	 * The gateway's listing names its provider by the provider's display name
	 * (`source`, the lookup's own `Name()`), not by the summary's `id`, so a
	 * listing is matched to a provider by either, case-insensitively. Names are
	 * not unique — a blacklist-sync row is named from free text and may repeat
	 * another row's or a registry provider's — so a key (folded name or id) that
	 * more than one provider answers to is ambiguous and matches none: those
	 * providers keep no category rather than show one another provider reported.
	 * A listed provider with no matched category keeps an empty list and the
	 * card falls back to a generic "Listed". A locked provider has none.
	 *
	 * @param array<int,array{id:string,name:string,evaluated:bool,penalty:int,matched_lists:array<int,string>,locked:bool}> $providers Sanitised providers.
	 * @param array<int,array{source:string,category:string,listed:bool,penalty:int}> $listings  Sanitised listings.
	 * @return array<int,array{id:string,name:string,evaluated:bool,penalty:int,matched_lists:array<int,string>,locked:bool,categories:array<int,string>}> The providers, each with `categories`.
	 */
	private function with_categories( array $providers, array $listings ): array {
		$by_source = array();
		foreach ( $listings as $listing ) {
			if ( ! $listing['listed'] || $listing['penalty'] <= 0 ) {
				continue;
			}
			$category = trim( $listing['category'] );
			if ( '' === $category ) {
				continue;
			}
			$source = strtolower( trim( $listing['source'] ) );
			if ( ! isset( $by_source[ $source ] ) ) {
				$by_source[ $source ] = array();
			}
			$by_source[ $source ][] = $category;
		}

		$owners = array();
		foreach ( $providers as $index => $provider ) {
			foreach ( $this->provider_keys( $provider ) as $key ) {
				$owners[ $key ][ $index ] = true;
			}
		}

		foreach ( $providers as $index => $provider ) {
			$categories = array();
			$seen       = array();
			if ( ! $provider['locked'] && $provider['penalty'] > 0 ) {
				foreach ( $this->provider_keys( $provider ) as $key ) {
					if ( 1 !== count( $owners[ $key ] ) ) {
						continue;
					}
					foreach ( $by_source[ $key ] ?? array() as $category ) {
						$folded = strtolower( $category );
						if ( isset( $seen[ $folded ] ) ) {
							continue;
						}
						$seen[ $folded ] = true;
						$categories[]    = $category;
					}
				}
			}
			$providers[ $index ]['categories'] = $categories;
		}
		return $providers;
	}

	/**
	 * The keys a listing's `source` can name a provider by: its name and its
	 * id, folded to lower case, blanks dropped, each once.
	 *
	 * @param array{id:string,name:string} $provider Sanitised provider.
	 * @return array<int,string>
	 */
	private function provider_keys( array $provider ): array {
		$keys = array();
		foreach ( array( $provider['name'], $provider['id'] ) as $key ) {
			$key = strtolower( trim( $key ) );
			if ( '' !== $key && ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Return an integer value without accepting numeric strings or fractions.
	 *
	 * @param mixed $value
	 */
	private function integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Return a non-negative integer value.
	 *
	 * @param mixed $value
	 */
	private function non_negative_integer( $value ): ?int {
		$value = $this->integer( $value );
		return null !== $value && $value >= 0 ? $value : null;
	}

	/**
	 * Build the request body for /domain-reputation.
	 *
	 * The gateway derives the host server-side from `site_url` and rejects any
	 * other host hint — see BlocklistScanRequest in the api-gateway DTO.
	 *
	 * The network's URL: one domain is bound per installation, so a subsite's own host is
	 * a domain the panel holds no reputation for.
	 *
	 * @return array{site_url:string}
	 */
	private function build_payload(): array {
		return array(
			'site_url' => (string) network_site_url(),
		);
	}

	/**
	 * Normalise the gateway's listing entries into a stable shape for the UI.
	 *
	 * The gateway returns one entry per provider sublist/tag; `listed` flags
	 * whether that specific check matched. Drops entries without a `source`,
	 * since the user needs to know who reported the verdict.
	 *
	 * @param array<int|string, mixed> $raw
	 * @return array<int, array{source:string,list:string,category:string,description:string,source_link:?string,added_at:?string,score:float,listed:bool,penalty:int}>
	 */
	private function sanitize_listings( array $raw ): array {
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$source = isset( $entry['source'] ) ? (string) $entry['source'] : '';
			if ( '' === $source ) {
				continue;
			}
			$out[] = array(
				'source'      => $source,
				'list'        => isset( $entry['list'] ) ? (string) $entry['list'] : '',
				'category'    => isset( $entry['category'] ) ? (string) $entry['category'] : '',
				'description' => isset( $entry['description'] ) ? (string) $entry['description'] : '',
				'source_link' => isset( $entry['source_link'] ) ? (string) $entry['source_link'] : null,
				'added_at'    => isset( $entry['added_at'] ) ? (string) $entry['added_at'] : null,
				'score'       => isset( $entry['score'] ) ? (float) $entry['score'] : 0.0,
				'listed'      => ! empty( $entry['listed'] ),
				'penalty'     => $this->non_negative_integer( $entry['penalty'] ?? null ) ?? 0,
			);
		}
		return $out;
	}

	/**
	 * Return unique adverse source/list matches.
	 *
	 * Informational matches (`penalty=0`) remain in the detailed listings but
	 * do not create a finding. Duplicate source/list pairs count once.
	 *
	 * @param array<int,array{source:string,list:string,category:string,description:string,source_link:?string,added_at:?string,score:float,listed:bool,penalty:int}> $listings
	 * @return array<int,array{source:string,list:string,category:string,description:string,source_link:?string,added_at:?string,score:float,listed:bool,penalty:int}>
	 */
	private function adverse_hits( array $listings ): array {
		$out  = array();
		$seen = array();
		foreach ( $listings as $listing ) {
			if ( ! $listing['listed'] || $listing['penalty'] <= 0 ) {
				continue;
			}

			$key = strtolower( trim( $listing['source'] ) ) . "\0" . strtolower( trim( $listing['list'] ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $listing;
		}
		return $out;
	}

	/**
	 * Map the gateway-owned weighted score to the canonical finding severity.
	 *
	 * Invalid scores degrade to low rather than recreating a local score or
	 * treating every listed entry as critical.
	 *
	 * @param mixed $raw_score
	 */
	private function severity_for_score( $raw_score ): string {
		$score = $this->integer( $raw_score );
		if ( null === $score || $score < 0 || $score > 100 ) {
			return CheckFinding::SEVERITY_LOW;
		}
		if ( $score <= 39 ) {
			return CheckFinding::SEVERITY_CRITICAL;
		}
		if ( $score <= 69 ) {
			return CheckFinding::SEVERITY_HIGH;
		}
		if ( $score <= 89 ) {
			return CheckFinding::SEVERITY_MEDIUM;
		}
		return CheckFinding::SEVERITY_LOW;
	}

	private function compose_title( int $count, bool $inconclusive ): string {
		if ( $inconclusive && 0 === $count ) {
			return __( 'Domain reputation check inconclusive', 'durabl' );
		}
		return 1 === $count
			? __( 'This site appears on one spam or abuse blocklist', 'durabl' )
			: sprintf(
				/* translators: blacklist count */
				__( 'This site appears on %d spam or abuse blocklists', 'durabl' ),
				$count
			);
	}

	private function compose_description( int $count, bool $inconclusive ): string {
		if ( $inconclusive && 0 === $count ) {
			return __( 'Some reputation services could not be reached, so the result is incomplete. Run the scan again to retry these checks.', 'durabl' );
		}
		$intro = 1 === $count
			? __( 'A third-party blacklist has flagged this site for sending spam, hosting malicious content, or other abusive activity', 'durabl' )
			: __( 'Multiple third-party blacklists have flagged this site for sending spam, hosting malicious content, or other abusive activity', 'durabl' );

		$followup = __( 'Listings damage email deliverability and search ranking. Review the source links to request delisting once the underlying issue (compromised account, outbound spam, injected content) has been remediated.', 'durabl' );

		return Sentences::join( $intro, $followup );
	}
}
