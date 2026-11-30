<?php

namespace Durabl\Plugin\TwoFactor;

defined( 'ABSPATH' ) || exit;

/**
 * Where a sign-in held by {@see LoginChallenge} on `wp-login.php` is shown: the
 * enrolment screens of {@see EnrollmentScreen} and the code step.
 */
interface ChallengeScreen extends EnrollmentScreen {

	/** The code step's "do not ask again on this device" box. */
	public const FIELD_TRUST = 'durabl_2fa_trust';

	/**
	 * The code step.
	 *
	 * @param string         $token   The step token.
	 * @param bool           $email   Whether the account's factor is the emailed code.
	 * @param bool           $interim Whether this is `wp-login.php`'s interim (modal) sign-in.
	 * @param \WP_Error|null $notice  What to show above the form; errors whose data is
	 *                                `message` are informational.
	 */
	public function code_form( string $token, bool $email, bool $interim, ?\WP_Error $notice ): void;
}
