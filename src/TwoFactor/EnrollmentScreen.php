<?php

namespace Durabl\Plugin\TwoFactor;

defined( 'ABSPATH' ) || exit;

/**
 * Where an enrolment held by {@see LoginChallenge} is shown: the expired screen and the
 * three enrolment steps.
 *
 * Presentation only. Every decision — the token, the attempts, the resend, the session —
 * stays in {@see LoginChallenge}, which calls exactly one of these per request.
 * {@see LoginScreen} renders `wp-login.php`'s chrome and ends the response there; the
 * shop's implementation stages the screen for the My Account page the request goes on to
 * render. The code step is {@see ChallengeScreen}'s alone: the shop asks for a code inside
 * its own login form instead.
 *
 * The field names are the contract between the two halves: what a screen prints is what
 * {@see LoginChallenge} reads back.
 */
interface EnrollmentScreen {

	public const FIELD_TOKEN  = 'durabl_2fa_token';
	public const FIELD_CODE   = 'durabl_2fa_code';
	public const FIELD_RESEND = 'durabl_2fa_resend';
	public const FIELD_METHOD = 'durabl_2fa_method';
	public const FIELD_DONE   = 'durabl_2fa_done';

	/** The step is over: the token is gone and the person has to sign in again. */
	public function expired( \WP_Error $error ): void;

	/** Enrolment, step one: the method choice. */
	public function choose( string $token, bool $interim, ?\WP_Error $error ): void;

	/**
	 * Enrolment, step two: the setup key (or the emailed code's notice) and the field
	 * that proves it.
	 *
	 * @param string $method `totp` or `email`.
	 * @param string $secret The TOTP secret, `''` for an email setup or a repeated attempt.
	 */
	public function verify( string $token, string $method, string $secret, string $otpauth_uri, bool $interim, ?\WP_Error $error ): void;

	/**
	 * Enrolment, step three: the backup codes, shown once.
	 *
	 * @param string[] $codes
	 */
	public function codes( string $token, array $codes, bool $interim ): void;
}
