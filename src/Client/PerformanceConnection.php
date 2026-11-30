<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;

defined( 'ABSPATH' ) || exit;

/**
 * Website performance (speed) benchmark calls, under `/performance-scan/*`:
 * verify this blog's host, enqueue a run, list history (every run,
 * or one row per URL), read the raw Lighthouse
 * report and its HTML rendering for a finished run, the monthly quota, the edge
 * delivery times of a run's page and the tracked URLs.
 *
 * Installation-level routes, not zone routes: the benchmark needs no connected
 * domain. **The credential decides the owner upstream**, and it is chosen here,
 * per call ({@see self::transport()}):
 *
 * | Installation state | Credential sent                                                      |
 * |--------------------|----------------------------------------------------------------------|
 * | connected          | the installation token (the injected account client)                 |
 * | not connected      | the restricted key ({@see RestrictedKeyApiClient}, consumer `performance`) |
 *
 * The panel files every run, quota count, verified host and tracked URL under
 * that credential's owner. A key's 401 goes to the key's own state, never to the
 * account's reconnect flag; whether the key is ready is the caller's to check
 * first ({@see \Durabl\Plugin\Service\PerformanceCredential}).
 */
class PerformanceConnection extends AbstractConnection {

	/** The route family every call below goes to. */
	public const BASE_PATH = '/performance-scan';

	/**
	 * Seconds a host verification may take. The panel calls this site back inside
	 * that request (for about ten seconds at most) before it answers, so the admin
	 * screen's default ceiling ({@see ApiClient::ADMIN_TIMEOUT_SECONDS}) would cut
	 * off a verification that is still succeeding.
	 */
	public const HOST_VERIFY_TIMEOUT_SECONDS = 25;

	/**
	 * Whether the calls can present this installation's credential: the account's
	 * token while connected, the restricted key's registration otherwise.
	 */
	public function has_credentials(): bool {
		return $this->transport()->has_credentials();
	}

	/**
	 * The lower-case SHA-256 hex digest of the credential the calls present, or `''`
	 * when that credential cannot be used yet (not connected, and the key is not
	 * registered). It keys the host proof; it is never logged, stored or sent.
	 */
	public function credential_digest(): string {
		$client = $this->transport();

		return $client->has_credentials() ? $client->bearer_digest() : '';
	}

	/**
	 * Ask the panel to verify that the caller controls the host of `$site_url`. The
	 * panel posts a nonce to `$callback_url` (same authority as `$site_url`) and
	 * checks the proof this site answers with
	 * ({@see \Durabl\Plugin\Service\PerformanceHostVerification::proof()}).
	 *
	 * Fires `POST /plugin/v1/performance-scan/hosts` with `{ site_url, callback_url }`.
	 * Resource shape: { "authority": "…", "verified_at": "…", "expires_at": "…" }.
	 * A failed verification is a 422 with `error.type` `host_verification_failed`.
	 * ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_host( string $site_url, string $callback_url ): array {
		return $this->resource(
			$this->transport()->request(
				'POST',
				self::BASE_PATH . '/hosts',
				array(
					'site_url'     => $site_url,
					'callback_url' => $callback_url,
				),
				array(),
				true,
				self::HOST_VERIFY_TIMEOUT_SECONDS
			)
		);
	}

	/**
	 * Enqueue an asynchronous performance (speed) benchmark of this blog's page.
	 * The backend SSRF-screens the resolved URL (it must point at a public
	 * address), requires a verified host for the caller's owner and hands the run
	 * to its speedtest_runner daemon; the result is produced later and read back
	 * with performance_scan_raw().
	 *
	 * Fires `POST /plugin/v1/performance-scan`.
	 * Resource shape: { "id": 123, "status": "pending" }. A host without a valid
	 * verification is a 409 with `error.type` `host_not_verified`.
	 *
	 * @param array{site_url:string,path?:string} $payload
	 * @return array<string, mixed> Resource object (may be empty when the gateway returns no data).
	 */
	public function performance_scan( array $payload ): array {
		$response = $this->transport()->post( self::BASE_PATH, $payload );

		$resource = $response['payload']['resource'] ?? array();
		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Fetch a paginated page of the owner's benchmark history (newest first by
	 * default) so the Performance page can render the observatory-style table.
	 * Unwraps the envelope into the `{ data, totalCount }` shape the frontend
	 * tables expect (see history_page()).
	 *
	 * Fires `GET /plugin/v1/performance-scan/list`.
	 *
	 * Every filter is optional and sent only when non-empty: `$url` narrows the
	 * history to the runs of that one page, which the panel matches by equality;
	 * `$status` keeps the runs in any of the listed statuses (sent comma-separated);
	 * `$since` (RFC 3339) keeps the runs created at or after that instant; `$sort`
	 * and `$order` pick the column and direction. The total counts the filtered runs.
	 *
	 * @param array<int, string> $status
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function performance_scan_list( int $start, int $end, string $url = '', array $status = array(), string $since = '', string $sort = '', string $order = '' ): array {
		$query = array(
			'_start' => $start,
			'_end'   => $end,
		);
		if ( '' !== $url ) {
			$query['url'] = $url;
		}
		if ( array() !== $status ) {
			$query['status'] = implode( ',', $status );
		}
		if ( '' !== $since ) {
			$query['since'] = $since;
		}

		return $this->history_page(
			$this->transport()->get( self::BASE_PATH . '/list', $this->with_sort( $query, $sort, $order ) )
		);
	}

