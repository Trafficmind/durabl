<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\Query\UserEnrollmentScope;

defined( 'ABSPATH' ) || exit;

/**
 * How many accounts sign in with a passkey — the passkey module's half of the
 * User Summary.
 *
 * `enabled()` is the installation's switch, so a network that has turned passkeys off
 * reports zero rather than the credentials still on file: nobody is signing in with one
 * while it is off, and the summary is about protection in force, not about rows.
 */
class PasskeyEnrollmentStats implements EnrollmentStatsProvider {

	/** @var PasskeyRepository */
	private $repository;

	public function __construct( PasskeyRepository $repository ) {
		$this->repository = $repository;
	}

	public function method(): string {
		return self::PASSKEYS;
	}

	public function enabled(): bool {
		return PasskeyPolicy::passkeys_enabled();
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
