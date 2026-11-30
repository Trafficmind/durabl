<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaVerifier;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings, the reCAPTCHA card.
 *
 * **The secret is write-only**: no answer carries it, only `secret_key_set`. A changed key
 * pair is checked against Google before it is stored, with a token the settings screen
 * minted from the site key being saved — under fail-closed, a wrong or mismatched pair
 * would otherwise send every sign-in through email — and an unreachable Google saves
 * nothing, so the operator retries rather than storing keys nobody checked.
 */
class RecaptchaSettingsService {

	/** @var RecaptchaVerifier */
	private $verifier;

	public function __construct( RecaptchaVerifier $verifier ) {
		$this->verifier = $verifier;
	}

	/**
	 * The settings as the card shows them; the secret only as whether one is stored.
	 *
	 * @return array{enabled: bool, site_key: string, secret_key_set: bool, threshold: float, test_mode: bool, active: bool}
	 */
	public function get(): array {
		return array(
			'enabled'        => RecaptchaPolicy::is_enabled(),
			'site_key'       => RecaptchaPolicy::site_key(),
			'secret_key_set' => RecaptchaPolicy::secret_key_set(),
			'threshold'      => RecaptchaPolicy::threshold(),
			'test_mode'      => RecaptchaPolicy::test_mode(),
			'active'         => RecaptchaPolicy::is_active(),
		);
	}

	/**
	 * Store the settings. `secret_key` null or empty keeps the stored one; a changed pair
	 * needs `key_check_token`.
	 *
	 * @param array{enabled: bool, site_key: string, secret_key?: string|null, key_check_token?: string|null, threshold: float, test_mode: bool} $data Validated by the route schema.
	 * @return array{enabled: bool, site_key: string, secret_key_set: bool, threshold: float, test_mode: bool, active: bool}|\WP_Error
	 */
	public function update( array $data ) {
		$site_key = trim( (string) $data['site_key'] );
		$secret   = isset( $data['secret_key'] ) ? trim( (string) $data['secret_key'] ) : '';
		$enabled  = (bool) $data['enabled'];

		if ( $enabled && ( '' === $site_key || ( '' === $secret && ! RecaptchaPolicy::secret_key_set() ) ) ) {
			return ApiError::validation(
				'recaptcha_keys_required',
				__( 'Enter both the site key and the secret key before turning reCAPTCHA on', 'durabl' )
			);
		}

		$pair_secret = '' !== $secret ? $secret : RecaptchaPolicy::secret_key();
		$changed     = '' !== $secret || RecaptchaPolicy::site_key() !== $site_key;
		if ( $changed && '' !== $site_key && '' !== $pair_secret ) {
			$refusal = $this->check_pair( $pair_secret, trim( (string) ( $data['key_check_token'] ?? '' ) ) );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		RecaptchaPolicy::save_settings(
			array(
				'enabled'    => $enabled,
				'site_key'   => $site_key,
				'secret_key' => '' !== $secret ? $secret : null,
				'threshold'  => (float) $data['threshold'],
				'test_mode'  => (bool) $data['test_mode'],
			)
		);

		return $this->get();
	}

	/**
	 * Why the pair cannot be stored, `null` when Google confirmed it.
	 */
	private function check_pair( string $secret, string $token ): ?\WP_Error {
		if ( '' === $token ) {
			return ApiError::validation(
				'recaptcha_key_check_required',
				__( 'The keys could not be checked with Google in this browser, so nothing was saved. Reload the page and try again.', 'durabl' )
			);
		}

		switch ( $this->verifier->verify_key_pair( $secret, $token ) ) {
			case RecaptchaVerifier::PAIR_VALID:
				return null;
			case RecaptchaVerifier::PAIR_SECRET_INVALID:
				return ApiError::validation(
					'recaptcha_secret_invalid',
					__( 'Google did not accept this secret key. Copy it again from the reCAPTCHA admin console.', 'durabl' )
				);
			case RecaptchaVerifier::PAIR_MISMATCH:
				return ApiError::validation(
					'recaptcha_keys_mismatch',
					__( 'Google did not accept this site key and secret key together. Make sure both come from the same reCAPTCHA v3 key.', 'durabl' )
				);
			case RecaptchaVerifier::PAIR_NOT_V3:
				return ApiError::validation(
					'recaptcha_keys_not_v3',
					__( 'These keys are not reCAPTCHA v3 keys. Create a key of the score-based (v3) type.', 'durabl' )
				);
			case RecaptchaVerifier::PAIR_EXPIRED:
				return ApiError::validation(
					'recaptcha_key_check_expired',
					__( 'The key check expired before it reached Google. Save the keys again.', 'durabl' )
				);
			default:
				return ApiError::external_unavailable(
					'recaptcha_unreachable',
					__( 'Google could not be reached to check the keys, so nothing was saved. Please try again.', 'durabl' )
				);
		}
	}
}
