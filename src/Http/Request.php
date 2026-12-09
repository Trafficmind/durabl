<?php
// phpcs:disable WordPress.Security.NonceVerification -- parses raw request data, nonce verification is not applicable here.
namespace Durabl\Plugin\Http;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\Ip\AsnResolver;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;

defined( 'ABSPATH' ) || exit;

class Request {

	/** @var self|null */
	private static $instance;

	/** @var string */
	private $uri;
	/** @var string */
	private $raw_query;
	/** @var string */
	private $decoded_query;
	/** @var string */
	private $body;
	/** @var string */
	private $raw_body;
	/**
	 * Whether the body is longer than the inspection limit ({@see InspectionLimits}); only
	 * the limit's worth was read into {@see self::$raw_body}.
	 *
	 * @var bool
	 */
	private $body_overflow = false;
	/**
	 * Bytes past the default body limit (up to the widest tier), kept apart from
	 * {@see self::$raw_body} until {@see self::widen_body_limit()} admits them; null until
	 * that first needs them, so a request no trusted tier applies to never reads them.
	 *
	 * @var string|null
	 */
	private $input_tail = '';
	/**
	 * The body limit {@see self::$raw_body} is cut at: the default tier until widened.
	 *
	 * @var int
	 */
	private $body_limit = 0;
	/**
	 * What {@see self::args()} is built from: the parsed superglobals and the headers as the
	 * server gave them, before {@see self::normalize_headers()} folded case variants together.
	 *
	 * @var array{files: array<mixed>, cookies: array<mixed>, headers: array<string|int, mixed>}
	 */
	private $args_input;
	/** @var RequestArgs|null */
	private $args;
	/** @var mixed[] */
	private $query_args;
	/** @var mixed[] */
	private $body_args;
	/** @var bool */
	private $has_form_input;
	/** @var list<string> */
	private $query_params;
	/** @var list<string> */
	private $query_param_names;
	/** @var list<array{name: string, value: string}> */
	private $query_arg_pairs;
	/** @var list<string> */
	private $body_params;
	/** @var list<string> */
	private $body_param_names;
	/** @var list<array{name: string, value: string}> */
	private $body_arg_pairs;
	/** @var list<array{name: string, value: string}>|null Built only when a legacy getter needs JSON leaves. */
	private $json_arg_pairs;
	/** @var list<string> */
	private $cookie_params;
	/** @var list<string> */
	private $cookie_param_names;
	/** @var list<array{name: string, value: string}> */
	private $cookie_arg_pairs;
	/** @var list<string> */
	private $file_names;
	/** @var array<string, string> */
	private $headers;
	/** @var string */
	private $user_agent;
	/** @var string */
	private $method;
	/** @var string */
	private $http_version;
	/** @var string */
	private $request_line;
	/** @var string */
	private $ip;

	/** {@see self::is_ip_shared()}'s answer; null until first asked.
	 *
	 * @var bool|null */
	private $ip_shared;

	/** {@see self::is_ip_vouched()}'s answer; null until first asked.
	 *
	 * @var bool|null */
	private $ip_vouched;

	/**
	 * The connection address and the forwarding headers, kept for the two checks
	 * computed on demand ({@see self::is_ip_shared()}, {@see self::is_ip_vouched()}).
	 *
	 * @var array<string, mixed>
	 */
	private $ip_provenance;
	/** @var string */
	private $country;

	/** Memoised {@see resolve_asn()} result; null until first read.
	 *
	 * @var array{asn:int, organization:string}|null */
	private $asn_lookup;

	/** @var string|null */
	private $verdict_system_type;
	/** @var mixed[] */
	private $verdict_details = array();
	/** @var int */
	private $verdict_anomaly_score = 0;
	/** @var mixed[] */
	private $owasp_match = array();
	/** @var mixed[] */
	private $allow_match = array();
	/** @var string|null */
	private $canonical_path;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		// The one place that takes the request whole, and raw on purpose: the firewalls
		// match what the client sent, and sanitized input would hide the attack from them.
		$server   = $_SERVER;
		$get      = $_GET;
		$post     = $_POST;
		$headers  = $this->collect_headers( $server );
		$raw_body = $this->read_raw_input();
		$files    = $_FILES;
		$cookies  = $_COOKIE;

