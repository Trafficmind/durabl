<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyRegisteredNotice;
use Durabl\Plugin\LoginSecurity\PasskeyTokens;
use Durabl\Plugin\LoginSecurity\RelyingPartyResolver;
use Durabl\Plugin\LoginSecurity\WebAuthn\AttestationObject;
use Durabl\Plugin\LoginSecurity\WebAuthn\AuthenticatorData;
use Durabl\Plugin\LoginSecurity\WebAuthn\Base64Url;
use Durabl\Plugin\LoginSecurity\WebAuthn\ClientData;
use Durabl\Plugin\LoginSecurity\WebAuthn\CoseKey;
use Durabl\Plugin\LoginSecurity\WebAuthn\SignatureVerifier;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebAuthnException;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;
use Durabl\Plugin\Model\Passkey;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Tools\FixedWindowCounter;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\TwoFactor\EmailCode;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Both WebAuthn ceremonies, orchestrated: mint a challenge, then verify what the browser
 * brings back and either store a credential or name an account.
 *
 * **This is where the parsers' exceptions stop.** `LoginSecurity\WebAuthn` throws a
 * {@see WebAuthnException} whose message says exactly which byte was wrong — which is
 * what an attacker probing the endpoint is trying to learn. Every call into it is
 * therefore wrapped: the detail goes to {@see Logger} and the caller gets one of the fixed
 * sentences below.
 *
 * **Sign-in fails one way.** Whether the credential is unknown, belongs to a deleted
 * account, or simply did not verify, `finish_login()` answers with the same message and
 * the same code. Distinguishing them would turn the endpoint into an oracle for which
 * credentials this site knows — and the browser has nothing to do with the difference
 * anyway, since it only ever offers credentials it holds.
 */
class PasskeyService {

	/** Throttle buckets; the identifier is the account, since both halves are authenticated. */
	private const BUCKET_REGISTRATION = 'passkey_registration';

	/**
	 * Throttle bucket for the refusal log lines, keyed by the client address subject
	 * ({@see IpUtil::subject()}). The sign-in routes are public and not limited at all on a
	 * shared IP, so one log line per refused ceremony would let any client grow the log
	 * files without bound.
	 */
	private const BUCKET_REFUSAL_LOG = 'passkey_refusal_log';

	/** Refusal lines logged per address subject per {@see self::REFUSAL_LOG_WINDOW}; the rest are dropped. */
	public const REFUSAL_LOG_MAX = 10;

	/** Window of {@see self::REFUSAL_LOG_MAX}, in seconds. */
	public const REFUSAL_LOG_WINDOW = 60;

	/** Bytes of a refusal reason kept in the log; the reason can carry a client-chosen origin. */
	public const REFUSAL_REASON_MAX_BYTES = 200;

	/**
	 * Seconds a verified second factor covers further registration attempts of the same
	 * session — long enough to retry a cancelled browser prompt, short enough that a
	 * session left open does not keep it.
	 */
	public const FACTOR_PROOF_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Fired as a registration starts, before its relying party is read — the moment
	 * `Service\PublicSuffixListUpdater` uses to fetch the full list while no passkey
	 * exists yet. An action rather than a dependency, so the download's graph is built
	 * only when a registration actually starts.
	 */
	public const REGISTRATION_STARTING_HOOK = DURABL_PREFIX . 'passkey_registration_starting';

	/** Transient prefix of that proof, per account; the value is the session's fingerprint. */
	private const FACTOR_PROOF_TRANSIENT = DURABL_PREFIX . 'passkey_factor_proof_';

	/** The `response` members each ceremony decodes; a new decoded member joins its list. */
	private const REGISTRATION_FIELDS = array( 'clientDataJSON', 'attestationObject' );

	private const LOGIN_FIELDS = array( 'clientDataJSON', 'authenticatorData', 'signature', 'userHandle' );

	/** @var PasskeyRepository */
	private $repository;
	/** @var TwoFactorService */
	private $two_factor;
	/** @var RelyingPartyResolver */
	private $relying_party;

	public function __construct(
		PasskeyRepository $repository,
		TwoFactorService $two_factor,
		RelyingPartyResolver $relying_party
	) {
		$this->repository    = $repository;
		$this->two_factor    = $two_factor;
		$this->relying_party = $relying_party;
	}

