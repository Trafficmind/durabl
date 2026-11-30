<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Recognises requests made by Trafficmind's own platform clients (uptime and
 * proxy-detection probes, scan callbacks).
 *
 * The identity comes from the public `GET /plugin/v1/trusted-proxy-presets` route and
 * is cached in options by
 * {@see \Durabl\Plugin\Service\DetectProxyService::refresh_trusted_proxy_ranges()}:
 * the `trafficmind` preset's IP/CIDR ranges (shared with the trusted-proxy
 * vocabulary of {@see IpResolver}) and the `durabl` user-agent list stored
 * under {@see OPTION_USER_AGENTS}.
 *
 * A request only counts as ours when **all three** hold: the resolved IP is in
 * those ranges, the peer address is ours or a configured trusted proxy (see
 * {@see peer_is_trustworthy()} — both halves of the published identity are
 * otherwise forgeable by a visitor), and the user agent matches. Only the last
 * one is a lenient substring test. Empty caches (before the first refresh) match
 * nothing, which is the safe direction: an unrecognised probe is merely logged.
 *
 * Consumed by {@see \Durabl\Plugin\RequestLog\RequestRecorder}, which drops
 * these requests instead of writing a `request_logs` row — they are our own
 * traffic and would otherwise crowd out visitor rows in a capped table.
 *
 * The same range cache answers a second, narrower question through
 * {@see peer_is_platform()}: did *this* request arrive through the edge.
 */
class TrafficmindProbe {

	/** Preset / user-agent key identifying the platform's own clients. */
	public const KEY = 'trafficmind';

	/**
	 * Panel-delivered user agents, stored as a map of preset key to its list of
	 * user-agent tokens. Autoloaded: read on every inspected request, so it must
	 * not cost an extra query. Empty until the first successful refresh.
	 *
	 * **Network-scoped** ({@see NetworkOptions}) — it arrives on the same payload as
	 * the trusted-proxy ranges and describes the platform, not the blog.
	 */
	public const OPTION_USER_AGENTS = DURABL_PREFIX . 'trusted_proxy_preset_user_agents';

	/** Longest user-agent token accepted from the panel payload. */
	private const MAX_USER_AGENT_LENGTH = 255;

	/**
	 * True when the request comes from one of the platform's own clients: resolved
	 * IP inside the `trafficmind` preset ranges, a trustworthy peer address, and a
	 * matching user agent.
	 */
	public static function matches( string $ip, string $user_agent ): bool {
		$ranges = IpResolver::preset_ranges( self::KEY );
		if ( empty( $ranges ) ) {
			return false;
		}

		// Normalize first — an address can arrive as an IPv4-mapped IPv6 literal,
		// which would never match a plain IPv4 range entry.
		$normalized = IpUtil::normalize( $ip );
		if ( '' === $normalized || ! IpUtil::in_ranges( $normalized, $ranges ) ) {
			return false;
		}

		return self::peer_is_trustworthy( $ranges ) && self::matches_user_agent( $user_agent );
	}

	/**
	 * True when the request reached this site **through the Trafficmind edge** — the
	 * connecting address is one of the platform's own. Read by the public token
	 * endpoint ({@see \Durabl\Plugin\Api\DomainVerifyController}).
	 *
	 * Deliberately not {@see self::peer_is_trustworthy()}: that also accepts a
	 * configured trusted proxy, since its question is whether forwarded headers may be
	 * believed. Here the peer address *is* the answer, so a site behind another CDN
	 * would report every direct visitor as having come through our edge.
	 *
	 * False covers two cases a probe cannot tell apart: a request that skipped the
	 * edge, and an empty range cache. It also assumes the platform probes an unproxied
	 * host from an address *outside* the `trafficmind` preset — folding the panel's own
	 * egress into that list would make every probe report `edge`.
	 */
	public static function peer_is_platform(): bool {
		$ranges = IpResolver::preset_ranges( self::KEY );
		if ( empty( $ranges ) ) {
			return false;
		}

		$peer = self::peer_address();

		return '' !== $peer && IpUtil::in_ranges( $peer, $ranges );
	}

