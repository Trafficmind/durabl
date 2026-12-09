<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Client\PluginBuild;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\NetworkSitesInventory;

defined( 'ABSPATH' ) || exit;

/**
 * The one call to Google's `siteverify`, and the checks Google leaves to the site.
 *
 * Google answers `success: true` for any unexpired token minted with this key pair, so
 * three checks are ours: the **action** must be the one this form's script passes, the
 * **hostname** must be the blog serving the form, and the token must be fresh. A token
 * that fails any of them is `invalid_token` — something the client controls — while a
 * check that could not be made at all is `error`. The gate decides both the same way;
 * the split exists for the error-burst counter and the log.
 *
 * No retries: the sign-in is waiting, and the gate fails closed anyway.
 */
class RecaptchaVerifier {

	public const ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

	/** Google answers in well under a second; a protected POST holds a worker this long at most. */
	public const TIMEOUT_SECONDS = 5;

	/** Seconds a token is accepted after `challenge_ts` — Google's own token lifetime. */
	public const MAX_TOKEN_AGE = 120;

	/** Clock skew tolerated for a `challenge_ts` in the future. */
	private const MAX_CLOCK_SKEW = 60;

	/** Longest token sent to Google; a real one is a few kilobytes at most. */
	public const MAX_TOKEN_LENGTH = 8192;

	/** The token alphabet, as a JSON Schema pattern; emptiness is checked separately. */
	public const TOKEN_PATTERN = '^[A-Za-z0-9_-]*$';

	/** The action the settings screen mints its key-check token with. */
	public const KEY_CHECK_ACTION = 'durabl_key_check';

	/** `verify_key_pair()` answers. */
	public const PAIR_VALID          = 'valid';
	public const PAIR_SECRET_INVALID = 'secret_invalid';
	public const PAIR_MISMATCH       = 'mismatch';
	public const PAIR_NOT_V3         = 'not_v3';
	public const PAIR_EXPIRED        = 'expired';
	public const PAIR_UNVERIFIED     = 'unverified';

	/** Google error codes that describe the request this site made rather than the token. */
	private const SERVER_SIDE_CODES = array( 'missing-input-secret', 'invalid-input-secret', 'bad-request' );

	/** Google error codes that describe the token the browser sent. */
	private const TOKEN_CODES = array( 'missing-input-response', 'invalid-input-response', 'timeout-or-duplicate' );

	/**
	 * Verify a browser's token for `$form`.
	 *
	 * @param string $token     As posted, trimmed; empty when the browser sent none.
	 * @param string $remote_ip The resolved client IP, '' when unknown.
	 */
	public function verify( string $token, string $form, string $remote_ip ): RecaptchaResult {
		if ( '' === $token ) {
			return RecaptchaResult::missing_token();
		}

		// Refused unsent: no real token looks like this, and the body is the visitor's.
		if ( ! self::well_formed( $token ) ) {
			return RecaptchaResult::invalid_token( array( 'malformed-response' ) );
		}

		$secret = RecaptchaPolicy::secret_key();
		if ( '' === $secret ) {
			return RecaptchaResult::error( array( 'missing-input-secret' ) );
		}

		$body = $this->post( $secret, $token, $remote_ip );
		if ( ! is_array( $body ) ) {
			return RecaptchaResult::error( array( $body ) );
		}

		$codes = self::error_codes( $body );

		if ( true !== ( $body['success'] ?? null ) ) {
			return array() !== array_intersect( $codes, self::TOKEN_CODES ) && array() === array_intersect( $codes, self::SERVER_SIDE_CODES )
				? RecaptchaResult::invalid_token( $codes )
				: RecaptchaResult::error( array() !== $codes ? $codes : array( 'unsuccessful' ) );
		}

		$hostname = is_string( $body['hostname'] ?? null ) ? $body['hostname'] : '';
		$action   = is_string( $body['action'] ?? null ) ? $body['action'] : '';

		if ( RecaptchaForm::action( $form ) !== $action ) {
			return RecaptchaResult::invalid_token( array( 'action-mismatch' ) );
		}

		if ( ! self::host_allowed( $hostname ) ) {
			return RecaptchaResult::invalid_token( array( 'hostname-mismatch' ) );
		}

		if ( ! self::fresh( $body['challenge_ts'] ?? null ) ) {
			return RecaptchaResult::invalid_token( array( 'token-expired' ) );
		}

		// A v2 key answers success without a score: the configuration, not the visitor.
		if ( ! isset( $body['score'] ) || ! is_numeric( $body['score'] ) ) {
			return RecaptchaResult::error( array( 'missing-score' ) );
		}

		return RecaptchaResult::scored( (float) $body['score'] );
	}

