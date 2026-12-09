<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\SiteLatencyConnection;

defined( 'ABSPATH' ) || exit;

/**
 * The round trip from a probe in each visitor country to this blog's own server,
 * beside the round trip to the edge — both measured by the panel.
 *
 * Needs no account and no plan, the CDN included. Answered unavailable without
 * a panel call while the blog has no host. Behind the edge the panel pings the
 * origin address the zone's DNS record points the edge at.
 *
 * | Installation state | Credential         | Host the panel measures                                   |
 * |--------------------|--------------------|-----------------------------------------------------------|
 * | connected          | installation token | the installation's own hosts                              |
 * | not connected      | restricted key     | only a host the key passed the host challenge for         |
 *
 * A key proves no ownership of a host, so a site without an account first passes
 * the Performance host challenge ({@see PerformanceHostVerification}, remembered
 * for its validity) and the panel refuses any host without that verification;
 * measurements can therefore never be aimed at a foreign host. Such a site is
 * answered unavailable with a `reason` while its key is being registered or was
 * refused, or while its host cannot be verified. The registration is started by
 * this administrator request ({@see RestrictedKeyRegistration::ensure()}).
 *
 * Without an account three answers are given without a panel call:
 *
 * - `not_consented` while the "Response time measurement" agreement is off
 *   ({@see ConsentService::AGREEMENT_SITE_LATENCY}): the screens that read this
 *   open on their own, so a view alone is no consent, and nothing is registered,
 *   verified or sent before it is granted.
 * - `host_not_measurable` for a site whose address has a path (a subdirectory
 *   install) or a non-default port: its verification proves that path or port
 *   only, and the panel measures `https://<host>/`, so it could never be measured
 *   and every read would verify again.
 * - `host_not_verified` for an hour after the panel refused the site's host
 *   ({@see self::HOST_REFUSED_TRANSIENT}; which answers are a refusal:
 *   {@see self::refuses_host()}), so an address the panel cannot reach or will
 *   not call (a local or protected stand, a firewall) is not verified again on
 *   every view. A refresh (the CDN card's Run again) ignores the memory.
 */
class SiteLatencyService {

	const MAX_COUNTRIES = 10;

	/** Packets one probe sends; a longer list from the panel is cut to it. */
	const MAX_REPLIES = 4;

	/** Without an account, the "Response time measurement" agreement is off. */
	public const REASON_NOT_CONSENTED = 'not_consented';

	/** The key's registration has not been answered yet. */
	public const REASON_KEY_PENDING = 'key_pending';

	/** The panel refused the key. */
	public const REASON_KEY_REJECTED = 'key_rejected';

	/** The site's host could not be verified for the key. */
	public const REASON_HOST_NOT_VERIFIED = 'host_not_verified';

	/** Without an account the site's address cannot be measured: it has a path or a non-default port. */
	public const REASON_HOST_NOT_MEASURABLE = 'host_not_measurable';

	/**
	 * Per-blog transient: the site address ({@see PerformanceHostVerification::site_url()})
	 * whose host the panel last refused for the restricted key. Read only while it
	 * names the current address.
	 */
	public const HOST_REFUSED_TRANSIENT = DURABL_PREFIX . 'site_latency_host_refused';

	/** How long a refused host is answered without asking the panel again. */
	public const HOST_REFUSAL_TTL = HOUR_IN_SECONDS;

	/** The default port of each scheme the site address may have. */
	private const DEFAULT_PORTS = array(
		'http'  => 80,
		'https' => 443,
	);

	/** @var SiteLatencyConnection */
	private $connection;

	/** @var RestrictedKeyRegistration */
	private $key;

	/** @var PerformanceHostVerification */
	private $hosts;

	public function __construct( SiteLatencyConnection $connection, RestrictedKeyRegistration $key, PerformanceHostVerification $hosts ) {
		$this->connection = $connection;
		$this->key        = $key;
		$this->hosts      = $hosts;
	}

