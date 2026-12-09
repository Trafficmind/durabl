<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PerformanceConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Proves to the panel that the caller controls the host a benchmark measures, so a
 * run or a tracked URL can only ever target a site that answered for the
 * credential asking.
 *
 * **The protocol (one round trip, stateless on both sides).** The plugin posts this
 * blog's `home_url()` and the proof route's URL ({@see self::callback_url()}) to
 * `POST /performance-scan/hosts`; within that request the panel posts a 64-character
 * lower-case hex nonce to the proof route, which answers
 * `{ "proof": hex( HMAC-SHA256( key, "durabl-performance-host:" . authority . ":" . nonce ) ) }`
 * ({@see self::proof()}), where:
 *
 * - `key` is the lower-case SHA-256 hex digest of the credential the performance
 *   calls present, used as the HMAC key bytes — the installation token while
 *   connected, the restricted key otherwise
 *   ({@see PerformanceConnection::credential_digest()}). The panel stores that same
 *   digest for both credentials, so it never needs the plaintext;
 * - `authority` is this blog's `home_url()` authority in the panel's spelling
 *   ({@see self::authority()}).
 *
 * The panel compares the proof with the one it computes for the credential of the
 * verification request and keeps the authority verified for that credential's owner
 * for 30 days. An answer is useless to anyone but the holder of the credential, who
 * could compute it anyway.
 *
 * **The proof route answers only while this blog has a verification in flight.**
 * {@see self::verify()} records a per-blog marker ({@see self::IN_FLIGHT_OPTION})
 * immediately before it sends `POST /performance-scan/hosts` and clears it when that
 * request ends, whether it succeeded, failed or threw. The marker expires after
 * {@see self::in_flight_lifetime()} seconds: this blog's own wait for the panel's answer
 * ({@see PerformanceConnection::HOST_VERIFY_TIMEOUT_SECONDS}, which covers the panel's
 * 10-second callback timeout) plus a margin, so a marker left behind by a request that
 * died before its `finally` lapses on its own. Per request to the proof route:
 *
 * | Marker of this blog  | Proof route                                    | WAF layers that judge the client          |
 * |----------------------|------------------------------------------------|-------------------------------------------|
 * | absent or expired    | 404 for any body; no HMAC, nothing written     | apply as to any request                   |
 * | present, not expired | answers; not throttled per address             | exempt for the panel's request shape only |
 *
 * The panel's request shape is a `POST` to exactly the callback URL the verification in
 * flight sent ({@see self::callback_url()} has the forms) with an
 * `application/json` body holding only `nonce`, a 64-character lower-case hex string
 * ({@see \Durabl\Plugin\Waf\WafExemptions::is_performance_host_proof()}); the OWASP
 * content inspection, which judges the request rather than the client, still applies.
 * The marker is the trust signal, as the stored nonce is for the proxy-detection
 * callback: only this blog's own verification sets it. Outside it, the callbacks the
 * panel sends for a verification of this blog's address that someone else requested
 * (with a credential of their own) meet a 404 and the WAF as usual, and spend no budget
 * this blog's own verification needs. Inside it, such a callback is answered with this
 * blog's proof, which does not match the other credential. On a network the marker, the
 * route and the verification are each blog's own.
 *
 * **The write flow** ({@see self::with_verified_host()}): before an enqueue or a tracked
 * URL add the host is verified unless this blog remembers a verification for the same
 * owner and authority; a write the panel still answers with `409 host_not_verified`
 * forgets that memory, verifies again and is retried once. The memory
 * ({@see self::CACHE_TRANSIENT}, per blog) is an optimisation only — the panel decides.
 * It ends {@see self::RENEWAL_MARGIN_SECONDS} before the panel's expiry.
 *
 * **The background renewal** ({@see self::renew_if_due()}, the daily per-blog event
 * {@see self::RENEWAL_HOOK}): the panel tests a tracked URL only while its host has a
 * valid verification, and nothing else renews one for a site that only tracks URLs.
 * The event sends `POST /performance-scan/hosts` only in the last row:
 *
 * | Installation and blog                                                        | Renewal     |
 * |------------------------------------------------------------------------------|-------------|
 * | not connected to an account (tracked URLs need one)                          | nothing     |
 * | connected, without the tracked-URL capability                                | nothing     |
 * | connected, capability, no marker of the connected account                    | nothing     |
 * | connected, capability, marker, no authority or credential to verify with     | nothing     |
 * | connected, capability, marker, memory held for this owner and authority      | nothing     |
 * | connected, capability, marker, no memory (near expiry, new owner or address) | one request |
 *
 * So the panel is called about once per validity period, and once a day only while it
 * refuses or cannot be reached. The capability ({@see FeaturesState::PERFORMANCE}) is
 * the one the tracked-URL writes and the screen's tracked section require, read from
 * the locally resolved feature set ({@see AccessGate::feature()}), with no panel call.
 * A lapsed add-on stops the renewal at once; a renewed one resumes it while the marker
 * holds.
 *
 * **The marker** ({@see self::TRACKED_OPTION}) says whether the blog has tracked URLs,
 * as this blog last saw it: the tracked list read from this blog
 * ({@see self::remember_tracked()}) and an add from it.
 * A URL removed from another blog's screen keeps the marker until this blog reads its
 * list again, which costs at most one verification per period.
 *
 * The marker belongs to the account it was written under, because that is the scope
 * in which the panel keeps an installation's tracked URLs and verified hosts: it keeps
 * them on a disconnect and on a reconnect to the same account, and deletes them only
 * when another account takes the installation over. Its value is a labelled one-way
 * hash of the connected account's email ({@see self::account_marker()}), the only
 * account identity the plugin stores; every connect mints a new installation token, so
 * the token cannot tell the same account from another one. Per transition:
 *
 * | Transition                         | Marker                                   | Renewal                 |
 * |------------------------------------|------------------------------------------|-------------------------|
 * | disconnect                         | kept, inert while no account is known    | stops                   |
 * | reconnect to the same account      | counts again                             | continues               |
 * | connect to another account         | deleted by the next renewal or list read | stops until a list read |
 * | connected, no account email stored | kept, inert while no account is known    | stops (fail safe)       |
 *
 * The same account means the same email after trimming and lower-casing, so a change
 * of case or surrounding spaces in the stored address does not end the marker.
 *
 * A transition takes effect on every blog of the network at once, without a walk over
 * the blogs. Known limit: an account whose email changes in the panel (the
 * heartbeat stores the new one) reads as another account, so the renewal stops until
 * the blog's Performance screen next reads its tracked list. That errs on the side of
 * sending nothing, as does a connection without a stored email.
 *
 * **Known gap: blogs upgraded from a version without the marker.** Such a blog has no
 * marker until an administrator opens its Performance screen (the tracked list read
 * writes it), so tracked URLs added before the upgrade may be paused by the panel once
 * their host verification expires. Accepted: no installation had tracked URLs when the
 * marker was introduced.
 */