		$this->args_input         = array(
			'files'   => $files,
			'cookies' => $cookies,
			'headers' => $headers,
		);
		$this->headers            = $this->normalize_headers( $headers );
		$this->uri                = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '';
		$this->raw_query          = isset( $server['QUERY_STRING'] ) ? (string) $server['QUERY_STRING'] : '';
		$this->query_args         = $get;
		$this->body_args          = $post;
		$this->has_form_input     = array() !== $post || array() !== $files;
		$this->query_params       = $this->flatten_values( $get );
		$this->query_param_names  = $this->flatten_names( $get );
		$this->query_arg_pairs    = $this->flatten_pairs( $get );
		$this->body_params        = $this->flatten_values( $post );
		$this->body_param_names   = $this->flatten_names( $post );
		$this->body_arg_pairs     = $this->flatten_pairs( $post );
		$this->cookie_params      = $this->flatten_values( $cookies );
		$this->cookie_param_names = $this->flatten_names( $cookies );
		$this->cookie_arg_pairs   = $this->flatten_pairs( $cookies );
		$this->raw_body           = $raw_body;
		$this->decoded_query      = $this->build_decoded_query( $this->raw_query, $get );
		$this->body               = $this->build_body( $post, $raw_body );
		$this->file_names         = $this->collect_file_names( $files );
		$this->user_agent         = $this->resolve_user_agent( $server );
		$this->method             = isset( $server['REQUEST_METHOD'] ) ? (string) $server['REQUEST_METHOD'] : '';
		$this->http_version       = isset( $server['SERVER_PROTOCOL'] ) ? (string) $server['SERVER_PROTOCOL'] : '';
		$this->request_line       = $this->build_request_line( $server );
		$this->ip                 = $this->resolve_ip( $server );
		$this->ip_provenance      = array_intersect_key( $server, array_flip( array_merge( array( 'REMOTE_ADDR' ), IpResolver::FORWARDING_HEADERS ) ) );
		$this->country            = $this->resolve_country();
	}

	public function resolve_country(): string {
		return GeoIpResolver::country_for( $this->ip );
	}

	/**
	 * Resolves the ASN and owning organization for the request IP. Same lookup cost
	 * as {@see self::resolve_country()} (one bundled-DB-IP lookup, gated by the same
	 * GeoIP consent), but unlike country — which firewalls read to make blocking
	 * decisions — nothing reads this except {@see RequestLog\RequestRecorder}, and
	 * only for a request it actually logs. So this one stays lazy: {@see get_asn()}/
	 * {@see get_asn_organization()} resolve and memoize it on first read instead of
	 * the constructor paying for it on every request, including ones a skip rule or
	 * the traffic-logging mode throws away before ever reading it.
	 *
	 * @return array{asn:int, organization:string}
	 */
	public function resolve_asn(): array {
		return AsnResolver::asn_for( $this->ip );
	}

	/**
	 * Memoised ASN lookup for the request IP.
	 *
	 * @return array{asn:int, organization:string}
	 */
	private function asn_lookup(): array {
		if ( null === $this->asn_lookup ) {
			$this->asn_lookup = $this->resolve_asn();
		}
		return $this->asn_lookup;
	}

	public function get_uri(): string {
		return $this->uri;
	}

	public function get_path(): string {
		$pos = strpos( $this->uri, '?' );
		return false !== $pos ? (string) substr( $this->uri, 0, $pos ) : $this->uri;
	}

	public function get_uri_path(): string {
		return $this->get_path();
	}

	public function get_uri_query_string(): string {
		return $this->raw_query;
	}

	/**
	 * Top-level `$_GET` value by name, unflattened, exactly as PHP parsed it (a
	 * string, or an array for `name[]=` syntax); null when absent.
	 *
	 * @return mixed
	 */
	public function get_query_arg( string $name ) {
		return $this->query_args[ $name ] ?? null;
	}

	/**
	 * Raw names of the query arguments the client sent in the request line
	 * (`REQUEST_URI`), in request order: undecoded, everything before a segment's
	 * first `=`, with segments split on `&` and on every `arg_separator.input`
	 * character, as PHP splits `QUERY_STRING`. Empty segments are skipped — PHP
	 * files nothing for them.
	 *
	 * Not `$_GET`: that also holds the arguments a server rewrite adds (nginx's
	 * legacy `/index.php?q=$uri&$args`), which the client did not send.
	 *
	 * @return string[]
	 */
	public function get_uri_query_arg_names(): array {
		$pos = strpos( $this->uri, '?' );
		if ( false === $pos ) {
			return array();
		}

		$separators = (string) ini_get( 'arg_separator.input' );
		$query      = strtr( (string) substr( $this->uri, $pos + 1 ), $separators, str_repeat( '&', strlen( $separators ) ) );
		$names      = array();

		foreach ( explode( '&', $query ) as $segment ) {
			if ( '' !== $segment ) {
				$names[] = explode( '=', $segment, 2 )[0];
			}
		}

		return $names;
	}

	/**
	 * Whether PHP parsed a form or multipart body into `$_POST`/`$_FILES` — the
	 * input other plugins' `init`/`wp_loaded` handlers read. A JSON body is not.
	 */
	public function has_form_input(): bool {
		return $this->has_form_input;
	}

	/**
	 * Top-level form-body (`$_POST`) value by name, unflattened; null when absent.
	 * JSON bodies are not a source — PHP does not parse them into `$_POST`.
	 *
	 * @return mixed
	 */
	public function get_body_arg( string $name ) {
		return $this->body_args[ $name ] ?? null;
	}

	public function get_cookie(): string {
		return $this->get_header( 'Cookie' );
	}

	public function get_referer(): string {
		return $this->get_header( 'Referer' );
	}

	public function get_x_forwarded_for(): string {
		return $this->get_header( 'X-Forwarded-For' );
	}

	public function get_x_requested_with(): string {
		return $this->get_header( 'X-Requested-With' );
	}

	public function get_mime_type(): string {
		$ct  = $this->get_header( 'Content-Type' );
		$pos = strpos( $ct, ';' );
		return false !== $pos ? trim( (string) substr( $ct, 0, $pos ) ) : $ct;
	}

	public function get_http_version(): string {
		return $this->http_version;
	}

	public function get_raw_query(): string {
		return $this->raw_query;
	}

	public function get_decoded_query(): string {
		return $this->decoded_query;
	}

	public function get_body(): string {
		return $this->body;
	}

	public function get_raw_body(): string {
		return $this->raw_body;
	}

	/** Whether the body is longer than the inspection limit, so {@see self::get_raw_body()} holds only its start. */
	public function is_body_overflow(): bool {
		return $this->body_overflow;
	}

	/** The body limit in force: the default tier, or the one {@see self::widen_body_limit()} set. */
	public function body_limit(): int {
		return $this->body_limit;
	}

	/**
	 * Admit more of the body past the default limit, up to `$limit` bytes in all. Called by
	 * the OWASP engine for the trusted tier, which is when the rest of the body is read (one
	 * byte past `$limit`). A body that cannot be read again stays an overflow, and is refused.
	 * Everything derived from the raw body is rebuilt.
	 */
	public function widen_body_limit( int $limit ): void {
		if ( ! $this->body_overflow || $limit <= $this->body_limit ) {
			return;
		}

		if ( null === $this->input_tail ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$read = file_get_contents( 'php://input', false, null, 0, max( 0, $limit ) + 1 );
			if ( ! is_string( $read ) || strlen( $read ) <= $this->body_limit ) {
				return;
			}
			$this->input_tail = (string) substr( $read, $this->body_limit );
		}

		$extra                = $limit - $this->body_limit;
		$this->raw_body      .= (string) substr( $this->input_tail, 0, $extra );
		$this->body_overflow  = strlen( $this->input_tail ) > $extra;
		$this->input_tail     = (string) substr( $this->input_tail, $extra );
		$this->body_limit     = $limit;
		$this->body           = $this->build_body( $this->body_args, $this->raw_body );
		$this->json_arg_pairs = null;
		$this->args           = null;
	}

	/**
	 * The request as the WAF's rules see it ({@see RequestArgs}), built on first use.
	 */
	public function args(): RequestArgs {
		if ( null === $this->args ) {
			$this->args = new RequestArgs(
				array(
					'get'              => $this->query_args,
					'post'             => $this->body_args,
					'files'            => $this->args_input['files'],
					'cookies'          => $this->args_input['cookies'],
					'raw_query'        => $this->raw_query,
					'path'             => $this->get_path(),
					'headers'          => $this->args_input['headers'],
					'raw_body'         => $this->raw_body,
					'truncated'        => $this->body_overflow,
					'content_type'     => $this->get_header( 'Content-Type' ),
					'content_encoding' => $this->get_header( 'Content-Encoding' ),
					'max_args'         => InspectionLimits::get()['args'],
				)
			);
		}

		return $this->args;
	}

	/**
	 * Whether {@see self::get_raw_body()} holds the whole body: not cut at the body limit
	 * ({@see self::is_body_overflow()}), and exactly as long as a `Content-Length` the client
	 * declared. A body cut at the limit reads as its prefix here while code reading
	 * `php://input` sees the rest.
	 */
	public function has_whole_body(): bool {
		if ( $this->body_overflow ) {
			return false;
		}

		$declared = $this->get_header( 'Content-Length' );

		return '' === $declared || trim( $declared ) === (string) strlen( $this->raw_body );
	}

	/**
	 * Every query string value, nested arrays flattened.
	 *
	 * @return list<string>
	 */
	public function get_query_params(): array {
		return $this->query_params;
	}

	/**
	 * Every query string parameter name, nested ones in bracket notation.
	 *
	 * @return list<string>
	 */
	public function get_query_param_names(): array {
		return $this->query_param_names;
	}

	/**
	 * Every query string value with its parameter name.
	 *
	 * @return list<array{name: string, value: string}>
	 */
	public function get_query_arg_pairs(): array {
		return $this->query_arg_pairs;
	}

	/**
	 * Every form body value, nested arrays flattened.
	 *
	 * @return list<string>
	 */
	public function get_body_params(): array {
		return $this->body_params;
	}

	/**
	 * Every form body parameter name, nested ones in bracket notation.
	 *
	 * @return list<string>
	 */
	public function get_body_param_names(): array {
		return $this->body_param_names;
	}

	/**
	 * Every form body and JSON body value with its parameter name.
	 *
	 * @return list<array{name: string, value: string}>
	 */
	public function get_body_arg_pairs(): array {
		if ( null === $this->json_arg_pairs ) {
			$this->json_arg_pairs = $this->flatten_json_pairs( $this->decode_json_body( $this->raw_body ), 'json' );
		}
		return array_merge( $this->body_arg_pairs, $this->json_arg_pairs );
	}

	/**
	 * Every query string and body value with its parameter name.
	 *
	 * @return list<array{name: string, value: string}>
	 */
	public function get_arg_pairs(): array {
		return array_merge( $this->query_arg_pairs, $this->get_body_arg_pairs() );
	}

	/**
	 * Every cookie value, nested arrays flattened.
	 *
	 * @return list<string>
	 */
	public function get_cookie_params(): array {
		return $this->cookie_params;
	}

	/**
	 * Every cookie name, nested ones in bracket notation.
	 *
	 * @return list<string>
	 */
	public function get_cookie_param_names(): array {
		return $this->cookie_param_names;
	}

	/**
	 * Every cookie value with its name.
	 *
	 * @return list<array{name: string, value: string}>
	 */
	public function get_cookie_arg_pairs(): array {
		return $this->cookie_arg_pairs;
	}

	/**
	 * The request headers, keyed by their normalised name.
	 *
	 * @return array<string, string>
	 */
	public function get_headers(): array {
		return $this->headers;
	}

	public function get_header( string $name ): string {
		foreach ( $this->headers as $header_name => $value ) {
			if ( 0 === strcasecmp( $header_name, $name ) ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * The client-side name of every uploaded file.
	 *
	 * @return list<string>
	 */
	public function get_file_names(): array {
		return $this->file_names;
	}

	public function get_host(): string {
		return $this->get_header( 'Host' );
	}

	public function get_user_agent(): string {
		return $this->user_agent;
	}

	public function get_method(): string {
		return $this->method;
	}

	public function get_request_line(): string {
		return $this->request_line;
	}

	public function get_ip(): string {
		return $this->ip;
	}

	/**
	 * Whether {@see self::get_ip()} is a peer that forwarded the request for others
	 * ({@see IpResolver::is_shared_peer()}): an undeclared CDN every visitor behind reads
	 * as, established by the peer lying in an unselected preset's published ranges rather
	 * than by a header a client could have sent itself, unless the operator dismissed the
	 * notice that named that preset ({@see UndeclaredProxySignal::dismissed_presets()}, one
	 * answer per preset). A private peer is never shared — not even one resolution fell
	 * back to because its X-Real-IP and X-Forwarded-For disagreed, where only clients that
	 * forged a header land (see {@see IpResolver::is_shared_peer()}).
	 *
	 * Computed on first ask: only the sign-in and password-reset paths ask, and the
	 * dismissal is an option no other request reads.
	 */
	public function is_ip_shared(): bool {
		if ( null === $this->ip_shared ) {
			$this->ip_shared = IpResolver::is_shared_peer( $this->ip_provenance, $this->ip, UndeclaredProxySignal::dismissed_presets() );
		}

		return $this->ip_shared;
	}

	/**
	 * Whether {@see self::get_ip()} may be a proxy hop rather than the client
	 * ({@see IpResolver::is_forwarding_peer()}): the connection address, while the request
	 * carries a forwarding header. Asked only by the crawler IP check, which then draws no
	 * conclusion from the address.
	 */
	public function is_ip_forwarding_peer(): bool {
		return IpResolver::is_forwarding_peer( $this->ip_provenance, $this->ip );
	}

	/**
	 * Every address this request may come from: {@see self::get_ip()} and each one the
	 * connection or a forwarding header names ({@see IpResolver::named_addresses()}), in
	 * canonical form. For a check that refuses what would reach the client, never for one
	 * that relaxes a check: the client writes those headers itself.
	 *
	 * @return string[]
	 */
	public function get_possible_ips(): array {
		$addresses = array();
		foreach ( array_merge( array( IpUtil::normalize( $this->ip ) ), IpResolver::named_addresses( $this->ip_provenance ) ) as $address ) {
			if ( '' !== $address ) {
				$addresses[ $address ] = true;
			}
		}

		return array_map( 'strval', array_keys( $addresses ) );
	}

	/**
	 * Where {@see self::get_ip()} came from ({@see IpResolver::source_of()}): `REMOTE_ADDR`,
	 * a forwarding header's `$_SERVER` key, or `''`. Asked only by the IP detection settings
	 * read, so the request path pays nothing for it.
	 */
	public function get_ip_source(): string {
		return IpResolver::source_of( $this->ip_provenance, $this->ip );
	}

	/**
	 * This request's address and its source as the IP settings **now stored** resolve them —
	 * what the next request will get once a save changed those settings mid-request. Read off
	 * the same headers the constructor resolved; {@see self::get_ip()} is left as it was, since
	 * every layer that ran before the save has acted on it. Asked only by the IP detection
	 * settings write.
	 *
	 * @return array{ip:string,source:string}
	 */
	public function resolve_ip_now(): array {
		$ip = IpResolver::resolve_ip( $this->ip_provenance );

		return array(
			'ip'     => $ip,
			'source' => IpResolver::source_of( $this->ip_provenance, $ip ),
		);
	}

	/**
	 * Whether {@see self::get_ip()} identifies one client and was not chosen by it
	 * ({@see IpResolver::is_vouched()}). Asked only where an address *relaxes* a check;
	 * computed on first use, so the request path pays nothing for it.
	 */
	public function is_ip_vouched(): bool {
		if ( null === $this->ip_vouched ) {
			$this->ip_vouched = IpResolver::is_vouched( $this->ip_provenance, $this->ip );
		}

		return $this->ip_vouched;
	}

	public function get_country(): string {
		return $this->country;
	}

	public function get_asn(): int {
		return $this->asn_lookup()['asn'];
	}

	public function get_asn_organization(): string {
		return $this->asn_lookup()['organization'];
	}

	/**
	 * Record the verdict a firewall is about to enforce on this request. The
	 * request recorder reads it at shutdown to stamp the log row, so layers
	 * report their action here instead of calling into the recorder directly.
	 *
	 * Safe to call multiple times — the latest call wins for the system type and
	 * details, which matches the firewall execution order: a blocking layer
	 * exits immediately after, so its verdict is the final one.
	 *
	 * The anomaly score is the exception: it is only ever raised, never cleared
	 * by a later default-0 call. OWASP in *log* mode records a score without
	 * blocking and lets execution continue; if a later layer then blocks, its
	 * verdict (system type + details) takes over but the OWASP score is kept —
	 * the two are orthogonal (one is the action taken, the other an OWASP metric).
	 *
	 * @param array<string,mixed> $details       Optional JSON details (e.g. matched expression, rule_id).
	 * @param int                 $anomaly_score OWASP anomaly score (0 for non-OWASP events).
	 */
	public function set_verdict( string $system_type, array $details = array(), int $anomaly_score = 0 ): void {
		$this->verdict_system_type = $system_type;

		if ( ! empty( $details ) ) {
			$this->verdict_details = $details;
		}

		if ( $anomaly_score > 0 ) {
			$this->verdict_anomaly_score = $anomaly_score;
		}
	}

	/**
	 * The recorded verdict, or null when no firewall acted (a plain proxied
	 * request). Callers apply their own default.
	 */
	public function get_verdict_system_type(): ?string {
		return $this->verdict_system_type;
	}

	/**
	 * Details attached to the recorded verdict (matched rule, expression, …).
	 *
	 * @return array<string,mixed>
	 */
	public function get_verdict_details(): array {
		return $this->verdict_details;
	}

	public function get_verdict_anomaly_score(): int {
		return $this->verdict_anomaly_score;
	}

	/**
	 * Store OWASP match metadata independently from the final firewall verdict.
	 *
	 * Later layers can replace verdict details, but OWASP reporting still needs
	 * the original matched rules for request_logs.details.owasp.
	 *
	 * @param array<string,mixed> $data OWASP details: mode, rules, owasp_group_id.
	 */
	public function set_owasp_match( array $data ): void {
		if ( empty( $data ) || ! empty( $this->owasp_match ) ) {
			return;
		}

		$this->owasp_match = $data;
	}

	/**
	 * Return stored OWASP match metadata.
	 *
	 * @return array<string,mixed>
	 */
	public function get_owasp_match(): array {
		return $this->owasp_match;
	}

	/**
	 * Store the rule that allowed this request, beside the verdict rather than as one.
	 *
	 * An allow is not a verdict: the request stays ordinary traffic (`proxy`), so
	 * the totals, the Events filters and the logging mode treat it as before, and
	 * a later layer may still block it. Write-once like {@see set_owasp_match()}:
	 * the first allow that applied is the one recorded.
	 *
	 * @param array<string,mixed> $data `layer` (`access_rule`|`custom_rule`), `rule_id`, and for an access rule `config_type`, `value`, `source`.
	 */
	public function set_allow_match( array $data ): void {
		if ( empty( $data ) || ! empty( $this->allow_match ) ) {
			return;
		}

		$this->allow_match = $data;
	}

	/**
	 * Return the stored allow match.
	 *
	 * @return array<string,mixed>
	 */
	public function get_allow_match(): array {
		return $this->allow_match;
	}

	/**
	 * Declare the URL this request would have used if the plugin were not
	 * rewriting asset URLs — the path the log row should carry.
	 *
	 * Set by {@see \Durabl\Plugin\RequestLog\StaticAssetProxy}, whose
	 * `/tm-assets/` prefix is an implementation detail the plugin injected into
	 * the page, not something a visitor chose. Logging the prefixed form would
	 * split one asset across two paths depending on whether the feature happened
	 * to be on, and would not line up with the rows the Trafficmind edge reports
	 * for the same file.
	 *
	 * Reported to the recorder the same way a firewall reports its verdict —
	 * through this object, never by calling into the recorder — and read back at
	 * shutdown via {@see self::get_logged_path()} / {@see self::get_logged_uri()}.
	 */
	public function set_canonical_path( string $path ): void {
		$this->canonical_path = $path;
	}

	/**
	 * The path for the log row: canonical when something declared one, otherwise
	 * exactly what was requested.
	 *
	 * Deliberately **not** folded into {@see self::get_path()}. The WAF layers run
	 * at `plugins_loaded` 0/1 and must keep matching on the literal request — an
	 * OWASP rule or a custom rule written against the real URL has to see the real
	 * URL. Only the recorder, which commits at shutdown, wants the canonical form.
	 */
	public function get_logged_path(): string {
		return $this->canonical_path ?? $this->get_path();
	}

	/**
	 * {@see self::get_logged_path()} with the query string reattached.
	 *
	 * Rebuilt from `QUERY_STRING` rather than sliced off the raw URI, so a
	 * canonical path never inherits the prefix through the query half.
	 */
	public function get_logged_uri(): string {
		if ( null === $this->canonical_path ) {
			return $this->uri;
		}

		return '' === $this->raw_query
			? $this->canonical_path
			: $this->canonical_path . '?' . $this->raw_query;
	}

	/**
	 * The HTTP request line: method, URI and protocol.
	 *
	 * @param array<string, mixed> $server
	 */
	private function build_request_line( array $server ): string {
		$method   = isset( $server['REQUEST_METHOD'] ) ? (string) $server['REQUEST_METHOD'] : '';
		$uri      = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '';
		$protocol = isset( $server['SERVER_PROTOCOL'] ) ? (string) $server['SERVER_PROTOCOL'] : '';

		return trim( $method . ' ' . $uri . ' ' . $protocol );
	}

	/**
	 * The request headers from the SAPI, or rebuilt from the `HTTP_*` server variables, as the
	 * client sent them ({@see SapiHeaders}: a server's empty `Content-*` and a decoded chunked
	 * body's `Content-Length` are not the client's headers).
	 *
	 * @param array<string, mixed> $server
	 * @return array<string, string>
	 */
	private function collect_headers( array $server ): array {
		if ( function_exists( 'getallheaders' ) ) {
			$headers = self::sapi_headers();

			if ( is_array( $headers ) ) {
				return SapiHeaders::normalize( $headers );
			}
		}

		$headers = array();

		foreach ( $server as $key => $value ) {
			if ( ! Str::starts_with( $key, 'HTTP_' ) && ! in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5' ), true ) ) {
				continue;
			}

			// Only the prefix: a name such as X-HTTP-Method-Override carries HTTP_ inside it too.
			$name                       = Str::starts_with( $key, 'HTTP_' ) ? (string) substr( $key, 5 ) : $key;
			$normalized_key             = str_replace( ' ', '-', ucwords( strtolower( str_replace( '_', ' ', $name ) ) ) );
			$headers[ $normalized_key ] = is_scalar( $value ) ? (string) $value : $this->stringify_data( $value );
		}

		return SapiHeaders::normalize( $headers );
	}

	/**
	 * `getallheaders()`, typed as its documented contract: an array, or false on a
	 * failure. A server API (or a polyfill another plugin defines) can answer
	 * something other than an array, which collect_headers() checks; the static
	 * analysis takes the PHP 7.1 signature, `array` only, which made that check look
	 * redundant. The caller checks that the function exists.
	 *
	 * Protected rather than private on purpose: for a private method the analysis
	 * reports `false` in the declared return type as never returned.
	 *
	 * @return array<string, string>|false
	 */
	protected static function sapi_headers() {
		return getallheaders();
	}

	/**
	 * Header names in `Title-Case`, values as strings.
	 *
	 * @param array<mixed> $headers
	 * @return array<string, string>
	 */
	private function normalize_headers( array $headers ): array {
		$normalized = array();

		foreach ( $headers as $name => $value ) {
			$raw_name                       = is_string( $name ) ? $name : (string) $name;
			$normalized_name                = str_replace( ' ', '-', ucwords( strtolower( str_replace( '-', ' ', $raw_name ) ) ) );
			$normalized[ $normalized_name ] = is_scalar( $value ) ? (string) $value : $this->stringify_data( $value );
		}

		return $normalized;
	}

	/**
	 * The form body and the raw body as one string; the raw body is left out when it repeats the form.
	 *
	 * @param array<mixed> $post
	 */
	private function build_body( array $post, string $raw_body ): string {
		$post_body = $this->stringify_data( $post );

		if ( '' === $post_body ) {
			return $raw_body;
		}

		if ( '' === $raw_body || $raw_body === $post_body ) {
			return $post_body;
		}

		return $post_body . "\n" . $raw_body;
	}

	/**
	 * The URL-decoded query string, or the query arguments re-encoded when the server passed no query string.
	 *
	 * @param array<mixed> $get
	 */
	private function build_decoded_query( string $raw_query, array $get ): string {
		if ( '' !== $raw_query ) {
			return urldecode( $raw_query );
		}

		return $this->stringify_data( $get );
	}

	/**
	 * The User-Agent header, or the server variable when the header is missing.
	 *
	 * @param array<string, mixed> $server
	 */
	private function resolve_user_agent( array $server ): string {
		if ( isset( $this->headers['User-Agent'] ) ) {
			return $this->headers['User-Agent'];
		}

		return isset( $server['HTTP_USER_AGENT'] ) ? (string) $server['HTTP_USER_AGENT'] : '';
	}

	/**
	 * The client IP address resolved from the server variables.
	 *
	 * @param array<string, mixed> $server
	 */
	private function resolve_ip( array $server ): string {
		return IpResolver::resolve_ip( $server );
	}

	/**
	 * The body up to the default inspection limit. One byte past it is read, so a longer
	 * body is told from one of exactly the limit by the bytes that arrived, never by
	 * `Content-Length` (absent on a chunked request, and the client's to state). The rest is
	 * read only for the trusted tier ({@see self::widen_body_limit()}), so the common
	 * request — the recorder builds this object with every firewall off — holds no more.
	 */
	private function read_raw_input(): string {
		$limit            = max( 0, InspectionLimits::get()['body_bytes'] );
		$this->body_limit = $limit;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_body = file_get_contents( 'php://input', false, null, 0, $limit + 1 );
		$raw_body = false === $raw_body ? '' : $raw_body;

		if ( strlen( $raw_body ) > $limit ) {
			$this->body_overflow = true;
			$this->input_tail    = null;
			$raw_body            = (string) substr( $raw_body, 0, $limit );
		}

		return $raw_body;
	}

	/**
	 * The JSON body as an array; empty unless the content type names JSON and the body decodes to an array.
	 *
	 * @return array<mixed>
	 */
	private function decode_json_body( string $raw_body ): array {
		if ( '' === trim( $raw_body ) ) {
			return array();
		}

		$content_type = $this->get_header( 'Content-Type' );
		if ( false === stripos( $content_type, 'json' ) ) {
			return array();
		}

		$decoded = json_decode( $raw_body, true );

		return JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Every non-null leaf of a nested array as a string.
	 *
	 * @param array<mixed> $data
	 * @return list<string>
	 */
	private function flatten_values( array $data ): array {
		$values = array();
		$this->collect_values( $data, $values );

		return $values;
	}

	/**
	 * Every key of a nested array, nested keys in bracket notation.
	 *
	 * @param array<mixed> $data
	 * @return list<string>
	 */
	private function flatten_names( array $data ): array {
		$names = array();
		$this->collect_names( $data, '', $names );

		return $names;
	}

	/**
	 * Every non-null leaf of a nested array with its name in bracket notation.
	 *
	 * @param array<mixed> $data
	 * @return list<array{name: string, value: string}>
	 */
	private function flatten_pairs( array $data ): array {
		$pairs = array();
		$this->collect_pairs( $data, '', $pairs, false );

		return $pairs;
	}

	/**
	 * Every non-null leaf of a decoded JSON document with its name in dot notation under `$prefix`.
	 *
	 * @param array<mixed> $data
	 * @return list<array{name: string, value: string}>
	 */
	private function flatten_json_pairs( array $data, string $prefix ): array {
		$pairs = array();
		$this->collect_pairs( $data, $prefix, $pairs, true );

		return $pairs;
	}

	/**
	 * Append every non-null leaf of a nested array to `$values`.
	 *
	 * The collectors append to one accumulator passed by reference. Merging the result of
	 * every nested call into its parent copied each leaf once per level of nesting, so a
	 * body of many small nested arrays (`[[1],[1],…]`) cost time quadratic in its size —
	 * seconds for a few hundred kilobytes, on every request, since the recorder builds this
	 * object before any firewall runs.
	 *
	 * @param array<mixed> $data
	 * @param list<string> $values
	 */
	private function collect_values( array $data, array &$values ): void {
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				$this->collect_values( $value, $values );
				continue;
			}

			$leaf = $this->leaf( $value, true );
			if ( null !== $leaf ) {
				$values[] = $leaf;
			}
		}
	}

	/**
	 * Append every key of a nested array to `$names`, nested keys in bracket notation.
	 *
	 * @param array<mixed> $data
	 * @param list<string> $names
	 */
	private function collect_names( array $data, string $prefix, array &$names ): void {
		foreach ( $data as $key => $value ) {
			$name    = '' === $prefix ? (string) $key : $prefix . '[' . $key . ']';
			$names[] = $name;

			if ( is_array( $value ) ) {
				$this->collect_names( $value, $name, $names );
			}
		}
	}

	/**
	 * Append every non-null leaf of a nested array with its name to `$pairs`.
	 *
	 * @param array<mixed>                             $data
	 * @param list<array{name: string, value: string}> $pairs
	 * @param bool                                     $json  JSON names (`prefix.key`) instead of bracket names; objects cannot occur.
	 */
	private function collect_pairs( array $data, string $prefix, array &$pairs, bool $json ): void {
		foreach ( $data as $key => $value ) {
			if ( $json ) {
				$name = $prefix . '.' . $key;
			} else {
				$name = '' === $prefix ? (string) $key : $prefix . '[' . $key . ']';
			}

			if ( is_array( $value ) ) {
				$this->collect_pairs( $value, $name, $pairs, $json );
				continue;
			}

			$leaf = $this->leaf( $value, ! $json );
			if ( null !== $leaf ) {
				$pairs[] = array(
					'name'  => $name,
					'value' => $leaf,
				);
			}
		}
	}

	/**
	 * A leaf as a string: booleans as `1`/`0`, objects as JSON when `$objects` allows, null as no leaf.
	 *
	 * @param mixed $value
	 */
	private function leaf( $value, bool $objects ): ?string {
		if ( $objects && is_object( $value ) ) {
			$encoded = wp_json_encode( $value );
			$value   = false === $encoded ? '' : $encoded;
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( null === $value ) {
			return null;
		}

		return (string) $value;
	}

	/**
	 * The client-side name of every uploaded file, multi-file fields flattened.
	 *
	 * @param array<mixed> $files
	 * @return list<string>
	 */
	private function collect_file_names( array $files ): array {
		$file_names = array();

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || ! isset( $file['name'] ) ) {
				continue;
			}

			$this->collect_values( (array) $file['name'], $file_names );
		}

		return $file_names;
	}

	/**
	 * Any value as a string: scalars as they are, arrays as `name=value` pairs joined by `&`, objects as JSON.
	 *
	 * @param mixed $data
	 */
	private function stringify_data( $data ): string {
		if ( null === $data ) {
			return '';
		}

		if ( is_scalar( $data ) ) {
			return (string) $data;
		}

		if ( ! is_array( $data ) ) {
			$encoded_data = wp_json_encode( $data );

			return false === $encoded_data ? '' : $encoded_data;
		}

		$pairs = array();

		foreach ( $this->flatten_data( $data ) as $pair ) {
			if ( '' !== $pair ) {
				$pairs[] = $pair;
			}
		}

		return implode( '&', $pairs );
	}

	/**
	 * Every leaf of a nested array as a `name=value` string, names in bracket notation.
	 *
	 * @param array<mixed> $data
	 * @return list<string>
	 */
	private function flatten_data( array $data ): array {
		$pairs = array();
		$this->collect_data( $data, '', $pairs );

		return $pairs;
	}

	/**
	 * Append every leaf of a nested array to `$pairs` as a `name=value` string.
	 *
	 * @param array<mixed> $data
	 * @param list<string> $pairs
	 */
	private function collect_data( array $data, string $prefix, array &$pairs ): void {
		foreach ( $data as $key => $value ) {
			$segment = '' === $prefix ? (string) $key : $prefix . '[' . $key . ']';

			if ( is_array( $value ) ) {
				$this->collect_data( $value, $segment, $pairs );
				continue;
			}

			$pairs[] = $segment . '=' . (string) $this->leaf( $value, true );
		}
	}

	/**
	 * Synthetic wire-size of the HTTP request: request line + headers + body.
	 * Approximate (ignores TLS overhead and any compression), but gives a
	 * stable per-request "bytes in" signal — the literal Content-Length
	 * header doesn't include the request line or headers and is 0 for plain
	 * GETs, which is useless for analytics.
	 */
	public function get_request_size(): int {
		$size = strlen( $this->method ) + 1
			+ strlen( $this->uri ) + 1
			+ strlen( $this->http_version ) + 2;

		foreach ( $this->headers as $name => $value ) {
			$size += strlen( (string) $name ) + 2 + strlen( (string) $value ) + 2;
		}

		// CRLF separating headers and body, then the body itself.
		$size += 2 + strlen( $this->raw_body );

		return $size;
	}
}
