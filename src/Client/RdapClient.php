<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\Whois\WhoisQuery;

defined( 'ABSPATH' ) || exit;

/**
 * RDAP (RFC 9083) over HTTPS, for the Whois lookup the plugin answers itself when
 * the panel cannot. The server for a query comes from the IANA bootstrap
 * registries (RFC 9224), cached network-wide for a day.
 *
 * Every request goes through `wp_safe_remote_get()`: the servers are named by
 * IANA and the registries' redirects, and WordPress refuses a private or local
 * address on every hop. Not a panel connection — nothing here is authenticated.
 */
class RdapClient {

	public const OUTCOME_FOUND       = 'found';
	public const OUTCOME_NOT_FOUND   = 'not_found';
	public const OUTCOME_UNAVAILABLE = 'unavailable';
	/** The bootstrap was read and names no RDAP server for the query: asking again cannot help. */
	public const OUTCOME_NO_SERVER = 'no_server';

	/** The IANA bootstrap registries, per lookup family. */
	public const BOOTSTRAP = array(
		'dns'  => 'https://data.iana.org/rdap/dns.json',
		'ipv4' => 'https://data.iana.org/rdap/ipv4.json',
		'ipv6' => 'https://data.iana.org/rdap/ipv6.json',
	);

	/** Site transient holding one parsed bootstrap file, per family. */
	public const BOOTSTRAP_TRANSIENT = 'durabl_rdap_bootstrap_';

	private const TIMEOUT_SECONDS = 6;
	/**
	 * The time one lookup may take over every request it makes (bootstrap and
	 * redirects included). It runs after the panel was asked, inside the same
	 * REST request, so the two together stay under PHP's usual 30-second limit.
	 */
	public const LOOKUP_BUDGET_SECONDS = 15;
	/** Below this much budget left no request is started: the lookup is unavailable. */
	private const MIN_REQUEST_SECONDS = 1;
	private const MAX_REDIRECTS       = 3;
	private const MAX_BODY_BYTES      = 1048576;
	private const ACCEPT              = 'application/rdap+json, application/json;q=0.9';

	/** @var float When the lookup in progress runs out of time, as a `now()` value. */
	private $deadline = 0.0;

	/**
	 * Look a normalised query up: the RDAP document comes with a found outcome only.
	 *
	 * @return array{outcome: self::OUTCOME_FOUND, doc: array<string, mixed>}|array{outcome: self::OUTCOME_NOT_FOUND|self::OUTCOME_UNAVAILABLE|self::OUTCOME_NO_SERVER}
	 */
	public function lookup( WhoisQuery $query ): array {
		$this->deadline = $this->now() + self::LOOKUP_BUDGET_SECONDS;

		$services = $this->bootstrap( self::bootstrap_family( $query ) );
		// A bootstrap file always lists services; an empty one is one that could not be read.
		if ( array() === $services ) {
			return array( 'outcome' => self::OUTCOME_UNAVAILABLE );
		}
		$base = self::server( $query, $services );
		if ( '' === $base ) {
			return array( 'outcome' => self::OUTCOME_NO_SERVER );
		}

		$path     = WhoisQuery::KIND_IP === $query->kind ? 'ip/' : 'domain/';
		$response = $this->get( rtrim( $base, '/' ) . '/' . $path . rawurlencode( $query->value ) );
		if ( null === $response ) {
			return array( 'outcome' => self::OUTCOME_UNAVAILABLE );
		}
		if ( 404 === $response['status'] ) {
			return array( 'outcome' => self::OUTCOME_NOT_FOUND );
		}
		$doc = 200 === $response['status'] ? json_decode( $response['body'], true ) : null;
		if ( ! is_array( $doc ) ) {
			return array( 'outcome' => self::OUTCOME_UNAVAILABLE );
		}
		return array(
			'outcome' => self::OUTCOME_FOUND,
			'doc'     => $doc,
		);
	}

	/**
	 * The bootstrap file that lists the query's servers.
	 *
	 * @return key-of<self::BOOTSTRAP>
	 */
	private static function bootstrap_family( WhoisQuery $query ): string {
		if ( WhoisQuery::KIND_DOMAIN === $query->kind ) {
			return 'dns';
		}
		return false === strpos( $query->value, ':' ) ? 'ipv4' : 'ipv6';
	}

