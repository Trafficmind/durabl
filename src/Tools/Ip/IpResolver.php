<?php

namespace Durabl\Plugin\Tools\Ip;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the real client IP from a $_SERVER array honouring the configured
 * source, and owns the IP-source configuration vocabulary (option keys,
 * selectable methods, trusted-proxy presets).
 *
 * Low-level — depends only on {@see IpUtil} and WP options. Consumed by
 * {@see \Durabl\Plugin\Http\Request} on every request and by
 * {@see \Durabl\Plugin\Service\DetectProxyService}, which populates the
 * recommendation this reads. Lives in Tools/ (not Service/) so the request
 * model can depend on it without an upward dependency on the service layer.
 */
class IpResolver {

	/**
	 * Every option on this class is **network-scoped** ({@see NetworkOptions}): one
	 * network is one webserver behind one proxy topology, so these describe the
	 * machine, not the blog. Two blogs disagreeing on which header carries the
	 * client IP means one of them resolves every visitor wrongly — and this
	 * resolver feeds all eight WAF layers.
	 */
	const OPTION_RECOMMENDATION = DURABL_PREFIX . 'detect_proxy_recommendation';
	const OPTION_HOW_GET_IPS    = DURABL_PREFIX . 'how_get_ips';
	const OPTION_TRUSTED        = DURABL_PREFIX . 'how_get_ips_trusted_proxies';
	const OPTION_TRUSTED_PRESET = DURABL_PREFIX . 'how_get_ips_trusted_proxy_preset';

	/**
	 * Cached trusted-proxy preset ranges, fetched from the platform
	 * (GET /plugin/v1/trusted-proxy-presets) and refreshed by
	 * {@see \Durabl\Plugin\Service\DetectProxyService}. Stored as a map of
	 * preset key to its IP/CIDR ranges; empty until the first successful refresh.
	 */
	const OPTION_PRESET_RANGES = DURABL_PREFIX . 'trusted_proxy_preset_ranges';

	/**
	 * "Automatic" IP source — empty string means "use the detected
	 * recommendation, then fall back".
	 */
	const METHOD_AUTO = '';

	/**
	 * One-shot cron hook that runs the detection round-trip
	 * ({@see \Durabl\Plugin\Service\DetectProxyService::run_detection()}, handled in
	 * {@see \Durabl\Plugin\Plugin}). Booked by {@see self::book_detection()} when a
	 * declared proxy forwards an X-Real-IP and an X-Forwarded-For hop that name different
	 * clients; cleared by {@see \Durabl\Plugin\Cron\CronRegistry::unschedule_all()}.
	 * The name lives here, beside the recommendation it refreshes, so this low-level class
	 * books it without depending on the service layer.
	 */
	const DETECTION_HOOK = DURABL_PREFIX . 'detect_proxy_run';

	/**
	 * Network-wide site transient that debounces {@see self::book_detection()}: one booking
	 * per {@see self::DETECTION_BOOKING_TTL}, never one per request.
	 */
	const DETECTION_BOOKED_GUARD = DURABL_PREFIX . 'ip_detection_booked';

	/**
	 * Network-wide site transient that throttles the warning logged when no detection may
	 * be booked. Separate from {@see self::DETECTION_BOOKED_GUARD}, so granting the consent
	 * lets the next such request book at once.
	 */
	const DETECTION_WITHHELD_GUARD = DURABL_PREFIX . 'ip_detection_withheld';

	/** Debounce of {@see self::book_detection()}; the round-trip's own cooldown (`DetectProxyService::DETECT_TTL`). */
	const DETECTION_BOOKING_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Selectable IP sources for the `how_get_ips` setting. The key is the
	 * stored value (a $_SERVER key); the value is the human-facing label.
	 * `METHOD_AUTO` ('') is offered separately as the default.
	 *
	 * @var array<string, string>
	 */
	const METHODS = array(
		'REMOTE_ADDR'           => 'Connection IP (REMOTE_ADDR)',
		'HTTP_X_FORWARDED_FOR'  => 'X-Forwarded-For',
		'HTTP_X_REAL_IP'        => 'X-Real-IP',
		'HTTP_TM_CLIENT_IP'     => 'Trafficmind (TM-Client-IP)',
		'HTTP_CF_CONNECTING_IP' => 'Cloudflare (CF-Connecting-IP)',
	);

	/**
	 * Selectable trusted-proxy presets. The display label and the `$_SERVER` key of
	 * the one client-address header that proxy writes live here; the actual IP/CIDR
	 * ranges are delivered by the platform and cached in {@see OPTION_PRESET_RANGES}
	 * (see {@see preset_ranges()}). Selecting a preset trusts its ranges as forwarding
	 * hops, so a client-supplied X-Forwarded-For is only trusted past those hops.
	 *
	 * `header` is what lets a selected preset be read without a detection result
	 * ({@see build_auto_candidates()}): the proxy overwrites that header and passes
	 * every other single-value one through as the client sent it — Cloudflare forwards
	 * a client's `TM-Client-IP` and `X-Real-IP` untouched — so it is the only one of
	 * them that names the visitor rather than whatever the visitor wrote.
	 *
	 * @var array<string, array{label: string, header: string}>
	 */
	const PRESETS = array(
		'trafficmind' => array(
			'label'  => 'Trafficmind',
			'header' => 'HTTP_TM_CLIENT_IP',
		),
		'cloudflare'  => array(
			'label'  => 'Cloudflare',
			'header' => 'HTTP_CF_CONNECTING_IP',
		),
	);

	/**
	 * The `$_SERVER` keys a proxy carries the client address in — the
	 * {@see self::METHODS} header sources.
	 */
	public const FORWARDING_HEADERS = array( 'HTTP_TM_CLIENT_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' );

