<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\IpBlacklistKeyLink;
use Durabl\Plugin\Access\LicenseSnapshot;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\PendingRevoke;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Exception\OAuthException;
use Durabl\Plugin\Installer\IpBlacklistRegistration;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\UrlUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the WordPress-install identity primitives the rest of the plugin
 * leans on when talking to the platform:
 *  - {@see self::OPTION_PLUGIN_INSTANCE_ID} — stable `wp_{hex}` id generated on
 *    activation. Identifies *this* install, not the customer / zone; publicly
 *    surfaced as `plugin_instance_id` for the new connection flow.
 *  - {@see self::TRANSIENT_CONNECTION_STATE} / {@see self::TRANSIENT_REDIRECT_URL}
 *    / {@see self::TRANSIENT_CODE_VERIFIER} — short-lived OAuth-style handshake
 *    state armed by {@see self::arm_handshake()} for the emailed-code connect.
 *    The panel echoes the state back on the verify answer to prove the answer
 *    is paired with our request. These are
 *    stored as **site** transients (network-scoped, like the identity they
 *    authenticate) with a {@see self::HANDSHAKE_TTL} expiry, so a handshake that
 *    is started but never completed evaporates on its own — and one started on any
 *    blog of a network resolves on any other. See
 *    {@see self::TRANSIENT_CONNECTION_STATE}.
 *
 * The site id is intentionally never cleared on deactivate/re-activate so
 * the install keeps the same identity across the plugin's lifecycle; the
 * handshake transients are replaced on an email-code start with no live
 * handshake, or one too close to its end for a resent code
 * (and expire after {@see self::HANDSHAKE_TTL}); an email-code resend otherwise
 * reuses the live one so the previous code stays redeemable. The persistent options are removed on
 * uninstall via the standard `durabl_%` sweep; the handshake transients
 * are wiped by {@see self::clear_oauth_handshake()} when a handshake resolves
 * and otherwise lapse on their own.
 */
class TrafficmindService {

	/**
	 * The panel's installation identity. **Network-scoped** ({@see NetworkOptions}):
	 * a subsite minting its own `plugin_instance_id` is a second installation on the
	 * panel — an orphan that has to be cleaned up by hand.
	 */
	public const OPTION_PLUGIN_INSTANCE_ID = DURABL_PREFIX . 'plugin_instance_id';

	/**
	 * Transient holding the one-time `state` for the in-flight handshake. The
	 * panel echoes it on the email-code verify answer, compared with `hash_equals`
	 * ({@see self::assert_handshake_state()}).
	 *
	 * Every handshake value below is a **site** transient (`*_site_transient`), not a
	 * per-blog one: the connection it authenticates is the network's (one installation
	 * token, one `plugin_instance_id`), and the panel's ownership probe can
	 * land on a different blog than the one that started the flow. There is no
	 * `is_multisite()` branch because WordPress needs none — the site-transient family
	 * falls through to `wp_options` on single-site, exactly as the network-option family
	 * does.
	 */
	public const TRANSIENT_CONNECTION_STATE = DURABL_PREFIX . 'connection_state';

	/**
	 * Transient holding the redirect URI this handshake was pushed with
	 * ({@see self::CALLBACK_ROUTE}); the token exchange presents it again.
	 */
	public const TRANSIENT_REDIRECT_URL = DURABL_PREFIX . 'redirect_url';

	/**
	 * One-shot nonce the panel fetches back off this site to prove we control the
	 * domain we claim (the ACME identifier-validation model, RFC 8555 §8 — OAuth
	 * has no such mechanism, and RFC 7591 §5 is explicit that client metadata is
	 * otherwise self-asserted). Published by {@see \Durabl\Plugin\Api\ConnectVerifyController}.
	 */
	public const TRANSIENT_CONNECT_NONCE = DURABL_PREFIX . 'connect_nonce';

	/**
	 * PKCE (RFC 7636) code verifier for the in-flight handshake. Kept
	 * server-side for the duration of the flow and never sent to the browser
	 * or the panel — only its SHA-256 `code_challenge` travels in the pushed
	 * authorization request, so a stolen `code` can't be redeemed without it.
	 */
	public const TRANSIENT_CODE_VERIFIER = DURABL_PREFIX . 'code_verifier';

	/**
	 * The `request_uri` the panel handed back for the in-flight handshake
	 * (RFC 9126). The email-code flow ({@see self::start_email_connect()},
	 * {@see self::verify_email_connect()}) posts it back to the panel so the
	 * connect is bound to the same pushed request. It also names the attempt
	 * the stored handshake belongs to ({@see self::clear_handshake_of()}).
	 */
	public const TRANSIENT_REQUEST_URI = DURABL_PREFIX . 'request_uri';

	/**
	 * The terms-of-service version the panel reported for this Durabl client
	 * with the pushed authorization request. Posted back on the email-code
	 * connect so the account's accepted terms are recorded at the version the
	 * plugin displayed.
	 */
	public const TRANSIENT_TERMS_VERSION = DURABL_PREFIX . 'connect_terms_version';

	/**
	 * Unix time the in-flight handshake stops being redeemable: the earlier of
	 * {@see self::HANDSHAKE_TTL} and the pushed request's `expires_in`, counted
	 * from the moment the handshake was armed. {@see self::start_email_connect()}
	 * reads it to decide whether a resend can still reuse the handshake.
	 */
	public const TRANSIENT_HANDSHAKE_EXPIRES = DURABL_PREFIX . 'connect_handshake_expires';

	/**
	 * SHA-256 of the lowercased email address the in-flight handshake was armed
	 * for, the key the panel counts addresses by. {@see self::start_email_connect()}
	 * reuses the handshake only for the same address; another address arms a
	 * fresh one.
	 */
	public const TRANSIENT_CONNECT_EMAIL = DURABL_PREFIX . 'connect_email';

	/**
	 * Lifetime of the handshake transients ({@see self::HANDSHAKE_TRANSIENTS}).
	 * A connect flow the user starts but never finishes self-destructs after
	 * this window, so a stale `state` / verifier can't linger to be paired with
	 * a later verify answer.
	 */
	private const HANDSHAKE_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * The shortest remaining handshake lifetime a resent code may be bound to —
	 * the lifetime of the code the panel emails. A resend with less left arms a
	 * fresh handshake, so the new code does not lapse with the old pushed
	 * request before the admin can enter it.
	 */
	private const RESEND_MIN_LIFETIME = 5 * MINUTE_IN_SECONDS;

	/**
	 * The `error.type` values of the panel's error envelope that the email-code
	 * connect acts on: a wrong or expired emailed code, a wrong authenticator
	 * code, a pushed authorization request the panel no longer knows, and a
	 * pushed authorization request that accepts no further email address.
	 */
	private const PANEL_INVALID_EMAIL_CODE       = 'invalid_email_code';
	private const PANEL_INVALID_TWO_FACTOR_CODE  = 'invalid_two_factor_code';
	private const PANEL_CONNECTION_REQUEST_GONE  = 'connection_request_gone';
	private const PANEL_CONNECT_EMAILS_EXHAUSTED = 'connect_emails_exhausted';

	/** Fixed prefix on the wire so consumers can recognise the shape. */
	private const ID_PREFIX = 'wp_';

	/** Hex chars from {@see random_bytes()} — 16 bytes → 32 hex → 128 bits. */
	private const ID_HEX_BYTES = 16;