class PerformanceHostVerification {

	/** Per-blog transient: the verified owner and authority, until {@see self::RENEWAL_MARGIN_SECONDS} before the verification expires. */
	public const CACHE_TRANSIENT = DURABL_PREFIX . 'performance_host_verified';

	/**
	 * Per-blog option, not autoloaded: while this blog has tracked URLs, as its last list
	 * read or add saw, the {@see self::account_marker()} of the account it was written
	 * under. Any other value counts as no tracked URLs.
	 */
	public const TRACKED_OPTION = DURABL_PREFIX . 'performance_tracked_urls';

	/**
	 * Per-blog option, not autoloaded: the host verification this blog has in flight, as
	 * `{token, expires_at, callback}` ({@see self::verification_in_flight()}), `callback`
	 * being the URL sent as `callback_url`. Written immediately before
	 * `POST /performance-scan/hosts` and deleted when that request ends.
	 */
	public const IN_FLIGHT_OPTION = DURABL_PREFIX . 'performance_host_in_flight';

	/** Daily per-blog event that renews the verification before it expires ({@see self::renew_if_due()}). */
	public const RENEWAL_HOOK = DURABL_PREFIX . 'performance_host_renewal';

	/** The panel's `error.type` for a write whose host has no valid verification (409). */
	public const TYPE_NOT_VERIFIED = 'host_not_verified';

	/** The panel's `error.type` for a verification the site did not pass (422). */
	public const TYPE_VERIFICATION_FAILED = 'host_verification_failed';

	/** The REST namespace of the proof route, called by the panel. */
	public const PROOF_NAMESPACE = 'performance-verify/v1';

	/** The proof route inside {@see self::PROOF_NAMESPACE}. */
	public const PROOF_ROUTE = '/proof';

	/** WordPress's own REST prefix, the only one the panel accepts in the path form of the callback URL. */
	private const DEFAULT_REST_PREFIX = 'wp-json';

