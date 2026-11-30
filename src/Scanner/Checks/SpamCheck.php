<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Scanner\Reputation\ReputationScore;
use Durabl\Plugin\Scanner\Reputation\ReputationStore;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Looks the server's outbound IP address up on spam and abuse blacklists.
 *
 * Runs only with the "Site reputation checks" consent
 * ({@see ConsentService::AGREEMENT_SITE_REPUTATION}); otherwise it sends nothing,
 * stores no snapshot and completes unverified, without a finding.
 */
class SpamCheck extends AbstractCheck {

	/**
	 * Finding type for a server IP address listed on at least one spam database.
	 * Its ignore identity is each listed IP in `spam_check_ips` with the
	 * `details[].source` providers listing it
	 * ({@see \Durabl\Plugin\Service\ScanIgnoreRuleService}).
	 */
	const TYPE_LISTED = 'listed';

	/** @var ScannerConnection */
	private $connection;

	public function __construct( ScannerConnection $connection ) {
		$this->connection = $connection;
	}

	public function id(): string {
		return ScanSettings::CHECK_SPAM_CHECK;
	}

	public function label(): string {
		return __( 'Checking site against spam database', 'durabl' );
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

		// The network's URL: one domain is bound per installation, so a subsite's own
		// host is a domain the endpoint holds no reputation for.
		$site_url  = (string) network_site_url();
		$post_data = array( 'site_url' => $site_url );

		try {
			$resource = $this->connection->spam_check( $post_data );
		} catch ( ApiException $e ) {
			$this->log_api_error(
				'spam_check_unavailable',
				__( 'Spam check could not be completed', 'durabl' ),
				$e,
				$post_data
			);
			return $this->complete_unverified( array() );
		}

		if ( ! isset( $resource['data'] ) || ! is_array( $resource['data'] ) ) {
			$this->log_error(
				'spam_check_invalid_response',
				__( 'Spam check returned an unexpected payload; no verdict recorded for this run', 'durabl' ),
				$post_data
			);
			return $this->complete_unverified( array() );
		}

		$answered = $this->record_reputation( $resource );
		if ( ! $answered ) {
			$this->log_error(
				'spam_check_unavailable',
				__( 'Spam check could not be completed: no reputation source answered, so this run has no verdict', 'durabl' ),
				$post_data
			);
		}

		$ips         = $this->sanitize_items( $resource['data'] );
		$blacklisted = array_filter(
			$ips,
			static function ( array $item ): bool {
				return $item['blacklisted'];
			}
		);

		if ( empty( $blacklisted ) ) {
			return $answered ? $this->complete( array() ) : $this->complete_unverified( array() );
		}

		return $this->complete(
			array(
				$this->high(
					self::TYPE_LISTED,
					__( 'Server IP address is listed on a third-party spam blocklist', 'durabl' ),
					__( 'The IP address this server connects to the internet from is present on at least one third-party spam, abuse or reputation database (DNSBL/RBL or commercial blocklist). Listings damage email deliverability and search ranking. Review the listings below, remediate the underlying cause (compromised account, outbound spam, injected content), then request delisting through each blocklist\'s official channel.', 'durabl' ),
					array(
						'site_url'       => $site_url,
						'spam_check_ips' => array_values( $ips ),
					)
				),
			)
		);
	}