	/**
	 * Every credential the account holds, newest information included.
	 *
	 * @return Passkey[]
	 */
	public function list_for_user( \WP_User $user ): array {
		return $this->repository->find_for_user( $user->ID );
	}

	/**
	 * How this account signs in: with a password as well as its passkeys, or not.
	 *
	 * Two values, because the screen has to show the stored *preference* while the
	 * request path obeys the *effective* answer — an account whose last credential is
	 * gone keeps its password whatever it once chose
	 * ({@see PasskeyPolicy::password_auth_enabled()}). The effective answer is the one
	 * {@see \Durabl\Plugin\LoginSecurity\PasswordAuthGate} gives, so it counts every
	 * credential the account holds, as the gate does.
	 *
	 * @return array{preference: bool, effective: bool}
	 */
	public function password_auth( \WP_User $user ): array {
		$has_passkey = $this->repository->count_for_user( $user->ID ) > 0;

		return array(
			'preference' => PasskeyPolicy::password_auth_preference( $user ),
			'effective'  => PasskeyPolicy::password_auth_enabled( $user, $has_passkey ),
		);
	}

	/**
	 * Choose whether the password still works for this account.
	 *
	 * Switching it **off** requires a credential to sign in with. The gate would allow
	 * the password through anyway in that state, so this refusal changes no outcome —
	 * what it prevents is the screen reporting "passkeys only" over an account still
	 * signing in exactly as before.
	 *
	 * An active second factor is **not** a reason to refuse: a passkey sign-in stands in
	 * for the code step ({@see \Durabl\Plugin\TwoFactor\LoginChallenge::intercept()}
	 * yields to {@see \Durabl\Plugin\LoginSecurity\PasskeySession}), so an account
	 * holding both keeps a way in after its password is switched off.
	 *
	 * @return array{preference: bool, effective: bool}|\WP_Error
	 */
	public function set_password_auth( \WP_User $user, bool $enabled ) {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return $this->disabled();
		}

		if ( ! $enabled && 0 === $this->repository->count_for_user( $user->ID ) ) {
			return ApiError::precondition(
				'passkey_required_first',
				__( 'Add a passkey before turning off password sign-in', 'durabl' )
			);
		}