	/** A nonce the panel sends: 32 random bytes as lower-case hex. */
	public const NONCE_PATTERN = '/^[0-9a-f]{64}\z/';

	/** The fixed label the proof's message starts with; it is part of the wire contract. */
	private const PROOF_LABEL = 'durabl-performance-host';

	/** The panel keeps a verification this long; the memory never outlives it. */
	private const VALIDITY_SECONDS = 30 * DAY_IN_SECONDS;

	/**
	 * How long before the panel's expiry the memory is dropped: longer than the daily
	 * renewal event can run late on a site with little traffic, so the renewal finds the
	 * memory gone while the verification still holds. Covers clock skew too.
	 */
	private const RENEWAL_MARGIN_SECONDS = 3 * DAY_IN_SECONDS;

	/**
	 * Seconds a verification marker outlives this blog's own wait for the panel's
	 * answer: the panel's callback can only arrive while that request waits.
	 */
	private const IN_FLIGHT_MARGIN_SECONDS = 5;

	/** The ports an authority leaves out, per scheme. */
	private const DEFAULT_PORTS = array(
		'http'  => 80,
		'https' => 443,
	);

	/** @var PerformanceConnection */
	private $connection;

	public function __construct( PerformanceConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The authority of an absolute `http`/`https` URL in the panel's spelling: the
	 * host lower-cased as the URL writes it (an IPv6 literal keeps its brackets),
	 * followed by `:port` only when the URL names a port other than its scheme's
	 * default (80 for `http`, 443 for `https`). `''` for anything else. The scheme
	 * itself is not part of it: a blog is the same blog over `http` and `https`.
	 *
	 * | URL                            | Authority          |
	 * |--------------------------------|--------------------|
	 * | `https://Example.com/blog`     | `example.com`      |
	 * | `https://example.com:443/`     | `example.com`      |
	 * | `http://example.com:80`        | `example.com`      |
	 * | `http://example.com:443/`      | `example.com:443`  |
	 * | `https://example.com:8443/`    | `example.com:8443` |
	 * | `http://localhost:8080/`       | `localhost:8080`   |
	 */
	public static function authority( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host || ! isset( self::DEFAULT_PORTS[ $scheme ] ) ) {
			return '';
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : self::DEFAULT_PORTS[ $scheme ];

		return self::DEFAULT_PORTS[ $scheme ] === $port ? $host : $host . ':' . $port;
	}

	/**
	 * The site a benchmark and its verification are for: **this blog's** front page,
	 * without a trailing slash. Never the network's: a subsite administrator may only
	 * ever benchmark their own blog.
	 */
	public static function site_url(): string {
		return rtrim( home_url(), '/' );
	}

	/**
	 * The proof route's address on this blog, which the panel calls back, in a form the
	 * panel accepts. The panel takes the path of {@see self::site_url()} as the site's
	 * path prefix (`''` at the root, `/site1` for a subdirectory install or a subfolder
	 * blog) and accepts only the proof route under that prefix, as one of:
	 *
	 * - the path form at the REST base `<prefix>/wp-json` (pretty permalinks) or
	 *   `<prefix>/index.php/wp-json` (index permalinks), with no query;
	 * - the query form `<prefix>/index.php?rest_route=/performance-verify/v1/proof`
	 *   ({@see WafExemptions::rest_query_url()}), which WordPress dispatches under every
	 *   permalink structure and REST prefix.
	 *
	 * Any other REST base is refused with a 400 before the panel calls back. So the
	 * path form is sent only where `rest_url()` produces it, and the query form
	 * everywhere else:
	 *
	 * | Permalinks                       | REST prefix (`rest_url_prefix`) | `rest_url()` of the route, scheme aside | Callback     |
	 * |----------------------------------|---------------------------------|-----------------------------------------|--------------|
	 * | plain (`''`)                     | any                             | any                                     | query form   |
	 * | index (`/index.php/…`) or pretty | `wp-json`                       | the path form above                     | `rest_url()` |
	 * | index or pretty                  | another one, or empty           | any                                     | query form   |
	 * | index or pretty                  | `wp-json`                       | anything else, from a `rest_url` filter | query form   |
	 *
	 * A `rest_url` filter that moves the REST base (a "hide WordPress" plugin), adds a
	 * language directory (a multilingual plugin) or names another host produces a URL
	 * the panel refuses, and such a plugin may block the original path, so the query
	 * form is sent. Each form is built for this blog's home, so a root install, a
	 * subdirectory install and a subfolder blog differ only in `<prefix>`.
	 *
	 * The comparison ignores the scheme, which `rest_url()` switches to `https` on a TLS
	 * request and the panel does not compare. The path form is the one
	 * {@see WafExemptions::rest_url()} builds from `home_url()` and the permalink
	 * structure. The WAF exempts the panel's callback only at the URL sent, which the
	 * verification records in its in-flight marker ({@see self::callback_in_flight()}).
	 * Call it only once WordPress has set up `$wp_rewrite` (REST and admin requests,
	 * cron): `rest_url()` needs it.
	 */
	public static function callback_url(): string {
		$route      = '/' . self::PROOF_NAMESPACE . self::PROOF_ROUTE;
		$query_form = WafExemptions::rest_query_url( $route );

		if ( '' === (string) get_option( 'permalink_structure' ) || self::DEFAULT_REST_PREFIX !== rest_get_url_prefix() ) {
			return $query_form;
		}

		$rest_url = rest_url( self::PROOF_NAMESPACE . self::PROOF_ROUTE );

		return self::without_scheme( $rest_url ) === self::without_scheme( WafExemptions::rest_url( $route ) ) ? $rest_url : $query_form;
	}

	/**
	 * The callback URL this blog's verification in flight sent to the panel, or null
	 * while no verification is in flight ({@see self::verification_in_flight()}). Reads
	 * only, like that check.
	 */
	public static function callback_in_flight(): ?string {
		$marker = self::in_flight_marker( get_option( self::IN_FLIGHT_OPTION, null ) );

		return null !== $marker && $marker['expires_at'] > time() ? $marker['callback'] : null;
	}

	/**
	 * The proof for one nonce, or null when there is nothing to prove with: the nonce
	 * is not 64 lower-case hex characters, this blog's address has no authority, or the
	 * performance credential cannot be used (not connected and the key not registered).
	 * Reads only; never registers the key and never calls the panel.
	 */
	public function proof( string $nonce ): ?string {
		if ( 1 !== preg_match( self::NONCE_PATTERN, $nonce ) ) {
			return null;
		}

		$authority = self::authority( self::site_url() );
		$digest    = $this->connection->credential_digest();
		if ( '' === $authority || '' === $digest ) {
			return null;
		}

		return hash_hmac( 'sha256', self::PROOF_LABEL . ':' . $authority . ':' . $nonce, $digest );
	}

	/**
	 * Whether this blog has a host verification in flight: a marker
	 * ({@see self::IN_FLIGHT_OPTION}) of the expected shape that has not expired. Reads
	 * only — an expired or malformed marker is left for the next verification to
	 * replace — so the proof route and its WAF exemption, which ask this for a public
	 * caller, never write. Safe at `plugins_loaded`, where the WAF asks it: the options
	 * API and the current blog are set up by then.
	 */
	public static function verification_in_flight(): bool {
		return null !== self::callback_in_flight();
	}

	/**
	 * Run a write that needs this blog's host verified for the caller's owner: verify
	 * first unless this blog remembers a verification for the same owner and
	 * authority, run the write, and when the panel answers it `409 host_not_verified`
	 * forget the memory, verify again and retry the write once. Any other failure,
	 * and a failed verification (`422 host_verification_failed`), propagates.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 * @throws ApiException
	 */
	public function with_verified_host( callable $write ) {
		$fingerprint = $this->fingerprint();
		if ( '' === $fingerprint || get_transient( self::CACHE_TRANSIENT ) !== $fingerprint ) {
			$this->verify( $fingerprint );
		}

		try {
			return $write();
		} catch ( ApiException $e ) {
			if ( self::TYPE_NOT_VERIFIED !== $e->type ) {
				throw $e;
			}
		}

		delete_transient( self::CACHE_TRANSIENT );
		$this->verify( $fingerprint );

		try {
			return $write();
		} catch ( ApiException $e ) {
			// The panel refused the host again right after verifying it: remember nothing.
			if ( self::TYPE_NOT_VERIFIED === $e->type ) {
				delete_transient( self::CACHE_TRANSIENT );
			}
			throw $e;
		}
	}

	/**
	 * The background renewal: verify this blog's host again when the installation is
	 * connected and holds the tracked-URL capability, the blog has tracked URLs under
	 * the connected account and no verification is remembered for the current owner
	 * and authority (the model is in the class docblock). A marker of another account
	 * is deleted. A refusal or a failed request is logged and left to the next day's
	 * event.
	 *
	 * @return bool Whether a verification request was sent.
	 */
	public function renew_if_due(): bool {
		self::forget_stale_marker();

		if ( ! AccessGate::connected() || ! AccessGate::feature( FeaturesState::PERFORMANCE ) || ! self::has_tracked_urls() ) {
			return false;
		}

		$fingerprint = $this->fingerprint();
		if ( '' === $fingerprint || get_transient( self::CACHE_TRANSIENT ) === $fingerprint ) {
			return false;
		}

		try {
			$this->verify( $fingerprint );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'Performance host renewal: the service did not confirm this site\'s address; the next attempt is tomorrow.',
				array(
					'status' => $e->status,
					'type'   => $e->type,
				)
			);
		}

		return true;
	}