	/**
	 * The round trips for this blog, from the panel.
	 *
	 * @param string[] $countries ISO 3166-1 alpha-2 codes, busiest first.
	 * @param bool     $refresh   Measure this blog's server again past the panel's cache;
	 *                            `refresh_limited` reports one the hourly budget refused.
	 * @return array{available:bool, pending:bool, countries:array<int, array<string, mixed>>, refresh_in:int, refresh_limited?:bool, reason?:string}
	 * @throws ApiException When the panel cannot be reached or refuses the read.
	 */
	public function for_countries( array $countries, bool $refresh = false ): array {
		$countries = self::normalize_countries( $countries );
		$host      = self::host();
		if ( '' === $host ) {
			return self::answer( false, false, array() );
		}
		if ( array() === $countries ) {
			return self::answer( true, false, array() );
		}

		$payload = $this->read( $host, $countries, $refresh );
		if ( isset( $payload['reason'] ) ) {
			return self::answer( false, false, array(), 0, (string) $payload['reason'] );
		}
		$rows = isset( $payload['countries'] ) && is_array( $payload['countries'] ) ? $payload['countries'] : array();

		$refresh_in = isset( $payload['refresh_in'] ) && is_numeric( $payload['refresh_in'] ) ? max( 0, (int) $payload['refresh_in'] ) : 0;

		$answer                    = self::answer( true, ! empty( $payload['pending'] ), self::rows( $rows ), $refresh_in );
		$answer['refresh_limited'] = $refresh && ! empty( $payload['refresh_limited'] );

		return $answer;
	}

	/**
	 * The panel's read under the credential this installation has: the account's
	 * while connected; otherwise the restricted key's, once the agreement is granted,
	 * the key registered and the host verified for it.
	 *
	 * @param string[] $countries
	 * @return array<string, mixed> The panel's payload, or `{reason}` when the site cannot be measured yet.
	 * @throws ApiException
	 */
	private function read( string $host, array $countries, bool $refresh ): array {
		if ( AccessGate::connected() ) {
			return $this->connection->site_latency( $host, $countries, $refresh );
		}

		if ( ! ConsentService::granted( ConsentService::AGREEMENT_SITE_LATENCY ) ) {
			return array( 'reason' => self::REASON_NOT_CONSENTED );
		}
		if ( ! self::measurable_without_account() ) {
			return array( 'reason' => self::REASON_HOST_NOT_MEASURABLE );
		}
		$site    = PerformanceHostVerification::site_url();
		$refused = get_transient( self::HOST_REFUSED_TRANSIENT );
		if ( ! $refresh && $site === $refused ) {
			return array( 'reason' => self::REASON_HOST_NOT_VERIFIED );
		}

		$state = $this->key->ensure();
		if ( RestrictedKeyRegistration::REJECTED === $state ) {
			return array( 'reason' => self::REASON_KEY_REJECTED );
		}
		if ( RestrictedKeyRegistration::READY !== $state ) {
			return array( 'reason' => self::REASON_KEY_PENDING );
		}

		// The failures the read itself raised, so a failure of the verification around it
		// is told apart from them.
		$read_failures = new \SplObjectStorage();
		try {
			$payload = $this->hosts->with_verified_host(
				function () use ( $host, $countries, $refresh, $read_failures ) {
					try {
						return $this->connection->site_latency( $host, $countries, $refresh );
					} catch ( ApiException $e ) {
						$read_failures->offsetSet( $e );
						throw $e;
					}
				}
			);
		} catch ( ApiException $e ) {
			if ( self::refuses_host( $e, ! $read_failures->offsetExists( $e ) ) ) {
				set_transient( self::HOST_REFUSED_TRANSIENT, $site, self::HOST_REFUSAL_TTL );
				return array( 'reason' => self::REASON_HOST_NOT_VERIFIED );
			}
			throw $e;
		}

		if ( false !== $refused ) {
			delete_transient( self::HOST_REFUSED_TRANSIENT );
		}

		return $payload;
	}