		$was_enabled = PasskeyPolicy::password_auth_preference( $user );
		PasskeyPolicy::set_password_auth_enabled( $user, $enabled );
		if ( $was_enabled !== $enabled ) {
			do_action( AuthEvents::HOOK, $enabled ? AuthEvents::PASSWORD_SIGN_IN_ENABLED : AuthEvents::PASSWORD_SIGN_IN_DISABLED, $user, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		return $this->password_auth( $user );
	}

	/**
	 * Start a registration: the options `navigator.credentials.create()` takes, and the
	 * token that binds the answer to them.
	 *
	 * **An account holding a second factor proves it here** (`$factor_code`: an
	 * authenticator or emailed code, or a backup code). A verified passkey replaces the
	 * code step at sign-in, so adding one is as much a change to the account's second
	 * factor as turning it off, which {@see TwoFactorService::disable()} also refuses
	 * without the code: otherwise a stolen session could register a passkey on the
	 * attacker's device and skip the factor at every sign-in after the session is gone.
	 * Asked whether or not the installation's 2FA switch is on — the factor stays on file
	 * while it is off, and a passkey added then would stand in for it once it is back.
	 * Checked after every other server-side refusal, so none of those spends the code.
	 * What can still fail after it — the browser prompt cancelled, an authenticator that
	 * already holds a credential, a refused finish — is covered by remembering the proof
	 * for this session for {@see self::FACTOR_PROOF_TTL}: a retry inside that window
	 * starts without a new code, since a TOTP step, an emailed code and a backup code are
	 * each good once, and the attempt budget a dead code would spend is the one the
	 * sign-in code step draws on too.
	 *
	 * @return array{token: string, options: array<string, mixed>, label: string}|\WP_Error
	 */
	public function begin_registration( \WP_User $user, string $label, string $factor_code = '' ) {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return $this->disabled();
		}

		// A role the policy closes may not register a *new* credential. Those already on
		// file keep working and stay removable — the policy withdraws an offer, and a
		// passkey nobody can sign in with is how an account that chose "passkeys only"
		// would be locked out by a setting on another screen.
		if ( MethodPolicy::DISABLED === MethodPolicy::for_user( PasskeyPolicy::OPTION_ROLES, $user ) ) {
			return $this->role_not_allowed();
		}

		$limited = $this->guard_registration_rate( $user );

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		do_action( self::REGISTRATION_STARTING_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$rp_id = $this->relying_party->effective();

		if ( '' === $rp_id ) {
			return $this->unavailable();
		}

		$label = PasskeyPolicy::normalize_label( $label );

		if ( '' === $label ) {
			return ApiError::validation(
				'passkey_label_invalid',
				__( 'Give the passkey a name so you can recognise it later', 'durabl' )
			);
		}

		$existing = $this->repository->find_for_user( $user->ID );

		if ( count( $existing ) >= PasskeyPolicy::MAX_PASSKEYS_PER_USER ) {
			return $this->limit_reached();
		}

		$handle = PasskeyPolicy::user_handle( $user );

		if ( '' === $handle ) {
			Logger::log_error( 'Passkey registration could not resolve a user handle.' );

			return ApiError::internal( 'passkey_handle_unavailable' );
		}

		$proof = $this->prove_second_factor( $user, $factor_code );

		if ( is_wp_error( $proof ) ) {
			return $proof;
		}

		// The handle travels in the token as well as in the options: the authenticator
		// bakes it into the credential and never rewrites it, so the finish has to be able
		// to tell that the account still holds the one the browser was given.
		$ceremony = PasskeyTokens::issue(
			PasskeyTokens::CEREMONY_REGISTRATION,
			$rp_id,
			$user->ID,
			Base64Url::encode( $handle )
		);

		return array(
			'token'   => $ceremony['token'],
			'label'   => $label,
			'options' => array(
				'challenge'              => $ceremony['challenge'],
				'rp'                     => array(
					'id'   => $rp_id,
					'name' => PasskeyPolicy::rp_name( $rp_id ),
				),
				'user'                   => array(
					'id'          => Base64Url::encode( $handle ),
					'name'        => $user->user_login,
					'displayName' => '' !== $user->display_name ? $user->display_name : $user->user_login,
				),
				'pubKeyCredParams'       => array(
					array(
						'type' => 'public-key',
						'alg'  => CoseKey::ALG_ES256,
					),
					array(
						'type' => 'public-key',
						'alg'  => CoseKey::ALG_RS256,
					),
				),
				'timeout'                => 60000,
				// Nothing verifies an attestation statement here, so asking for one would
				// be theatre — see AttestationObject.
				'attestation'            => 'none',
				'authenticatorSelection' => array(
					'residentKey'        => 'required',
					'requireResidentKey' => true,
					'userVerification'   => 'required',
				),
				// What the account already has, so an authenticator that holds one of them
				// says so instead of silently creating a second credential for this site.
				'excludeCredentials'     => $this->exclude_credentials( $existing ),
				'extensions'             => array( 'credProps' => true ),
			),
		);
	}

	/**
	 * The second factor's proof for {@see self::begin_registration()}; `true` for an
	 * account that holds none.
	 *
	 * @return bool|\WP_Error
	 */
	private function prove_second_factor( \WP_User $user, string $factor_code ) {
		if ( ! $this->two_factor->is_enabled( $user->ID ) || self::factor_proven( $user->ID ) ) {
			return true;
		}

		if ( '' === trim( $factor_code ) ) {
			return ApiError::permission(
				'passkey_factor_required',
				__( 'Enter a code from your two-factor authentication to add a passkey', 'durabl' )
			);
		}

		$verified = $this->two_factor->verify_active( $user->ID, $factor_code, EmailCode::PURPOSE_PASSKEY );

		if ( true === $verified ) {
			self::remember_factor_proof( $user->ID );
		}

		return $verified;
	}

	/**
	 * Whether this session proved the account's second factor within
	 * {@see self::FACTOR_PROOF_TTL}. Bound to the session token, so another session of the
	 * same account — a stolen cookie included — proves nothing by it; a request with no
	 * session token (an application password) never has one.
	 */
	private static function factor_proven( int $user_id ): bool {
		$fingerprint = self::session_fingerprint();
		$stored      = get_transient( self::FACTOR_PROOF_TRANSIENT . $user_id );

		return '' !== $fingerprint && is_string( $stored ) && hash_equals( $stored, $fingerprint );
	}

	private static function remember_factor_proof( int $user_id ): void {
		$fingerprint = self::session_fingerprint();

		if ( '' !== $fingerprint ) {
			set_transient( self::FACTOR_PROOF_TRANSIENT . $user_id, $fingerprint, self::FACTOR_PROOF_TTL );
		}
	}

	/** A keyed hash of the session token, so the stored value names no usable cookie. */
	private static function session_fingerprint(): string {
		$token = (string) wp_get_session_token();

		return '' === $token ? '' : hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	}

	/**
	 * Finish a registration: verify the attestation and store the credential.
	 *
	 * @param array<string, mixed> $credential The `PublicKeyCredential` as JSON.
	 * @return Passkey|\WP_Error
	 */
	public function finish_registration( \WP_User $user, string $token, array $credential, string $label ) {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return $this->disabled();
		}

		$limited = $this->guard_registration_rate( $user );

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		// Checked, not spent: the token is spent only once the attestation below has
		// verified, so a refused finish writes nothing (`PasskeyTokens`).
		$ceremony = PasskeyTokens::verify( $token, PasskeyTokens::CEREMONY_REGISTRATION );

		if ( null === $ceremony || $ceremony['user_id'] !== $user->ID || ! $this->rp_still_current( $ceremony['rp_id'] ) ) {
			return $this->ceremony_expired();
		}

		$label = PasskeyPolicy::normalize_label( $label );

		if ( '' === $label ) {
			return ApiError::validation(
				'passkey_label_invalid',
				__( 'Give the passkey a name so you can recognise it later', 'durabl' )
			);
		}

		$response = $this->credential_response( $credential, self::REGISTRATION_FIELDS );

		if ( null === $response ) {
			return $this->registration_failed( 'payload is not a public-key credential' );
		}

		try {
			$client = ClientData::parse( Base64Url::decode( $response['clientDataJSON'] ?? '' ), ClientData::TYPE_CREATE );

			if ( ! $client->matches_challenge( $ceremony['challenge'] ) ) {
				return $this->registration_failed( 'challenge mismatch' );
			}

			// A registration that ran in a frame is refused outright: the account owner has
			// to be looking at this site's own page when they create a credential for it.
			if ( $client->cross_origin() ) {
				return $this->registration_failed( 'cross-origin ceremony' );
			}

			if ( ! PasskeyPolicy::origin_allowed( WebOrigin::parse( $client->origin() ), $ceremony['rp_id'] ) ) {
				return $this->registration_failed( 'origin not allowed: ' . $client->origin() );
			}

			$data   = AttestationObject::parse( Base64Url::decode( $response['attestationObject'] ?? '' ) )->authenticator_data();
			$raw_id = Base64Url::decode( $credential['rawId'] );
		} catch ( WebAuthnException $e ) {
			return $this->registration_failed( $e->getMessage() );
		}

		if ( ! $data->matches_rp_id( $ceremony['rp_id'] ) ) {
			return $this->registration_failed( 'authenticator signed for another relying party' );
		}

		if ( ! $data->user_present() || ! $data->user_verified() ) {
			return $this->registration_failed( 'user presence or verification missing' );
		}

		// The credential the browser names and the one the authenticator attested must be
		// the same one — otherwise the row would be looked up by an id nothing signs with.
		if ( ! hash_equals( (string) $data->credential_id(), $raw_id ) ) {
			return $this->registration_failed( 'credential id does not match the attested one' );
		}

		if ( $this->repository->count_for_user( $user->ID ) >= PasskeyPolicy::MAX_PASSKEYS_PER_USER ) {
			return $this->limit_reached();
		}

		// **Read, never mint.** `PasskeyPolicy::user_handle()` creates one when the account
		// has none, and calling it here would quietly store the credential under a handle
		// the browser never saw — the authenticator already holds the one issued at
		// `begin_registration()` and will assert it forever, so the row would be a passkey
		// that can never sign in and cannot be told from a stolen one. The account can lose
		// its handle mid-ceremony for real: the privacy eraser deletes that meta key.
		$account_handle = PasskeyPolicy::stored_user_handle( $user );
		$encoded_handle = null === $account_handle ? '' : Base64Url::encode( $account_handle );

		if (
			'' === $encoded_handle
			|| '' === $ceremony['user_handle']
			|| ! hash_equals( $ceremony['user_handle'], $encoded_handle )
		) {
			return $this->registration_failed( 'the account handle changed during the ceremony' );
		}

		// Everything is verified; spend the ceremony before acting on it. A spend that
		// loses is a replay or a concurrent second finish of the same ceremony, refused
		// the way an expired token is.
		if ( ! PasskeyTokens::spend( $ceremony ) ) {
			return $this->ceremony_expired();
		}

		$stored = $this->repository->insert(
			$user->ID,
			$raw_id,
			(string) $data->public_key_bytes(),
			(string) $account_handle,
			$data->sign_count(),
			$this->transports( $credential ),
			$label,
			$ceremony['rp_id']
		);

		if ( null === $stored ) {
			// The UNIQUE on the credential hash is the likely refusal, and it means this
			// authenticator already has a passkey here — `excludeCredentials` normally
			// prevents it, so this is a resubmitted ceremony rather than a failure of ours.
			Logger::log_warning( 'Passkey could not be stored.', array( 'reason' => 'the credential is already registered here' ) );

			return ApiError::precondition(
				'passkey_already_registered',
				__( 'This device already has a passkey for this site', 'durabl' )
			);
		}

		/**
		 * A credential was added to an account. Fired here rather than mailed here: the
		 * service knows what happened, `LoginSecurity\PasskeyRegisteredNotice` knows who
		 * to tell — the same split the scanner's report dispatcher uses.
		 *
		 * @param \WP_User $user    The account it was added to.
		 * @param Passkey  $stored  The credential as it was stored.
		 */
		do_action( PasskeyRegisteredNotice::HOOK, $user, $stored ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		// The proof covered this registration and no other: the next one asks again.
		delete_transient( self::FACTOR_PROOF_TRANSIENT . $user->ID );

		return $stored;
	}

	/**
	 * Rename one of the account's credentials.
	 *
	 * The label is the only thing on a passkey its holder can change, and it is display
	 * detail throughout — nothing on the sign-in path reads it — so this is not gated on
	 * `passkeys_enabled()` any more than {@see self::remove()} is: a credential already on
	 * file stays the account holder's to label whatever the installation currently offers.
	 *
	 * @return Passkey|\WP_Error The renamed credential.
	 */
	public function rename( \WP_User $user, int $id, string $label ) {
		$label = PasskeyPolicy::normalize_label( $label );

		if ( '' === $label ) {
			return ApiError::validation(
				'passkey_label_invalid',
				__( 'Give the passkey a name so you can recognise it later', 'durabl' )
			);
		}

		$renamed = $id < 1 ? null : $this->repository->rename( $id, $user->ID, $label );

		if ( null === $renamed ) {
			return ApiError::not_found(
				'passkey_not_found',
				__( 'That passkey is no longer registered', 'durabl' )
			);
		}

		return $renamed;
	}

	/**
	 * Remove one of the account's credentials.
	 *
	 * **Losing the last one clears the sign-in preference as well**, and that is the point
	 * rather than tidiness. `PasskeyPolicy::password_auth_enabled()` already lets the
	 * password through while no credential is left, so nothing is locked in the meantime —
	 * but the stored `'0'` would survive, invisible (the card is hidden with no credential
	 * to show it for), and switch "passkeys only" back on the moment a new passkey was
	 * registered. Choosing that again is one click; having it chosen for you is a sign-in
	 * method changing without anybody asking.
	 *
	 * @return bool|\WP_Error
	 */
	public function remove( \WP_User $user, int $id ) {
		if ( $id < 1 || ! $this->repository->delete_for_user( $id, $user->ID ) ) {
			return ApiError::not_found(
				'passkey_not_found',
				__( 'That passkey is no longer registered', 'durabl' )
			);
		}

		if ( 0 === $this->repository->count_for_user( $user->ID ) ) {
			PasskeyPolicy::set_password_auth_enabled( $user, true );
		}
		do_action( AuthEvents::HOOK, AuthEvents::PASSKEY_REMOVED, $user, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return true;
	}

	/**
	 * Start a sign-in.
	 *
	 * No `allowCredentials`: the credentials are discoverable, so the browser offers what
	 * it holds for this relying party and the account is named by the assertion. Sending a
	 * list would mean knowing who is signing in before they have proved anything.
	 *
	 * @return array{token: string, options: array<string, mixed>}|\WP_Error
	 */
	public function begin_login() {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return $this->disabled();
		}

		$rp_id = $this->relying_party->effective();

		if ( '' === $rp_id ) {
			return $this->unavailable();
		}

		$ceremony = PasskeyTokens::issue( PasskeyTokens::CEREMONY_LOGIN, $rp_id );

		return array(
			'token'   => $ceremony['token'],
			'options' => array(
				'challenge'        => $ceremony['challenge'],
				'rpId'             => $rp_id,
				'timeout'          => 60000,
				'userVerification' => 'required',
			),
		);
	}

	/**
	 * Finish a sign-in: verify the assertion and say whose it is.
	 *
	 * Establishing the session is deliberately not done here — that is the caller's, so
	 * this stays usable from a REST route, from the login form and from a test without
	 * each of them inheriting a cookie write.
	 *
	 * @param array<string, mixed> $credential The `PublicKeyCredential` as JSON.
	 * @return array{user: \WP_User, passkey: Passkey}|\WP_Error
	 */
	public function finish_login( string $token, array $credential ) {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return $this->disabled();
		}

		// Checked, not spent: the token is spent only once the assertion below has
		// verified, so a refused finish — the unthrottled case on a shared IP included —
		// writes nothing (`PasskeyTokens`).
		$ceremony = PasskeyTokens::verify( $token, PasskeyTokens::CEREMONY_LOGIN );

		if ( null === $ceremony || ! $this->rp_still_current( $ceremony['rp_id'] ) ) {
			return $this->ceremony_expired();
		}

		$response = $this->credential_response( $credential, self::LOGIN_FIELDS );

		if ( null === $response ) {
			return $this->login_failed( 'payload is not a public-key credential' );
		}

		try {
			$client = ClientData::parse( Base64Url::decode( $response['clientDataJSON'] ?? '' ), ClientData::TYPE_GET );

			if ( ! $client->matches_challenge( $ceremony['challenge'] ) ) {
				return $this->login_failed( 'challenge mismatch' );
			}

			if ( $client->cross_origin() ) {
				return $this->login_failed( 'cross-origin ceremony' );
			}

			if ( ! PasskeyPolicy::origin_allowed( WebOrigin::parse( $client->origin() ), $ceremony['rp_id'] ) ) {
				return $this->login_failed( 'origin not allowed: ' . $client->origin() );
			}

			$authenticator_data = Base64Url::decode( $response['authenticatorData'] ?? '' );
			$signature          = Base64Url::decode( $response['signature'] ?? '' );
			$user_handle        = Base64Url::decode( $response['userHandle'] ?? '' );
			$raw_id             = Base64Url::decode( $credential['rawId'] );
			$data               = AuthenticatorData::for_assertion( $authenticator_data );
		} catch ( WebAuthnException $e ) {
			return $this->login_failed( $e->getMessage() );
		}

		if ( ! $data->matches_rp_id( $ceremony['rp_id'] ) || ! $data->user_present() || ! $data->user_verified() ) {
			return $this->login_failed( 'relying party or user verification refused' );
		}

		$passkey = $this->repository->find_by_credential_id( $raw_id );

		if ( null === $passkey ) {
			return $this->login_failed( 'no such credential' );
		}

		$user = get_user_by( 'id', $passkey->user_id );

		if ( ! $user instanceof \WP_User ) {
			// The account is gone and the row outlived it; it can never sign in again.
			$this->repository->delete_all_for_user( $passkey->user_id );

			return $this->login_failed( 'credential belongs to a deleted account' );
		}

		// Three handles that must agree: the one the browser asserted, the one stored with
		// the credential, and the one the account holds now. A disagreement means the
		// credential is no longer this account's, whatever the signature says.
		$account_handle = PasskeyPolicy::stored_user_handle( $user );

		if (
			null === $account_handle
			|| ! hash_equals( $account_handle, $passkey->user_handle )
			|| ! hash_equals( $account_handle, $user_handle )
		) {
			return $this->login_failed( 'user handle mismatch' );
		}

		try {
			$verified = SignatureVerifier::verify(
				CoseKey::parse( $passkey->public_key ),
				SignatureVerifier::signed_data( $authenticator_data, Base64Url::decode( $response['clientDataJSON'] ?? '' ) ),
				$signature
			);
		} catch ( WebAuthnException $e ) {
			return $this->login_failed( $e->getMessage() );
		}

		if ( ! $verified ) {
			return $this->login_failed( 'signature did not verify' );
		}

		if ( ! PasskeyPolicy::sign_count_acceptable( $passkey->sign_count, $data->sign_count() ) ) {
			// The specification's cloned-authenticator signal: a counter that did not move
			// forward means two authenticators are answering for one credential.
			return $this->login_failed(
				sprintf(
					'signature counter did not advance (stored %d, offered %d)',
					$passkey->sign_count,
					$data->sign_count()
				)
			);
		}

		// The assertion verified; spend the ceremony before anything acts on it. A spend
		// that loses is a replayed or concurrently resubmitted assertion — the signature
		// counter cannot catch that for an authenticator that keeps none — and is refused
		// the way an expired token is.
		if ( ! PasskeyTokens::spend( $ceremony ) ) {
			return $this->ceremony_expired();
		}

		$this->repository->touch_usage( $passkey->id, $data->sign_count() );

		return array(
			'user'    => $user,
			'passkey' => $passkey,
		);
	}

