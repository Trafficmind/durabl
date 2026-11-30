<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\TwoFactor\TwoFactorEnrollmentStats;

defined( 'ABSPATH' ) || exit;

/**
 * The enrollment providers the User Summary reads.
 *
 * A method registers by taking its provider as a constructor dependency here (the
 * container autowires it) and keying it below. A method missing from this map is
 * reported `available: false` with a null count — never a zero nobody measured — so
 * leaving one out is a visible gap rather than a wrong figure.
 */
class EnrollmentStatsRegistry {

	/** @var TwoFactorEnrollmentStats */
	private $two_factor;
	/** @var PasskeyEnrollmentStats */
	private $passkeys;

	public function __construct(
		TwoFactorEnrollmentStats $two_factor,
		PasskeyEnrollmentStats $passkeys
	) {
		$this->two_factor = $two_factor;
		$this->passkeys   = $passkeys;
	}

	/**
	 * Every registered provider.
	 *
	 * @return array<string, EnrollmentStatsProvider> Keyed by {@see EnrollmentStatsProvider::method()}.
	 */
	public function providers(): array {
		return array(
			$this->two_factor->method() => $this->two_factor,
			$this->passkeys->method()   => $this->passkeys,
		);
	}
}