	/**
	 * Normalise the gateway's per-IP entries into a stable shape for the UI.
	 *
	 * @param array<int|string, mixed> $raw
	 * @return array<int, array{value:string,blacklisted:bool,details:array<int,array{source:string,category:string}>}>
	 */
	private function sanitize_items( array $raw ): array {
		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$value = isset( $item['value'] ) ? (string) $item['value'] : '';
			if ( '' === $value ) {
				continue;
			}
			$details = array();
			if ( isset( $item['details'] ) && is_array( $item['details'] ) ) {
				foreach ( $item['details'] as $detail ) {
					if ( ! is_array( $detail ) ) {
						continue;
					}
					$details[] = array(
						'source'   => isset( $detail['source'] ) ? (string) $detail['source'] : '',
						'category' => isset( $detail['category'] ) ? (string) $detail['category'] : '',
					);
				}
			}
			$out[] = array(
				'value'       => $value,
				'blacklisted' => ! empty( $item['blacklisted'] ),
				'details'     => $details,
			);
		}
		return $out;
	}

	/**
	 * Persist the reputation-card snapshot (score + per-source verdicts) on every
	 * successful run, including a clean one — the card reflects the last scan and
	 * carries `score` forward as `last_score`. Clean/total counts are derived from
	 * the gateway's site-level `sources` list (added for this card — a clean source
	 * is not otherwise enumerated in `data`), symmetric with SpamvertisingCheck.
	 * Skipped when no source was consulted, so a meaningless 0 never clobbers a
	 * good prior snapshot. When sources were listed but none could answer the score
	 * is 0; the card reads only the per-source rows, which keep the `failed` flag.
	 *
	 * @param array<string,mixed> $payload Gateway resource.
	 * @return bool False when no source answered: none was listed, or every listed one failed.
	 */
	private function record_reputation( array $payload ): bool {
		$sources = $this->sanitize_sources( (array) ( $payload['sources'] ?? array() ) );
		$total   = count( $sources );
		if ( 0 === $total ) {
			// An empty list carries no verdict, so the run is reported as unavailable.
			return false;
		}

		// A provider that failed told nothing about the site: it is neither clean
		// nor listed, so the score is over the providers that answered.
		$checked = count(
			array_filter(
				$sources,
				static function ( array $source ): bool {
					return ! $source['failed'];
				}
			)
		);
		$clean   = count(
			array_filter(
				$sources,
				static function ( array $source ): bool {
					return ! $source['listed'] && ! $source['failed'];
				}
			)
		);

		ReputationStore::record(
			$this->id(),
			array(
				'score'         => ReputationScore::spam_check( $clean, $checked ),
				'sources_total' => $total,
				'sources_clean' => $clean,
				'sources'       => $sources,
				'listed_ips'    => $this->listed_ips( $payload ),
			),
			$this->run_id
		);

		return $checked > 0;
	}

	/**
	 * The addresses the gateway flagged, as strings: what the `scan.ip_blocklisted` event names.
	 * Read from the same per-IP entries as the finding, so the two never disagree.
	 *
	 * @param array<string,mixed> $payload Gateway resource.
	 * @return string[]
	 */
	private function listed_ips( array $payload ): array {
		$ips = array();
		foreach ( $this->sanitize_items( (array) ( $payload['data'] ?? array() ) ) as $item ) {
			if ( $item['blacklisted'] ) {
				$ips[] = $item['value'];
			}
		}

		return $ips;
	}

	/**
	 * Normalise the gateway's site-level source list into a stable shape for the
	 * UI. One entry per IP-reputation source consulted; `listed` flags whether it
	 * flagged the server's outbound IP, `categories` lists every blocklist
	 * category it matched (the address can be listed under several) — only a listed
	 * source can carry any, so a clean one is stored without them whatever the
	 * gateway sent. Drops entries without a `name`.
	 *
	 * @param array<int|string, mixed> $raw
	 * @return array<int, array{name:string,listed:bool,failed:bool,categories:array<int,string>}>
	 */
	private function sanitize_sources( array $raw ): array {
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$name = isset( $entry['name'] ) ? (string) $entry['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$listed = ! empty( $entry['listed'] );
			$out[]  = array(
				'name'       => $name,
				'listed'     => $listed,
				'failed'     => ! $listed && ! empty( $entry['failed'] ),
				'categories' => $listed ? $this->sanitize_categories( $entry['categories'] ?? null ) : array(),
			);
		}
		return $out;
	}

	/**
	 * Normalise one source's matched category names: strings only, trimmed, blanks
	 * and duplicates dropped. The gateway's order is preserved (it sorts by
	 * category id) so the API, the stored snapshot and the card agree.
	 *
	 * Deliberately not length-capped: a source's list is the intersection of the
	 * categories that provider is bound to and those the lookup reported, so it is
	 * bounded by the platform's own category vocabulary — nothing a caller can
	 * inflate. A cap could only ever silently drop a real category.
	 *
	 * @param mixed $raw
	 * @return array<int,string>
	 */
	private function sanitize_categories( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $category ) {
			if ( ! is_string( $category ) ) {
				continue;
			}
			$category = trim( $category );
			if ( '' === $category || in_array( $category, $out, true ) ) {
				continue;
			}
			$out[] = $category;
		}
		return $out;
	}
}