	/**
	 * Whether a failure of the read without an account is the panel's refusal of this
	 * blog's host, which is remembered for {@see self::HOST_REFUSAL_TTL} and answered
	 * `host_not_verified` until then, so the host is not verified again on every view.
	 *
	 * The read has two steps: the host verification (`POST /performance-scan/hosts`,
	 * `$in_verification`), and the read itself (`GET /wordpress/site-latency`), which
	 * {@see PerformanceHostVerification::with_verified_host()} sends again once after a
	 * new verification when it is answered `409 host_not_verified`.
	 *
	 * | Answer                                                    | Step         | Decision                |
	 * |-----------------------------------------------------------|--------------|-------------------------|
	 * | 409 `host_not_verified`, 422 `host_verification_failed`   | either       | refusal                 |
	 * | 409 `host_limit_reached`                                  | verification | refusal                 |
	 * | any other 4xx except 401, 403, 408 and 429                | verification | refusal                 |
	 * | 401, 403                                                  | either       | credential, propagates  |
	 * | 408, 429, 5xx, no answer (status 0)                       | either       | transient, propagates   |
	 * | any other 4xx                                             | read         | propagates              |
	 *
	 * - **Refusal.** The verification request is built from this blog's address and
	 *   settings only, so within the hour the panel answers it the same way unless the
	 *   address changes, and the memory is kept per address. Besides the two typed
	 *   answers this covers those the panel gives before any challenge: 409
	 *   `host_limit_reached` while the key holds valid verifications of as many other
	 *   hosts as it may; 400 `callback_url is not allowed` for a local or private
	 *   address (`localhost`, a `.local` name, a private IP address); 400 for a port
	 *   it does not measure, a callback URL off the proof route or an invalid URL; and
	 *   422 for a request that fails its validation. A refresh ignores the memory.
	 * - **Credential.** A 401 has already handed the key back to registration
	 *   ({@see \Durabl\Plugin\Client\RestrictedKeyApiClient}), so the next read answers
	 *   with the key's state; a 403 is not about the host either.
	 * - **Transient.** A rate limit, a timeout, a panel failure (including the 503 the
	 *   read answers when the host's DNS lookup fails) and a request that never reached
	 *   the panel say nothing about the host and are not remembered. A failed read
	 *   keeps the remembered verification, so the next view does not verify again.
	 * - **Any other 4xx of the read** is about the request, not the host.
	 */
	public static function refuses_host( ApiException $e, bool $in_verification ): bool {
		if ( PerformanceHostVerification::is_host_refusal( $e ) ) {
			return true;
		}
		if ( ! $in_verification || $e->status < 400 || $e->status >= 500 ) {
			return false;
		}

		return ! in_array( $e->status, array( 401, 403, 408, 429 ), true );
	}

