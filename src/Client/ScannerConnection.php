<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Caller for the Trafficmind scan endpoints (namespace /plugin/v1).
 *
 * Groups every scan-related platform call behind one thin caller. The
 * platform-neutral lookups sit at the namespace root; the ones that speak
 * WordPress slugs or the WordPress file layout carry the /wordpress sub-prefix:
 *   - spam-check / domain-reputation — site-level reputation lookups (sent
 *     without credentials while the site is not connected), and
 *     reputation-providers, the providers they consult.
 *   - wordpress/vulnerability-scan — core/plugin/theme inventory against the
 *     vulnerability feed.
 *   - wordpress/files, wordpress/files/results — remote malware analysis
 *     (hash-first upload + poll).
 *   - wordpress/signatures — public malware regex catalog.
 *
 * This class only transports what it is given and unwraps the v2 envelope; it
 * does NOT decide batch sizes. Server limits surface as ApiException (HTTP 400)
 * when exceeded; the batching/chunking policy lives in the calling checks.
 */
class ScannerConnection {

	/** Seconds the provider listing waits; a slow panel must not hold the scan page. */
	const REPUTATION_PROVIDERS_TIMEOUT = 5;

	/** The status the panel answers a token it no longer accepts with. */
	const STATUS_UNAUTHORIZED = 401;

	/**
	 * Analysis result statuses returned by analysis_results(). Mirror the server's
	 * WPAnalysisStatus* constants exactly. The server now distinguishes four
	 * terminal/transient states per hash:
	 *   - STATUS_READY     — analysis finished; result (score/summary) is available.
	 *   - STATUS_PENDING   — hash is known and still being processed; keep polling.
	 *   - STATUS_FAILED    — analysis ran but failed; do not retry, do not persist.
	 *   - STATUS_NOT_FOUND — server has no record of the hash; upload it (collect
	 *                        phase) or drop it (poll phase — an uploaded hash the
	 *                        server no longer knows about).
	 * Only STATUS_READY carries a result worth persisting; the other three are
	 * status-only.
	 */
	const STATUS_READY     = 'ready';
	const STATUS_PENDING   = 'pending';
	const STATUS_FAILED    = 'failed';
	const STATUS_NOT_FOUND = 'not_found';

	/**
	 * `ApiException::$type` of a per-hash request the panel answered with the
	 * preview summary: on the panel this installation has no Deep File Inspection,
	 * whatever its own entitlement snapshot says.
	 */
	const PREVIEW_ANSWER = 'preview_answer';

	/** @var ApiClient */
	private $client;

	public function __construct( ApiClient $client ) {
		$this->client = $client;
	}

	/**
	 * POST the manifest and return the gateway's `resource` payload.
	 *
	 * The gateway takes at most KnownVulnerabilitiesCheck::MAX_ITEMS_PER_REQUEST
	 * components per request (core and PHP count when present) and refuses a
	 * larger request whole, so the check sends the inventory in batches; `core`
	 * and `php` are absent from all but the first. `plugins` and `themes` go out
	 * as JSON objects even when empty or keyed by numeric slugs, which a PHP
	 * array would encode as a list the gateway cannot decode.
	 *
	 * @param array{core?:string,php?:string,plugins:array<string,string>,themes:array<string,string>} $manifest
	 * @return array<string, mixed> Resource object (may be empty when the gateway returns no data).
	 */
	public function vulnerabilities( array $manifest ): array {
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$manifest[ $group ] = (object) ( $manifest[ $group ] ?? array() );
		}

		$response = $this->client->post( '/wordpress/vulnerability-scan', $manifest );