	/**
	 * The RDAP base URL the bootstrap names for the query, '' when none does: the
	 * longest matching domain suffix, or the longest block holding the address.
	 *
	 * @param array<int, array{keys: string[], url: string}> $services The bootstrap's services.
	 */
	private static function server( WhoisQuery $query, array $services ): string {
		$best        = '';
		$best_length = -1;
		foreach ( $services as $service ) {
			foreach ( $service['keys'] as $key ) {
				$length = self::match_length( $query, strtolower( (string) $key ) );
				if ( $length > $best_length ) {
					$best        = $service['url'];
					$best_length = $length;
				}
			}
		}
		return $best;
	}

	private static function match_length( WhoisQuery $query, string $key ): int {
		if ( WhoisQuery::KIND_DOMAIN === $query->kind ) {
			if ( $query->value === $key || substr( $query->value, -strlen( '.' . $key ) ) === '.' . $key ) {
				return substr_count( $key, '.' ) + 1;
			}
			return -1;
		}
		if ( false === strpos( $key, '/' ) || ! IpUtil::cidr_contains( $key, $query->value ) ) {
			return -1;
		}
		return (int) substr( $key, strpos( $key, '/' ) + 1 );
	}

	/**
	 * One bootstrap file's services, each with its HTTPS URL: cached for a day, an
	 * empty list when it cannot be fetched (not cached, so the next lookup asks again).
	 *
	 * @param key-of<self::BOOTSTRAP> $family
	 * @return array<int, array{keys: string[], url: string}>
	 */
	private function bootstrap( string $family ): array {
		$cached = get_site_transient( self::BOOTSTRAP_TRANSIENT . $family );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = $this->get( self::BOOTSTRAP[ $family ] );
		$decoded  = null !== $response && 200 === $response['status'] ? json_decode( $response['body'], true ) : null;
		if ( ! is_array( $decoded ) || ! is_array( $decoded['services'] ?? null ) ) {
			return array();
		}

		$services = array();
		foreach ( $decoded['services'] as $service ) {
			if ( ! is_array( $service ) || ! is_array( $service[0] ?? null ) || ! is_array( $service[1] ?? null ) ) {
				continue;
			}
			$url = '';
			foreach ( $service[1] as $candidate ) {
				if ( is_string( $candidate ) && 0 === stripos( $candidate, 'https://' ) ) {
					$url = $candidate;
					break;
				}
			}
			if ( '' !== $url ) {
				$services[] = array(
					'keys' => array_values( array_filter( $service[0], 'is_string' ) ),
					'url'  => $url,
				);
			}
		}

		set_site_transient( self::BOOTSTRAP_TRANSIENT . $family, $services, DAY_IN_SECONDS );
		return $services;
	}

	/**
	 * GET a URL; null when nothing usable came back. Redirects are followed here
	 * rather than by WordPress, so that each hop is checked to stay on HTTPS —
	 * `wp_safe_remote_get()` still refuses a private address on every one. Each
	 * request waits no longer than the lookup's budget has left, and none starts
	 * once less than `MIN_REQUEST_SECONDS` is left.
	 *
	 * @return array{status: int, body: string}|null
	 */
	private function get( string $url ): ?array {
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( 0 !== stripos( $url, 'https://' ) ) {
				return null;
			}
			$left = $this->deadline - $this->now();
			if ( $left < self::MIN_REQUEST_SECONDS ) {
				return null;
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => min( (float) self::TIMEOUT_SECONDS, $left ),
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BODY_BYTES,
					// Its own, so the registry is not sent the site's address in WordPress's default.
					'user-agent'          => PluginBuild::user_agent(),
					'headers'             => array( 'Accept' => self::ACCEPT ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return null;
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			// A string, or an array when the header repeats: the last one counts, as in WP_Http.
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( is_array( $location ) ) {
				$location = (string) end( $location );
			}
			if ( $status < 300 || $status >= 400 || '' === $location ) {
				return array(
					'status' => $status,
					'body'   => (string) wp_remote_retrieve_body( $response ),
				);
			}
			$url = \WP_Http::make_absolute_url( $location, $url );
		}
		return null;
	}

	/** The current time in seconds; a seam for the tests. */
	protected function now(): float {
		return microtime( true );
	}
}