	/**
	 * Whether this blog has tracked URLs under the connected account, as its last
	 * tracked list read or add saw. False while not connected or while no account
	 * email is stored.
	 */
	public static function has_tracked_urls(): bool {
		$account = self::account_marker();
		$stored  = get_option( self::TRACKED_OPTION, '' );

		return '' !== $account && is_string( $stored ) && hash_equals( $account, $stored );
	}

	/**
	 * Record whether this blog has tracked URLs, from a tracked list read or an add made
	 * on this blog. Writes only on a change; a blog that gains tracked URLs also gets its
	 * renewal event booked, should its activation have predated the event. Without a
	 * connected account identity nothing is recorded (tracked URLs need an account), and
	 * "none" deletes a marker of any account.
	 */
	public static function remember_tracked( bool $has_tracked ): void {
		if ( ! $has_tracked ) {
			if ( false !== get_option( self::TRACKED_OPTION, false ) ) {
				delete_option( self::TRACKED_OPTION );
			}
			return;
		}

		$account = self::account_marker();
		if ( '' === $account || self::has_tracked_urls() ) {
			return;
		}

		update_option( self::TRACKED_OPTION, $account, false );
		self::schedule();
	}

	/** Book this blog's daily renewal event unless it is booked already. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::RENEWAL_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RENEWAL_HOOK );
		}
	}

	/** Clear this blog's renewal event. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::RENEWAL_HOOK );
	}

	/**
	 * Whether an exception is the panel's answer that this blog's host could not be
	 * verified, or still has no verification after one: the two answers the screen
	 * explains the same way.
	 *
	 * This is how the Performance screen words a failure, not the decision to stop
	 * asking: the response time read without an account remembers a wider set of
	 * answers as a refusal of the host ({@see SiteLatencyService::refuses_host()}).
	 */
	public static function is_host_refusal( ApiException $e ): bool {
		return in_array( $e->type, array( self::TYPE_NOT_VERIFIED, self::TYPE_VERIFICATION_FAILED ), true );
	}