	/**
	 * Resolve the real client IP from a $_SERVER array honouring the configured
	 * source. Used by Http\Request on every inspected request.
	 *
	 *   - explicit header: read it, fall back to the connection IP;
	 *   - automatic ('')  : prioritise the detected recommendation, then —
	 *                       only if the connection IP is itself a configured
	 *                       trusted proxy — the header the selected preset writes
	 *                       when its edge is the hop in front, then the client the
	 *                       proxy forwarded ({@see self::forwarded_hop()}:
	 *                       the nearest public hop of X-Forwarded-For, X-Real-IP,
	 *                       or with both the hop when X-Real-IP agrees or is
	 *                       itself a hop); from an undeclared private peer only
	 *                       the appended hop, and only when X-Real-IP is absent,
	 *                       names the same address, or is a private or trusted
	 *                       hop that also closes X-Forwarded-For; otherwise the
	 *                       connection IP (see {@see build_auto_candidates()}
	 *                       for why order matters here).
	 *
	 * Forwarding chains are walked from the hop nearest the server outward,
	 * skipping configured trusted proxies, so a client-supplied X-Forwarded-For
	 * cannot spoof the result (see {@see IpUtil::resolve()}).
	 *
	 * @param array<string, mixed> $server
	 */
	public static function resolve_ip( array $server ): string {
		$connection_ip = isset( $server['REMOTE_ADDR'] ) ? (string) $server['REMOTE_ADDR'] : '';
		$how           = (string) NetworkOptions::get( self::OPTION_HOW_GET_IPS, self::METHOD_AUTO );
		$trusted       = self::collect_trusted_proxies();

		if ( self::METHOD_AUTO !== $how && array_key_exists( $how, self::METHODS ) ) {
			if ( 'REMOTE_ADDR' === $how ) {
				return IpUtil::resolve( array( $connection_ip ), $trusted );
			}

			if ( empty( $trusted ) ) {
				// Explicit header source with no trusted proxy/preset configured:
				// resolution still proceeds (an admin who picked a header source
				// is asserting they sit behind a proxy that sets it authentically),
				// but this is a common, easy-to-miss misconfiguration — surface it
				// instead of failing silently.
				self::warn_untrusted_header_source( $how );
			}

			$header = isset( $server[ $how ] ) ? (string) $server[ $how ] : '';

			return IpUtil::resolve( array( $header, $connection_ip ), $trusted );
		}

		$candidates = self::build_auto_candidates( $server, $connection_ip, $trusted );
		$ip         = IpUtil::resolve( $candidates, $trusted );

		return '' !== $ip ? $ip : $connection_ip;
	}

	/**
	 * Candidate order for "auto" mode. A confirmed detection ("recommendation")
	 * is read first, but only from a peer that can be a proxy: one in the
	 * trusted set, or a private address, which no client on the internet
	 * connects from. Detection records the header and not the proxy's address,
	 * so read from any peer it let a client reaching the origin directly name
	 * its own IP — a fresh {@see \Durabl\Plugin\Waf\LoginLimit\LoginLimiter}
	 * budget per guess. Behind an undeclared public CDN that collapses every
	 * visitor onto the edge address instead, which {@see self::is_shared_peer()}
	 * reports — when a preset's published ranges hold that edge — so the limiter
	 * can narrow its key.
	 *
	 * Otherwise: IpUtil::resolve() returns the first candidate that is a
	 * single (non-chained) public value — and the connection IP
	 * almost always is one, since a reverse proxy/CDN's own address is public.
	 * Putting it ahead of the forwarding headers therefore makes every visitor
	 * behind an otherwise-correctly-configured trusted proxy resolve to that
	 * proxy's one IP — exactly the "everyone looks like one attacker" failure
	 * this method exists to avoid. So: only when the connection IP is itself
	 * in the configured trusted-proxy set (manual list or preset), or private while
	 * no trusted proxy is entered ({@see self::peer_is_declared()}), do forwarding
	 * values take priority over it — and only the ones the proxy wrote: the
	 * selected preset's own header when that preset's edge is the hop in front,
	 * then the client the proxy forwarded ({@see self::forwarded_hop()}).
	 * Otherwise the connection IP is the only candidate (a private peer aside,
	 * see below), since it is the one value a client cannot spoof.
	 *
	 * @param array<string, mixed> $server
	 * @param string[]             $trusted
	 * @return string[]
	 */
	private static function build_auto_candidates( array $server, string $connection_ip, array $trusted ): array {
		// Normalize before the membership check — REMOTE_ADDR can come back as
		// an IPv4-mapped IPv6 literal (e.g. "::ffff:203.0.113.5") depending on
		// the server/PHP-FPM socket setup, which would never match a plain
		// IPv4 trusted entry otherwise (IpUtil::resolve() normalizes every
		// candidate it walks internally; this check must match that).
		$peer_ip         = IpUtil::normalize( $connection_ip );
		$peer_is_trusted = self::peer_is_declared( $peer_ip, $trusted );
		$peer_is_private = '' !== $peer_ip && IpUtil::is_private( $peer_ip );

		$candidates  = array();
		$recommended = (string) NetworkOptions::get( self::OPTION_RECOMMENDATION, '' );
		if (
			'' !== $recommended
			&& 'UNKNOWN' !== $recommended
			&& isset( $server[ $recommended ] )
			&& ( $peer_is_trusted || $peer_is_private )
		) {
			$candidates[] = (string) $server[ $recommended ];
		}

		// Whether any forwarding header arrived — what the two undeclared-header
		// warnings below key on.
		$forwarded = array() !== array_intersect_key( $server, array_flip( self::FORWARDING_HEADERS ) );

		if ( $peer_is_trusted ) {
			// A declared proxy writes at most one single-value header and passes the
			// others through as the client sent them — neither Cloudflare nor nginx
			// strips TM-Client-IP — so taking the first public value among all four let
			// any client name its own address: a fresh LoginLimiter budget per guess,
			// someone else's lockout, a claimed allowlist entry that skips every layer.
			// Read instead: the header a selected preset writes, when the hop in front is
			// that preset's edge ({@see self::trusted_preset_header()}), then
			// the client the proxy forwarded through X-Forwarded-For or X-Real-IP
			// ({@see self::forwarded_hop()}).
			$named = array() !== $candidates;

			$preset_header = self::trusted_preset_header( $server, $peer_ip );
			if ( '' !== $preset_header && isset( $server[ $preset_header ] ) ) {
				$candidates[] = (string) $server[ $preset_header ];
				$named        = true;
			}

			$hop = self::forwarded_hop( $server, $trusted, true, IpUtil::in_ranges( $peer_ip, $trusted ) );
			if ( '' !== $hop['ip'] ) {
				$candidates[] = $hop['ip'];
			} elseif ( ! $named && $hop['conflict'] ) {
				// The two headers name different clients and nothing on file says which
				// one the proxy writes: fall back to its own address, and ask detection.
				self::book_detection( $peer_ip );
			} elseif ( ! $named && $forwarded ) {
				self::warn_unread_trusted_proxy( $peer_ip );
			}
			$candidates[] = $connection_ip;

			return $candidates;
		}

		// An untrusted peer's single-value headers are never read. Listing them after
		// the connection IP was not enough: IpUtil::resolve() defers a private
		// candidate to a last resort, so behind a local proxy nobody declared (nginx
		// on 127.0.0.1, Docker, a VPC load balancer) the first public value in a
		// single-value header won — and the client chose it: a fresh counter per
		// failed login for LoginLimiter, someone else's lockout, a claimed Access
		// Rules allowlist entry.
		//
		// A *private* peer is still read as one hop, through the right end of
		// X-Forwarded-For: that is what the proxy appended, and no client on the
		// internet connects from a private address. Ignoring it too collapsed every
		// visitor behind such a proxy onto its address — with LoginLimiter on by
		// default, a few bad passwords from anyone locked every administrator out.
		// A public peer gets nothing: it is the client, or a proxy that has to be
		// declared. Hops in the trusted set (a CDN preset in front of that local
		// proxy) are stepped over too, or every visitor of one edge would read as it.
		//
		// The appended hop is read only when X-Real-IP, if it arrived, names the same
		// address ({@see self::forwarded_hop()}). nginx with `proxy_set_header X-Real-IP
		// $remote_addr` and no X-Forwarded-For directive passes the client's own
		// X-Forwarded-For through untouched, so its right end is the client's choice
		// there, and a public X-Real-IP is what tells that proxy apart from one that
		// appends. On a conflict the peer's address stands in — not shared
		// ({@see self::is_shared_peer()}) — and detection is booked. A private or
		// trusted X-Real-IP is a hop, never the client, so the appended hop is still read
		// past it, and detection is booked unless that hop also closes X-Forwarded-For.
		// Nothing read from this peer's headers is vouched for ({@see self::is_vouched()}).
		// X-Real-IP alone is never read from this peer: every visitor then resolves to the
		// peer, so detection is booked too — its recommendation is read first from then on.
		if ( $peer_is_private ) {
			$named = array() !== $candidates;

			$hop = self::forwarded_hop( $server, $trusted, false, false );
			if ( '' !== $hop['ip'] ) {
				$candidates[] = $hop['ip'];
			}
			if ( $hop['conflict'] ) {
				if ( ! $named ) {
					self::book_detection( $peer_ip );
				}
			} elseif ( '' === $hop['ip'] && $forwarded ) {
				self::warn_undeclared_private_proxy( $peer_ip );
				if ( ! $named && isset( $server['HTTP_X_REAL_IP'] ) && '' !== trim( (string) $server['HTTP_X_REAL_IP'] ) ) {
					self::book_detection( $peer_ip );
				}
			}
		}

		$candidates[] = $connection_ip;

		return $candidates;
	}