	/** Random bytes behind the PKCE verifier — 32 bytes → 43-char base64url, the RFC 7636 minimum. */
	private const PKCE_VERIFIER_BYTES = 32;

	/**
	 * Transients that make up a single OAuth handshake — armed by
	 * {@see self::arm_handshake()} (with a {@see self::HANDSHAKE_TTL}
	 * expiry), validated by {@see self::verify_email_connect()}, and wiped the
	 * moment a handshake resolves either way ({@see self::clear_oauth_handshake()})
	 * so the next attempt starts from a blank slate.
	 *
	 * @var string[]
	 */
	private const HANDSHAKE_TRANSIENTS = array(
		self::TRANSIENT_CONNECTION_STATE,
		self::TRANSIENT_REDIRECT_URL,
		self::TRANSIENT_CODE_VERIFIER,
		self::TRANSIENT_CONNECT_NONCE,
		self::TRANSIENT_REQUEST_URI,
		self::TRANSIENT_TERMS_VERSION,
		self::TRANSIENT_HANDSHAKE_EXPIRES,
		self::TRANSIENT_CONNECT_EMAIL,
	);

	/**
	 * REST path the pushed `callback_path` and the token exchange's `redirect_uri`
	 * are built from. No route serves it: the panel never sends a browser there.
	 * The panel requires `callback_path` on the pushed authorization request,
	 * derives `redirect_uri` from it and compares the exchange's `redirect_uri`
	 * with that value exactly, so this path must not change.
	 */
	private const CALLBACK_ROUTE = 'durabl/oauth-callback';

	public const CONNECT_VERIFY_NAMESPACE = 'connect-verify/v1';
	public const CONNECT_VERIFY_REST_BASE = 'token';

	private const CONNECT_VERIFY_ROUTE = self::CONNECT_VERIFY_NAMESPACE . '/' . self::CONNECT_VERIFY_REST_BASE;

	/**
	 * The connection-status enum surfaced to the admin UI ({@see self::status()}).
	 * Stable string values shared with the frontend — do not rename.
	 */
	public const STATE_CONNECTED          = 'connected';
	public const STATE_DISCONNECTED       = 'disconnected';
	public const STATE_RECONNECT_REQUIRED = 'reconnect_required';
	public const STATE_DOMAIN_CONFLICT    = 'domain_conflict';
	public const STATE_SUSPICIOUS         = 'suspicious';

	/**
	 * The panel's `error.type` for a connect refused because the installation is
	 * still connected under another account. Wire value — the panel defines it.
	 */
	public const OWNER_CONFLICT_TYPE = 'installation_owned_by_another_account';

	/**
	 * The {@see OAuthException::$error_code} of that refusal, which the controller
	 * refines into the reason it answers with.
	 */
	public const OWNER_CONFLICT_ERROR = 'owned_by_another_account';

	/** Pause between two attempts of a disconnect that is retried in one request. */
	private const REVOKE_RETRY_PAUSE_SECONDS = 0.3;

	/** @var PlatformConnection */
	private $connection;
	/** @var InstallationMetadataService */
	private $metadata;
	/** @var LicenseService */
	private $license;

	public function __construct(
		PlatformConnection $connection,
		InstallationMetadataService $metadata,
		LicenseService $license
	) {
		$this->connection = $connection;
		$this->metadata   = $metadata;
		$this->license    = $license;
	}

	/**
	 * Generate + persist the site id on activation.
	 * {@see NetworkOptions::claim()} is create-only, so a re-activation never
	 * overwrites it — and it un-primes, which matters here because
	 * activation runs the network copy-up first.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_PLUGIN_INSTANCE_ID, self::generate_plugin_instance_id(), true );
	}

	/**
	 * Return the site id, generating + storing one if the option somehow
	 * went missing post-activation (e.g. manual `delete_option` in admin).
	 */
	public static function get(): string {
		$id = (string) NetworkOptions::get( self::OPTION_PLUGIN_INSTANCE_ID, '' );
		if ( '' !== $id ) {
			return $id;
		}

		// `claim()`, not `add()`: two concurrent mints on a network would each get their
		// own id back, and a second id is a second installation on the panel. Autoloaded
		// — read on every connection-status check.
		return (string) NetworkOptions::claim(
			self::OPTION_PLUGIN_INSTANCE_ID,
			self::generate_plugin_instance_id(),
			true
		)['value'];
	}

	/**
	 * Stable, non-secret identifier of *this* WordPress install, surfaced under
	 * the name the rest of the connection flow and the service speak:
	 * `plugin_instance_id`. It is an alias over the existing `durabl_plugin_instance_id`
	 * option (same value the panel already receives as `plugin_instance_id` in the OAuth
	 * flow), so reusing it keeps any eventual migration seamless.
	 *
	 * Stability contract:
	 *  - never regenerated between requests;
	 *  - survives connect/reconnect (the token rotates, the instance id does not);
	 *  - never cleared on deactivate/re-activate (see create_defaults() — add_option);
	 *  - NON-SECRET: may travel in the connect URL (it already does, as `plugin_instance_id`),
	 *    but MUST NOT be used as a credential / auth header.
	 */
	public static function plugin_instance_id(): string {
		return self::get();
	}

	/**
	 * The installation connection-status surface for the admin UI — the resolved
	 * {@see self::STATE_CONNECTED} enum plus the raw signals it derives from. A
	 * read-model composed locally from the Access-layer state ({@see AccessGate::connected()}
	 * + {@see InstallationTokenState::reconnect_required()} + {@see InstallationState});
	 * it never performs a synchronous health-check — the heartbeat updates the
	 * persisted signals asynchronously ({@see \Durabl\Plugin\Plugin::handle_heartbeat()}).
	 * Static so the container-less {@see \Durabl\Plugin\Admin\Admin} bootstrap
	 * and {@see \Durabl\Plugin\Api\InstallationStatusController} can share it.
	 *
	 * Connection state is derived as:
	 * - connected: `connected && ! reconnect_required`;
	 * - reconnect_required: `connected && reconnect_required`;
	 * - disconnected: `! connected`.
	 *
	 * `sync_age` and `awaiting_first_sync` are {@see InstallationState::sync_age()} and
	 * {@see InstallationState::awaiting_first_sync()}.
	 *
	 * `domain_linked` rides along because it is not a second connection signal but
	 * the **mode selector**: it is what {@see \Durabl\Plugin\Api\AICrawlersController::update_status()}
	 * branches on, so it decides whether a write lands in the local blocked-crawler
	 * list this plugin enforces or in the zone the edge enforces. A screen that has
	 * to tell the operator what a block will actually do — Crawl Control's reserved
	 * unnamed-bot row, whose local enforcement exempts WP-Cron and whose upstream
	 * enforcement does not — cannot answer that from `connected` alone.
	 *
	 * `account_email` is personal data, so only a network administrator gets it:
	 * the header showing it is also on Login Security, which every role can open.
	 *
	 * `may_be_copy` is the conservative destructive-action refusal signal: a connected
	 * site with a missing, malformed or mismatching address hash cannot establish
	 * ownership ({@see InstallationTokenState::ownership_unproven()}). It is not proof
	 * that the site was copied and applies on every supported WordPress version.
	 *
	 * `pending_revoke` is {@see PendingRevoke::summary()}: a disconnect the panel did not
	 * confirm, which the site retries and the administrator can retry.
	 *
	 * @return array{state:string, connected:bool, domain_linked:bool, reconnect_required:bool, domain_conflict:bool, suspicious:bool, last_sync:?string, sync_age:?int, awaiting_first_sync:bool, account_email:string, may_be_copy:bool, pending_revoke:array{pending:bool, can_retry:bool, gave_up:bool, since:?int, attempts:int}}
	 */
	public static function status(): array {
		$connected          = AccessGate::connected();
		$reconnect_required = InstallationTokenState::reconnect_required();
		$domain_conflict    = InstallationState::domain_conflict();
		$suspicious         = InstallationState::suspicious();
		$account_email      = InstallationState::account_email();

		return array(
			'state'               => self::resolve_state( $connected, $reconnect_required, $domain_conflict, $suspicious ),
			'connected'           => $connected,
			'domain_linked'       => AccessGate::domain_linked(),
			'reconnect_required'  => $reconnect_required,
			'domain_conflict'     => $domain_conflict,
			'suspicious'          => $suspicious,
			'last_sync'           => InstallationState::last_sync(),
			'sync_age'            => InstallationState::sync_age(),
			'awaiting_first_sync' => InstallationState::awaiting_first_sync(),
			'account_email'       => '' !== $account_email && Scope::permitted( Scope::NETWORK ) ? $account_email : '',
			'may_be_copy'         => $connected && InstallationTokenState::ownership_unproven(),
			'pending_revoke'      => PendingRevoke::summary(),
		);
	}