	/**
	 * What the authenticator must not create a second credential for.
	 *
	 * @param Passkey[] $passkeys
	 * @return array<int, array<string, mixed>>
	 */
	private function exclude_credentials( array $passkeys ): array {
		$excluded = array();

		foreach ( $passkeys as $passkey ) {
			$excluded[] = array(
				'type'       => 'public-key',
				'id'         => Base64Url::encode( $passkey->credential_id ),
				'transports' => $passkey->transports,
			);
		}

		return $excluded;
	}

	/**
	 * The credential's `response` object, or null when the payload is not one.
	 *
	 * Every member the ceremony hands to {@see Base64Url::decode()} must be a string when
	 * present: the body is untrusted JSON, and an array there is a `TypeError` — a 500 on
	 * an unauthenticated route. An absent or null member still reaches the decoder, whose
	 * refusal of the empty string is the ceremony's own failure.
	 *
	 * @param array<string, mixed> $credential
	 * @param string[]             $decoded    The `response` members this ceremony decodes.
	 * @return array<string, mixed>|null
	 */
	private function credential_response( array $credential, array $decoded ): ?array {
		if (
			! isset( $credential['rawId'], $credential['type'], $credential['response'] )
			|| ! is_string( $credential['rawId'] )
			|| 'public-key' !== $credential['type']
			|| ! is_array( $credential['response'] )
		) {
			return null;
		}

		foreach ( $decoded as $field ) {
			if ( isset( $credential['response'][ $field ] ) && ! is_string( $credential['response'][ $field ] ) ) {
				return null;
			}
		}

		return $credential['response'];
	}