	/**
	 * Whether `$secret` and the site key that minted `$token` are one working v3 pair.
	 *
	 * The token is a real one, minted on the settings screen with the site key being
	 * saved: Google checks a secret only against a real token, and answers
	 * `invalid-input-response` for a made-up one whatever the secret is.
	 */
	public function verify_key_pair( string $secret, string $token ): string {
		$token = trim( $token );
		if ( '' === $token || ! self::well_formed( $token ) ) {
			return self::PAIR_MISMATCH;
		}

		$body = $this->post( trim( $secret ), $token, '' );
		if ( ! is_array( $body ) ) {
			return self::PAIR_UNVERIFIED;
		}

		$codes = self::error_codes( $body );
		if ( in_array( 'invalid-input-secret', $codes, true ) || in_array( 'missing-input-secret', $codes, true ) ) {
			return self::PAIR_SECRET_INVALID;
		}

		if ( true !== ( $body['success'] ?? null ) ) {
			if ( in_array( 'timeout-or-duplicate', $codes, true ) ) {
				return self::PAIR_EXPIRED;
			}

			return in_array( 'invalid-input-response', $codes, true ) ? self::PAIR_MISMATCH : self::PAIR_UNVERIFIED;
		}

		if ( self::KEY_CHECK_ACTION !== ( $body['action'] ?? null ) ) {
			return self::PAIR_MISMATCH;
		}

		return isset( $body['score'] ) && is_numeric( $body['score'] ) ? self::PAIR_VALID : self::PAIR_NOT_V3;
	}

	/**
	 * The decoded answer, or the error code describing why there is none.
	 *
	 * @return array<string, mixed>|string
	 */
	private function post( string $secret, string $response, string $remote_ip ) {
		$fields = array(
			'secret'   => $secret,
			'response' => $response,
		);
		if ( '' !== $remote_ip ) {
			$fields['remoteip'] = $remote_ip;
		}

		$reply = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'     => self::TIMEOUT_SECONDS,
				'redirection' => 0,
				// Its own, so Google is not sent the site's address in WordPress's default.
				'user-agent'  => PluginBuild::user_agent(),
				'body'        => $fields,
			)
		);

		if ( is_wp_error( $reply ) ) {
			Logger::log_warning( '[recaptcha] siteverify request failed', array( 'error_code' => (string) $reply->get_error_code() ) );
			return 'http-request-failed';
		}

		$status = (int) wp_remote_retrieve_response_code( $reply );
		if ( 200 !== $status ) {
			Logger::log_warning( '[recaptcha] siteverify answered an unexpected status', array( 'http' => $status ) );
			return 'http-' . $status;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $reply ), true );

		return is_array( $body ) ? $body : 'invalid-json';
	}

	/** Whether `$token` is short enough and in the token alphabet; refused unsent otherwise. */
	private static function well_formed( string $token ): bool {
		return strlen( $token ) <= self::MAX_TOKEN_LENGTH && 1 === preg_match( '/' . self::TOKEN_PATTERN . '/D', $token );
	}

	/**
	 * Google's `error-codes`, strings only.
	 *
	 * @param array<string, mixed> $body
	 * @return string[]
	 */
	private static function error_codes( array $body ): array {
		$codes = $body['error-codes'] ?? array();

		return is_array( $codes ) ? array_values( array_filter( $codes, 'is_string' ) ) : array();
	}

	/**
	 * Whether Google's `hostname` is the blog serving the form: its `home_url()` or its
	 * `site_url()` host, both normalised the way the network inventory reports hosts.
	 */
	private static function host_allowed( string $hostname ): bool {
		$reported = NetworkSitesInventory::reported_host( $hostname );
		if ( '' === $reported ) {
			return false;
		}

		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( is_string( $host ) && NetworkSitesInventory::reported_host( $host ) === $reported ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the token was issued within {@see self::MAX_TOKEN_AGE}.
	 *
	 * @param mixed $challenge_ts ISO 8601, as Google sends it.
	 */
	private static function fresh( $challenge_ts ): bool {
		if ( ! is_string( $challenge_ts ) || '' === $challenge_ts ) {
			return false;
		}

		$issued = strtotime( $challenge_ts );
		if ( false === $issued ) {
			return false;
		}

		$age = time() - $issued;

		return $age <= self::MAX_TOKEN_AGE && $age >= -self::MAX_CLOCK_SKEW;
	}
}