	private static function resolve_state( bool $connected, bool $reconnect, bool $conflict, bool $suspicious ): string {
		if ( ! $connected ) {
			return self::STATE_DISCONNECTED;
		}
		if ( $reconnect ) {
			return self::STATE_RECONNECT_REQUIRED;
		}
		if ( $conflict ) {
			return self::STATE_DOMAIN_CONFLICT;
		}
		if ( $suspicious ) {
			return self::STATE_SUSPICIOUS;
		}

		return self::STATE_CONNECTED;
	}

	/**
	 * Arm a fresh connection handshake: mint `state`, the PKCE `code_verifier`
	 * and the ownership `nonce`, push the authorization request (RFC 9126) and
	 * persist the handshake ({@see self::HANDSHAKE_TTL}): the pushed
	 * `request_uri`, the `terms_version` a Durabl client receives with it,
	 * `state`, the verifier, the redirect URL, the hash of the email address it
	 * is armed for ({@see self::TRANSIENT_CONNECT_EMAIL}) and the moment it
	 * stops being redeemable ({@see self::TRANSIENT_HANDSHAKE_EXPIRES}).
	 *
	 * A handshake belongs to the attempt whose `request_uri` is stored
	 * ({@see self::clear_handshake_of()}). Arming therefore first removes the
	 * stored `request_uri`, so a clear by the previous attempt changes nothing
	 * from then on, and writes its own values only once the panel answered,
	 * `request_uri` first. Before the push only the nonce is stored, since the
	 * panel's synchronous ownership probe reads it. A handshake another arm
	 * wrote over while this one was written is cleared and refused, so no
	 * mixed handshake is left for a resend to reuse.
	 *
	 * No `redirect_uri` is pushed: the panel derives it from `home_url` and the
	 * pushed `callback_path`, and {@see UrlUtil::relative_route()} keeps the two
	 * in step so the exact match at the token exchange (RFC 6749 §10.6) holds.
	 * `home_url`, not `site_url`, because `rest_url()` builds on `home_url()`;
	 * the two differ on a "Give WordPress its own directory" install.
	 *
	 * A failed push removes the nonce it stored, and a value that cannot be
	 * persisted after the push clears this handshake alone.
	 *
	 * @param string $email_hash {@see self::email_hash()} of the address the code is sent to.
	 * @return array{request_uri: string, terms_version: string}
	 * @throws OAuthException When entropy or persistence fails (500), the panel
	 *                        refuses the push (its 4xx status), it cannot be
	 *                        reached or answers 5xx (502), or another arm wrote
	 *                        over this handshake (409).
	 */
	private function arm_handshake( string $email_hash ): array {
		try {
			$state    = bin2hex( random_bytes( self::ID_HEX_BYTES ) );
			$verifier = self::base64url( random_bytes( self::PKCE_VERIFIER_BYTES ) );
			$nonce    = bin2hex( random_bytes( self::ID_HEX_BYTES ) );
		} catch ( \Exception $e ) {
			Logger::log_error(
				'Failed to generate the Trafficmind OAuth state.',
				array( 'message' => $e->getMessage() )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), 500 );
		}

		$armed_at           = time();
		$challenge          = self::base64url( hash( 'sha256', $verifier, true ) );
		$redirect_url       = self::handshake_rest_url( self::CALLBACK_ROUTE );
		$plugin_instance_id = self::get();
		$metadata           = $this->metadata->gather();

		delete_site_transient( self::TRANSIENT_REQUEST_URI );
		delete_site_transient( self::TRANSIENT_HANDSHAKE_EXPIRES );

		$this->persist_handshake( self::TRANSIENT_CONNECT_NONCE, $nonce, 'Failed to persist the Trafficmind connect nonce.' );

