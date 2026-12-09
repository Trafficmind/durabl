<?php

namespace Durabl\Plugin\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Strips PII from log entries before they are encoded and written to disk.
 * Called by Logger::write() on every channel — PII must never reach the
 * log file, not merely the shipping pipeline.
 *
 * Five transforms, applied in order:
 *   1. Key whitelist  — $data keys not in ALLOWED_KEYS are silently dropped.
 *      ip, ip_address, remote_addr, and user_agent are absent from the list
 *      deliberately: they are excluded rather than transformed.
 *   2. URL query strip — values stored under URL_KEYS have their query string
 *      and fragment removed (scheme + host + path kept). api_url is
 *      intentionally excluded: internal API URLs carry version/locale params
 *      that are useful for diagnostics.
 *   3. Secret redaction — the message and every $data value, nested arrays
 *      included, go through {@see Redactor}: secret names, secret shapes,
 *      stack-trace arguments and quoted database values. IDENTIFIER_KEYS are
 *      left whole.
 *   4. IP mask in message — IP addresses embedded in the message string are
 *      masked: IPv4 keeps its first two octets (a.b.x.x), IPv6 collapses to
 *      [::x]. Safety net for IPs accidentally interpolated into message text;
 *      structured $data keys are already gone after step 1.
 *   5. Length bound — the message and each $data string value are truncated to
 *      a byte cap kept under the platform ingest limits, so a single
 *      oversized line can never get the whole shipped batch rejected server-side.
 *
 * The whitelist is top-level only: a value stored under an allowed key is kept
 * with its secrets redacted, but its string values are not IP-masked. Callers
 * must not nest PII inside an allowed key.
 *
 * Adding a new $data key: add it to ALLOWED_KEYS or it will be silently
 * dropped on every write.
 */
class LogSanitizer {

	/**
	 * Permitted $data keys. Every key used by any Logger call site must appear
	 * here. Keys absent from this list are silently dropped — the safer failure
	 * mode (data lost, not leaked).
	 */
	private const ALLOWED_KEYS = array(
		// error context
		'message',
		'exception',
		'error',
		'error_code',
		'error_msg',
		'first_error',
		'reason',
		// The upstream call a failure belongs to (`info`, `analyze`).
		'call',
		// domain / site
		'domain',
		'domain_id',
		// The panel's opaque id of this installation's CDN storage. The unlink and
		// the release of a storage kept for another zone log it because it is the
		// only handle to that storage — the panel owns the id, so shipping it adds
		// nothing the panel does not already hold.
		'storage_id',
		'domains',
		'dns_method',
		'scope_type',
		// versioning / scanner
		'version',
		'remote_version',
		'hash',
		'status',
		// One host's outcome from a per-host panel answer (`unproxied`, `wildcard`,
		// `out_of_zone`, …) — a fixed vocabulary, never a value from a request. The
		// host lifecycle's release is the only line that would be silent without it,
		// and silence there is a proxied record nothing can find.
		'state',
		'severity',
		'pattern',
		'check',
		'run_id',
		// analytics rollup: which tier a failed fold belongs to
		'kind',
		// upload gate: whether a refused file it could not delete was made unreadable
		'contained',
		'resolution',
		'id',
		'issue_id',
		'found',
		'failed',
		'disabled',
		'enabled',
		'total',
		'count',
		'index',   // position of an entry in a list, never the entry itself
		// How many local WAF rules were left enforcing when a subscription lapsed —
		// a count off the rule tables, never a rule's own content.
		'local_rules',
		// Which part of the WAF configuration a move or a sync of it was handling
		// (`custom_rules`, `owasp_settings`, …) — a fixed vocabulary, never a rule.
		'section',
		'at',
		'age_sec',
		'duration_sec',
		// scan watchdog: seconds since a running scan step last reported progress
		'idle_sec',
		'behind_seconds',
		'next_tick_in',
		'period',
		// analytics rollup: one pass/phase trace line
		'window',
		'rows',
		'passes',
		'written',
		'pending',
		'phase',
		'probe_sec',
		// Static proxy switch-on: the HTTP status of each URL shape, and the local
		// access file that refused the test asset, relative to the web root (`.htaccess`,
		// `wp-content/.htaccess`) — never its contents or an absolute path.
		'plain_status',
		'suffixed_status',
		'access_config',
		'size',
		'cache_version',
		// URLs — two distinct keys with different treatment
		'url',     // user-facing page URL: query string stripped (see URL_KEYS)
		'method',  // HTTP verb of the request an entry belongs to (GET/POST/…)
		'api_url', // internal / API URL: query kept, secrets redacted (Redactor::redact_uri())
		'query',   // non-PII API params array (e.g. ChecksumsFetcher kind/slug/version)
		'path',    // filesystem path
		'endpoint',
		// multisite lifecycle: which blog a per-blog step ran for, and what a deleted
		// blog's row sweep removed or could not reach. Without these the sweep's own
		// failure line names neither the blog nor the tables, which is the one thing
		// that would make leftover rows unfindable.
		'blog_id',
		'deleted',
		'tables',
		// multisite retention/rollup: what one trim removed and what a blog's own fold
		// horizon held back, and which blogs a sweep could not reach inside its budget.
		// Counts and blog ids only — the line is useless without them, since the whole
		// question is whether the shared table is converging on its budget.
		'trimmed',
		'remaining',
		'over',
		'remaining_blogs',
		'unfolded_from',
		// An administrator's action on another account (the two-factor reset): who acted
		// and on which account, both as WordPress user ids — the line is an audit record
		// and says nothing without them. Never a login or an email address.
		'user_id',
		'actor_id',
		// action / event
		'action',
		'event',
		// Which notification transport failed (`wordpress`, `service`) — a fixed vocabulary.
		'transport',
		// Which copy of a split email was lost (`owner`, `site`, `recipients`) — a fixed vocabulary.
		'copy',
		'source',
		'origin',
		'class',
		'type',
		'context',
		'content',
		'config_type',
		'resource',
		'http',
		// frontend client-log specific
		'page',
		'component_stack',
		'stack',
		'client_timestamp',
		// misc
		'value',
		'description',
		'directory',
		'verified',
		'file',
		'line',
	);