	/**
	 * Transport hints the browser reported, as a plain list of strings.
	 *
	 * @param array<string, mixed> $credential
	 * @return string[]
	 */
	private function transports( array $credential ): array {
		$transports = $credential['transports'] ?? array();

		if ( ! is_array( $transports ) ) {
			return array();
		}

		return array_values( array_filter( $transports, 'is_string' ) );
	}

	/** Whether the relying party a ceremony started under is still this blog's. */
	private function rp_still_current( string $rp_id ): bool {
		$current = $this->relying_party->effective();

		return '' !== $current && hash_equals( $current, $rp_id );
	}

	private function guard_registration_rate( \WP_User $user ): ?\WP_Error {
		$exceeded = FixedWindowCounter::exceeded(
			self::BUCKET_REGISTRATION,
			(string) $user->ID,
			PasskeyPolicy::REGISTRATION_RATE_LIMIT,
			PasskeyPolicy::REGISTRATION_RATE_WINDOW
		);

		if ( ! $exceeded ) {
			return null;
		}

		return ApiError::rate_limited(
			'passkey_rate_limited',
			__( 'Too many passkey attempts. Please wait a moment and try again.', 'durabl' )
		);
	}

	/**
	 * The refusal for an installation whose network administrator switched passkeys off.
	 *
	 * **Reading and removing stay open**, and only these five are closed: a credential
	 * already on file is the account holder's, and hiding it behind the switch would
	 * leave rows only the database can reach. What the switch withholds is anything that
	 * creates one, signs in with one, or promises the login form will honour one.
	 */
	private function disabled(): \WP_Error {
		return ApiError::precondition(
			'passkey_disabled',
			__( 'Passkeys are turned off for this site', 'durabl' )
		);
	}