	/**
	 * The client a proxy forwarded without a header named for it — what automatic
	 * resolution reads from a declared peer once neither detection's recommendation nor the
	 * selected preset's own header answered, and from an undeclared private peer after the
	 * recommendation; what {@see self::is_vouched()} compares against for a declared peer.
	 * `ip` is `''` when nothing usable arrived; `conflict` is true when the two headers
	 * disagreed.
	 * One method serves both peers, and the vouching check for a declared one, so the two
	 * cannot drift.
	 *
	 * - **X-Forwarded-For alone**: its nearest public hop past the declared ones
	 *   ({@see IpUtil::nearest_public_hop()}) — what the proxy appended, which a client can
	 *   only prepend to. Cloud load balancers write nothing else.
	 * - **X-Real-IP alone**: that header, as nginx writes it with
	 *   `proxy_set_header X-Real-IP $remote_addr`. Such a proxy passes the client's own
	 *   X-Forwarded-For through untouched, which is why the appended hop cannot be the only
	 *   value read.
	 * - **Both**: the appended hop when X-Real-IP is the same address, or when X-Real-IP
	 *   is itself a hop — private or in the trusted set. A proxy behind another proxy (a
	 *   VPC load balancer, a CDN preset's edge) writes that inner hop into X-Real-IP, which
	 *   is never the client, so comparing it with the appended hop collapsed every visitor
	 *   onto the declared proxy's address. A public, untrusted X-Real-IP that disagrees
	 *   with the appended hop is a conflict: a proxy that writes one of them passes the
	 *   other through as the client sent it, so one is the client's choice and nothing here
	 *   says which. `ip` is `''` and resolution falls back to the proxy's own address,
	 *   which is not vouched for.
	 *
	 * X-Forwarded-For counts as arrived only when it names such a hop, and an X-Real-IP
	 * in the trusted set is never read as the client — it names a declared proxy. A
	 * private X-Real-IP stepped over this way is trusted the way an undeclared private peer
	 * is: no client on the internet connects from a private address, so only a client on
	 * the proxy's own network can reach it with an X-Forwarded-For of its choosing.
	 * **Accepted risk**: a declared proxy that passes a client-sent X-Real-IP through and
	 * writes no X-Forwarded-For lets that client choose its address — the header arrives
	 * alone and is read. Nothing in the request tells that proxy apart from one that writes
	 * X-Real-IP; detection's recommendation, or an explicit IP source, is what names the
	 * header.
	 *
	 * **Undeclared private peer** (`$peer_declared` false) — a stricter rule, and the result
	 * is **counted, never vouched for** ({@see self::is_vouched()}). X-Real-IP is never read
	 * on its own — `ip` is `''` unless X-Forwarded-For yields an appended hop. An untrusted
	 * peer's single-value headers are never read (see {@see self::build_auto_candidates()}),
	 * and the accepted risk above is accepted only for a proxy the operator declared.
	 * X-Real-IP still decides whether the appended hop can be believed: behind nginx writing
	 * only X-Real-IP the right end of X-Forwarded-For is whatever the client sent, so a
	 * public, untrusted X-Real-IP admits the hop only by naming the same address. A **private
	 * or trusted X-Real-IP is always stepped over** (it names a hop, never the client), and so
	 * is one inside an **unselected preset's published ranges** ({@see self::unselected_preset_for()}):
	 * that CDN's edge, written by nginx in front of which the CDN appended the client.
	 * Counting keeps every visitor on their own address in the setups that write one: the
	 * stock "cloud load balancer → nginx (`X-Real-IP $remote_addr`, `X-Forwarded-For
	 * $proxy_add_x_forwarded_for`) → PHP" chain (`10.0.0.5` / `203.0.113.5, 10.0.0.5`), an
	 * appending L7 balancer in front of an nginx that writes only X-Real-IP (`10.0.0.5` /
	 * `203.0.113.5`), and a CDN preset's edge in front of the same nginx. Collapsing them
	 * onto the peer locked every visitor out together. Behind a TCP-level NAT with no
	 * header-writing proxy, or with nginx writing `X-Real-IP $remote_addr` (Docker's userland
	 * proxy or Swarm ingress, a Kubernetes Service with the `Cluster` traffic policy, a
	 * network load balancer without the PROXY protocol), the client writes X-Forwarded-For —
	 * and there X-Real-IP too, so an agreeing pair proves nothing. There the client chooses
	 * the counted address, exactly as on every build before TM-2903, but never a vouched one:
	 * no skipped second factor and no allowlist entry, which requires a vouched address
	 * ({@see \Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall::is_allowed()}). `conflict`
	 * is set when a stepped-over hop does not also close X-Forwarded-For (what an appending
	 * proxy produces), so detection is booked and its recommendation, or declaring the proxy,
	 * settles which header to read.
	 *
	 * The returned address is canonical ({@see IpUtil::normalize()}), so two spellings of
	 * one IPv6 client never read as two clients to an exact-IP rule or a counter key.
	 *
	 * A private peer declared only because no trusted proxy was entered
	 * ({@see self::peer_is_declared()}) takes the declared rule, but still steps over an
	 * unselected preset's edge in X-Real-IP: nothing listed it, and reading that edge as the
	 * client, or as a conflict, put every visitor on one address.
	 *
	 * @param array<string, mixed> $server
	 * @param string[]             $trusted
	 * @param bool                 $peer_declared Whether the peer is a declared proxy ({@see self::peer_is_declared()}); false for an undeclared private peer.
	 * @param bool                 $peer_listed   Whether the peer is in the trusted set itself, not declared only because the list is empty.
	 * @return array{ip: string, conflict: bool}
	 */
	private static function forwarded_hop( array $server, array $trusted, bool $peer_declared, bool $peer_listed ): array {
		$appended = self::appended_hop( $server, $trusted );
		if ( '' === $appended && ! $peer_declared ) {
			return array(
				'ip'       => '',
				'conflict' => false,
			);
		}

		$real_ip = isset( $server['HTTP_X_REAL_IP'] ) ? IpUtil::normalize( (string) $server['HTTP_X_REAL_IP'] ) : '';

		$real_ip_trusted = '' !== $real_ip && IpUtil::in_ranges( $real_ip, $trusted );
		$real_ip_is_hop  = $real_ip_trusted || ( '' !== $real_ip && IpUtil::is_private( $real_ip ) );

		// From a peer nobody listed, an X-Real-IP inside an unselected preset's published ranges
		// is that CDN's edge in front of an nginx writing `X-Real-IP $remote_addr`: a hop,
		// never the client. Read as a conflict it put every visitor on the peer's address,
		// one LoginLimiter row for the whole site.
		$real_ip_edge = false;
		if ( ! $peer_listed && ! $real_ip_is_hop && '' !== $real_ip ) {
			$real_ip_edge   = '' !== self::unselected_preset_for( $real_ip );
			$real_ip_is_hop = $real_ip_edge;
		}

		if ( '' === $appended || '' === $real_ip || $real_ip_is_hop ) {
			return array(
				'ip'       => '' !== $appended ? $appended : ( $real_ip_trusted || $real_ip_edge ? '' : $real_ip ),
				// From an undeclared peer, a hop in X-Real-IP that does not also close
				// X-Forwarded-For means the proxy did not append — booked for detection.
				'conflict' => ! $peer_declared && $real_ip_is_hop
					&& self::rightmost_forwarded_entry( $server ) !== $real_ip,
			);
		}

		// Both values are canonical ({@see IpUtil::normalize()}), so equal addresses are equal strings.
		$agree = $appended === $real_ip;

		return array(
			'ip'       => $agree ? $appended : '',
			'conflict' => ! $agree,
		);
	}