	/**
	 * Verify this blog's host and remember the verification until shortly before the
	 * panel's `expires_at`, when the answer carries one and there is an owner to file
	 * it under.
	 *
	 * @throws ApiException
	 */
	private function verify( string $fingerprint ): void {
		$callback = self::callback_url();
		$token    = self::begin_flight( $callback );
		try {
			$answer = $this->connection->verify_host( self::site_url(), $callback );
		} finally {
			self::end_flight( $token );
		}

		if ( '' === $fingerprint ) {
			return;
		}

		$ttl = self::memory_ttl( $answer['expires_at'] ?? null );
		if ( $ttl > 0 ) {
			set_transient( self::CACHE_TRANSIENT, $fingerprint, $ttl );
		}
	}

	/**
	 * Record this blog's verification in flight, with the callback URL it sends the
	 * panel, and return the marker's token, which {@see self::end_flight()} needs to
	 * clear only its own marker.
	 */
	private static function begin_flight( string $callback ): string {
		// Not a secret: it only tells this verification's marker from another one's.
		try {
			$token = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			$token = str_replace( '.', '', uniqid( '', true ) );
		}

		update_option(
			self::IN_FLIGHT_OPTION,
			array(
				'token'      => $token,
				'expires_at' => time() + self::in_flight_lifetime(),
				'callback'   => $callback,
			),
			false
		);

		return $token;
	}