	private function role_not_allowed(): \WP_Error {
		return ApiError::precondition(
			'passkey_role_not_allowed',
			__( 'Passkeys are not available for your role on this site', 'durabl' )
		);
	}

	private function unavailable(): \WP_Error {
		return ApiError::precondition(
			'passkey_unavailable',
			__( 'Passkeys are unavailable because this site’s address could not be determined', 'durabl' )
		);
	}

	private function limit_reached(): \WP_Error {
		return ApiError::precondition(
			'passkey_limit_reached',
			sprintf(
				/* translators: %d: the number of passkeys one account may keep. */
				__( 'You already have the maximum of %d passkeys. Remove one before adding another.', 'durabl' ),
				PasskeyPolicy::MAX_PASSKEYS_PER_USER
			)
		);
	}

	private function ceremony_expired(): \WP_Error {
		return ApiError::validation(
			'passkey_ceremony_expired',
			__( 'That passkey request has expired or was already used. Please try again.', 'durabl' )
		);
	}

	private function registration_failed( string $reason ): \WP_Error {
		self::log_refusal( 'Passkey registration refused.', $reason );

		return ApiError::unprocessable(
			'passkey_registration_failed',
			__( 'The passkey could not be registered. Please try again.', 'durabl' )
		);
	}

	/**
	 * One refusal for every way a sign-in can fail.
	 *
	 * The reason is logged and never answered with: the endpoint is unauthenticated, and
	 * telling a caller whether a credential is known here is the whole of what it could
	 * otherwise be used for.
	 */
	private function login_failed( string $reason ): \WP_Error {
		self::log_refusal( 'Passkey sign-in refused.', $reason );

		return ApiError::unprocessable(
			'passkey_login_failed',
			__( 'That passkey could not be used to sign in', 'durabl' )
		);
	}

