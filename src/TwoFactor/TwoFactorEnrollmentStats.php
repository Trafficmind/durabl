<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider;
use Durabl\Plugin\Repository\Query\UserEnrollmentScope;
use Durabl\Plugin\Repository\TwoFactorEnrollmentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * How many accounts hold an active second factor — the 2FA module's half of the
 * User Summary.
 *
 * `enabled()` is the installation's switch ({@see TwoFactorPolicy}), so while it is off
 * the summary reports zero rather than the factors still on file: no sign-in asks for
 * one, and the figure is about protection in force. Switching it back on returns the
 * count untouched, exactly as it returns the factors.
 */
class TwoFactorEnrollmentStats implements EnrollmentStatsProvider {

	/** @var TwoFactorEnrollmentRepository */
	private $repository;

	public function __construct( TwoFactorEnrollmentRepository $repository ) {
		$this->repository = $repository;
	}

	public function method(): string {
		return self::TWO_FACTOR;
	}

	public function enabled(): bool {
		return TwoFactorPolicy::two_factor_enabled();
	}

	public function count_enrolled(): int {
		return $this->repository->count_enrolled_users();
	}

	/**
	 * Enrolled accounts per role of the blog this runs in.
	 *
	 * @return array<string, int>
	 */
	public function count_enrolled_by_role(): array {
		return UserEnrollmentScope::tally_roles( $this->repository->enrolled_role_capabilities() );
	}
}