	/**
	 * Sanitize the panel's `user_agents` map for storage: scalar tokens only,
	 * trimmed, control characters stripped, length-capped and de-duplicated.
	 * Unknown preset keys are kept as delivered so a new one needs no code change.
	 *
	 * @param array<array-key, mixed> $raw
	 * @return array<string, string[]>
	 */
	public static function sanitize_map( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $agents ) {
			if ( ! is_array( $agents ) ) {
				continue;
			}

			$clean = array();
			foreach ( $agents as $agent ) {
				if ( ! is_scalar( $agent ) ) {
					continue;
				}

				$token = self::sanitize_user_agent( (string) $agent );
				if ( '' !== $token ) {
					$clean[] = $token;
				}
			}

			$out[ (string) $key ] = array_values( array_unique( $clean ) );
		}

		return $out;
	}

	/**
	 * The cached user-agent tokens for the platform's clients. Re-sanitized on
	 * read so a malformed cache (hand-edited option, older format) can never
	 * widen the match.
	 *
	 * @return string[]
	 */
	public static function user_agents(): array {
		$cached = NetworkOptions::get( self::OPTION_USER_AGENTS, array() );
		if ( ! is_array( $cached ) ) {
			return array();
		}

		$map = self::sanitize_map( $cached );

		return $map[ self::KEY ] ?? array();
	}

	/**
	 * True when the connecting address is either the platform itself or a
	 * configured trusted proxy.
	 *
	 * The resolved IP alone is not enough: on an install with an explicit header IP
	 * source and no trusted proxy configured (the misconfiguration
	 * {@see IpResolver} warns about rather than refuses), the resolved IP is
	 * whatever the client put in that header — so a visitor who read the public
	 * presets endpoint could forge one of our addresses plus our user agent and
	 * silence their own `request_logs` rows, WAF blocks included. The peer address
	 * is the one value a client cannot choose.
	 *
	 * Not peer-only, though: on an edge/CDN-fronted site the peer is the CDN, not
	 * the platform — hence "our range **or** a configured trusted proxy", which is
	 * exactly the set whose forwarded headers the resolver already believes.
	 *
	 * @param string[] $ranges The `trafficmind` preset ranges, already loaded.
	 */
	private static function peer_is_trustworthy( array $ranges ): bool {
		$peer = self::peer_address();
		if ( '' === $peer ) {
			return false;
		}

		return IpUtil::in_ranges( $peer, $ranges )
			|| IpUtil::in_ranges( $peer, IpResolver::unified_trusted_proxies() );
	}

	/**
	 * The connecting address, normalized — the one value a client cannot choose. Never
	 * the resolved visitor IP: the question here is the hop in front of us, not who is
	 * behind it.
	 */
	private static function peer_address(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return IpUtil::normalize( $raw );
	}

	/**
	 * Case-insensitive containment against the cached tokens. Containment rather
	 * than equality so a client appending a suffix (build/platform detail) still
	 * matches; safe because {@see matches()} has already pinned both the resolved
	 * IP and the peer address.
	 */
	private static function matches_user_agent( string $user_agent ): bool {
		$user_agent = trim( $user_agent );
		if ( '' === $user_agent ) {
			return false;
		}

		foreach ( self::user_agents() as $token ) {
			if ( false !== stripos( $user_agent, $token ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Strip control characters (a user agent is a single header line), collapse
	 * whitespace and cap the length.
	 */
	private static function sanitize_user_agent( string $agent ): string {
		$agent = (string) preg_replace( '/[\x00-\x1f\x7f]+/', ' ', $agent );
		$agent = trim( (string) preg_replace( '/\s+/', ' ', $agent ) );

		return (string) substr( $agent, 0, self::MAX_USER_AGENT_LENGTH );
	}
}