	/**
	 * Log a refused ceremony, at most {@see self::REFUSAL_LOG_MAX} lines per client address
	 * subject per {@see self::REFUSAL_LOG_WINDOW} seconds, with the reason cut to
	 * {@see self::REFUSAL_REASON_MAX_BYTES}. Counting costs one counter entry per address
	 * per window — a `wp_options` transient row without a persistent object cache — which
	 * is the only storage a refused ceremony touches. A request with no resolved address
	 * (CLI) is logged unthrottled.
	 */
	private static function log_refusal( string $message, string $reason ): void {
		$ip      = Request::instance()->get_ip();
		$subject = IpUtil::subject( $ip );
		$key     = '' !== $subject ? $subject : $ip;

		if ( FixedWindowCounter::exceeded( self::BUCKET_REFUSAL_LOG, $key, self::REFUSAL_LOG_MAX, self::REFUSAL_LOG_WINDOW ) ) {
			return;
		}

		if ( strlen( $reason ) > self::REFUSAL_REASON_MAX_BYTES ) {
			// mb_strcut() keeps a multibyte character whole; mbstring is optional.
			$reason = function_exists( 'mb_strcut' )
				? mb_strcut( $reason, 0, self::REFUSAL_REASON_MAX_BYTES, 'UTF-8' )
				: substr( $reason, 0, self::REFUSAL_REASON_MAX_BYTES );
		}

		Logger::log_warning( $message, array( 'reason' => $reason ) );
	}
}