		try {
			$pushed = $this->connection->push_authorization_request(
				array(
					'client_id'             => $plugin_instance_id,
					'site_url'              => (string) ( $metadata['site_url'] ?? '' ),
					'home_url'              => (string) ( $metadata['home_url'] ?? '' ),
					'callback_path'         => UrlUtil::relative_route( $redirect_url ),
					'verify_path'           => self::connect_verify_path(),
					'nonce'                 => $nonce,
					'code_challenge'        => $challenge,
					'code_challenge_method' => 'S256',
					'state'                 => $state,
				)
			);
		} catch ( ApiException $e ) {
			$this->forget_nonce( $nonce );
			$status = $e->is_upstream_unavailable() ? 502 : $e->status;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), $status );
		}

		$request_uri = (string) ( $pushed['request_uri'] ?? '' );
		if ( '' === $request_uri ) {
			$this->forget_nonce( $nonce );
			Logger::log_error( 'Trafficmind pushed authorization request returned no request_uri.' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), 502 );
		}

		// `terms_version` is omitempty panel-side and only Durabl clients receive
		// one; absent on an older panel means the verify posts nothing back.
		$terms_version = (string) ( $pushed['terms_version'] ?? '' );

		$lifetime   = self::HANDSHAKE_TTL;
		$expires_in = (int) ( $pushed['expires_in'] ?? 0 );
		if ( $expires_in > 0 ) {
			$lifetime = min( $lifetime, $expires_in );
		}

		try {
			$this->persist_handshake( self::TRANSIENT_REQUEST_URI, $request_uri, 'Failed to persist the Trafficmind request URI.' );
			$this->persist_handshake( self::TRANSIENT_CONNECTION_STATE, $state, 'Failed to persist the Trafficmind OAuth connection state.' );
			$this->persist_handshake( self::TRANSIENT_CODE_VERIFIER, $verifier, 'Failed to persist the Trafficmind PKCE code verifier.' );
			$this->persist_handshake( self::TRANSIENT_REDIRECT_URL, $redirect_url, 'Failed to persist the Trafficmind OAuth redirect URL.' );
			$this->persist_handshake( self::TRANSIENT_CONNECT_EMAIL, $email_hash, 'Failed to persist the Trafficmind connect email hash.' );
			if ( '' !== $terms_version ) {
				$this->persist_handshake( self::TRANSIENT_TERMS_VERSION, $terms_version, 'Failed to persist the Trafficmind terms version.' );
			} else {
				delete_site_transient( self::TRANSIENT_TERMS_VERSION );
			}
			$this->persist_handshake( self::TRANSIENT_HANDSHAKE_EXPIRES, (string) ( $armed_at + $lifetime ), 'Failed to persist the Trafficmind handshake expiry.' );
		} catch ( OAuthException $e ) {
			$this->clear_handshake_of( $request_uri );
			throw $e;
		}

		$stored = array(
			self::stored_now( self::TRANSIENT_REQUEST_URI ),
			self::stored_now( self::TRANSIENT_CONNECTION_STATE ),
			self::stored_now( self::TRANSIENT_CODE_VERIFIER ),
			self::stored_now( self::TRANSIENT_CONNECT_EMAIL ),
		);
		if ( array( $request_uri, $state, $verifier, $email_hash ) !== $stored ) {
			// Another arm wrote over part of this handshake: neither could be verified.
			$this->clear_handshake_of( $request_uri );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), 409 );
		}

		return array(
			'request_uri'   => $request_uri,
			'terms_version' => $terms_version,
		);
	}

	/**
	 * Start the password-less connect: use the in-flight handshake, or arm a
	 * new one when none exists ({@see self::arm_handshake()} — `state`, PKCE
	 * verifier, ownership nonce, the pushed `request_uri`), then
	 * ask the panel to email a 6-digit code to `$email`
	 * (`POST /plugin/v1/oauth/connect/email-code`). The panel answers
	 * `{ email_timer }`, identically for an existing account and for a fresh
	 * registration — which of the two the address belongs to is resolved on the
	 * panel at the verify step, so this call discloses no account existence.
	 *
	 * The call carries `consented: true` / `terms_accepted: true` and the
	 * `terms_version` the panel reported for this Durabl client: every screen
	 * that offers this step shows the Terms of Service line beside the email
	 * field, and continuing is the consent.
	 *
	 * A send reuses the in-flight handshake only when it was armed for the same
	 * address and has at least {@see self::RESEND_MIN_LIFETIME} left; another
	 * address, less time left or no recorded expiry arms a fresh handshake, so
	 * every address gets its own pushed request and the resent code stays
	 * redeemable. Only a failed attempt on a freshly armed handshake is
	 * cleared; a refused resend on a reused one leaves the previous code and
	 * its handshake redeemable. When the panel answers that the reused pushed
	 * request is gone (`connection_request_gone`), the handshake is cleared and
	 * the send is retried once by the same rule. When the panel answers that
	 * the pushed request accepts no further address
	 * (`connect_emails_exhausted`), the handshake is cleared without a retry,
	 * so the next send arms a fresh one. Every clear here is the send's own
	 * handshake ({@see self::clear_handshake_of()}).
	 *
	 * @return array{email_timer: int}
	 * @throws OAuthException When the email is invalid (422, `invalid_email`),
	 *                        or the panel refuses the call — its own message
	 *                        and status for a 4xx that carries the panel's
	 *                        envelope (`invalid_email` when the refusal names
	 *                        the email field), a fixed sentence and 502 for a
	 *                        transport failure or a panel 5xx.
	 */
	public function start_email_connect( string $email, string $country = '' ): array {
		$email = trim( $email );
		if ( '' === $email || false === is_email( $email ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Enter a valid email address', 'durabl' ), 422, 'invalid_email' );
		}

		$email_hash = self::email_hash( $email );
		$handshake  = $this->reusable_handshake( $email_hash );

		try {
			try {
				$response = $this->send_email_code( $email, $email_hash, $handshake, $country );
			} catch ( ApiException $e ) {
				if ( null === $handshake || self::PANEL_CONNECTION_REQUEST_GONE !== $e->type ) {
					throw $e;
				}
				// The panel no longer knows the reused pushed request: clear the
				// handshake and send once more by the same rule.
				$this->clear_handshake_of( $handshake['request_uri'] );
				$response = $this->send_email_code( $email, $email_hash, $this->reusable_handshake( $email_hash ), $country );
			}
		} catch ( ApiException $e ) {
			$error_code = self::refuses_email( $e ) ? 'invalid_email' : '';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::connect_refused( $e, __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), $error_code );
		}

		return array(
			'email_timer' => (int) ( $response['email_timer'] ?? 0 ),
		);
	}

	/**
	 * The in-flight handshake a send to the address with `$email_hash` may
	 * reuse, or null when a fresh one must be armed. The handshake transients
	 * are read once, so the decision and the values posted come from the same
	 * snapshot.
	 *
	 * @return array{request_uri: string, terms_version: string}|null
	 */
	private function reusable_handshake( string $email_hash ): ?array {
		$request_uri   = (string) get_site_transient( self::TRANSIENT_REQUEST_URI );
		$expires_at    = (int) get_site_transient( self::TRANSIENT_HANDSHAKE_EXPIRES );
		$armed_for     = (string) get_site_transient( self::TRANSIENT_CONNECT_EMAIL );
		$terms_version = (string) get_site_transient( self::TRANSIENT_TERMS_VERSION );

		if ( '' === $request_uri || $expires_at - time() < self::RESEND_MIN_LIFETIME || $armed_for !== $email_hash ) {
			return null;
		}

		return array(
			'request_uri'   => $request_uri,
			'terms_version' => $terms_version,
		);
	}

	/**
	 * SHA-256 of the trimmed, lowercased email address: the key the panel
	 * counts the addresses of one pushed request by.
	 */
	private static function email_hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Ask the panel to email the connect code, bound to the reusable handshake
	 * or, when there is none, to a freshly armed one. A failed send clears a
	 * freshly armed handshake and keeps a reused one, so the previous code
	 * stays redeemable, unless the panel accepts no further address for it
	 * (`connect_emails_exhausted`): then the next send arms a fresh one.
	 *
	 * @param array{request_uri: string, terms_version: string}|null $handshake {@see self::reusable_handshake()}.
	 * @param string                                                 $country   The buyer's country from the Plans checkout, '' for none.
	 * @return array<string, mixed> The panel's answer.
	 * @throws ApiException   When the panel refuses the send or cannot be reached.
	 * @throws OAuthException When a fresh handshake cannot be armed.
	 */
	private function send_email_code( string $email, string $email_hash, ?array $handshake, string $country = '' ): array {
		$fresh = null === $handshake;
		if ( null === $handshake ) {
			$handshake = $this->arm_handshake( $email_hash );
		}

		$body = array(
			'email'          => $email,
			'request_uri'    => $handshake['request_uri'],
			'client_id'      => self::plugin_instance_id(),
			'consented'      => true,
			'terms_accepted' => true,
			'terms_version'  => $handshake['terms_version'],
		);
		// A new account is billed in the currency of the buyer's country.
		if ( '' !== $country ) {
			$body['country'] = $country;
		}

		try {
			return $this->connection->send_connect_email_code( $body );
		} catch ( \Throwable $e ) {
			if ( $fresh || ( $e instanceof ApiException && self::PANEL_CONNECT_EMAILS_EXHAUSTED === $e->type ) ) {
				$this->clear_handshake_of( $handshake['request_uri'] );
			}
			throw $e;
		}
	}

	/**
	 * Hand out the in-flight connect nonce and immediately consume it, making the
	 * public endpoint genuinely one-shot.
	 *
	 * The nonce is only needed for the panel's single probe, so keeping it readable
	 * for the rest of the handshake window buys nothing and lets any Internet
	 * client sample it — the precondition for replaying it in someone else's pushed
	 * request. Consuming on serve narrows that to one read.
	 *
	 * Losing the race is graceful: the panel's probe then reads nothing, records
	 * `verified: false`, and the connect continues behind the consent screen.
	 */
	public function consume_connect_nonce(): string {
		$nonce = (string) get_site_transient( self::TRANSIENT_CONNECT_NONCE );
		if ( '' !== $nonce ) {
			delete_site_transient( self::TRANSIENT_CONNECT_NONCE );
		}

		return $nonce;
	}

	/**
	 * Remove the stored nonce while it is still `$nonce`, the one a failed push
	 * left behind; a nonce stored since belongs to another attempt.
	 */
	private function forget_nonce( string $nonce ): void {
		if ( self::stored_now( self::TRANSIENT_CONNECT_NONCE ) === $nonce ) {
			delete_site_transient( self::TRANSIENT_CONNECT_NONCE );
		}
	}

	private static function connect_verify_path(): string {
		return UrlUtil::relative_route( self::handshake_rest_url( self::CONNECT_VERIFY_ROUTE ) );
	}

	/**
	 * Absolute REST URL of a handshake route, on the **main site**.
	 *
	 * The panel derives both the redirect URI and the ownership probe from the
	 * `home_url` we push — the *network's* on multisite, see
	 * {@see InstallationMetadataService::gather()} — plus the path we push. A path taken
	 * from whichever blog started the connect would then be resolved against a different
	 * blog's host, so the probe would land on a route that either does not exist
	 * (subfolder network) or belongs to another blog (subdomain network). Every blog
	 * serves the verify route and the handshake state is network-scoped, so the main
	 * site's copy is a valid target for a flow started anywhere in the network.
	 *
	 * No `is_multisite()` branch: `get_main_site_id()` answers 1 on single-site and
	 * `get_rest_url()` ignores a blog id there, so this is `rest_url()` unchanged.
	 */
	private static function handshake_rest_url( string $route ): string {
		return get_rest_url( Network::main_site_id(), $route );
	}

	/**
	 * The values of the in-flight handshake, read once. A call that asks the
	 * panel about the handshake reads them before the call and uses only this
	 * snapshot afterwards, so a handshake armed while the panel answers is
	 * never paired with the answer to the previous one.
	 *
	 * @return array{request_uri: string, state: string, verifier: string, redirect_url: string} '' for a value that is not stored.
	 */
	private function read_handshake(): array {
		return array(
			'request_uri'  => (string) get_site_transient( self::TRANSIENT_REQUEST_URI ),
			'state'        => (string) get_site_transient( self::TRANSIENT_CONNECTION_STATE ),
			'verifier'     => (string) get_site_transient( self::TRANSIENT_CODE_VERIFIER ),
			'redirect_url' => (string) get_site_transient( self::TRANSIENT_REDIRECT_URL ),
		);
	}

	/**
	 * Whether the stored handshake is still the one pushed as `$request_uri`.
	 * False once it lapsed, was cleared or was replaced by a newer one.
	 */
	private function is_current_handshake( string $request_uri ): bool {
		return '' !== $request_uri && self::stored_now( self::TRANSIENT_REQUEST_URI ) === $request_uri;
	}

	/**
	 * A handshake value as stored now, '' when absent. WordPress caches a site
	 * transient for the rest of the request once it was read or written, so a
	 * plain read answers what this request last saw and never another attempt's
	 * write or delete. Every ownership comparison reads through here
	 * ({@see NetworkOptions::forget_site_transient()}).
	 */
	private static function stored_now( string $transient ): string {
		NetworkOptions::forget_site_transient( $transient );

		return (string) get_site_transient( $transient );
	}

	/**
	 * Clear the handshake pushed as `$request_uri`, and only that one: a
	 * handshake armed since, or being armed, belongs to another attempt and
	 * stays ({@see self::arm_handshake()}). The stored `request_uri` is
	 * compared just before the clear, so an arm that starts in between loses
	 * what it stored so far: during the push its nonce, and the panel records
	 * the attempt as unverified; during its writes the handshake, and its arm
	 * is refused.
	 */
	private function clear_handshake_of( string $request_uri ): void {
		if ( $this->is_current_handshake( $request_uri ) ) {
			$this->clear_oauth_handshake();
		}
	}

	/**
	 * Compare the `state` the panel answered with against the one the handshake
	 * was armed with ({@see self::read_handshake()}) — `hash_equals` so a
	 * mismatch can't be probed by timing. A handshake without a state never
	 * matches, and neither does an answer without one.
	 *
	 * A mismatch must NOT clear the handshake: a forged or stale `state` would
	 * otherwise be able to wipe a legitimate concurrent connect attempt.
	 *
	 * @param array{state: string} $handshake {@see self::read_handshake()}.
	 * @param string               $state     The `state` of the panel's answer ({@see self::string_field()}).
	 * @throws OAuthException When the state can't be verified (403).
	 */
	private function assert_handshake_state( array $handshake, string $state ): void {
		if ( '' === $handshake['state'] || ! hash_equals( $handshake['state'], $state ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'The connection could not be verified. Please start connecting again.', 'durabl' ), 403 );
		}
	}

	/**
	 * A field of the panel's answer when it is a string, '' otherwise. A value
	 * of another type is never cast: it reads as absent.
	 *
	 * @param array<string, mixed> $answer
	 */
	private static function string_field( array $answer, string $field ): string {
		$value = $answer[ $field ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Finish a verified handshake: require its PKCE `code_verifier`,
	 * exchange the one-time `$code` for the installation token, persist the
	 * credential + the connection state it establishes, and fire the
	 * license-activated side effects — then tear the handshake down on every
	 * outcome, so a spent or failed code can't be replayed and the next
	 * connection attempt starts from a blank slate. Only the handshake the
	 * code was issued for is torn down ({@see self::clear_handshake_of()}).
	 *
	 * Called by the password-less email-code flow
	 * ({@see self::verify_email_connect()}) once the panel's `state` matches.
	 *
	 * @param array{request_uri: string, verifier: string, redirect_url: string} $handshake {@see self::read_handshake()}, read before the panel was asked for the code.
	 * @return array{token: string, linked: bool, email: string} The credentials the exchange established.
	 * @throws OAuthException When the handshake has no verifier (403), the exchange is refused (its 4xx status), or the panel cannot be reached or answers 5xx (502).
	 */
	private function complete_connection( string $code, array $handshake ): array {
		try {
			if ( '' === $handshake['verifier'] ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new OAuthException( __( 'The connection could not be verified. Please start connecting again.', 'durabl' ), 403 );
			}

			try {
				$credentials = $this->exchange_code_for_credentials( $code, $handshake );
			} catch ( ApiException $e ) {
				// Upstream rejected the exchange — an external failure, surfaced to
				// the admin via the controller, not logged as a plugin fault.
				$status = $e->is_upstream_unavailable() ? 502 : $e->status;
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new OAuthException( __( 'Could not complete the connection with Trafficmind. Please try again.', 'durabl' ), $status, self::OWNER_CONFLICT_TYPE === $e->type ? self::OWNER_CONFLICT_ERROR : '' );
			}

			// Failures recorded while disconnected are never shared.
			if ( ! AccessGate::connected() ) {
				LoginFailuresReporter::skip_recorded();
			}

			InstallationTokenState::store( $credentials['token'] );
			InstallationTokenState::store_home_url();
			InstallationTokenState::clear_reconnect_required();
			// A new connection settles whatever an earlier unconfirmed disconnect
			// left the registration in.
			IpBlacklistKeyLink::clear_unlink_unconfirmed();
			// The old token is moot, and repeating its revoke would delete the new one.
			PendingRevoke::clear();
			IpBlacklistKeyLink::mark_linked( $credentials['linked'] );
			InstallationState::reset_flags();
			InstallationState::touch_connected_at();
			InstallationState::store_account_email( $credentials['email'] );
			ActionLogsShipper::reset_cursors();
			// On a network the hourly ticks share one send window, so drop it first —
			// otherwise this one-off ping is suppressed and a site that just connected
			// waits up to Heartbeat::LEASE_SECONDS for its first sync.
			Heartbeat::release_network_lease();
			wp_schedule_single_event( time(), Heartbeat::HEARTBEAT_HOOK );

			Logger::log_info( 'Trafficmind connection established.' );

			// Connecting is now the only way a credential lands locally, so this is
			// where the "credential available" side effects fire (e.g. scheduled
			// file installers re-arm — see AbstractScheduledFileInstaller).
			do_action( LicenseService::LICENSE_ACTIVATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

			return $credentials;
		} finally {
			$this->clear_handshake_of( $handshake['request_uri'] );
		}
	}

	/**
	 * Check the emailed connect code and, on success, finish the connection
	 * without ever leaving wp-admin (the password-less flow's second half).
	 *
	 * Posts `{ email, code, request_uri, client_id, two_factor_code }`
	 * to `POST /plugin/v1/oauth/connect/verify` — `two_factor_code` only after
	 * the panel asked for the account's second factor. Three outcomes:
	 *  - `{ two_factor_required: true }`: the account has TOTP 2FA and no
	 *    second factor was sent. Returned as is, WITHOUT touching the
	 *    handshake — the email code stays redeemable and the retry arms
	 *    nothing new.
	 *  - `{ code, state }`: the one-time connection code. `state` is validated
	 *    against the handshake's ({@see self::assert_handshake_state()}), and
	 *    the connection completes through {@see self::complete_connection()}
	 *    (PKCE exchange, token persist, heartbeat, license-activated hook,
	 *    handshake teardown).
	 *  - a refusal carrying the panel's own sentence. Mapped to an
	 *    OAuthException with the panel's message and status; the panel's
	 *    `error.type` names the REST error code for a refused code
	 *    ({@see self::code_refusal()}) and decides whether the handshake ends
	 *    (`connection_request_gone` only).
	 *
	 * The handshake is read once, before the panel is asked
	 * ({@see self::read_handshake()}): the answer is checked against that
	 * snapshot and exchanged with its values, and only that handshake is cleared.
	 *
	 * @return array{account_email: string}|array{two_factor_required: true}
	 * @throws OAuthException When the panel refuses the call (its 4xx status and
	 *                        message), the state can't be verified (403), or
	 *                        the panel cannot be reached or answers 5xx (502).
	 */
	public function verify_email_connect( string $email, string $code, string $two_factor_code = '' ): array {
		$handshake   = $this->read_handshake();
		$request_uri = $handshake['request_uri'];
		if ( '' === $request_uri ) {
			// The handshake lapsed ({@see self::HANDSHAKE_TTL}) or a previous
			// attempt consumed it — posting an empty request_uri would only earn
			// the panel's validation refusal, which says nothing actionable.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'The connection session has expired. Please request a new code.', 'durabl' ), 400 );
		}

		try {
			$response = $this->connection->verify_connect_email_code(
				array(
					'email'           => trim( $email ),
					'code'            => trim( $code ),
					'request_uri'     => $request_uri,
					'client_id'       => self::plugin_instance_id(),
					'two_factor_code' => trim( $two_factor_code ),
				)
			);
		} catch ( ApiException $e ) {
			// Only a pushed request the panel no longer knows ends the handshake:
			// the email code is bound to it, so a retry could only fail again, and
			// the admin requests a new code. Every other refusal (a wrong, expired
			// or reused code, a closed account, a rate limit, a transport failure)
			// keeps it, so the retry posts the same request_uri.
			if ( self::PANEL_CONNECTION_REQUEST_GONE === $e->type ) {
				$this->clear_handshake_of( $request_uri );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::connect_refused( $e, __( 'Could not complete the connection with Trafficmind. Please try again.', 'durabl' ), self::code_refusal( $e ) );
		}

		if ( true === ( $response['two_factor_required'] ?? null ) ) {
			return array( 'two_factor_required' => true );
		}

		$this->assert_handshake_state( $handshake, self::string_field( $response, 'state' ) );

		$credentials = $this->complete_connection( self::string_field( $response, 'code' ), $handshake );

		return array( 'account_email' => $credentials['email'] );
	}

	/**
	 * Map a refused email-code connect call to the OAuthException the
	 * controller answers with.
	 *
	 * A 4xx that carries the panel's own JSON envelope keeps the panel's
	 * crafted sentence — for a 422 validation refusal the field details (which
	 * say what was wrong) take precedence over the generic "Validation error"
	 * headline — and `$error_code`. A 4xx without the envelope (an
	 * intermediary's page in front of the panel) keeps its status and answers
	 * with the caller's fixed sentence. A transport failure or a panel 5xx
	 * answers with the fixed sentence and 502, the status the controller maps
	 * onto an upstream answer, so a cURL diagnostic never reaches the operator.
	 *
	 * @param string $fallback   Fixed sentence for a failure that is not the panel's own refusal.
	 * @param string $error_code REST error code for the panel's own refusal; '' for the route's.
	 */
	private static function connect_refused( ApiException $e, string $fallback, string $error_code = '' ): OAuthException {
		if ( ! $e->is_upstream_unavailable() && null !== $e->body ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			return new OAuthException( ( 422 === $e->status ? $e->details_message() : null ) ?? $e->getMessage(), $e->status, $error_code );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		return new OAuthException( $fallback, $e->is_upstream_unavailable() ? 502 : $e->status );
	}

	/**
	 * Whether the panel refused the email address itself: a 422 whose envelope
	 * names the `email` field among its details. The route's other 422
	 * refusals name `terms_accepted` or `terms_version`.
	 */
	private static function refuses_email( ApiException $e ): bool {
		$details = $e->body['error']['details'] ?? null;
		if ( 422 !== $e->status || ! is_array( $details ) ) {
			return false;
		}

		foreach ( $details as $detail ) {
			if ( is_array( $detail ) && 'email' === ( $detail['field'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The REST error code for the panel's refusal of a code: `invalid_code` for
	 * a wrong or expired emailed code, `invalid_two_factor_code` for a wrong
	 * authenticator code, and '' for any other refusal.
	 */
	private static function code_refusal( ApiException $e ): string {
		switch ( $e->type ) {
			case self::PANEL_INVALID_EMAIL_CODE:
				return 'invalid_code';
			case self::PANEL_INVALID_TWO_FACTOR_CODE:
				return 'invalid_two_factor_code';
			default:
				return '';
		}
	}

	/**
	 * Wipe every handshake transient ({@see self::HANDSHAKE_TRANSIENTS}) so a
	 * resolved or failed handshake can't be replayed and the next connection
	 * attempt starts from a blank slate. It wipes whichever handshake is stored,
	 * so the disconnect calls it directly; every connect step clears through
	 * {@see self::clear_handshake_of()}. The authorization code is never
	 * persisted; it only lives for the duration of the request.
	 */
	public function clear_oauth_handshake(): void {
		foreach ( self::HANDSHAKE_TRANSIENTS as $transient ) {
			delete_site_transient( $transient );
		}
	}

	/**
	 * Disconnect the install: free the seat, revoke the connection upstream, then
	 * drop the stored credentials + any in-flight handshake so the plugin falls
	 * back to local mode. Invoked by the user via the REST controller and on
	 * uninstall ({@see \Durabl\Plugin\Lifecycle\Uninstaller}).
	 *
	 * Both upstream calls run first, while the installation token is still present
	 * (the panel resolves what to release from it), and both are best-effort —
	 * failures are swallowed and logged so the local teardown always proceeds and
	 * the plugin never gets stuck connected because the network was down:
	 *  1. {@see LicenseService::deactivate_license()} frees the seat this install
	 *     claimed. Every seat operation is token-gated, so it must happen here,
	 *     before the token is dropped — otherwise a disconnected site could never
	 *     release its seat and it would sit stranded on the subscription.
	 *  2. {@see PlatformConnection::revoke_connection()} deletes the token and
	 *     clears the connected-domain link, so the installation shows disconnected.
	 *     The panel unlinks a linked IP blacklist registration in the same step; when
	 *     that call fails the unlink is recorded as unconfirmed, never as done.
	 *
	 * The domain registration itself is left intact upstream — its status is
	 * subscription-governed and the plugin never touches it.
	 *
	 * @param int        $attempts   How many times the revoke call is tried while the panel
	 *                               cannot be reached; the uninstall asks for several.
	 * @param float|null $give_up_at `microtime( true )` after which no new attempt starts.
	 * @return bool Whether the panel confirmed the disconnect. `false` is not always
	 *              retried: only a site that proves it owns the connection keeps the
	 *              token ({@see PendingRevoke::record()}); any other, the uninstall of a
	 *              copy included, ends with no record and nothing left to repeat.
	 */
	public function revoke( int $attempts = 1, ?float $give_up_at = null ): bool {
		// Read before the credential goes: a retry needs the token, and a site that
		// cannot prove it owns the connection must never keep it for one.
		$token = InstallationTokenState::token();
		$owned = '' !== $token && ! InstallationTokenState::ownership_unproven();

		try {
			$this->license->deactivate_license();
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Trafficmind revoke: freeing the license seat failed.',
				array( 'message' => $e->getMessage() )
			);
		}

		$confirmed = true;
		$failure   = $this->repeat_while_unreachable(
			function (): void {
				$this->connection->revoke_connection();
			},
			$attempts,
			$give_up_at
		);
		if ( null !== $failure ) {
			Logger::log_error(
				'Trafficmind revoke: upstream teardown failed.',
				array( 'message' => $failure->getMessage() )
			);
			// The panel unlinks the IP blacklist registration in the same
			// transaction as the revoke, so a failed revoke may leave it linked —
			// and the key then still charged by the account's policy. That is
			// reported, never presented as done, and nothing re-registers.
			if ( IpBlacklistKeyLink::linked() ) {
				IpBlacklistKeyLink::mark_unlink_unconfirmed();
			}
			// A 401 says the panel no longer knows the token, so there is nothing
			// left to repeat; any other failure leaves it active there.
			if ( ! ( $failure instanceof ApiException && 401 === $failure->status ) ) {
				$confirmed = false;
				if ( $owned ) {
					PendingRevoke::record( $token );
				}
			}
		}
		IpBlacklistKeyLink::mark_linked( false );

		$this->forget_credentials();
		Logger::log_info( $confirmed ? 'Trafficmind connection revoked.' : 'Trafficmind connection revoked locally; the panel did not confirm.' );

		// With the account gone, an installation that consented to the IP
		// blacklist needs its own registration to keep the layer running.
		IpBlacklistRegistration::schedule_if_needed();

		return $confirmed;
	}

	/**
	 * The panel call of {@see self::revoke()} or {@see self::retry_revoke()}, repeated
	 * while the panel could not be reached (a transport failure or a 5xx — a 4xx is an
	 * answer) and time remains. Only the uninstall asks for more than one attempt: after
	 * it nothing is left on the site that could repeat the call, so a reset connection
	 * must not end it.
	 *
	 * @param callable(): void $call       The panel call.
	 * @param int              $attempts   How many times to try, at least one.
	 * @param float|null       $give_up_at `microtime( true )` after which no new attempt starts.
	 * @return \Throwable|null The last failure, null once the panel answered.
	 */
	private function repeat_while_unreachable( callable $call, int $attempts, ?float $give_up_at ): ?\Throwable {
		for ( $attempt = 1; ; ++$attempt ) {
			try {
				$call();
				return null;
			} catch ( \Throwable $e ) {
				$retry = $attempt < $attempts
					&& $e instanceof ApiException
					&& $e->is_upstream_unavailable()
					&& ( null === $give_up_at || microtime( true ) + self::REVOKE_RETRY_PAUSE_SECONDS < $give_up_at );
				if ( ! $retry ) {
					return $e;
				}
				usleep( (int) ( self::REVOKE_RETRY_PAUSE_SECONDS * 1000000 ) );
			}
		}
	}

	/**
	 * Repeat a disconnect the panel did not confirm, under the token kept for it
	 * ({@see PendingRevoke}). Driven by the hourly tick, by the administrator and by
	 * the uninstall, which asks for several attempts as {@see self::revoke()} does.
	 *
	 * A confirmed answer, or a 401 (the panel no longer knows the token), settles it.
	 * A new connection, or a copy of the site under another address, drops the record
	 * without a call: either would otherwise revoke a connection that is not this
	 * one's to revoke.
	 *
	 * @param int        $attempts   How many times the call is tried while the panel
	 *                               cannot be reached.
	 * @param float|null $give_up_at `microtime( true )` after which no new attempt starts.
	 * @param bool       $only_if_due Re-check {@see PendingRevoke::due()} under the lock, so a
	 *                               tick that waited behind another blog's attempt does not
	 *                               make a second one in the same window.
	 * @return string `confirmed`, `failed`, `skipped` (nothing to repeat, or another
	 *                request is repeating it).
	 */
	public function retry_revoke( int $attempts = 1, ?float $give_up_at = null, bool $only_if_due = false ): string {
		$repeat = function () use ( $attempts, $give_up_at, $only_if_due ): string {
			if ( ! PendingRevoke::can_retry() || ( $only_if_due && ! PendingRevoke::due() ) ) {
				return 'skipped';
			}
			if ( AccessGate::connected() || ! PendingRevoke::issued_here() ) {
				PendingRevoke::clear();
				return 'skipped';
			}

			$token   = PendingRevoke::token();
			$failure = $this->repeat_while_unreachable(
				function () use ( $token ): void {
					$this->connection->revoke_connection_as( $token );
				},
				$attempts,
				$give_up_at
			);
			if ( null !== $failure && ! ( $failure instanceof ApiException && 401 === $failure->status ) ) {
				Logger::log_error(
					'Trafficmind revoke: the repeated teardown failed.',
					array( 'message' => $failure->getMessage() )
				);
				PendingRevoke::note_failed_attempt();
				return 'failed';
			}

			PendingRevoke::clear();
			IpBlacklistKeyLink::clear_unlink_unconfirmed();
			Logger::log_info( 'Trafficmind connection revoke confirmed by the panel.' );
			return 'confirmed';
		};

		$attempt = NamedLock::attempt_network( 'revoke_retry', 0, $repeat );
		if ( $attempt->busy() ) {
			return 'skipped';
		}

		// A server without advisory locks runs it unlocked: the call is idempotent.
		return $attempt->unsupported() ? $repeat() : (string) $attempt->result();
	}

	/** The hourly tick's share: repeat the disconnect when it is due. */
	public function retry_revoke_if_due(): void {
		if ( PendingRevoke::due() ) {
			$this->retry_revoke( 1, null, true );
		}
	}

	/**
	 * Drop the stored connection credentials + any in-flight handshake so the
	 * install is back to its pre-connection state. Also drops resolved
	 * license snapshot ({@see LicenseSnapshot::purge()}) — a disconnected site
	 * must not keep reporting stale subscription or entitlement state — and the local
	 * domain binding ({@see DomainSettingsService::clear_options()}): once the
	 * token is gone the site can no longer talk to its zone, so a stale local
	 * `domain_id` must not linger (reads already re-gate on the token, this makes
	 * the local state match), along with the unlink marker
	 * ({@see DomainState::OPTION_UNLINKED}), and the local CDN storage descriptor with
	 * delivery and link replacement ({@see CdnSettingsService::forget_storage()}): the
	 * panel releases the installation's storage on revoke. Local-only cleanup — the
	 * upstream teardown (seat + domain link) already ran in {@see self::revoke()}.
	 *
	 * The WAF lapse marker goes with them ({@see WafEnforcementService::forget_lapse()}),
	 * and it has to be cleared *here* rather than never set: dropping the entitlements
	 * two lines up announces a revoked `edge` exactly as an expired subscription does,
	 * so without this the site the user just disconnected would be told its
	 * subscription had expired and its cloud rules were gone for good.
	 */
	private function forget_credentials(): void {
		InstallationTokenState::clear_reconnect_required();
		InstallationState::clear();
		LicenseSnapshot::purge();
		DomainSettingsService::clear_options();
		// The panel releases the installation's CDN storage on a disconnect, so the
		// local credentials and delivery host are dead: drop them and switch delivery
		// and link replacement off. The file table stays, as after a disable.
		CdnSettingsService::forget_storage();
		// The "unlinked" notice names a zone of the account being disconnected; a
		// different account connected next must not be told it can re-link it.
		// Born network-scoped (no copy-up source), so a plain delete suffices.
		NetworkOptions::delete( DomainState::OPTION_UNLINKED );
		WafEnforcementService::forget_lapse();
		ActionLogsShipper::reset_cursors();
		// Prices and the offers are the disconnected account's.
		AddonCatalogService::forget();
		InstallationTokenState::clear();
		WebhookSecretState::clear();
		OriginAuthKeys::clear();
		$this->clear_oauth_handshake();
	}

	/**
	 * Exchange the authorization code for the installation token via
	 * {@see PlatformConnection::exchange_oauth_token()} (POST `/oauth/token`,
	 * sent without credentials — this call *mints* the credential, so there is
	 * no token to present yet).
	 *
	 * The connection already throws on transport failure / non-2xx and returns a
	 * decoded payload, so the only check left here is a present installation
	 * token from the response contract.
	 *
	 * The PKCE `$verifier` is forwarded so the panel can recompute the
	 * `code_challenge` it stored at authorization and reject a stolen code.
	 *
	 * The `redirect_uri` sent here must match the one the panel received at
	 * authorization, so the value the handshake was armed with
	 * ({@see self::TRANSIENT_REDIRECT_URL}) is authoritative — recomputing from
	 * {@see rest_url()} is only a fallback for a handshake that holds none.
	 *
	 * @param array{verifier: string, redirect_url: string} $handshake {@see self::read_handshake()}.
	 * @return array{token: string, linked: bool, email: string} `linked` when the panel answered that the IP blacklist registration is linked to this installation; `email` the connected account's.
	 * @throws ApiException On transport failure, a non-2xx status, or a missing token.
	 */
	private function exchange_code_for_credentials( string $code, array $handshake ): array {
		$verifier     = $handshake['verifier'];
		$redirect_url = $handshake['redirect_url'];
		if ( '' === $redirect_url ) {
			$redirect_url = self::handshake_rest_url( self::CALLBACK_ROUTE );
		}
		$metadata = $this->metadata->gather();
		// Only while the consent stands: a registration kept through a withdrawn
		// consent is not offered to the account.
		$proof = ConsentService::granted( ConsentService::AGREEMENT_IP_BLACKLIST ) ? IpBlacklistKeyLink::link_proof() : '';
		try {
			$data = $this->connection->exchange_oauth_token( $code, $verifier, $redirect_url, self::plugin_instance_id(), $metadata, $proof );
			// The panel's answer, never the fact that the key was sent: a key that
			// proves no registration of this installation (retired there, or
			// registered under another instance ID) is ignored and the connect goes
			// on. Only a strict `true` counts, so a panel predating the field reads
			// as not linked.
			$linked = '' !== $proof && true === ( $data['restricted_key_linked'] ?? null );
		} catch ( ApiException $e ) {
			// A 409 naming the owner conflict is not the registration's: connecting
			// without the link would be refused the same way.
			if ( '' === $proof || 409 !== $e->status || self::OWNER_CONFLICT_TYPE === $e->type ) {
				throw $e;
			}
			// The registration is linked to another installation, or this one to
			// another registration. The panel rolled the exchange back, code
			// included, so the connect goes on without the link: the account's own
			// policy applies, and the registration stays as it is.
			Logger::log_warning( 'Trafficmind connect: the IP blacklist registration could not be linked to this account; connecting without it.' );
			$data   = $this->connection->exchange_oauth_token( $code, $verifier, $redirect_url, self::plugin_instance_id(), $metadata );
			$linked = false;
		}

		$token = (string) ( $data['installation_token'] ?? '' );
		if ( '' === $token ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'OAuth token endpoint returned no installation token.' );
		}

		return array(
			'token'  => $token,
			'linked' => $linked,
			'email'  => is_string( $data['account_email'] ?? null ) ? $data['account_email'] : '',
		);
	}

	/**
	 * Write one handshake transient and confirm it stuck.
	 *
	 * Each value carries the {@see self::HANDSHAKE_TTL} expiry, so a connect
	 * flow that is started but abandoned lapses on its own. `set_transient`'s
	 * own return value is unreliable here (it reports "unchanged" as `false`
	 * even when the value is still stored — the redirect URL repeats across
	 * handshakes), so persistence is confirmed by reading the value back: an
	 * `''`/`false` read means the write was lost and the handshake can't be
	 * armed.
	 *
	 * @throws OAuthException When the value cannot be persisted (500).
	 */
	private function persist_handshake( string $transient, string $value, string $error_context ): void {
		set_site_transient( $transient, $value, self::HANDSHAKE_TTL );
		if ( (string) get_site_transient( $transient ) !== $value ) {
			Logger::log_error( $error_context );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new OAuthException( __( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' ), 500 );
		}
	}

	/**
	 * URL-safe base64 without padding (RFC 4648 §5) — the encoding RFC 7636
	 * mandates for the PKCE `code_verifier` and `code_challenge`.
	 */
	private static function base64url( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636 PKCE encoding, not obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Build a fresh `wp_<hex>` id. `random_bytes` throws on entropy failure;
	 * the activation path is allowed to propagate — a site without working
	 * RNG has bigger problems than activating a security plugin.
	 */
	private static function generate_plugin_instance_id(): string {
		return self::ID_PREFIX . bin2hex( random_bytes( self::ID_HEX_BYTES ) );
	}
}