	/**
	 * $data keys whose string values have their query string and fragment
	 * stripped. api_url is intentionally absent (see class docblock).
	 */
	private const URL_KEYS = array( 'url' );

	/**
	 * $data keys holding the plugin's own identifiers — rule UUIDs, run ids, file
	 * checksums — which are hex by design and would otherwise read as a secret's
	 * shape. Never a credential.
	 */
	private const IDENTIFIER_KEYS = array( 'id', 'issue_id', 'run_id', 'storage_id', 'domain_id', 'hash' );

	/**
	 * IPv4 — captures the first two octets so the replacement emits a.b.x.x.
	 * Masking two octets removes the /24 subnet, leaving only the broad /16
	 * network class (private vs public range) — the standard used by
	 * GDPR-compliant analytics tools (Matomo et al.).
	 */
	private const IPV4_RE = '/\b(\d{1,3}\.\d{1,3})\.\d{1,3}\.\d{1,3}\b/';

	/**
	 * IPv6 full form — eight colon-separated hex groups (no compression).
	 * Word boundaries work here because every group starts/ends with a hex
	 * digit (\w), so \b fires at the address edges.
	 * Example: 2001:0db8:85a3:0000:0000:8a2e:0370:7334 → [::x]
	 */
	public const IPV6_FULL_RE = '/\b(?:[0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}\b/i';

	/**
	 * IPv6 compressed form — any address containing the "::" elision marker.
	 * The lookbehind/lookahead prevent matching a colon in a URL or version
	 * string that happens to be adjacent to the address.
	 * Examples: ::1  fe80::1  2001:db8::8a2e:370:7334 → [::x]
	 */
	public const IPV6_COMPRESSED_RE = '/(?<![:\w])[0-9a-fA-F]{0,4}(?::[0-9a-fA-F]{0,4})*::(?:[0-9a-fA-F]{0,4}:?)*[0-9a-fA-F]{0,4}(?![:\w])/i';

	/**
	 * Length bounds mirroring the platform ingest contract (platform
	 * dto.WPLogEntry: message ≤ 10000 runes, data ≤ 65536 bytes). Kept well under
	 * those so a line can never be rejected: an 8000-byte message is < 10000 runes
	 * regardless of encoding (every rune is ≥ 1 byte), and the per-value data cap
	 * keeps realistic payloads under the data limit. Must stay ≤ the server limits
	 * — see Logging/CLAUDE.md.
	 */
	private const MAX_MESSAGE_BYTES    = 8000;
	private const MAX_DATA_VALUE_BYTES = 8192;

