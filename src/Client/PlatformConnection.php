<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\InstallationMetadataService;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Account/installation-scoped platform calls (namespace /plugin/v1) — authenticated
 * by the stored installation token rather than bound to a zone. A few of them are
 * deliberately public and send no token, which the individual methods call out.
 */
class PlatformConnection extends AbstractConnection {

	/**
	 * The panel bounds a lookup at nine seconds (its referral chain, then RDAP); the
	 * rest is the network between the two.
	 */
	private const WHOIS_TIMEOUT_SECONDS = 12;

	/**
	 * Queue one notification event on the platform for the installation's account.
	 *
	 * Fires `POST /plugin/v1/wordpress/notification` with `{ event, data, locale }` — a delivery
	 * test is `{ event: "", data: site identity, locale, test: true }` — and returns the unwrapped
	 * payload: `{ status: "queued", unverified?: string[] }`, `unverified` naming the sent
	 * `recipients` the panel does not hold as verified under the site's restricted key. An
	 * installation with a linked domain names its verified `recipients`, and then the body also
	 * carries the registered restricted key as `restricted_key`, the proof of access to the
	 * recipients the key owns; a send without recipients carries no key. An installation that is
	 * not eligible for recipients gets a 409 `notification_recipients_not_eligible`; a key the panel
	 * does not accept gets a 409 `restricted_key_required`, nothing is queued and the key is handed
	 * back to registration ({@see self::hand_back_refused_key()}). The panel keeps the closed list
	 * of event ids ({@see \Durabl\Plugin\Notifications\Events\EventCatalogue}), renders its own
	 * template from `data` and mails the account owner and every verified recipient. ApiException
	 * propagates so the caller can convert it to a safe delivery result.
	 *
	 * The body carries no markup; the panel refuses a `site_url`/`report_url` off the installation's host with a 400.
	 *
	 * @param array{event:string,data:array<string,mixed>,locale:string,test?:bool,recipients?:string[]} $wire The event's wire form ({@see \Durabl\Plugin\Notifications\Events\NotificationEvent::to_wire()}).
	 * @return array<string, mixed>
	 */
	public function send_notification( array $wire ): array {
		if ( empty( $wire['recipients'] ) ) {
			$response = $this->client->post( '/wordpress/notification', $wire, true );

			return $this->resource( $this->payload( $response ) );
		}

		$registered_at = RestrictedKey::registered_at();
		$key           = RestrictedKey::key();
		if ( '' !== $key ) {
			$wire['restricted_key'] = $key;
		}

		try {
			$response = $this->client->post( '/wordpress/notification', $wire, true );
		} catch ( ApiException $exception ) {
			self::hand_back_refused_key( $exception, $registered_at );
			throw $exception;
		}

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Request or resend the verification code for a proposed notification recipient.
	 * `$client_ip` is the requesting administrator's address as the plugin resolves it
	 * (`Http\Request`), which the code email shows; it goes as the optional `client_ip`
	 * field by {@see self::with_client_ip()}.
	 *
	 * @return array<string,mixed>
	 */
	public function request_notification_recipient( string $email, string $client_ip = '' ): array {
		return $this->notification_recipient_call(
			'POST',
			'/wordpress/notification-recipients',
			self::with_client_ip( array( 'email' => $email ), $client_ip )
		);
	}

	/**
	 * Verify a proposed notification recipient with its six-digit code.
	 *
	 * @return array<string,mixed>
	 */
	public function verify_notification_recipient( string $email, string $code ): array {
		return $this->notification_recipient_call(
			'POST',
			'/wordpress/notification-recipients/verify',
			array(
				'email' => $email,
				'code'  => $code,
			)
		);
	}

	/**
	 * Request a code that removes an existing additional notification recipient.
	 * `$client_ip` is the visitor's address as the plugin resolves it (`Http\Request`); it
	 * goes as the optional `client_ip` field by {@see self::with_client_ip()}.
	 *
	 * @return array<string,mixed>
	 */
	public function request_notification_unsubscribe( string $email, string $client_ip ): array {
		return $this->notification_recipient_call(
			'POST',
			'/wordpress/notification-recipients/unsubscribe',
			self::with_client_ip( array( 'email' => $email ), $client_ip )
		);
	}

	/**
	 * Add the optional `client_ip` field to a code request's body.
	 *
	 * The panel refuses a `client_ip` that is present but not an IP address with a 400, and
	 * the resolved address is not always one: `Http\Request` falls back to the raw
	 * `REMOTE_ADDR`, which is `unix:` behind a web server on a UNIX socket. The supported
	 * model: the value is normalized by {@see IpUtil::normalize()} — surrounding whitespace
	 * trimmed, a port dropped (`192.0.2.1:8080`, `[2001:db8::1]:8080`), an IPv4-mapped IPv6
	 * address unwrapped to IPv4, IPv6 in its canonical form — and the field is sent with the
	 * normalized value only when that is an IP address; anything else (empty, `unix:`, a host
	 * name) leaves the field off, so the code is still sent without the address.
	 *
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	private static function with_client_ip( array $body, string $client_ip ): array {
		$client_ip = IpUtil::normalize( $client_ip );
		if ( '' !== $client_ip ) {
			$body['client_ip'] = $client_ip;
		}

		return $body;
	}

	/**
	 * Verify the removal code and delete the additional recipient on the platform.
	 *
	 * @return array<string,mixed>
	 */
	public function verify_notification_unsubscribe( string $email, string $code ): array {
		return $this->notification_recipient_call(
			'POST',
			'/wordpress/notification-recipients/unsubscribe/verify',
			array(
				'email' => $email,
				'code'  => $code,
			)
		);
	}

	/**
	 * Delete a proposed or verified notification recipient.
	 *
	 * @return array<string,mixed>
	 */
	public function delete_notification_recipient( string $email ): array {
		return $this->notification_recipient_call(
			'DELETE',
			'/wordpress/notification-recipients',
			array( 'email' => $email )
		);
	}

	/**
	 * One call to the notification recipient routes. The records belong to the site's
	 * restricted key in every state. Without an account the registered key is the
	 * bearer ({@see RestrictedKeyApiClient}, whose 401 hands the key back to
	 * registration). While connected the account token is the bearer, for the
	 * account's context, and the body carries the key as `restricted_key`, the proof
	 * of access to the key's records; a key the panel does not accept is handed back
	 * to registration ({@see self::hand_back_refused_key()}). The caller registers the
	 * key first and retries once after a refusal.
	 *
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	private function notification_recipient_call( string $method, string $path, array $body ): array {
		if ( ! AccessGate::connected() ) {
			$client   = new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_NOTIFICATION_RECIPIENT );
			$response = 'POST' === $method ? $client->post( $path, $body, true ) : $client->request( $method, $path, $body );

			return $this->resource( $this->payload( $response ) );
		}

		$registered_at = RestrictedKey::registered_at();
		$key           = RestrictedKey::key();
		if ( '' !== $key ) {
			$body['restricted_key'] = $key;
		}

		try {
			$response = 'POST' === $method ? $this->client->post( $path, $body, true ) : $this->client->request( $method, $path, $body );
		} catch ( ApiException $exception ) {
			self::hand_back_refused_key( $exception, $registered_at );
			throw $exception;
		}

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The panel refused the restricted key sent as proof beside the account token
	 * (409 `restricted_key_required`): it does not know the key, retired it, or holds
	 * it for another installation. The answer is the same in every case, so the key is
	 * handed back to registration as a 401 on the key's own routes would hand it back
	 * ({@see RestrictedKey::refused()}, against the registration the request was sent
	 * under), and {@see RestrictedKeyApiClient::REFUSED_HOOK} fires for the
	 * notification recipient consumer, so the next registration reactivates a retired
	 * key. Without this a connected site would never learn that its key was retired.
	 */
	private static function hand_back_refused_key( ApiException $exception, int $registered_at ): void {
		if ( ! $exception->is_restricted_key_required() || ! RestrictedKey::refused( $registered_at ) ) {
			return;
		}

		Logger::log_warning( 'Restricted key: the notification service no longer accepts this installation\'s key; registering it again.' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		do_action( RestrictedKeyApiClient::REFUSED_HOOK, RestrictedKeyApiClient::CONSUMER_NOTIFICATION_RECIPIENT );
	}

	/**
	 * Store the notification settings the panel evaluates edge-blocked traffic with.
	 *
	 * Fires `PUT /plugin/v1/wordpress/notification-settings` with the object
	 * {@see \Durabl\Plugin\Notifications\Events\EdgeNotificationSettings::payload()} builds; the
	 * heartbeat carries the same object as `notification_settings`. ApiException propagates.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	public function push_notification_settings( array $settings ): array {
		$response = $this->client->put( '/wordpress/notification-settings', $settings, true );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The TLS certificate the platform sees when it connects to `$domain` (`site.ssl_expiring`).
	 *
	 * Fires `POST /plugin/v1/ssl/certificate` with `{ domain }`. The route is public (rate limited per
	 * client address), but it adds `auto_renewal` only for a request authenticated by the installation
	 * whose connected domain is that host, so a connected site sends its installation token. A site
	 * without a token, a possible copy of the connected site ({@see InstallationTokenState::ownership_unproven()})
	 * and a site whose token the panel already rejected ({@see InstallationTokenState::reconnect_required()})
	 * ask without credentials. The panel answers a refused token as an anonymous caller, never
	 * with a 401, so the authenticated call leaves the reconnect flag alone
	 * ({@see ApiClient::post_soft_auth()}). The answer carries `issuer`, `expires_at` (RFC 3339), `valid_from`,
	 * `is_valid` and, authenticated, `auto_renewal`. ApiException propagates; the caller treats any
	 * failure as "no answer today".
	 *
	 * @return array<string, mixed>
	 */
	public function ssl_certificate( string $domain ): array {
		$authenticated = AccessGate::connected()
			&& ! InstallationTokenState::ownership_unproven()
			&& ! InstallationTokenState::reconnect_required();
		$response      = $authenticated
			? $this->client->post_soft_auth( '/ssl/certificate', array( 'domain' => $domain ) )
			: $this->client->post( '/ssl/certificate', array( 'domain' => $domain ), false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Send the current site metadata under the stored installation token.
	 *
	 * Fires `POST /plugin/v1/heartbeat` with `{ metadata }`; auth stays in the
	 * Authorization: Bearer header, so the installation token is never repeated
	 * in the request body. ApiException propagates so the cron job can convert
	 * it to a safe result without killing the WP-Cron tick.
	 *
	 * @param array<string, mixed> $metadata Payload from InstallationMetadataService::gather().
	 * @return array<string, mixed>
	 */
	public function heartbeat( array $metadata ): array {
		$response = $this->client->post(
			'/heartbeat',
			array( 'metadata' => $metadata ),
			true
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Report one chunk of the network's blogs.
	 *
	 * Fires `POST /plugin/v1/wordpress/network-sites` with `{ generation, last_chunk, sites }`.
	 * Installation-scoped like the heartbeat: the panel applies the chunk to
	 * whichever installation the token resolves to, so the body names no network.
	 *
	 * `$generation` stamps the sync run — every chunk of one run carries the same
	 * value — and `$last_chunk` is what authorises the panel to drop the blogs no
	 * chunk refreshed. ApiException propagates: only the caller knows whether a
	 * failure means "retry from the same cursor" or "start a new run".
	 *
	 * @param array<int, array{blog_id:int, host:string, path:string, is_main:bool}> $sites
	 * @return array<string, mixed>
	 */
	public function sync_network_sites( int $generation, bool $last_chunk, array $sites ): array {
		$response = $this->client->post(
			'/wordpress/network-sites',
			array(
				'generation' => $generation,
				'last_chunk' => $last_chunk,
				'sites'      => array_values( $sites ),
			),
			true
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Read one page of the panel's registry for this installation.
	 *
	 * Fires `GET /plugin/v1/wordpress/network-sites` and returns `{sites, page, per_page, total,
	 * counts, zone}`. The hosts themselves the plugin already knows from
	 * `wp_blogs`; what only the panel can answer rides here — the per-host DNS
	 * verdict, the two distinctions the plugin cannot make (`out_of_zone` versus
	 * "no record") and the zone-level `sync_ns`.
	 *
	 * **`$sites` carries the hosts, not just the ids, and that is what makes the
	 * answer current.** Each pair says "this blog runs on this hostname now", the
	 * panel classifies *those* names against the zone during the request, and it
	 * replaces the paging — the plugin cuts its page from `wp_blogs`, and two
	 * independently-offset windows over two registries drift apart the moment a blog
	 * is created or deleted. Sending ids alone left the answer at the mercy of the
	 * last sync: a freshly connected network read "Not checked yet" everywhere until
	 * one ran, a blog created since had no row to answer from, and a subsite moved to
	 * another hostname was answered for the host it used to have. `page`/`per_page`
	 * stay for the unfiltered read.
	 *
	 * ApiException propagates: a table that cannot reach the panel still lists
	 * this network's hosts, and only the caller knows that.
	 *
	 * @param array<int, array{blog_id:int, host:string}> $sites
	 * @return array<string, mixed>
	 */
	public function list_network_sites( int $page, int $per_page, string $status = '', array $sites = array() ): array {
		$pairs = array();
		foreach ( $sites as $site ) {
			$host = (string) ( $site['host'] ?? '' );
			if ( '' !== $host ) {
				$pairs[] = (int) ( $site['blog_id'] ?? 0 ) . ':' . $host;
			}
		}

		$response = $this->client->get(
			'/wordpress/network-sites',
			array_filter(
				array(
					'page'     => $page,
					'per_page' => $per_page,
					'status'   => $status,
					'sites'    => implode( ',', $pairs ),
				),
				static function ( $value ): bool {
					return '' !== $value;
				}
			),
			true
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Ask the panel to probe one blog's host and report how it answered.
	 *
	 * Fires `POST /plugin/v1/wordpress/network-sites/check` with `{ blog_id, verify_path, token }`,
	 * installation-scoped like the sync it complements. The body carries **no
	 * hostname** on purpose: the panel takes it from the registry row it resolves for
	 * `$blog_id`, so nothing here can aim its outbound request. `$token` is minted
	 * locally and only compared upstream.
	 *
	 * The answer is a state — `{ blog_id, host, probe_state, probe_checked_at,
	 * resolves_to_edge, reason }` — so an unreachable host arrives as a `200`.
	 * ApiException propagates: only the caller can tell a not-yet-synced blog (404)
	 * apart from a transport failure.
	 *
	 * @return array<string, mixed>
	 */
	public function check_network_site( int $blog_id, string $verify_path, string $token ): array {
		$response = $this->client->post(
			'/wordpress/network-sites/check',
			array(
				'blog_id'     => $blog_id,
				'verify_path' => $verify_path,
				'token'       => $token,
			),
			true
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The public registry record of an IP address or a domain (Tools → Whois Lookup).
	 *
	 * Fires `GET /plugin/v1/wordpress/whois?query=…` and returns the record
	 * `contract/whois/record.json` describes. The panel answers 400, 404 or 422 for a
	 * query it refuses or no registry holds, and those are answers; anything else is
	 * the caller's cue to look the query up itself. A 200 that is not a record is
	 * thrown as a transport failure (status 0), so it falls back too.
	 *
	 * @return array<string, mixed>
	 */
	public function whois( string $query ): array {
		$response = $this->client->request( 'GET', '/wordpress/whois', null, array( 'query' => $query ), true, self::WHOIS_TIMEOUT_SECONDS );
		$record   = $this->resource( $this->payload( $response ) );

		$valid = is_string( $record['query'] ?? null )
			&& in_array( $record['kind'] ?? null, array( 'ip', 'domain' ), true )
			&& is_string( $record['checked_at'] ?? null )
			&& in_array( $record['protocol'] ?? null, array( 'whois', 'rdap' ), true )
			&& is_array( $record['sections'] ?? null )
			&& is_string( $record['raw'] ?? null );
		if ( ! $valid ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API returned an unexpected whois record shape.' );
		}

		return $record;
	}

	/**
	 * Put hosts behind the edge in the zone this installation is connected to.
	 *
	 * Fires `POST /plugin/v1/wordpress/hosts/bind` with `{hosts}` and returns `{zone, results}`,
	 * one result per host — a host with no origin yet is a result, not a failure,
	 * so a batch never fails as a whole. ApiException propagates.
	 *
	 * @param string[] $hosts
	 * @return array<string, mixed>
	 */
	public function bind_hosts( array $hosts ): array {
		$response = $this->client->post( '/wordpress/hosts/bind', array( 'hosts' => array_values( $hosts ) ), true );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Take hosts back off the edge. Fires `POST /plugin/v1/wordpress/hosts/unbind`; the records
	 * stay and only `proxy_status` is cleared, so a host keeps resolving — just
	 * past the edge. Same response shape as {@see self::bind_hosts()}.
	 *
	 * @param string[] $hosts
	 * @return array<string, mixed>
	 */
	public function unbind_hosts( array $hosts ): array {
		$response = $this->client->post( '/wordpress/hosts/unbind', array( 'hosts' => array_values( $hosts ) ), true );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Ship a batch of file-logger entries to the platform, over whichever of
	 * the two routes the stored credential still supports.
	 *
	 * With a usable installation token the call is unchanged: account-scoped
	 * `POST /plugin/v1/logs` with `{ logs: [...] }`, auth in the Authorization: Bearer
	 * header. Without one it falls back to the public `POST /plugin/v1/anonymous-logs`,
	 * which exists so the batches describing a *failed* connect, activation or
	 * provisioning still arrive — those are written before there is any token to
	 * send, so gating shipping on the token would drop precisely the diagnostics
	 * worth having. Each entry is the decoded JSON-line object (timestamp, level,
	 * message, optional data) either way.
	 *
	 * The public body names the install with `plugin_instance_id` and `site_url`.
	 * Neither is a credential: the route is unauthenticated, the id is a
	 * non-secret value minted at activation ({@see TrafficmindService::plugin_instance_id()}),
	 * and it travels in the body rather than a header precisely so it cannot be
	 * mistaken for one — the panel records both as claims and never resolves them
	 * to an account.
	 *
	 * Delivery stays at-least-once with no server-side dedup on either route, so a
	 * retried batch may append duplicate lines — acceptable for diagnostics, and
	 * unchanged by the fallback since the two sinks are independent files. Both
	 * routes raise ApiException on failure, so {@see \Durabl\Plugin\Logging\LogShipper}
	 * retries or dead-letters a batch exactly as before, without knowing which
	 * route carried it.
	 *
	 * @param array<int, array<string, mixed>> $logs
	 * @return array<string, mixed>
	 */
	public function submit_logs( array $logs ): array {
		$logs = array_values( $logs );

		if ( self::log_credential_usable() ) {
			$response = $this->client->post( '/logs', array( 'logs' => $logs ) );

			return $this->resource( $this->payload( $response ) );
		}

		$response = $this->client->post(
			'/anonymous-logs',
			array(
				'plugin_instance_id' => TrafficmindService::plugin_instance_id(),
				'site_url'           => InstallationMetadataService::installation_site_url(),
				'logs'               => $logs,
			),
			false
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Whether the stored installation token can still authenticate a log POST.
	 *
	 * `connected()` alone is not enough: a token the panel has already rejected
	 * ({@see InstallationTokenState::reconnect_required()}, raised by
	 * {@see ApiClient::inspect_connection_status()} on a 401) would send every
	 * batch into a 401 → attempt-bump → dead-letter loop, losing exactly the
	 * diagnostics that explain the rejection. The flag clears itself on the first
	 * accepted authenticated call, so the fallback is self-healing.
	 */
	private static function log_credential_usable(): bool {
		return AccessGate::connected() && ! InstallationTokenState::reconnect_required();
	}

	/**
	 * Ask the platform to perform a proxy-detection callback. The panel makes
	 * an HTTP request to `$callback_url`, echoing `$nonce` and the source IP(s)
	 * it connected from.
	 *
	 * The site's public callback receiver matches those IPs against its request
	 * headers to learn which header carries the real client IP.
	 *
	 * Fires `POST /plugin/v1/detect-proxy` **without** credentials — the route is
	 * public (like `/geoip/country` and `/trusted-proxy-presets`), so IP detection
	 * works on a site that has no installation token and no subscription. The
	 * request carries everything the panel needs to answer: the callback URL to
	 * hit and the nonce to echo, neither of which identifies an account. Since the
	 * call is unauthenticated, a rejection here also no longer marks the
	 * installation as needing a reconnect (see `ApiClient::inspect_connection_status()`).
	 *
	 * @return array<string, mixed>
	 */
	public function detect_proxy( string $callback_url, string $nonce ): array {
		$response = $this->client->post(
			'/detect-proxy',
			array(
				'callback_url' => $callback_url,
				'nonce'        => $nonce,
			),
			false
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Fetch the IP or CIDR ranges per trusted-proxy preset (e.g. "cloudflare",
	 * "trafficmind") the plugin should trust as forwarding hops, plus the
	 * `user_agents` the platform's own HTTP clients identify themselves with.
	 * Fires `GET /plugin/v1/trusted-proxy-presets` **without** credentials — the route
	 * is public (like `/geoip/country`), so the presets install on a site that is
	 * not connected yet. ApiException propagates so the caller can keep the
	 * last-known lists on failure.
	 *
	 * @return array{presets: array<string, string[]>, user_agents: array<string, string[]>}
	 */
	public function get_trusted_proxy_presets(): array {
		// Public endpoint — no installation token required (works while disconnected).
		$response = $this->client->get( '/trusted-proxy-presets', array(), false );
		$data     = $this->resource( $this->payload( $response ) );

		return array(
			'presets'     => $this->string_list_map( $data['presets'] ?? null ),
			'user_agents' => $this->string_list_map( $data['user_agents'] ?? null ),
		);
	}

	/**
	 * Normalize a panel `{ key: [scalar, …] }` map to `{ key: [string, …] }`.
	 * A non-list value (or a missing/scalar map) collapses to an empty map, and
	 * non-scalar entries are dropped rather than stringified — the callers store
	 * these lists, so a malformed payload must not reach an option.
	 *
	 * @param mixed $raw
	 * @return array<string, string[]>
	 */
	private function string_list_map( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $key => $values ) {
			if ( ! is_array( $values ) ) {
				continue;
			}

			$list = array();
			foreach ( $values as $value ) {
				if ( is_scalar( $value ) ) {
					$list[] = (string) $value;
				}
			}

			$out[ (string) $key ] = $list;
		}

		return $out;
	}

	/**
	 * Push the authorization request to the panel before the email-code connect
	 * (RFC 9126). Fires `POST /plugin/v1/oauth/par` with no credentials
	 * (`requires_auth: false`) — this runs before any installation token exists.
	 *
	 * Returns the panel's `{ request_uri, expires_in, terms_version }`; the caller
	 * posts the `request_uri` back with the email-code send and verify.
	 * ApiException propagates so the caller can clear the half-started handshake.
	 *
	 * @param array<string, string> $params Authorization params plus the site-ownership challenge.
	 * @return array<string, mixed>
	 */
	public function push_authorization_request( array $params ): array {
		$response = $this->client->post( '/oauth/par', $params, false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Ask the panel to email a 6-digit connection code to the account address
	 * (the password-less connect flow: sign in, or register a new account, with
	 * an email address and the emailed code — no browser redirect to the panel).
	 *
	 * Fires `POST /plugin/v1/oauth/connect/email-code` with no credentials
	 * (`requires_auth: false`) — this runs before any installation token exists.
	 * The body is the caller's contract verbatim: `{ email, request_uri,
	 * client_id, consented, terms_accepted, terms_version }`. The panel answers
	 * `200 { email_timer }` identically for an existing account and for a fresh
	 * registration (it discloses no account existence); during the resend
	 * cooldown it also answers 200, with the time left in `email_timer`. A
	 * refusal keeps its own status (422 for a bad email) and names its
	 * `error.type`. ApiException propagates so the caller can clear the
	 * half-armed handshake and map the refusal.
	 *
	 * @param array<string, mixed> $body Connect request contract from the caller.
	 * @return array<string, mixed>
	 */
	public function send_connect_email_code( array $body ): array {
		$response = $this->client->post( '/oauth/connect/email-code', $body, false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Check an emailed connection code and receive the one-time connection code
	 * the PKCE exchange redeems (the password-less connect flow's second half).
	 *
	 * Fires `POST /plugin/v1/oauth/connect/verify` with no credentials
	 * (`requires_auth: false`) — the token this precedes does not exist yet.
	 * The body is the caller's contract verbatim: `{ email, code, request_uri,
	 * client_id, two_factor_code }` (`two_factor_code` only for a TOTP 2FA
	 * account).
	 *
	 * The answer is one of three shapes: `{ code, state }` on success (the
	 * connection code, redeemed through {@see self::exchange_oauth_token()}),
	 * `{ two_factor_required: true }` when
	 * the account wants the second factor (the email code stays redeemable), or
	 * a refusal carrying the panel's own sentence and `error.type` (a wrong code,
	 * a closed account, a pushed request that is gone). ApiException propagates
	 * so the caller can map it.
	 *
	 * @param array<string, mixed> $body Verify request contract from the caller.
	 * @return array<string, mixed>
	 */
	public function verify_connect_email_code( array $body ): array {
		$response = $this->client->post( '/oauth/connect/verify', $body, false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Exchange the OAuth authorization code for an installation token.
	 *
	 * Fires `POST /plugin/v1/oauth/token` with `{ code, code_verifier, redirect_uri,
	 * plugin_instance_id, site_url, home_url, wp_version }` and no
	 * credentials (`requires_auth: false`) — this call *mints* the credential, so
	 * there is no token to present yet. The PKCE `$verifier` lets the panel
	 * recompute the `code_challenge` it stored at authorization and reject a
	 * stolen code.
	 *
	 * The site metadata is sent as **top-level** fields (not a nested `metadata`
	 * object): the panel's `WPTokenExchangeRequest` contract validates `site_url`
	 * (`required,url`) at the top level and classifies the environment itself,
	 * so the keys from `$metadata` are spread directly into the body.
	 * Returns the unwrapped payload; the caller reads the token field out of it.
	 * ApiException propagates.
	 *
	 * `restricted_key` is added to the body only when given: the installation's
	 * registered restricted key, the proof the panel links the key's IP blacklist
	 * registration to the account with.
	 *
	 * @param array<string, mixed>  $metadata         Installation metadata ({@see \Durabl\Plugin\Service\InstallationMetadataService::gather()}), spread top-level into the request body.
	 * @param string                $restricted_key   Registered restricted key, or '' for none.
	 * @return array<string, mixed>
	 */
	public function exchange_oauth_token(
		string $code,
		string $verifier,
		string $redirect_url,
		string $plugin_instance_id,
		array $metadata,
		string $restricted_key = ''
	): array {
		$body = array(
			'code'               => $code,
			'code_verifier'      => $verifier,
			'redirect_uri'       => $redirect_url,
			'plugin_instance_id' => $plugin_instance_id,
		) + $metadata;
		// The proof of this installation's restricted key registration, sent server
		// to server only, never in the state or a redirect. The panel links the
		// registration to the account inside the exchange, so connecting creates
		// no second one.
		if ( '' !== $restricted_key ) {
			$body['restricted_key'] = $restricted_key;
		}

		$response = $this->client->post( '/oauth/token', $body, false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Revoke this installation upstream — the full connection teardown, antagonist
	 * of the OAuth connect. Fires `POST /plugin/v1/revoke` with the stored token and no
	 * body: the panel resolves the installation from the token, deletes it and
	 * clears the connected-domain link. Idempotent. ApiException propagates so the
	 * best-effort caller ({@see \Durabl\Plugin\Service\TrafficmindService::revoke()})
	 * decides whether to swallow it.
	 */
	public function revoke_connection(): void {
		$this->client->post_teardown( '/revoke', array() );
	}

	/**
	 * {@see self::revoke_connection()} under a token the site no longer stores: the
	 * repeat of a disconnect the panel did not confirm. A 401 answers that the panel
	 * no longer knows the token, which is what a revoke leaves behind.
	 */
	public function revoke_connection_as( string $token ): void {
		$this->client->post_as( $token, '/revoke', array() );
	}
}
