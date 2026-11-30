<?php
namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Client\RobotsSnapshotFetcher;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\Repository\CrawlEventsRepository;
use Durabl\Plugin\Repository\RobotsEventsRepository;
use Durabl\Plugin\Tools\RobotsSnapshotRequest;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Tools\AiReferralDomains;
use Durabl\Plugin\Service\RequestLogsService;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\TrafficmindProbe;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Waf\AiCrawler\CrawlerIdentity;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a single row to `wp_durabl_request_logs` for every incoming
 * request, from a shutdown handler.
 *
 * This is NOT a firewall — it never blocks. It is a passive observer wired to
 * run before the WAF layers (priority -1) so it can register the shutdown
 * handler before any layer can `exit`. The log row itself is built entirely in
 * {@see self::commit()} at shutdown, from {@see Request::instance()} (which
 * froze the request at -1) plus the response metrics and the verdict the WAF
 * layers recorded via {@see Request::set_verdict()} — firewalls report there
 * rather than calling back into this class.
 */
class RequestRecorder {

	/** CRLF terminating each header line and the header block. */
	private const CRLF_BYTES = 2;

	/**
	 * Reason phrases for the statuses this plugin actually emits, used only to
	 * size the status line for `bytes_out`.
	 *
	 * The 206/304/404/405/416 entries are the static-asset proxy's: it answers
	 * ranged and conditional requests, so leaving them out charged every one of
	 * those responses the length of the word "Unknown" instead of its real phrase.
	 */
	private const REASON_PHRASES = array(
		200 => 'OK',
		206 => 'Partial Content',
		304 => 'Not Modified',
		403 => 'Forbidden',
		404 => 'Not Found',
		405 => 'Method Not Allowed',
		416 => 'Range Not Satisfiable',
		429 => 'Too Many Requests',
	);

	/** The roles the "Publishing users" switch keeps out of the log. */
	private const PUBLISHER_ROLES = array( 'administrator', 'editor', 'author' );

	/** OWASP evidence variables that hold what a visitor sent: the URL, parameters, body, cookies, file names. */
	private const VISITOR_EVIDENCE = array( 'ARGS', 'ARGS_GET', 'ARGS_NAMES', 'REQUEST_URI', 'REQUEST_LINE', 'REQUEST_BODY', 'REQUEST_COOKIES', 'FILES', 'REQUEST' );

	/** Request headers whose OWASP evidence is the visitor's own. */
	private const VISITOR_HEADERS = array( 'referer', 'cookie' );

	/** @var bool */
	private static $registered = false;

	/** @var ResponseSizeCounter|null */
	private static $response_size_counter;

	public static function inspect(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		$request = Request::instance();

		if (
			// Proven ours by signature — scan and CDN-scan steps, loopback pings and
			// exposure probes, plus `spawn_cron()`'s wp-cron.php hit. Unconditional
			// on purpose: see the predicate for why no toggle reaches it.
			self::skip_by_self_request()
			|| RobotsSnapshotRequest::matches( $request )
			// Guessed ours by topology — an externally triggered cron with no client
			// to sign it. A heuristic, so the admin owns it via the toggle.
			|| self::skip_by_local_cron( $request )
			// The platform's own clients (uptime/proxy-detection probes): our
			// traffic, not the visitor's, and the table is capped.
			|| TrafficmindProbe::matches( $request->get_ip(), $request->get_user_agent() )
		) {
			return;
		}

		self::$response_size_counter = new ResponseSizeCounter();
		try {
			self::$response_size_counter->start();
		} catch ( \Throwable $e ) {
			// Response accounting is best-effort and must never break the response.
			self::$response_size_counter = null;
		}

		register_shutdown_function( array( __CLASS__, 'commit' ) );
	}