	/**
	 * Sanitize a log entry before it is encoded and written to disk.
	 *
	 * @param string              $message Human-readable message string.
	 * @param array<string,mixed> $data    Structured context.
	 * @return array{string, array<string,mixed>} Sanitized [$message, $data].
	 */
	public static function sanitize( string $message, array $data ): array {
		$data    = self::apply_whitelist( $data );
		$data    = self::strip_url_queries( $data );
		$data    = self::redact_secrets( $data );
		$message = self::mask_ips( Redactor::redact_text( $message ) );
		$message = self::truncate_bytes( $message, self::MAX_MESSAGE_BYTES );
		$data    = self::bound_data_lengths( $data );
		return array( $message, $data );
	}

	/**
	 * Drop every $data key not present in ALLOWED_KEYS.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private static function apply_whitelist( array $data ): array {
		static $lookup = null;
		if ( null === $lookup ) {
			$lookup = array_flip( self::ALLOWED_KEYS );
		}
		return array_intersect_key( $data, $lookup );
	}

	/**
	 * Remove the query string and fragment from values stored under URL_KEYS.
	 * Non-string and empty values are left unchanged.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private static function strip_url_queries( array $data ): array {
		foreach ( self::URL_KEYS as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
				$data[ $key ] = self::remove_query( $data[ $key ] );
			}
		}
		return $data;
	}

	/**
	 * Redact every $data value but the plugin's own identifiers: a URL as a URL, any
	 * other string as text, an array field by field ({@see Redactor}).
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private static function redact_secrets( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, self::IDENTIFIER_KEYS, true ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$data[ $key ] = in_array( $key, self::URL_KEYS, true ) || 'api_url' === $key
					? Redactor::redact_uri( $value )
					: Redactor::redact_text( $value );
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = Redactor::redact_array( $value );
			}
		}
		return $data;
	}

	/**
	 * Strip the query string and fragment from a URL, keeping scheme + host +
	 * optional port + path. Falls back to a regex strip when parse_url cannot
	 * parse the value, so a malformed URL never returns with its query string
	 * intact.
	 */
	private static function remove_query( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$parts = parse_url( $url );
		if ( false === $parts ) {
			// Regex fallback: drop everything from the first ? or # onward so
			// a malformed URL does not leak its query string.
			return (string) preg_replace( '/[?#].*$/s', '', $url );
		}

		$out = '';
		if ( isset( $parts['scheme'] ) ) {
			$out .= $parts['scheme'] . '://';
		}
		if ( isset( $parts['host'] ) ) {
			$out .= $parts['host'];
		}
		if ( isset( $parts['port'] ) ) {
			$out .= ':' . $parts['port'];
		}
		if ( isset( $parts['path'] ) ) {
			$out .= $parts['path'];
		}
		return $out;
	}

	/**
	 * Mask IP addresses embedded in $message:
	 *   IPv4  192.168.1.55  →  192.168.x.x  (last two octets)
	 *   IPv6  2001:db8::1   →  [::x]        (full address replaced)
	 *
	 * Applied as a safety net for addresses accidentally interpolated into
	 * message text. Structured $data IP keys are removed by apply_whitelist()
	 * before this step runs.
	 *
	 * Falls back to the original message on PCRE error (preg_replace returns
	 * null on backtrack limit) rather than casting null to an empty string.
	 */
	private static function mask_ips( string $message ): string {
		$masked = preg_replace(
			array( self::IPV4_RE, self::IPV6_FULL_RE, self::IPV6_COMPRESSED_RE ),
			array( '$1.x.x', '[::x]', '[::x]' ),
			$message
		);
		return null !== $masked ? $masked : $message;
	}

	/**
	 * Cap each top-level string value in $data to MAX_DATA_VALUE_BYTES so the
	 * encoded payload stays under the server's data limit. Non-string values are
	 * small scalars left as-is; nested arrays are not recursed. Bounds per value,
	 * not the total — acceptable since the allowed keys are few and short in
	 * practice.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private static function bound_data_lengths( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $value ) ) {
				$data[ $key ] = self::truncate_bytes( $value, self::MAX_DATA_VALUE_BYTES );
			}
		}
		return $data;
	}

	/**
	 * Truncate a string to a byte bound without splitting a multibyte char.
	 * Prefers mb_strcut; falls back to substr when mbstring is absent. A byte-cut
	 * tail is safe: Logger::prepare_json() replaces invalid UTF-8 (the JSON flag
	 * on PHP 7.2+, wp_json_encode()'s sanity check on 7.1), so the line is still
	 * written.
	 * Mirrors the guarded mb_* truncation in ClientLogsController.
	 */
	private static function truncate_bytes( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $max_bytes );
		}
		return (string) substr( $value, 0, $max_bytes );
	}
}
