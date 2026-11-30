<?php
namespace Durabl\Plugin\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Single extraction → normalization → prefix-hash lookup pipeline over the
 * local domain blocklist, shared by every scan check that inspects content
 * for blocklisted URLs (database rows and file-content windows alike), so
 * the lookup logic lives in exactly one place.
 */
class BlocklistedUrlFinder {

	/**
	 * Upper bound on URLs gathered and inspected per scanned source (one DB
	 * row or one file-content window). The scan timer is only sampled on
	 * source boundaries, so a pathological source — a huge serialized option
	 * or an injected post stuffed with thousands of links — must not be able
	 * to blow the step budget. The cap is pushed into
	 * UrlExtractor::extract_urls() so it bounds the regex/extraction work and
	 * memory, not just the lookup loop; the first match still short-circuits.
	 */
	public const MAX_URLS_PER_SOURCE = 1000;

	/** @var DomainBlocklistProvider */
	private $provider;
	/** @var UrlExtractor */
	private $extractor;

	public function __construct(
		DomainBlocklistProvider $provider,
		UrlExtractor $extractor
	) {
		$this->provider  = $provider;
		$this->extractor = $extractor;
	}

	public function is_available(): bool {
		return $this->provider->is_available();
	}

	/** The snapshot's {@see DomainBlocklistProvider::fingerprint()}. */
	public function fingerprint(): ?string {
		return $this->provider->fingerprint();
	}

	/**
	 * Return the first blocklisted URL/domain pair found in a content blob.
	 *
	 * @return array{url:string,domain:string}|null
	 */
	public function find_in( string $content ): ?array {
		$checked = array();
		foreach ( $this->extractor->extract_urls( $content, self::MAX_URLS_PER_SOURCE ) as $url ) {
			$host = $this->extractor->host_from_url( $url );
			if ( null === $host ) {
				continue;
			}
			foreach ( $this->extractor->candidate_domains( $host ) as $domain ) {
				// Skip domains already looked up for this source: the same host
				// (and its parent candidates) typically recurs across many links,
				// and the provider answer is stable within a run.
				if ( isset( $checked[ $domain ] ) ) {
					continue;
				}
				$checked[ $domain ] = true;
				if ( $this->provider->contains_domain( $domain ) ) {
					return array(
						'url'    => $url,
						'domain' => $domain,
					);
				}
			}
		}
		return null;
	}
}