	/**
	 * Fetch a paginated page of the owner's benchmarked URLs: one row per unique
	 * URL, carrying that URL's latest run (the same fields as a history row) and
	 * `runs_count`, the number of its runs. The total is the number of unique URLs.
	 *
	 * Fires `GET /plugin/v1/performance-scan/grouped`. `$sort` and
	 * `$order` are sent only when non-empty; the panel defaults to the newest run first.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function performance_scan_grouped( int $start, int $end, string $sort = '', string $order = '' ): array {
		$query = array(
			'_start' => $start,
			'_end'   => $end,
		);

		return $this->history_page(
			$this->transport()->get( self::BASE_PATH . '/grouped', $this->with_sort( $query, $sort, $order ) )
		);
	}

	/**
	 * The sort column and direction added to a history query, each only when set.
	 *
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private function with_sort( array $query, string $sort, string $order ): array {
		if ( '' !== $sort ) {
			$query['_sort'] = $sort;
		}
		if ( '' !== $order ) {
			$query['_order'] = $order;
		}

		return $query;
	}

	/**
	 * Unwrap a history answer into `{ data, totalCount }`.
	 *
	 * Two row shapes are in the wild and both are handled: paginated lists put the
	 * rows under `payload.items` with `payload.pagination.total`; plain resource
	 * lists put them under `payload.resource` (same as performance_scan()). The
	 * total falls back to `meta.pagination.total` and finally to the page count.
	 *
	 * @param array<string, mixed> $response
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	private function history_page( array $response ): array {
		$payload = is_array( $response['payload'] ?? null ) ? $response['payload'] : array();
		$rows    = $payload['items'] ?? ( $payload['resource'] ?? array() );
		$items   = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();

		$meta       = is_array( $response['meta'] ?? null ) ? $response['meta'] : array();
		$pagination = $payload['pagination'] ?? ( $meta['pagination'] ?? array() );
		$pagination = is_array( $pagination ) ? $pagination : array();

		return array(
			'data'       => $items,
			'totalCount' => isset( $pagination['total'] ) ? (int) $pagination['total'] : count( $items ),
		);
	}

	/**
	 * Fetch the raw Lighthouse report for a finished benchmark so the detail
	 * view can render the full audit breakdown (score, metrics, recommendations
	 * and screenshots). Only successful runs carry a report.
	 *
	 * Fires `GET /plugin/v1/performance-scan/raw?id=...`.
	 *
	 * @return array<mixed> Lighthouse report (may be empty when the gateway returns no data).
	 */
	public function performance_scan_raw( int $id ): array {
		return $this->resource_get( '/raw', array( 'id' => $id ) );
	}