		return $this->resource( $response );
	}

	/**
	 * POST the site URL and return the spam-check resource.
	 *
	 * The backend checks the address this request reaches it from — the
	 * server's own outbound IP — against spam databases (DNSBL/RBL and
	 * commercial blocklists). It does not resolve the URL: behind a CDN or a
	 * reverse proxy its DNS records name the proxy, not this server. The URL
	 * is still sent because the endpoint requires it.
	 *
	 * The resource carries the per-IP verdicts under `data`, plus a site-level
	 * `sources` list for the reputation card — one entry per source consulted,
	 * `{name, listed, failed?, categories[]}` (clean sources included; `failed` is true for
	 * a source that could not answer, neither clean nor listed; `categories` holds
	 * every blocklist category a listed source matched, ordered and de-duplicated
	 * by the gateway, and is absent for a clean one). A `site` block (`ip`, `org`,
	 * `country`, `country_code`, `rdns`) describes that outbound IP. This caller is
	 * shape-agnostic; SpamCheck sanitises that list and derives the clean/total
	 * counts itself (the gateway sends no counts on the wire).
	 *
	 * @param array{site_url:string} $data
	 * @return array<string, mixed> Resource object (may be empty when the gateway returns no data).
	 */
	public function spam_check( array $data ): array {
		return $this->reputation_check( '/spam-check', $data );
	}

	/**
	 * POST the site URL and return the domain-reputation resource.
	 *
	 * Resource shape:
	 *   {
	 *     "site_url":     "https://example.com",
	 *     "checked_at":   "2026-05-29T12:34:56Z",
	 *     "inconclusive": false,
	 *     "score": 85,
	 *     "sources_total": 3,
	 *     "sources_checked": 2,
	 *     "providers": [
	 *       {
	 *         "id": "surbl", "name": "SURBL", "evaluated": true,
	 *         "penalty": 15, "matched_lists": ["dm"]
	 *       }
	 *     ],
	 *     "listings": [
	 *       {
	 *         "source":      "SURBL",
	 *         "list":        "abuse",
	 *         "source_link": "https://surbl.org/...",
	 *         "category":    "spam"|"malware"|"phishing"|...,
	 *         "description": "Listed in SURBL abuse blocklist",
	 *         "added_at":    "2026-05-20T08:00:00Z",
	 *         "score":       0.85,
	 *         "listed":      true,
	 *         "penalty":     10
	 *       }
	 *     ]
	 *   }
	 *
	 * The gateway returns one `listings` entry per provider sublist/tag and owns
	 * the weighted score. Provider availability is reported separately under
	 * `providers` and `sources_checked / sources_total`; `score` is null when no
	 * provider was evaluated.
	 *
	 * @param array{site_url:string} $payload
	 * @return array<string, mixed> Resource object (may be empty when the gateway returns no data).
	 */
	public function domain_reputation( array $payload ): array {
		return $this->reputation_check( '/domain-reputation', $payload );
	}

	/**
	 * Run one reputation check, with the installation token when there is one.
	 *
	 * The panel takes the token optionally on both routes: with one it budgets the
	 * call per installation, without one per client address, and answers the
	 * domain check as for a free installation. A token the panel refuses (401 —
	 * revoked, or the account removed) is answered 401 rather than served as
	 * anonymous, so the call is repeated once without it, letting a site waiting
	 * to reconnect still get its verdict; the client has already raised the
	 * reconnect flag by then. Any other failure, a 429 included, is the answer.
	 *
	 * @param array{site_url:string} $payload
	 * @return array<string, mixed>
	 */
	private function reputation_check( string $path, array $payload ): array {
		if ( $this->client->has_credentials() ) {
			try {
				return $this->resource( $this->client->post( $path, $payload ) );
			} catch ( ApiException $e ) {
				if ( self::STATUS_UNAUTHORIZED !== $e->status ) {
					throw $e;
				}
			}
		}

		return $this->resource( $this->client->post( $path, $payload, false ) );
	}

	/**
	 * GET the providers the two reputation checks above consult, without
	 * running either.
	 *
	 * Resource shape:
	 *   {
	 *     "domain": [ { "id": "google_safe_browsing", "name": "Google Safe Browsing", "locked": false } ],
	 *     "ip":     [ { "id": "spamhaus_zen", "name": "Spamhaus ZEN", "locked": false } ]
	 *   }
	 *
	 * `domain` follows `/domain-reputation`'s order and flags for a free
	 * installation (a provider the free plan does not cover is `locked` and comes
	 * after the others); `ip` follows `/spam-check`'s sources (the enabled DNSBLs, then the active feeds).
	 *
	 * The route is public and the call carries no credentials: the list is the
	 * same for every caller, and a site that has not connected yet shows it too.
	 * It runs inside the scan page's reputation read and only names providers, so
	 * it waits {@see self::REPUTATION_PROVIDERS_TIMEOUT} seconds, not the default.
	 *
	 * @return array<string, mixed> Resource object (may be empty when the gateway returns no data).
	 */
	public function reputation_providers(): array {
		$response = $this->client->request( 'GET', '/reputation-providers', null, array(), false, self::REPUTATION_PROVIDERS_TIMEOUT );

		return $this->resource( $response );
	}

	/**
	 * Upload several files in one request (POST /files). Each multipart part shares
	 * the `files` field name and is named after its SHA-256 hash. The class sends
	 * exactly what it is handed; on a too-large batch the server replies 400 and an
	 * ApiException propagates.
	 *
	 * @param  array<int, array{hash:string, contents:string}> $files
	 * @return array<int, array{hash:string, submitted:bool}>
	 */
	public function submit_files( array $files ): array {
		$parts = array();
		foreach ( $files as $file ) {
			$hash    = (string) ( $file['hash'] ?? '' );
			$parts[] = array(
				'name'     => 'files',
				'filename' => $hash,
				'contents' => (string) ( $file['contents'] ?? '' ),
			);
		}

		$response = $this->client->post_multipart( '/wordpress/files', array(), $parts );
		$resource = $this->resource( $response );

		$results = array();
		foreach ( (array) ( $resource['files'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$results[] = array(
				'hash'      => (string) ( $entry['hash'] ?? '' ),
				'submitted' => (bool) ( $entry['submitted'] ?? false ),
			);
		}

		return $results;
	}

	/**
	 * Fetches analysis status for a batch of SHA-256 hashes in one request
	 * (POST /wordpress/files/results).
	 *
	 * Maps each hash to one of the four server statuses (see the STATUS_*
	 * constants). Only STATUS_READY carries score/summary/analyzed_at; the other
	 * three are status-only. Any unrecognised status string is treated as
	 * STATUS_PENDING (conservative — keep polling rather than drop or re-upload).
	 *
	 * Hashes absent from the server response (should not happen with the batch
	 * endpoint but guarded defensively) map to STATUS_NOT_FOUND — the server has
	 * no record for them, so the caller uploads (collect phase) or drops (poll
	 * phase) rather than polling a hash the server never acknowledged.
	 *
	 * @param  array<int, string> $hashes  SHA-256 hex digests.
	 * @return array<string, array{status:string, score?:float, summary?:string, analyzed_at?:string}>
	 * @throws ApiException With type PREVIEW_ANSWER when the panel answered with the preview summary.
	 */
	public function analysis_results( array $hashes ): array {
		if ( empty( $hashes ) ) {
			return array();
		}

		$response = $this->client->post( '/wordpress/files/results', array( 'hashes' => array_values( $hashes ) ) );
		$resource = $this->resource( $response );
		if ( is_array( $resource['preview'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message and type, never rendered.
			throw new ApiException( 'File analysis answered with the preview summary', 402, null, self::PREVIEW_ANSWER );
		}

		$out = array();
		foreach ( (array) ( $resource['results'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$hash = (string) ( $entry['file_hash'] ?? '' );
			if ( '' === $hash ) {
				continue;
			}

			$status = (string) ( $entry['status'] ?? '' );

			if ( self::STATUS_READY === $status ) {
				$result       = is_array( $entry['result'] ?? null ) ? $entry['result'] : array();
				$out[ $hash ] = array(
					'status'      => self::STATUS_READY,
					'score'       => (float) ( $result['score'] ?? 0 ),
					'summary'     => (string) ( $result['summary'] ?? '' ),
					'analyzed_at' => self::utc_datetime( (string) ( $result['analyzed_at'] ?? '' ) ),
				);
			} elseif ( self::STATUS_FAILED === $status ) {
				$out[ $hash ] = array( 'status' => self::STATUS_FAILED );
			} elseif ( self::STATUS_NOT_FOUND === $status ) {
				$out[ $hash ] = array( 'status' => self::STATUS_NOT_FOUND );
			} else {
				$out[ $hash ] = array( 'status' => self::STATUS_PENDING );
			}
		}

		// Guard: hashes absent from the response are treated as not-found — the
		// server acknowledged no result for them.
		foreach ( $hashes as $hash ) {
			$hash = (string) $hash;
			if ( ! isset( $out[ $hash ] ) ) {
				$out[ $hash ] = array( 'status' => self::STATUS_NOT_FOUND );
			}
		}

		return $out;
	}

	/**
	 * The preview summary (POST /wordpress/files/results without Deep File
	 * Inspection): totals over every file this installation uploaded in its
	 * preview window, whatever hashes the request names, and nothing per file.
	 * While any of those files is still being analysed, `pending` is true and the
	 * totals are zero. Null when the answer is per hash instead: the installation
	 * gained the subscription meanwhile, and the tier upgrade replaces the summary.
	 *
	 * @param  array<int, string> $hashes SHA-256 hex digests of the files sent.
	 * @return array{checked:int,flagged:int,pending:bool}|null
	 * @throws ApiException On a failed request, and with status 0 on an answer that
	 *                      is neither a summary nor per hash.
	 */
	public function analysis_summary( array $hashes ): ?array {
		$response = $this->client->post( '/wordpress/files/results', array( 'hashes' => array_values( $hashes ) ) );
		$resource = $this->resource( $response );

		if ( ! is_array( $resource['preview'] ?? null ) ) {
			if ( is_array( $resource['results'] ?? null ) ) {
				return null;
			}
			throw new ApiException( 'File analysis summary answer could not be read', 0 );
		}
		$preview = $resource['preview'];
		return array(
			'checked' => max( 0, (int) ( $preview['checked'] ?? 0 ) ),
			'flagged' => max( 0, (int) ( $preview['flagged'] ?? 0 ) ),
			'pending' => true === ( $preview['pending'] ?? false ),
		);
	}

	/**
	 * An RFC 3339 timestamp from the panel as `Y-m-d H:i:s` UTC, the form the
	 * plugin stores; '' when it cannot be read. The panel is Go and may send nine
	 * fractional digits, which PHP 7 refuses, so the fraction is dropped first.
	 */
	public static function utc_datetime( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$value = (string) preg_replace( '/(\d{2}:\d{2}:\d{2})\.\d+/', '$1', $value );
		$time  = strtotime( $value );
		return false === $time || $time <= 0 ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Fetches the raw malware signature catalog from the Trafficmind backend
	 * (GET /wordpress/signatures → { version: string, signatures: [...] }).
	 *
	 * The route is intentionally public so scanners can fetch signatures without
	 * credentials. Conditional on the catalog version: when $known_version is
	 * supplied it is sent as If-None-Match, and a `304 Not Modified` is reported as
	 * null so the caller can keep its cached copy instead of re-downloading an
	 * unchanged catalog. Without a version (or on any 2xx) the decoded body is
	 * returned.
	 *
	 * @return array<string, mixed>|null Null when the server reports 304 Not Modified.
	 */
	public function fetch_signatures( ?string $known_version = null ): ?array {
		$response = $this->client->get_conditional( '/wordpress/signatures', $known_version, false );

		if ( 304 === $response['status'] ) {
			return null;
		}

		return $response['data'];
	}

	/**
	 * Fetches what each catalogue signature detects
	 * (GET /wordpress/signatures/descriptions → { version: string, descriptions: { id: text } }).
	 *
	 * Deep File Inspection's: the public catalogue carries a neutral text in their place, and
	 * the platform answers this route only with the installation token of an installation
	 * holding `file_inspection` (403 otherwise). Conditional like {@see self::fetch_signatures()}.
	 *
	 * @return array<string, mixed>|null Null when the server reports 304 Not Modified.
	 */
	public function fetch_signature_descriptions( ?string $known_version = null ): ?array {
		$response = $this->client->get_conditional( '/wordpress/signatures/descriptions', $known_version, true );

		if ( 304 === $response['status'] ) {
			return null;
		}

		return $response['data'];
	}

	/**
	 * Strip the v2 envelope and return the inner `resource` object.
	 *
	 * @param array<string, mixed> $response
	 * @return array<string, mixed>
	 */
	private function resource( array $response ): array {
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}
}