	/**
	 * Clear the marker of the verification `$token` started, unless a verification
	 * started meanwhile on this blog has replaced it, so the end of one verification
	 * never refuses the callback another one waits for. Read past this request's cache:
	 * the other verification wrote in its own request.
	 *
	 * Read, compare and delete are not atomic, and one marker serves one verification:
	 * when two overlap, the one that ends first clears the marker of the other, whose
	 * callback, if still pending, is refused. That costs one verification, which the
	 * next write or renewal repeats.
	 */
	private static function end_flight( string $token ): void {
		wp_cache_delete( self::IN_FLIGHT_OPTION, 'options' );
		$marker = self::in_flight_marker( get_option( self::IN_FLIGHT_OPTION, null ) );
		if ( null !== $marker && hash_equals( $marker['token'], $token ) ) {
			delete_option( self::IN_FLIGHT_OPTION );
		}
	}

	/** Seconds a verification marker stays valid; see {@see self::IN_FLIGHT_MARGIN_SECONDS}. */
	private static function in_flight_lifetime(): int {
		return PerformanceConnection::HOST_VERIFY_TIMEOUT_SECONDS + self::IN_FLIGHT_MARGIN_SECONDS;
	}

	/**
	 * A stored marker as `{token, expires_at, callback}`, or null for anything else.
	 *
	 * @param mixed $stored
	 * @return array{token: string, expires_at: int, callback: string}|null
	 */
	private static function in_flight_marker( $stored ): ?array {
		if ( ! is_array( $stored ) || ! isset( $stored['token'], $stored['expires_at'], $stored['callback'] ) || ! is_string( $stored['token'] ) || '' === $stored['token'] || ! is_int( $stored['expires_at'] ) || ! is_string( $stored['callback'] ) || '' === $stored['callback'] ) {
			return null;
		}

		return array(
			'token'      => $stored['token'],
			'expires_at' => $stored['expires_at'],
			'callback'   => $stored['callback'],
		);
	}

	/** `$url` without its scheme, for a comparison the scheme does not take part in. */
	private static function without_scheme( string $url ): string {
		return (string) preg_replace( '#^[a-z][a-z0-9+.-]*:#i', '', $url );
	}

	/**
	 * Seconds to remember a verification expiring at `$expires_at` (RFC 3339): until
	 * {@see self::RENEWAL_MARGIN_SECONDS} before it, never past
	 * {@see self::VALIDITY_SECONDS}, and `0` for an answer without a readable expiry.
	 *
	 * @param mixed $expires_at
	 */
	private static function memory_ttl( $expires_at ): int {
		if ( ! is_string( $expires_at ) || '' === $expires_at ) {
			return 0;
		}

		// PHP before 8.0 reads at most six fractional digits; the fraction is irrelevant here.
		$expires = strtotime( (string) preg_replace( '/\.\d+/', '', $expires_at ) );
		if ( false === $expires ) {
			return 0;
		}

		return max( 0, min( $expires - time(), self::VALIDITY_SECONDS ) - self::RENEWAL_MARGIN_SECONDS );
	}

	/**
	 * The value a marker written now carries: a one-way hash of the connected account's
	 * email, trimmed and lower-cased so that spellings of one address differing only in
	 * case or surrounding spaces are one account. `''` while not connected or while no
	 * email is stored, so no marker counts then. The hash is labelled, so it is neither
	 * the credential digest the proof is keyed with nor the memory's fingerprint.
	 */
	private static function account_marker(): string {
		if ( ! InstallationTokenState::has_token() ) {
			return '';
		}

		$email = strtolower( trim( InstallationState::account_email() ) );

		return '' === $email ? '' : hash( 'sha256', self::PROOF_LABEL . '-tracked:' . $email );
	}

	/**
	 * Delete this blog's marker when it was written under another account than the
	 * connected one. While no account identity is known (not connected, or no email
	 * stored) a marker is inert and kept: a reconnect to the same account resumes it.
	 */
	private static function forget_stale_marker(): void {
		$stored = get_option( self::TRACKED_OPTION, false );
		if ( false === $stored || '' === self::account_marker() || self::has_tracked_urls() ) {
			return;
		}

		delete_option( self::TRACKED_OPTION );
	}

	/**
	 * Who the remembered verification is for: a one-way hash of the owner's credential
	 * digest and this blog's authority, so a new credential (connecting an account,
	 * a reconnect) or a new address is never answered from an old verification. `''`
	 * when either is unknown.
	 */
	private function fingerprint(): string {
		$authority = self::authority( self::site_url() );
		$digest    = $this->connection->credential_digest();
		if ( '' === $authority || '' === $digest ) {
			return '';
		}

		return hash( 'sha256', self::PROOF_LABEL . '-memory:' . $authority . ':' . $digest );
	}
}