	/**
	 * The owner's monthly allowance of manual runs.
	 *
	 * Fires `GET /plugin/v1/performance-scan/usage`.
	 * Resource shape: { "limit": 100, "used": 3, "remaining": 97, "resets_at": "…" }.
	 *
	 * @return array<mixed>
	 */
	public function performance_usage(): array {
		return $this->resource_get( '/usage' );
	}

	/**
	 * The standalone Lighthouse HTML report of a finished manual run, rebuilt by
	 * the panel from the stored JSON.
	 *
	 * Fires `GET /plugin/v1/performance-scan/report?id=...`.
	 * Resource shape: { "id": 55, "url": "…", "created_time": "…", "html": "…" }.
	 *
	 * @return array<mixed>
	 */
	public function performance_report( int $id ): array {
		return $this->resource_get( '/report', array( 'id' => $id ) );
	}

	/**
	 * How the edge served a finished run's page in the 24 hours before the run.
	 * The panel answers `{ available: false, reason: "not_proxied" }` unless the
	 * run's host is proxied by a zone of the caller's account.
	 *
	 * Fires `GET /plugin/v1/performance-scan/delivery?id=...`.
	 * Resource shape: { "available": true, "reason": "", "url": "…", "window_start": "…",
	 * "window_end": "…", "requests": 120, "edge_ms": { "p50", "p75" },
	 * "origin_ms": { "p50", "p75" }, "origin_samples": 14 }.
	 *
	 * @return array<mixed>
	 */
	public function performance_delivery( int $id ): array {
		return $this->resource_get( '/delivery', array( 'id' => $id ) );
	}

	/**
	 * The tracked URLs the panel benchmarks once a day.
	 *
	 * Fires `GET /plugin/v1/performance-scan/tracked`.
	 * Resource shape: { "items": [ … ], "limit": 3, "used": 1 } — `limit` and `used`
	 * are the owner's, whichever blog asks; an owner without the tracked URLs
	 * capability is answered `limit: 0, used: 0, items: []`.
	 *
	 * @return array<mixed>
	 */
	public function tracked_list(): array {
		return $this->resource_get( '/tracked' );
	}

	/**
	 * Start tracking a page. The panel screens the URL as it does a manual run's
	 * and requires a verified host, like an enqueue.
	 *
	 * Fires `POST /plugin/v1/performance-scan/tracked`.
	 *
	 * @param array{site_url:string,path?:string} $payload
	 * @return array<mixed> The new tracked URL.
	 */
	public function tracked_add( array $payload ): array {
		return $this->resource( $this->transport()->post( self::BASE_PATH . '/tracked', $payload ) );
	}

	/**
	 * Stop tracking a URL. Its past runs stay until the panel's retention.
	 *
	 * Fires `DELETE /plugin/v1/performance-scan/tracked/{id}`.
	 */
	public function tracked_delete( int $id ): void {
		$this->transport()->delete( self::BASE_PATH . '/tracked/' . $id );
	}

	/**
	 * The client one call goes through, chosen when the call is made: the injected
	 * account client while the installation is connected, otherwise a restricted
	 * key client built for this call, since such a client takes the registration it
	 * sends under when it is built ({@see RestrictedKeyApiClient}).
	 */
	protected function transport(): ApiClient {
		return AccessGate::connected() ? $this->client : new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_PERFORMANCE );
	}

	/**
	 * GET one route of the family and unwrap `payload.resource`, `array()` on a shape
	 * mismatch. ApiException propagates.
	 *
	 * @param array<string, scalar> $query
	 * @return array<mixed>
	 */
	private function resource_get( string $route, array $query = array() ): array {
		$response = $this->transport()->get( self::BASE_PATH . $route, $query );
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}
}