	public static function commit(): void {
		$user    = wp_get_current_user();
		$request = Request::instance();

		// Latest set_verdict() wins, matching firewall execution order — a
		// blocking layer exits right after, so its verdict is final. No verdict
		// (a plain proxied request) maps to the PROXY default.
		$system_type = $request->get_verdict_system_type() ?? RequestLogType::SYSTEM_TYPE_PROXY;

		$anomaly_score = $request->get_verdict_anomaly_score();

		if ( self::skip_by_publisher( $system_type, $anomaly_score, $user ) ) {
			return;
		}

		if ( self::skip_by_admin_request( $system_type, $anomaly_score, $user ) ) {
			return;
		}

		$full_log   = self::log_by_traffic_logging_mode( $system_type, $anomaly_score );
		$collection = LiveTrafficSettingsService::crawl_collection_enabled();
		if ( ! $full_log && ! $collection ) {
			return;
		}

		if ( self::skip_by_ignore_rules( $request, $system_type, $anomaly_score, $user ) ) {
			return;
		}

		// Only a full-log row needs the browser, OS and device buckets; the minimal
		// collection needs the crawler code alone, which spares a browser the regex walk.
		$ua_code = $full_log
			? UserAgentParser::parse( $request->get_user_agent() )->crawler_code
			: UserAgentParser::crawler_code( $request->get_user_agent() );
		$crawler = $collection ? CrawlerIdentity::resolve( $ua_code, $request ) : null;
		if ( $collection ) {
			self::record_robots( $request, $crawler );
		}
		if ( ! $full_log ) {
			if ( null === $crawler && '' === AiReferralDomains::host( $request->get_referer() ) ) {
				return;
			}
			$headers = self::response_headers();
			$status  = self::response_status();
			self::record_minimal(
				array(
					'crawler_code'    => $crawler,
					'host'            => $request->get_host(),
					'path'            => $request->get_logged_path(),
					'referer'         => $request->get_referer(),
					'mime_type'       => $request->get_mime_type(),
					'request_type'    => RequestType::resolve( $request->get_header( 'Sec-Fetch-Dest' ), self::response_mime_type( $headers ), $status ),
					'response_status' => $status,
					'system_type'     => $system_type,
					'bytes_out'       => self::bytes_out( $headers, $status ),
				),
				false
			);
			return;
		}
		// Answered from the parser's single-entry memo: the code above parsed this UA.
		$parsed_ua = UserAgentParser::parse( $request->get_user_agent() );
		$details   = self::verdict_details( $request );

		$response_headers = self::response_headers();
		$sent_mime_type   = self::response_mime_type( $response_headers );
		$response_status  = self::response_status();

		$entry = array(
			'ip'               => $request->get_ip(),
			'country'          => $request->get_country(),
			'asn'              => $request->get_asn(),
			'asn_organization' => $request->get_asn_organization(),
			'host'             => $request->get_host(),
			'method'           => $request->get_method(),
			'path'             => $request->get_logged_path(),
			'uri'              => $request->get_logged_uri(),
			'query_string'     => $request->get_uri_query_string(),
			'user_agent'       => $request->get_user_agent(),
			// The firewall's own answer (CrawlerIdentity): what was blocked as an
			// unknown bot is counted as one.
			'crawler_code'     => $crawler,
			'referer'          => $request->get_referer(),
			'http_version'     => $request->get_http_version(),
			// Request Content-Type only — the response's is `sent_mime_type`. Do not
			// reintroduce a fallback between the two; DSL rules read this one.
			'mime_type'        => $request->get_mime_type(),
			'sent_mime_type'   => $sent_mime_type,
			'request_type'     => RequestType::resolve(
				$request->get_header( 'Sec-Fetch-Dest' ),
				$sent_mime_type,
				$response_status
			),
			'x_forwarded_for'  => $request->get_x_forwarded_for(),
			'x_requested_with' => $request->get_x_requested_with(),
			'bytes_in'         => $request->get_request_size(),
			'bytes_out'        => self::bytes_out( $response_headers, $response_status ),
			'response_status'  => $response_status,
			'system_type'      => $system_type,
			'anomaly_score'    => $anomaly_score,
			'details'          => empty( $details ) ? null : $details,
			'user_id'          => $user->ID > 0 ? $user->ID : null,
			'username'         => $user->ID > 0 ? $user->user_login : null,
			'browser'          => $parsed_ua->browser,
			'os'               => $parsed_ua->os,
			'device_type'      => $parsed_ua->device_type,
			'ssl_protocol'     => self::ssl_protocol(),
		);

		$inserted = false;
		try {
			$inserted = null !== ( new RequestLogsService( new RequestLogsRepository() ) )->record( self::with_privacy( $entry ) );
		} catch ( \Throwable $e ) {
			// Logging must never break the response.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: request log insert failed: ' . Redactor::redact_text( $e->getMessage() ) );
		}

		// Only omitted or failed full-log writes contribute supplemental crawler rows.
		// Referral inputs are minimal in both modes; no request identity is stored.
		if ( $collection ) {
			self::record_minimal( $entry, $inserted );
		}

		// Any successful insert can push the table over its cap — proxy traffic
		// is the bulk of it — so schedule a deferred trim regardless of type.
		// This only checks for a pending event; the COUNT/DELETE runs in cron.
		if ( $inserted ) {
			try {
				RequestLogsPurger::schedule_deferred_trim();
			} catch ( \Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Durabl: scheduling request log trim failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * The row as the privacy switches allow it to be stored.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private static function with_privacy( array $entry ): array {
		if ( null === $entry['user_id'] && LiveTrafficSettingsService::exclude_personal_data() ) {
			$entry['referer']      = '';
			$entry['query_string'] = '';
			$entry['uri']          = $entry['path'];
			$entry['details']      = self::without_visitor_evidence( $entry['details'] );
			// The name a refused sign-in typed, often an email address.
			if ( isset( $entry['details']['login_limit']['username'] ) ) {
				$entry['details']['login_limit']['username'] = '';
			}
		}

		if ( LiveTrafficSettingsService::anonymize_ip() ) {
			$entry['ip'] = IpUtil::anonymize( (string) $entry['ip'] );

			$forwarded = array();
			foreach ( explode( ',', (string) $entry['x_forwarded_for'] ) as $hop ) {
				$hop = IpUtil::anonymize( $hop );
				if ( '' !== $hop ) {
					$forwarded[] = $hop;
				}
			}
			$entry['x_forwarded_for'] = implode( ', ', $forwarded );

			// A User-Agent may name an address too, and the evidence below shortens the same string.
			$entry['user_agent'] = self::anonymize_addresses( $entry['user_agent'] );

			// The details name the visitor's address in more than one place: an IP access
			// rule, the IP list's record, a header the OWASP rules matched.
			$entry['details'] = self::anonymize_addresses( $entry['details'] );
		}

		return $entry;
	}

	/**
	 * The details with the OWASP evidence the visitor supplied emptied: the query string,
	 * the URL, the body, the cookies, file names, and the Referer and Cookie headers.
	 *
	 * @param mixed $details
	 * @return mixed
	 */
	private static function without_visitor_evidence( $details ) {
		if ( ! isset( $details['owasp']['matches'] ) || ! is_array( $details['owasp']['matches'] ) ) {
			return $details;
		}

		foreach ( $details['owasp']['matches'] as $rule => $match ) {
			$var    = (string) ( $match['var'] ?? '' );
			$header = 0 === strpos( $var, 'REQUEST_HEADERS:' ) ? (string) substr( $var, 16 ) : ( 'REQUEST_HEADERS' === $var ? (string) ( $match['key'] ?? '' ) : '' );
			if ( in_array( strtolower( $header ), self::VISITOR_HEADERS, true ) || in_array( $var, self::VISITOR_EVIDENCE, true ) ) {
				$details['owasp']['matches'][ $rule ]['value']   = '';
				$details['owasp']['matches'][ $rule ]['matched'] = '';
			}
		}

		return $details;
	}

	/**
	 * Every IP address in a string, or in the strings of an array at any depth, shortened.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function anonymize_addresses( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'anonymize_addresses' ), $value );
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}

		return (string) preg_replace_callback(
			'/[0-9A-Fa-f]*:[0-9A-Fa-f:.]*[0-9A-Fa-f]|\d{1,3}(?:\.\d{1,3}){3}/',
			static function ( array $found ): string {
				// The IPv6 pattern also takes in what precedes an address, as in `client:203.0.113.7`.
				for ( $i = 0, $length = strlen( $found[0] ); $i < $length; $i++ ) {
					$address = (string) substr( $found[0], $i );
					if ( IpUtil::is_valid( $address ) ) {
						return substr( $found[0], 0, $i ) . IpUtil::anonymize( $address );
					}
				}
				return $found[0];
			},
			$value
		);
	}

	/** No HTTP, DNS or policy parsing belongs on this shutdown path. */
	private static function record_robots( Request $request, ?string $crawler ): void {
		if ( ! Str::starts_with( $request->get_uri_path(), '/' ) || ( null === $crawler && '/robots.txt' !== $request->get_uri_path() ) ) {
			return;
		}
		try {
			if ( RobotsSnapshotRequest::matches( $request ) ) {
				return;
			}
			$product = '';
			foreach ( UserAgentParser::AI_CRAWLER_SIGNATURES as $signature ) {
				if ( $signature['code'] === $crawler && false !== stripos( $request->get_user_agent(), $signature['pattern'] ) && 1 === preg_match( '/^[a-z_-]+$/iD', $signature['pattern'] ) ) {
					$product = strtolower( $signature['pattern'] );
					break;
				}
			}
			( new RobotsEventsRepository() )->record(
				array(
					'path'            => $request->get_uri_path(),
					'origin'          => RobotsSnapshotFetcher::observed_origin( $request->get_host() ),
					'crawler_code'    => $crawler ?? '',
					'product'         => $product,
					'has_query'       => '' !== $request->get_uri_query_string(),
					'response_status' => self::response_status(),
				)
			);
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: robots observation insert failed.' );
		}
	}

	/**
	 * The verdict's details with the two side channels merged in: the OWASP
	 * match (`owasp`) and the rule that allowed the request (`allow`). Both
	 * survive a later layer replacing the verdict's own details.
	 *
	 * @return array<string,mixed>
	 */
	private static function verdict_details( Request $request ): array {
		$details = $request->get_verdict_details();
		$owasp   = $request->get_owasp_match();
		$allow   = $request->get_allow_match();

		if ( ! empty( $owasp ) ) {
			$details['owasp'] = $owasp;
		}
		if ( ! empty( $allow ) ) {
			$details['allow'] = $allow;
		}

		return $details;
	}

	/**
	 * Minimal observations never read request bodies or enrich visitor identity.
	 *
	 * @param array<string, mixed> $entry The observed request.
	 */
	private static function record_minimal( array $entry, bool $full_log ): void {
		try {
			( new CrawlEventsRepository() )->record( $entry, $full_log );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: minimal crawl event insert failed.' );
		}
	}

	private static function log_by_traffic_logging_mode( string $system_type, int $anomaly_score ): bool {
		$logging_mode = LiveTrafficSettingsService::logging_mode();

		return ! (
			LiveTrafficSettingsService::MODE_SECURITY_ONLY === $logging_mode
			&& RequestLogType::SYSTEM_TYPE_PROXY === $system_type
			&& $anomaly_score <= 0
		);
	}

	/**
	 * A request no layer blocked, challenged or scored — the only kind the switches and
	 * the ignore rules may leave out. Most fields a rule reads are the client's to choose,
	 * so letting one drop a block would let an attacker remove their own attempts.
	 */
	private static function is_ordinary( string $system_type, int $anomaly_score ): bool {
		return RequestLogType::SYSTEM_TYPE_PROXY === $system_type && $anomaly_score <= 0;
	}

	/**
	 * An ordinary wp-admin request of a signed-in user while "Log WordPress admin requests"
	 * is off; blocks and scored ones stay. Signed out, `admin-ajax.php` is the front end's.
	 */
	private static function skip_by_admin_request( string $system_type, int $anomaly_score, \WP_User $user ): bool {
		return self::is_ordinary( $system_type, $anomaly_score )
			&& $user->ID > 0
			&& is_admin()
			&& ! LiveTrafficSettingsService::log_admin_requests();
	}

	/**
	 * A request this server made to itself, proven by one of the two signatures —
	 * the only unforgeable signals available here. A signature must stay the whole
	 * test on both halves: `DOING_CRON` is set for **anyone** who requests
	 * wp-cron.php, so an untagged hit stays logged and an external flood of that
	 * file remains visible in the stats.
	 *
	 * The scanner half is deliberately **not** paired with `wp_doing_cron()` — that
	 * would tie the exclusion to the scan transport, since a site with no working
	 * loopback runs its steps *inside* the wp-cron.php request.
	 *
	 * **No switch gates this**, unlike the System cron exclusion below: a
	 * signature proves this is the plugin's own housekeeping, never the visitor
	 * traffic the table exists to show, and a scan fires one per step.
	 */
	private static function skip_by_self_request(): bool {
		return LoopbackDetector::is_loopback_request() || LoopbackDetector::is_cron_self_request();
	}

	/** A wp-cron.php hit from this machine while "System cron" is on, at any install path. */
	private static function skip_by_local_cron( Request $request ): bool {
		return '/wp-cron.php' === substr( $request->get_path(), -12 )
			&& LiveTrafficSettingsService::ignore_local_cron()
			&& self::from_this_server( $request );
	}

	/**
	 * An ordinary request of a signed-in administrator, editor or author while "Publishing
	 * users" is on; blocks and scored ones stay. A super administrator browsing a blog may
	 * hold no role there and counts as an administrator.
	 */
	private static function skip_by_publisher( string $system_type, int $anomaly_score, \WP_User $user ): bool {
		if ( $user->ID <= 0 || ! self::is_ordinary( $system_type, $anomaly_score ) || ! LiveTrafficSettingsService::ignore_publishers() ) {
			return false;
		}

		return array() !== array_intersect( (array) $user->roles, self::PUBLISHER_ROLES ) || is_super_admin( $user->ID );
	}

	/**
	 * Whether the request was opened from this machine — what the System cron switch and
	 * the ignore rules' `http.request.loopback` read. The switch is for the
	 * `DISABLE_WP_CRON` + system crontab setup, where a `curl`/`wget` fires wp-cron.php
	 * and no PHP client exists to sign it. The trust signal is the raw `REMOTE_ADDR`, never the resolved client
	 * IP: the TCP peer is the one value a remote client cannot choose, so an
	 * external flood of wp-cron.php stays logged — that flood is the attack signal.
	 *
	 * The three guards below stop a same-host *proxy* from reading as a same-host
	 * cron: on an nginx→Apache-on-127.0.0.1 stack every visitor arrives with a local
	 * peer, and trusting that blindly would hide the very flood we must see. Where
	 * no header is set *and* nothing is configured, client IPs are unresolvable
	 * site-wide anyway — nothing here can recover that.
	 *
	 * Looks like a bug but isn't: a crontab hitting the **public** URL on a
	 * CDN-fronted site arrives with the edge as peer and a forwarding header, so no
	 * switch can hide it — it is shaped exactly like an external flood. The escape
	 * hatch is an ignore rule on the address.
	 *
	 * Log-only, and it must stay that way: a topology heuristic may never grant a
	 * WAF exemption.
	 */
	private static function from_this_server( Request $request ): bool {
		if ( self::has_forwarding_header() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$raw  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$peer = IpUtil::normalize( $raw );

		if ( '' === $peer || ! self::is_server_local( $peer ) || $request->get_ip() !== $peer ) {
			return false;
		}

		return ! IpUtil::in_ranges( $peer, IpResolver::unified_trusted_proxies() );
	}

	/**
	 * The first ignore rule matching an ordinary request counts it, and nothing is logged.
	 * Blocks and scored requests stay, so a rule is never a way to hide an attack.
	 */
	private static function skip_by_ignore_rules( Request $request, string $system_type, int $anomaly_score, \WP_User $user ): bool {
		if ( ! self::is_ordinary( $system_type, $anomaly_score ) ) {
			return false;
		}

		$rules = IgnoreRules::enabled();
		if ( empty( $rules ) ) {
			return false;
		}

		$rule_id = IgnoreRules::first_match( $rules, IgnoreRules::context( $request, $user, self::from_this_server( $request ) ) );
		if ( null === $rule_id ) {
			return false;
		}

		IgnoreRules::count_hit( $rule_id );
		return true;
	}

	/**
	 * Whether the request carries any of the client-IP headers a proxy would set.
	 * Derived from `IpResolver::METHODS` (minus `REMOTE_ADDR`, which is the peer
	 * itself) so a newly supported source extends this guard for free.
	 */
	private static function has_forwarding_header(): bool {
		foreach ( array_keys( IpResolver::METHODS ) as $server_key ) {
			if ( 'REMOTE_ADDR' !== $server_key && ! empty( $_SERVER[ $server_key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether an address belongs to this machine: loopback, or the webserver's own. */
	private static function is_server_local( string $peer ): bool {
		if ( in_array( $peer, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$raw = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';

		return '' !== $raw && IpUtil::normalize( $raw ) === $peer;
	}

	/**
	 * Returns the TLS/SSL protocol version string when the server makes it
	 * available via $_SERVER (e.g. Apache with SSLOptions +StdEnvVars sets
	 * SSL_PROTOCOL = "TLSv1.3").  Returns empty string for plain HTTP or when
	 * the SAPI does not expose this variable — matching Go's empty-string default.
	 */
	private static function ssl_protocol(): string {
		if ( isset( $_SERVER['SSL_PROTOCOL'] ) && is_string( $_SERVER['SSL_PROTOCOL'] ) && '' !== $_SERVER['SSL_PROTOCOL'] ) {
			return (string) substr( sanitize_text_field( wp_unslash( $_SERVER['SSL_PROTOCOL'] ) ), 0, 16 );
		}
		// Some reverse-proxy setups forward the negotiated protocol in a header.
		if ( isset( $_SERVER['HTTP_X_SSL_PROTOCOL'] ) && is_string( $_SERVER['HTTP_X_SSL_PROTOCOL'] ) && '' !== $_SERVER['HTTP_X_SSL_PROTOCOL'] ) {
			return (string) substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SSL_PROTOCOL'] ) ), 0, 16 );
		}
		return '';
	}

	/**
	 * The last effective response Content-Type, including optional parameters.
	 *
	 * @param string[] $headers Response headers from headers_list().
	 */
	private static function response_mime_type( array $headers ): string {
		$mime_type = '';

		foreach ( $headers as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$mime_type = trim( (string) substr( $header, strlen( 'content-type:' ) ) );
			}
		}

		return (string) substr( $mime_type, 0, 64 );
	}

	/**
	 * The response status, defaulting to 200 when the SAPI does not expose it.
	 */
	private static function response_status(): int {
		$status = function_exists( 'http_response_code' ) ? http_response_code() : false;

		return is_int( $status ) ? $status : 200;
	}

	/**
	 * PHP response body bytes plus the existing HTTP/1.x header estimate.
	 *
	 * @param string[] $headers Response headers from headers_list().
	 * @param int      $status  Response status, as resolved for this log row.
	 */
	private static function bytes_out( array $headers, int $status ): int {
		$body_bytes = null !== self::$response_size_counter
			? self::$response_size_counter->body_bytes()
			: 0;

		return $body_bytes + self::response_headers_size( $headers, $status );
	}

	/**
	 * Return response headers exposed by the active SAPI.
	 *
	 * @return string[]
	 */
	private static function response_headers(): array {
		if ( ! function_exists( 'headers_list' ) ) {
			return array();
		}

		$headers = headers_list();

		return $headers;
	}

	/**
	 * Estimate the HTTP/1.x response-header block size.
	 *
	 * @param string[] $headers Response headers from headers_list().
	 * @param int      $status  Response status, as resolved for this log row.
	 */
	private static function response_headers_size( array $headers, int $status ): int {
		if ( empty( $headers ) ) {
			return 0;
		}

		$total = 0;
		foreach ( $headers as $line ) {
			// headers_list() returns "Name: value" without the trailing CRLF.
			$total += strlen( $line ) + self::CRLF_BYTES;
		}

		// Plus the status line and the blank line that terminates the header
		// block. HTTP/2+ carries no textual status line, so this is a
		// best-effort estimate for HTTP/1.x.
		return $total + self::status_line_size( $status ) + self::CRLF_BYTES;
	}

	/**
	 * Estimated wire size of the HTTP/1.x status line, including its CRLF.
	 * Built from the status already resolved for the row — the same value the
	 * `response_status` column gets — so non-200 responses (403/429 from a blocked
	 * or challenged request, the rows this recorder cares about most) are not
	 * undercounted as a fixed "200 OK".
	 */
	private static function status_line_size( int $status ): int {
		$reason = self::REASON_PHRASES[ $status ] ?? 'Unknown';

		// "HTTP/1.1 " + 3-digit code + " " + reason + CRLF.
		return strlen( 'HTTP/1.1 ' ) + 3 + 1 + strlen( $reason ) + self::CRLF_BYTES;
	}
}