	/**
	 * Whether the panel can measure this blog's address for a restricted key: an
	 * address at the root of its host on the scheme's default port. The panel
	 * measures `https://<host>/` and only a verification covering it counts, while a
	 * verification proves the address's own path and port.
	 */
	private static function measurable_without_account(): bool {
		$parts = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		if ( '' !== trim( (string) ( $parts['path'] ?? '' ), '/' ) ) {
			return false;
		}
		if ( ! isset( $parts['port'] ) ) {
			return true;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		return isset( self::DEFAULT_PORTS[ $scheme ] ) && self::DEFAULT_PORTS[ $scheme ] === (int) $parts['port'];
	}

	/**
	 * This blog's own host, lower-cased and without a trailing dot.
	 */
	private static function host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) ? rtrim( strtolower( $host ), '.' ) : '';
	}

	/**
	 * Upper-cased, de-duplicated ISO codes, at most MAX_COUNTRIES, in the given order.
	 *
	 * @param array<int, mixed> $countries
	 * @return string[]
	 */
	private static function normalize_countries( array $countries ): array {
		$normalized = array();
		foreach ( $countries as $country ) {
			$code = strtoupper( trim( (string) $country ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) && ! in_array( $code, $normalized, true ) ) {
				$normalized[] = $code;
			}
		}

		return array_slice( $normalized, 0, self::MAX_COUNTRIES );
	}

	/**
	 * Keep the panel's rows in the shape this route answers with.
	 *
	 * @param array<int, mixed> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $rows ): array {
		$normalized = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['country'] ) ) {
				continue;
			}
			$normalized[] = array(
				'country' => (string) $row['country'],
				'origin'  => isset( $row['origin'] ) && is_array( $row['origin'] ) ? self::value( $row['origin'] ) : null,
				'edge'    => isset( $row['edge'] ) && is_array( $row['edge'] ) ? self::value( $row['edge'] ) : null,
			);
		}

		return $normalized;
	}

	/**
	 * One measured value: its state and, when measured, the round trip. When the
	 * panel reports packets one by one it also carries the share of packets lost
	 * and each packet's round trip (null for a lost one); otherwise both keys are
	 * left out. `measured_at` is when the panel measured it, in UTC, and is left
	 * out when the panel sends no valid instant.
	 *
	 * @param mixed $value
	 * @return array{state:string, rtt_ms:float|null, loss_pct?:float, replies_ms?:array<int, float|null>, measured_at?:string}
	 */
	private static function value( $value ): array {
		$state = is_array( $value ) && isset( $value['state'] ) ? (string) $value['state'] : 'failed';
		$rtt   = is_array( $value ) && isset( $value['rtt_ms'] ) && is_numeric( $value['rtt_ms'] ) ? (float) $value['rtt_ms'] : null;

		$answer = array(
			'state'  => $state,
			'rtt_ms' => $rtt,
		);

		$replies = is_array( $value ) ? self::replies( $value['replies_ms'] ?? null ) : null;
		if ( null !== $replies && isset( $value['loss_pct'] ) && is_numeric( $value['loss_pct'] ) ) {
			$answer['loss_pct']   = max( 0.0, min( 100.0, (float) $value['loss_pct'] ) );
			$answer['replies_ms'] = $replies;
		}

		$measured_at = is_array( $value ) && isset( $value['measured_at'] ) && is_string( $value['measured_at'] )
			? self::normalize_timestamp( $value['measured_at'] )
			: null;
		if ( null !== $measured_at ) {
			$answer['measured_at'] = $measured_at;
		}

		return $answer;
	}

	/**
	 * An RFC 3339 instant re-emitted in UTC (`Y-m-d\TH:i:s\Z`), or null for
	 * anything else — relative or partial date strings included.
	 */
	private static function normalize_timestamp( string $value ): ?string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/i', $value ) ) {
			return null;
		}

		// The panel is Go and sends up to nine fractional digits, while PHP before
		// 8.0 cannot parse more than six; the canonical form drops the fraction anyway.
		$value = (string) preg_replace( '/(\.\d{6})\d+/', '$1', $value );

		try {
			$date = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		// DateTimeImmutable rolls an impossible date over (Feb 30 into March).
		if ( $date->format( 'Y-m-d\TH:i:s' ) !== strtoupper( (string) substr( $value, 0, 19 ) ) ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Each packet's round trip, null for a lost one; null for an answer that is
	 * not a list.
	 *
	 * @param mixed $replies
	 * @return array<int, float|null>|null
	 */
	private static function replies( $replies ): ?array {
		if ( ! is_array( $replies ) ) {
			return null;
		}

		$normalized = array();
		foreach ( array_slice( array_values( $replies ), 0, self::MAX_REPLIES ) as $reply ) {
			$normalized[] = is_numeric( $reply ) ? (float) $reply : null;
		}

		return $normalized;
	}

	/**
	 * The route's answer. `refresh_in` is the seconds until this blog's server
	 * can be measured again past the panel's cache, 0 when it can be now.
	 *
	 * @param array<int, array<string, mixed>> $countries
	 * @return array{available:bool, pending:bool, countries:array<int, array<string, mixed>>, refresh_in:int, reason?:string}
	 */
	private static function answer( bool $available, bool $pending, array $countries, int $refresh_in = 0, string $reason = '' ): array {
		$answer = array(
			'available'  => $available,
			'pending'    => $pending,
			'countries'  => $countries,
			'refresh_in' => $refresh_in,
		);
		if ( '' !== $reason ) {
			$answer['reason'] = $reason;
		}

		return $answer;
	}
}