	/**
	 * Whether `$resolved` may be a proxy hop rather than the client: resolution settled on
	 * the connection address while the request carries a forwarding header, and the IP
	 * source is not explicitly `REMOTE_ADDR` (where the operator has stated the connection
	 * address is the client). Broader than {@see self::is_shared_peer()}, which needs a
	 * preset's ranges as evidence: this one also covers a public proxy no preset names, so
	 * it may only ever withhold a conclusion drawn from the address, never relax a check.
	 * A client that reaches the origin directly can make it true by sending a header.
	 *
	 * @param array<string, mixed> $server
	 */
	public static function is_forwarding_peer( array $server, string $resolved ): bool {
		$peer_ip = IpUtil::normalize( isset( $server['REMOTE_ADDR'] ) ? (string) $server['REMOTE_ADDR'] : '' );
		if ( '' === $peer_ip || IpUtil::normalize( $resolved ) !== $peer_ip ) {
			return false;
		}
		if ( 'REMOTE_ADDR' === (string) NetworkOptions::get( self::OPTION_HOW_GET_IPS, self::METHOD_AUTO ) ) {
			return false;
		}

		foreach ( self::FORWARDING_HEADERS as $header ) {
			if ( isset( $server[ $header ] ) && '' !== trim( (string) $server[ $header ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every address `$server` names for the client, whatever the IP settings: `REMOTE_ADDR`
	 * and each value of {@see self::FORWARDING_HEADERS}, every `X-Forwarded-For` hop
	 * included, in canonical form and without duplicates. Each can be the address an
	 * enforcement point sees: the connection address for this site's own firewall when no
	 * proxy is declared, the forwarded one for the edge in front of it.
	 *
	 * The client writes these headers itself, so the list may only ever make a check refuse
	 * more, never relax one: a forged value can only get its own sender refused.
	 *
	 * @param array<string, mixed> $server
	 * @return string[]
	 */
	public static function named_addresses( array $server ): array {
		$addresses = array();
		foreach ( array_merge( array( 'REMOTE_ADDR' ), self::FORWARDING_HEADERS ) as $key ) {
			if ( ! isset( $server[ $key ] ) || ! is_scalar( $server[ $key ] ) ) {
				continue;
			}
			foreach ( explode( ',', (string) $server[ $key ] ) as $value ) {
				$address = IpUtil::normalize( $value );
				if ( '' !== $address ) {
					$addresses[ $address ] = true;
				}
			}
		}

		return array_map( 'strval', array_keys( $addresses ) );
	}

	/**
	 * Where `$resolved` came from: `REMOTE_ADDR`, or the forwarding header carrying it (any
	 * `X-Forwarded-For` hop counts); `''` when none does. Display only — it labels the
	 * address on Tools → Client IP detection and never decides anything — so it is read
	 * off the values, not traced through {@see self::resolve_ip()}. The connection address
	 * wins a tie, as resolution falls back to it; then the configured header, the detected
	 * one, and the rest of {@see self::FORWARDING_HEADERS}. Only a key of that fixed list
	 * is answered, never a header value.
	 *
	 * @param array<string, mixed> $server
	 */
	public static function source_of( array $server, string $resolved ): string {
		$ip = IpUtil::normalize( $resolved );
		if ( '' === $ip ) {
			return '';
		}

		if ( isset( $server['REMOTE_ADDR'] ) && is_scalar( $server['REMOTE_ADDR'] ) && IpUtil::normalize( (string) $server['REMOTE_ADDR'] ) === $ip ) {
			return 'REMOTE_ADDR';
		}

		$preferred = array(
			(string) NetworkOptions::get( self::OPTION_HOW_GET_IPS, self::METHOD_AUTO ),
			(string) NetworkOptions::get( self::OPTION_RECOMMENDATION, '' ),
		);
		$headers   = array_unique( array_merge( array_intersect( $preferred, self::FORWARDING_HEADERS ), self::FORWARDING_HEADERS ) );

		foreach ( $headers as $header ) {
			if ( ! isset( $server[ $header ] ) || ! is_scalar( $server[ $header ] ) ) {
				continue;
			}
			foreach ( explode( ',', (string) $server[ $header ] ) as $token ) {
				if ( IpUtil::normalize( $token ) === $ip ) {
					return $header;
				}
			}
		}

		return '';
	}

	/**
	 * Whether `$resolved` is the address of an undeclared proxy that forwarded the request for
	 * others — every visitor behind it reads as this one address. One shape: an undeclared
	 * CDN, when all of these hold: the peer is
	 * public, is what resolution settled on, sent a forwarding header, is not a trusted
	 * proxy, **and lies inside the published ranges of a preset that is not selected**
	 * ({@see self::unselected_preset_for()}) and not among `$dismissed_presets`; never while the
	 * IP source is explicitly `REMOTE_ADDR`, where the operator has stated the connection
	 * address is the client.
	 *
	 * The preset ranges are the evidence because the client that connects does not choose
	 * them or the connection address, while it does choose a forwarding header. Without them
	 * a client reaching the origin directly only had to add `X-Forwarded-For: x` to be
	 * counted per username by {@see \Durabl\Plugin\Waf\LoginLimit\LoginLimiter} —
	 * `max_attempts` per name instead of in total, so spraying one password across usernames
	 * was unlimited. A proxy no preset names therefore reads as a client: its visitors share
	 * one address-wide budget until it is declared.
	 *
	 * **The ranges are not proof that this site is behind that CDN**, only that the request
	 * passed through it — and anyone can relay a request through a public CDN to any origin
	 * (a free Cloudflare zone pointed at it, a Worker `fetch()`). On a site that is not
	 * behind it such a client is counted per username rather than per address, and raises
	 * the undeclared-proxy notice at will. `$dismissed_presets` are the operator's answers to
	 * that notice, one per preset ({@see \Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal::dismissed_presets()}):
	 * from then on those presets' ranges are not read as shared, while another preset's still are.
	 *
	 * **A private peer is never shared**, conflict or not. When an undeclared private peer
	 * forwards an X-Real-IP and an appended X-Forwarded-For hop that disagree
	 * ({@see self::forwarded_hop()}), resolution settles on the peer's own address — not
	 * vouched for, detection booked — and that address is counted address-wide like any
	 * other. Behind a proxy that appends X-Forwarded-For and writes no X-Real-IP (a cloud
	 * load balancer, Apache `mod_proxy`, HAProxy `forwardfor`) only a client that forged an
	 * X-Real-IP lands there, so an address-wide lock reaches the forgers alone; behind nginx
	 * writing only X-Real-IP with an appending CDN in front, the edge in X-Real-IP is stepped
	 * over when a preset names it ({@see self::forwarded_hop()}), and every visitor lands on
	 * that address only behind a CDN no preset names (the accepted cost in `Waf/LoginLimit/CLAUDE.md`). Reporting it as shared handed the forger per-name budgets, pair-only locks
	 * and unthrottled passkey routes. **Accepted exposure**: a client behind an undeclared
	 * X-Forwarded-For-only proxy that forges X-Real-IP escapes an IP block or a country rule
	 * on its real address and lands on the peer's address — counted there address-wide,
	 * together with every other forger — until detection stores a recommendation that names
	 * the header the proxy writes.
	 *
	 * @param array<string, mixed> $server
	 * @param string[]             $dismissed_presets Presets whose ranges are not evidence of a proxy here.
	 */
	public static function is_shared_peer( array $server, string $resolved, array $dismissed_presets = array() ): bool {
		$peer_ip = IpUtil::normalize( isset( $server['REMOTE_ADDR'] ) ? (string) $server['REMOTE_ADDR'] : '' );
		if ( '' === $peer_ip || IpUtil::normalize( $resolved ) !== $peer_ip ) {
			return false;
		}

		if ( IpUtil::is_private( $peer_ip ) ) {
			return false;
		}

		$forwarded = false;
		foreach ( self::FORWARDING_HEADERS as $header ) {
			if ( isset( $server[ $header ] ) && '' !== trim( (string) $server[ $header ] ) ) {
				$forwarded = true;
				break;
			}
		}

		if ( ! $forwarded
			|| 'REMOTE_ADDR' === (string) NetworkOptions::get( self::OPTION_HOW_GET_IPS, self::METHOD_AUTO )
			|| self::peer_is_declared( $peer_ip, self::collect_trusted_proxies() ) ) {
			return false;
		}

		$preset = self::unselected_preset_for( $peer_ip );

		return '' !== $preset && ! in_array( $preset, $dismissed_presets, true );
	}

	/**
	 * Whether `$resolved` names one client and is not the client's own choice — what a
	 * check that *relaxes* protection for an address must ask before it does
	 * (`LoginSecurity\GeneralPolicy::request_trusted()`). Resolution itself answers a
	 * different question, "the best guess at the client", and a guess is fine for a
	 * counter but not for skipping a second factor.
	 *
	 * - The connection address is vouched for — nothing a client sends changes it —
	 *   except a peer that forwarded the request for others and is **private, a declared
	 *   proxy, or an undeclared CDN edge** inside an unselected preset's published ranges
	 *   ({@see self::unselected_preset_for()}, the peer {@see self::is_shared_peer()}
	 *   reports): every visitor behind it reads as its one address. A declared proxy's own
	 *   address is therefore not vouched for once any forwarding header arrived with the
	 *   request, even when resolution fell back to it because none could be read — or
	 *   because X-Real-IP and X-Forwarded-For disagreed. The CDN edge stays refused after
	 *   the operator dismissed the undeclared-proxy notice for its preset: the dismissal
	 *   changes how failed sign-ins are counted, not what the address is, and anyone who
	 *   relays a request through that CDN still arrives from it.
	 * - An address taken from a header is vouched for only when the peer that set it is a
	 *   declared proxy (manual list, selected preset, or a private peer while no trusted proxy
	 *   is entered — {@see self::peer_is_declared()}). **Nothing an undeclared private peer
	 *   forwarded is vouched for** — not its appended `X-Forwarded-For` hop, with or without
	 *   an agreeing X-Real-IP, and not detection's recommendation, although resolution reads
	 *   both from such a peer ({@see self::forwarded_hop()}): behind a TCP-level NAT that
	 *   writes no header the client wrote every one of them, and the recommendation names a
	 *   header without naming the proxy that writes it. Resolution is a best guess for a
	 *   counter; vouching skips a second factor and grants an allowlist entry. The drift runs
	 *   the safe way (an address that is not vouched for only loses those shortcuts);
	 *   declaring the proxy is what makes its headers vouched for. A header read from any
	 *   other peer — an explicit header source with no proxy declared, reached directly — is
	 *   whatever the client wrote.
	 * - From a declared proxy, only the values resolution itself reads from such a peer
	 *   ({@see self::resolve_ip()}, {@see self::build_auto_candidates()}): the **one
	 *   header that proxy is known to write** — the explicit source or the header
	 *   detection recommended, else, when the selected preset's edge is the hop in front
	 *   ({@see self::trusted_preset_header()}), the header that preset writes — and
	 *   otherwise the client the proxy forwarded ({@see self::forwarded_hop()}): the
	 *   nearest public hop of `X-Forwarded-For` past the declared hops, X-Real-IP when it
	 *   arrives alone (unless it names a trusted hop), and with both only an appended hop
	 *   that X-Real-IP agrees with or that follows an X-Real-IP naming a private or
	 *   trusted hop. A proxy sets one header and passes the rest through as the client
	 *   sent them (Cloudflare forwards a client's `TM-Client-IP` untouched), so any other
	 *   single-value header is the client's own choice and fails the comparison; declaring
	 *   a proxy must not switch the trusted list off either, which is why the forwarded
	 *   client still counts. The accepted risk documented on {@see self::forwarded_hop()}
	 *   applies here too: a declared proxy that passes a client's X-Real-IP through and
	 *   writes no X-Forwarded-For lets that client choose an address that is vouched for.
	 *
	 * @param array<string, mixed> $server
	 */
	public static function is_vouched( array $server, string $resolved ): bool {
		$peer_ip = IpUtil::normalize( isset( $server['REMOTE_ADDR'] ) ? (string) $server['REMOTE_ADDR'] : '' );
		$ip      = IpUtil::normalize( $resolved );
		if ( '' === $peer_ip || '' === $ip ) {
			return false;
		}

		$peer_is_private = IpUtil::is_private( $peer_ip );

		if ( $ip === $peer_ip ) {
			$forwarded = false;
			foreach ( self::FORWARDING_HEADERS as $header ) {
				if ( isset( $server[ $header ] ) && '' !== trim( (string) $server[ $header ] ) ) {
					$forwarded = true;
					break;
				}
			}

			if ( ! $forwarded ) {
				return true;
			}

			// A declared proxy's own address standing in for its visitors is no more one
			// client than an undeclared private proxy's: resolution falls back to it when
			// none of its headers can be read. Nor is an undeclared CDN edge's, whatever
			// the notice for its preset was answered (see the doc above).
			return ! $peer_is_private
				&& ! self::peer_is_declared( $peer_ip, self::collect_trusted_proxies() )
				&& '' === self::unselected_preset_for( $peer_ip );
		}

		$trusted = self::collect_trusted_proxies();
		if ( self::peer_is_declared( $peer_ip, $trusted ) ) {
			$listed = IpUtil::in_ranges( $peer_ip, $trusted );

			// Past an unselected preset's edge the client is whoever relayed through that
			// CDN, and the edge itself is an address all of its visitors share: counted,
			// never vouched for, as from an undeclared peer — whichever header names it.
			if ( ! $listed && (
				'' !== self::unselected_preset_for( $ip )
				|| ( isset( $server['HTTP_X_REAL_IP'] )
					&& '' !== self::unselected_preset_for( IpUtil::normalize( (string) $server['HTTP_X_REAL_IP'] ) ) )
			) ) {
				return false;
			}

			$header = self::written_header();

			if ( '' !== $header ) {
				// A header only a CDN edge writes passes through an internal proxy untouched.
				// From a peer declared only because the list is empty, it counts only when
				// that preset's edge is the hop in front, or a client reaching the proxy
				// directly names any address through it.
				if ( ! $listed && in_array( $header, array_column( self::PRESETS, 'header' ), true )
					&& self::trusted_preset_header( $server, $peer_ip ) !== $header ) {
					return false;
				}

				return isset( $server[ $header ] )
					&& IpUtil::normalize( IpUtil::resolve( array( (string) $server[ $header ] ), $trusted ) ) === $ip;
			}

			// The selected preset's own header, when the CDN sent it — what automatic
			// resolution reads first from such a peer; the forwarded client otherwise.
			$header = self::trusted_preset_header( $server, $peer_ip );
			if ( '' !== $header && isset( $server[ $header ] ) ) {
				return IpUtil::normalize( IpUtil::resolve( array( (string) $server[ $header ] ), $trusted ) ) === $ip;
			}

			return self::forwarded_hop( $server, $trusted, true, $listed )['ip'] === $ip;
		}

		return false;
	}

	/**
	 * The right-most entry of `X-Forwarded-For` exactly as it arrived, canonical; `''`
	 * without the header or when that entry is not an address. Unlike
	 * {@see self::appended_hop()} nothing is stepped over: this is the value the hop nearest
	 * the server wrote, private or not.
	 *
	 * @param array<string, mixed> $server
	 */
	private static function rightmost_forwarded_entry( array $server ): string {
		if ( ! isset( $server['HTTP_X_FORWARDED_FOR'] ) ) {
			return '';
		}

		$hops = preg_split( '/[\s,]+/', trim( (string) $server['HTTP_X_FORWARDED_FOR'] ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $hops ) || array() === $hops ) {
			return '';
		}

		return IpUtil::normalize( (string) end( $hops ) );
	}

	/**
	 * The nearest public hop of `X-Forwarded-For`, past the declared ones — the address the
	 * proxy in front appended; `''` without the header.
	 *
	 * @param array<string, mixed> $server
	 * @param string[]             $trusted
	 */
	private static function appended_hop( array $server, array $trusted ): string {
		return isset( $server['HTTP_X_FORWARDED_FOR'] )
			? IpUtil::normalize( IpUtil::nearest_public_hop( (string) $server['HTTP_X_FORWARDED_FOR'], $trusted ) )
			: '';
	}

	/**
	 * The header a declared proxy is known to write: the explicit source, or the one
	 * detection recommended; `''` in automatic mode without a recommendation, where
	 * nothing says which of the forwarding headers the proxy set.
	 */
	private static function written_header(): string {
		$how = (string) NetworkOptions::get( self::OPTION_HOW_GET_IPS, self::METHOD_AUTO );
		if ( self::METHOD_AUTO !== $how ) {
			return array_key_exists( $how, self::METHODS ) && 'REMOTE_ADDR' !== $how ? $how : '';
		}

		$recommended = (string) NetworkOptions::get( self::OPTION_RECOMMENDATION, '' );

		return in_array( $recommended, self::FORWARDING_HEADERS, true ) ? $recommended : '';
	}

	/**
	 * The header the selected preset's proxy writes, for a declared peer whose request
	 * came through that preset's edge: the peer itself lies in the preset's ranges, or — a
	 * declared local proxy behind the CDN — **every** value that proxy can have written the
	 * edge's address into does: X-Real-IP when it arrived, and the right end of
	 * `X-Forwarded-For` (the hop it appended) when that arrived, with at least one of them
	 * present. `''` otherwise: a declared proxy with no preset edge in front writes no
	 * header this resolver can name, so a client reaching it directly must not be able to
	 * choose the address through one.
	 *
	 * Both are required because the request does not say which of them the proxy writes.
	 * One that writes only X-Real-IP appends nothing and passes the client's
	 * `X-Forwarded-For` through untouched, so a right end inside the ranges alone let a
	 * client reaching that proxy directly send one and then name its address through
	 * CF-Connecting-IP or TM-Client-IP — vouched for, too. Its X-Real-IP is that client's
	 * own address and lies outside the ranges. The cost runs the safe way: behind such a
	 * proxy the right end is the client Cloudflare appended rather than the edge, so the
	 * preset's header is not read and {@see self::forwarded_hop()} answers instead,
	 * stepping over the edge in X-Real-IP to the same client.
	 *
	 * @param array<string, mixed> $server
	 */
	private static function trusted_preset_header( array $server, string $peer_ip ): string {
		$header = self::preset_header_for( $peer_ip );
		if ( '' !== $header ) {
			return $header;
		}

		$written = array();
		if ( isset( $server['HTTP_X_REAL_IP'] ) && '' !== trim( (string) $server['HTTP_X_REAL_IP'] ) ) {
			$written[] = (string) $server['HTTP_X_REAL_IP'];
		}
		if ( isset( $server['HTTP_X_FORWARDED_FOR'] ) ) {
			$hops = preg_split( '/[\s,]+/', trim( (string) $server['HTTP_X_FORWARDED_FOR'] ), -1, PREG_SPLIT_NO_EMPTY );
			if ( is_array( $hops ) && array() !== $hops ) {
				$written[] = (string) end( $hops );
			}
		}

		foreach ( $written as $hop ) {
			$header = self::preset_header_for( IpUtil::normalize( $hop ) );
			if ( '' === $header ) {
				return '';
			}
		}

		return $header;
	}

	/**
	 * The header the selected preset's proxy writes ({@see self::PRESETS}), when `$peer_ip`
	 * lies inside that preset's ranges; `''` otherwise — no preset selected, its ranges not
	 * delivered yet, or an address outside them.
	 */
	private static function preset_header_for( string $peer_ip ): string {
		$preset = (string) NetworkOptions::get( self::OPTION_TRUSTED_PRESET, '' );
		if ( '' === $peer_ip || ! isset( self::PRESETS[ $preset ] ) || ! IpUtil::in_ranges( $peer_ip, self::preset_ranges( $preset ) ) ) {
			return '';
		}

		return self::PRESETS[ $preset ]['header'];
	}

	/**
	 * Warn (at most once per day) that forwarding headers arrive from a private
	 * peer nobody declared as a proxy and none of them could be used — no public
	 * hop at the right end of X-Forwarded-For, only single-value headers — so
	 * every visitor behind that proxy resolves to its one address until it is
	 * declared, detection recommends the header it writes, or the IP source names
	 * it. Declaring it is enough for a proxy that writes X-Real-IP, which is read
	 * from a declared proxy ({@see self::forwarded_hop()}); one that writes
	 * only TM-Client-IP or CF-Connecting-IP still needs detection or the IP source.
	 * Throttled because it would otherwise fire on every request.
	 */
	private static function warn_undeclared_private_proxy( string $peer_ip ): void {
		$guard = DURABL_PREFIX . 'ip_undeclared_proxy_warned';
		if ( false !== get_transient( $guard ) ) {
			return;
		}
		set_transient( $guard, 1, DAY_IN_SECONDS );

		Logger::log_warning(
			"Forwarding headers arrive from private address {$peer_ip}, which is not a trusted proxy, and none of them could be used (only X-Forwarded-For is read from an undeclared proxy); every visitor behind it resolves to that address until it is added as a trusted proxy (enough when it writes X-Real-IP), IP detection is run, or the IP source is set to the header the proxy writes."
		);
	}

	/**
	 * Warn (at most once per day) that a declared proxy sends forwarding headers but none
	 * of them can be read without a named header: no public hop past the declared ones in
	 * X-Forwarded-For, no X-Real-IP, and no selected preset's edge in front, so every
	 * visitor behind it resolves to its one address. A proxy that writes only TM-Client-IP
	 * or CF-Connecting-IP is read once detection has recommended that header or the IP
	 * source names it — never by default, since a declared proxy passes such a header
	 * through as the client sent it.
	 */
	private static function warn_unread_trusted_proxy( string $peer_ip ): void {
		$guard = DURABL_PREFIX . 'ip_unread_trusted_proxy_warned';
		if ( false !== get_transient( $guard ) ) {
			return;
		}
		set_transient( $guard, 1, DAY_IN_SECONDS );

		Logger::log_warning(
			"Forwarding headers arrive from trusted proxy {$peer_ip}, but neither X-Forwarded-For past the trusted proxies nor X-Real-IP names a client and no selected preset's edge is in front; every visitor behind it resolves to that address until IP detection is run or the IP source is set to the header the proxy writes."
		);
	}

	/**
	 * A proxy forwarded headers that cannot be read without knowing which one it writes,
	 * and no detection result or preset header says so: X-Real-IP and an X-Forwarded-For
	 * hop that name different clients ({@see self::forwarded_hop()}), or an undeclared
	 * private proxy's X-Real-IP with no usable X-Forwarded-For hop. Log it and book one
	 * detection round-trip ({@see self::DETECTION_HOOK}), whose recommendation is read first
	 * from then on.
	 *
	 * Cheap on the request path: the consent is a primed option, the
	 * network-wide guard is one transient read per such request, and the warning and the
	 * booking happen at most once per {@see self::DETECTION_BOOKING_TTL}, never once per
	 * request. The round-trip itself runs in WP-Cron and keeps its own cooldown, so a proxy
	 * that keeps sending both headers costs one detection per window at most.
	 *
	 * Nothing is booked without the "Automatic proxy detection" consent
	 * ({@see ConsentService::AGREEMENT_PROXY_DETECTION}); the warning then names
	 * the manual way instead, throttled by its own guard, so the booking guard is set only
	 * by a booking and a consent granted later books on the next such request.
	 */
	private static function book_detection( string $peer_ip ): void {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_PROXY_DETECTION ) ) {
			if ( false !== get_site_transient( self::DETECTION_WITHHELD_GUARD ) ) {
				return;
			}
			set_site_transient( self::DETECTION_WITHHELD_GUARD, 1, self::DETECTION_BOOKING_TTL );
			Logger::log_warning(
				"Proxy {$peer_ip} forwards client-address headers that cannot be read until IP detection names the header it writes; visitors behind it may be counted under the wrong address until then. Run IP detection under Tools → IP Detection, or turn on Automatic proxy detection under Settings → Privacy and data."
			);
			return;
		}

		if ( false !== get_site_transient( self::DETECTION_BOOKED_GUARD ) ) {
			return;
		}
		set_site_transient( self::DETECTION_BOOKED_GUARD, 1, self::DETECTION_BOOKING_TTL );

		Logger::log_warning(
			"Proxy {$peer_ip} forwards client-address headers that cannot be read until IP detection names the header it writes; visitors behind it may be counted under the wrong address until then. An IP detection run has been scheduled."
		);

		if ( false === wp_next_scheduled( self::DETECTION_HOOK ) ) {
			wp_schedule_single_event( time(), self::DETECTION_HOOK );
		}
	}

	/**
	 * Manual trusted proxies plus the selected preset's ranges, de-duplicated.
	 * This is the set the resolver trusts when walking a forwarding chain.
	 *
	 * @return string[]
	 */
	public static function unified_trusted_proxies(): array {
		return self::collect_trusted_proxies();
	}

	/**
	 * Warn (at most once per day) that a header-based IP source is configured
	 * with no trusted proxy — the header value is still used (this does not
	 * change resolution), but an admin relying on it should know there is no
	 * hop verification backing it. Throttled because this runs on every
	 * front-end request while misconfigured.
	 */
	private static function warn_untrusted_header_source( string $how ): void {
		$guard = DURABL_PREFIX . 'ip_untrusted_header_warned';
		if ( false !== get_transient( $guard ) ) {
			return;
		}
		set_transient( $guard, 1, DAY_IN_SECONDS );

		Logger::log_warning(
			"IP source is set to header '{$how}' with no trusted proxy configured; the header value is trusted as-is until a trusted proxy or preset is set."
		);
	}

	/**
	 * Whether `$ip` is in the trusted set the resolver walks a forwarding chain with
	 * (manual list plus the selected preset) — i.e. whether a peer once reported by
	 * {@see self::is_shared_peer()} has since been declared.
	 */
	public static function is_trusted_proxy( string $ip ): bool {
		$ip = IpUtil::normalize( $ip );

		return '' !== $ip && IpUtil::in_ranges( $ip, self::collect_trusted_proxies() );
	}

	/**
	 * Whether `$ip` is a proxy this site knows of: a trusted one ({@see self::is_trusted_proxy()})
	 * or a node in the published ranges of a preset not selected ({@see self::unselected_preset_for()}).
	 * Such an address forwards visitors rather than being one, so its own country says
	 * nothing about the visitor behind it.
	 */
	public static function is_known_proxy( string $ip ): bool {
		return self::is_trusted_proxy( $ip ) || '' !== self::unselected_preset_for( $ip );
	}

	/**
	 * Manual trusted proxies merged with the selected preset's ranges.
	 *
	 * @return string[]
	 */
	private static function collect_trusted_proxies(): array {
		$manual     = self::manual_trusted_proxies();
		$preset_key = (string) NetworkOptions::get( self::OPTION_TRUSTED_PRESET, '' );
		$preset     = self::preset_ranges( $preset_key );

		return array_values( array_unique( array_merge( $manual, $preset ) ) );
	}

	/**
	 * The trusted proxies the administrator entered, without the preset's ranges.
	 *
	 * @return string[]
	 */
	private static function manual_trusted_proxies(): array {
		return IpUtil::parse_proxy_list( (string) NetworkOptions::get( self::OPTION_TRUSTED, '' ) );
	}

	/**
	 * Whether the connecting peer is treated as a declared proxy: it lies in the trusted
	 * set, or it is a private address and the administrator entered no trusted proxy of
	 * their own. A site behind an internal proxy (nginx, a load balancer, a container
	 * network) then reads its visitors' addresses without any setup. Entering a single
	 * trusted proxy restores the strict rule: only the listed peers and the selected
	 * preset's ranges are believed.
	 *
	 * A public peer is never declared this way: no client on the internet connects from a
	 * private address, so a visitor that reaches the origin directly still resolves to its
	 * own address whatever forwarding headers it sends. **Accepted risk**: with the list
	 * empty, a client on the proxy's own network, or behind a TCP-level NAT that writes no
	 * header, can choose the address it resolves to and is vouched for.
	 *
	 * @param string[] $trusted The unified trusted set, already loaded.
	 */
	private static function peer_is_declared( string $peer_ip, array $trusted ): bool {
		if ( '' === $peer_ip ) {
			return false;
		}

		if ( IpUtil::in_ranges( $peer_ip, $trusted ) ) {
			return true;
		}

		return IpUtil::is_private( $peer_ip ) && array() === self::manual_trusted_proxies();
	}

	/**
	 * The preset whose published ranges hold `$ip` while it is **not** the selected
	 * one, `''` for none. It rests on the address the connection came from and on ranges
	 * the platform delivered, not on a header — but a client can still produce it by
	 * relaying through that CDN, so it says the request passed through the CDN, not that
	 * this site is behind it ({@see self::is_shared_peer()}).
	 * {@see \Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal} reports only this.
	 */
	public static function unselected_preset_for( string $ip ): string {
		$ip       = IpUtil::normalize( $ip );
		$selected = (string) NetworkOptions::get( self::OPTION_TRUSTED_PRESET, '' );
		if ( '' === $ip ) {
			return '';
		}

		foreach ( array_keys( self::PRESETS ) as $preset ) {
			if ( $preset !== $selected && IpUtil::in_ranges( $ip, self::preset_ranges( $preset ) ) ) {
				return $preset;
			}
		}

		return '';
	}

	/**
	 * Ranges for one preset, read from the platform-delivered cache
	 * ({@see OPTION_PRESET_RANGES}). Empty until the first successful refresh or
	 * for an unknown key. Entries are re-validated so a malformed cache can never
	 * widen trust.
	 *
	 * Public because the cache is also the source of truth for "is this request
	 * from the platform itself" ({@see \Durabl\Plugin\Tools\TrafficmindProbe}),
	 * which asks for the `trafficmind` preset regardless of the selected one.
	 *
	 * @return string[]
	 */
	public static function preset_ranges( string $preset_key ): array {
		if ( '' === $preset_key ) {
			return array();
		}

		$cached = NetworkOptions::get( self::OPTION_PRESET_RANGES, array() );
		$ranges = ( is_array( $cached ) && is_array( $cached[ $preset_key ] ?? null ) )
			? $cached[ $preset_key ]
			: array();

		return IpUtil::parse_proxy_list( implode( "\n", $ranges ) );
	}
}
