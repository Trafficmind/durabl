<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Shared base for the per-domain platform callers (Platform, Domain,
 * Blocklist, Ssl, Cache, Dns, Performance, Ai*, *Analytics).
 *
 * Holds the ApiClient and the envelope/zone/pagination helpers every domain
 * caller funnels through, so the per-domain classes stay thin — each exposes
 * only its own feature surface over the same transport. Concrete callers take
 * ApiClient via the container and call $this->client->get/post/... with the
 * path relative to the namespace.
 */
abstract class AbstractConnection {

	/** @var ApiClient */
	protected $client;

	public function __construct( ApiClient $client ) {
		$this->client = $client;
	}

	/**
	 * Whether the underlying client has platform credentials configured.
	 *
	 * Delegates to ApiClient so callers gate on the same env/constant/option
	 * lookup the request layer uses to attach auth headers — see
	 * {@see ApiClient::has_credentials()}.
	 */
	public function has_credentials(): bool {
		return $this->client->has_credentials();
	}

	/**
	 * Unwrap the `payload.resource` shape used by single-object endpoints
	 * (anything that falls through buildApiPayload's default case server-side).
	 * Falls back to the raw payload when no `resource` key is present.
	 *
	 * @param array<string, mixed> $response
	 * @return array<mixed> An object, or a list for the endpoints that answer one.
	 */
	protected function resource( array $response ): array {
		$payload = $this->payload( $response );
		if ( isset( $payload['resource'] ) && is_array( $payload['resource'] ) ) {
			return $payload['resource'];
		}
		return $payload;
	}

	/**
	 * Strip the v2 envelope and return the inner payload, or the raw decoded
	 * body when the response did not follow the expected shape.
	 *
	 * @param array<string, mixed> $response
	 * @return array<string, mixed>
	 */
	protected function payload( array $response ): array {
		if ( isset( $response['payload'] ) && is_array( $response['payload'] ) ) {
			return $response['payload'];
		}

		return $response;
	}

	/**
	 * Build a zone-scoped path: `/zones/{enc-zone}/seg/seg/...`. The single
	 * place that knows the per-zone path shape, so every zone route (ai/*,
	 * analytics/*, future) funnels through it instead of hand-concatenating
	 * `rawurlencode()`. No segments → `/zones/{enc-zone}` (the zone resource).
	 */
	protected function zone_path( string $zone_id, string ...$segments ): string {
		$path = '/zones/' . rawurlencode( $zone_id );

		return array() === $segments ? $path : $path . '/' . implode( '/', $segments );
	}

	/**
	 * GET a zone-scoped endpoint that returns a single v2-envelope resource.
	 * Drops empty/null query values (so the Go side's `omitempty` validators
	 * stay happy) and unwraps `payload.resource`, returning `array()` on shape
	 * mismatch. ApiException propagates.
	 *
	 * @param array<string, mixed> $query
	 * @return array<mixed> An object or a list, as the endpoint answers.
	 */
	protected function zone_get( string $path, array $query = array() ): array {
		$response = $this->client->get(
			$path,
			array_filter(
				$query,
				static function ( $value ): bool {
					return null !== $value && '' !== $value;
				}
			)
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Shared transport for paginated list endpoints. Drops empty filter
	 * values from the query (`null`/`''`) so the Go side's `omitempty` /
	 * `*string` validators stay happy, then unwraps the new envelope:
	 *
	 *     { payload: { items: [...], pagination: { total: N, ... } } }
	 *
	 * Returns `{ data, totalCount }` — matches the contract the frontend
	 * paginated tables already expect.
	 *
	 * A screen degrades a malformed answer to an empty table. `$strict` is for a
	 * caller that acts on the listing as the whole set — the local WAF copy deletes
	 * every row the answer does not hold — and turns a missing `items` or
	 * `pagination.total` into an exception instead, so a malformed 2xx can never
	 * read as an empty set. The one empty answer it accepts is the panel's own:
	 * `items: null` beside `pagination.total: 0`, which is how Go's encoding/json
	 * serialises an empty (nil) slice. An `items` that is not a list is refused too.
	 * Strict mode checks one page; that the pages together reach the total is the
	 * caller's check (`WafLocalMirror::pull()`).
	 *
	 * @param array<string, mixed> $query
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 * @throws ApiException In strict mode, when the envelope lacks the items or the total,
	 *                      answers `items` that are not a list, or `items: null` with a
	 *                      total other than zero.
	 */
	protected function get_paginated_list( string $path, array $query, bool $strict = false ): array {
		$response = $this->client->get(
			$path,
			array_filter(
				$query,
				static function ( $value ): bool {
					return null !== $value && '' !== $value;
				}
			)
		);

		$payload = $response['payload'] ?? array();
		if ( $strict && ! self::is_complete_listing( $payload ) ) {
			throw new ApiException( 'Trafficmind answered a listing without its items or total.', 502 );
		}
		if ( ! is_array( $payload ) ) {
			return array(
				'data'       => array(),
				'totalCount' => 0,
			);
		}

		$items      = is_array( $payload['items'] ?? null ) ? array_values( $payload['items'] ) : array();
		$pagination = is_array( $payload['pagination'] ?? null ) ? $payload['pagination'] : array();

		return array(
			'data'       => $items,
			'totalCount' => isset( $pagination['total'] ) ? (int) $pagination['total'] : 0,
		);
	}

	/**
	 * Whether a listing payload states both its items and its total: `items` a JSON
	 * array (a list — an object keyed by anything else is not a page of rows), or
	 * `null` when the total is zero (an empty Go slice), and a numeric
	 * `pagination.total`. An absent `items` key is never an empty set. Whether the
	 * items reach the total is the caller's to check across pages.
	 *
	 * @param mixed $payload
	 */
	private static function is_complete_listing( $payload ): bool {
		if ( ! is_array( $payload ) || ! array_key_exists( 'items', $payload ) ) {
			return false;
		}

		$total = is_array( $payload['pagination'] ?? null ) ? ( $payload['pagination']['total'] ?? null ) : null;
		if ( ! is_numeric( $total ) ) {
			return false;
		}

		if ( is_array( $payload['items'] ) ) {
			return self::is_list( $payload['items'] );
		}

		return null === $payload['items'] && 0 === (int) $total;
	}

	/**
	 * Whether an array is a list — keys `0 … n-1` in order, as a decoded JSON array
	 * has. `array_is_list()` is PHP 8.1+.
	 *
	 * @param array<mixed> $items
	 */
	private static function is_list( array $items ): bool {
		return array() === $items || array_keys( $items ) === range( 0, count( $items ) - 1 );
	}
}
