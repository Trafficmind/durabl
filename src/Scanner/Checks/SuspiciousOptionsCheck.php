<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Registration risk and siteurl/home mismatch, per site: `default_role`, `siteurl` and
 * `home` are the blog's own, and one subsite left on "anyone can register as
 * administrator" is the finding that matters.
 *
 * Whether registration is open at all is the exception — a network answers that once,
 * for every blog on it, so it comes from {@see ScanSites::registration_open()}.
 */
class SuspiciousOptionsCheck extends AbstractCheck {

	public function id(): string {
		return ScanSettings::CHECK_SUSPICIOUS_OPTIONS;
	}

	public function label(): string {
		return __( 'Checking WordPress configuration options for suspicious changes', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		return $this->walk_sites(
			$state,
			function (): array {
				return array_merge(
					$this->check_registration_risk(),
					$this->check_url_mismatch()
				);
			}
		);
	}

	/**
	 * Evaluates the registration-risk matrix (default role × open registration)
	 * and returns the single most appropriate finding.
	 *
	 * Severity is driven by the default role tier (administrator → critical,
	 * any other elevated role → high, subscriber → at most a medium open-
	 * registration notice); the wording then varies by whether public
	 * registration is enabled. Handling both axes in one place avoids the
	 * double-reporting that two coupled checks would risk.
	 *
	 * @return CheckFinding[]
	 */
	private function check_registration_risk(): array {
		// `default_role` is genuinely this blog's — it is what a user added to it
		// receives — while whether registration is open at all is the installation's
		// answer on a network ({@see ScanSites::registration_open()}).
		$role              = (string) get_option( 'default_role', 'subscriber' );
		$registration_open = ScanSites::registration_open();

		if ( 'administrator' === $role ) {
			return array(
				$registration_open
					? $this->critical(
						CheckFinding::TYPE_CONFIG_ISSUE,
						__( 'Public registration creates administrator accounts', 'durabl' ),
						__( 'Anyone can create an account on this site and each new account is granted administrator privileges. Disable public registration or change the default role to Subscriber immediately.', 'durabl' ),
						array( 'default_role' => $role )
					)
					: $this->critical(
						CheckFinding::TYPE_CONFIG_ISSUE,
						__( 'The default user role is Administrator', 'durabl' ),
						__( 'Any newly registered user is automatically granted administrator privileges. This is a critical security misconfiguration — change the default role to Subscriber immediately under Settings → General.', 'durabl' ),
						array( 'default_role' => $role )
					),
			);
		}

		if ( 'subscriber' !== $role ) {
			$role_label = wp_roles()->get_names()[ $role ] ?? $role;
			return array(
				$registration_open
					? $this->high(
						CheckFinding::TYPE_CONFIG_ISSUE,
						sprintf(
							/* translators: role name */
							__( 'Public registration grants elevated role: %s', 'durabl' ),
							$role_label
						),
						__( 'Anyone can create an account on this site and new accounts receive elevated privileges. Disable public registration or change the default role to Subscriber.', 'durabl' ),
						array( 'default_role' => $role )
					)
					: $this->high(
						CheckFinding::TYPE_CONFIG_ISSUE,
						sprintf(
							/* translators: role name */
							__( 'Default user role is set to an elevated role: %s', 'durabl' ),
							$role_label
						),
						__( 'Newly registered users are automatically granted elevated privileges. Change the default role to Subscriber to prevent unauthorised access.', 'durabl' ),
						array( 'default_role' => $role )
					),
			);
		}

		if ( $registration_open ) {
			return array(
				$this->medium(
					CheckFinding::TYPE_CONFIG_ISSUE,
					__( 'Public user registration is enabled', 'durabl' ),
					__( 'Anyone can create a subscriber account on this site. If public registration is not required, disable it under Settings → General to reduce the attack surface.', 'durabl' ),
					array( 'default_role' => $role )
				),
			);
		}

		return array();
	}

	/**
	 * Reports a site URL whose host differs from the home URL's.
	 *
	 * @return CheckFinding[]
	 */
	private function check_url_mismatch(): array {
		$siteurl = rtrim( (string) get_option( 'siteurl', '' ), '/' );
		$home    = rtrim( (string) get_option( 'home', '' ), '/' );

		if ( '' === $siteurl || '' === $home || $siteurl === $home ) {
			return array();
		}

		// siteurl ≠ home is legitimate when WordPress is installed in a subdirectory —
		// only flag when the hosts differ, which indicates a potential redirect injection.
		$siteurl_host = wp_parse_url( $siteurl, PHP_URL_HOST );
		$home_host    = wp_parse_url( $home, PHP_URL_HOST );

		if ( $siteurl_host === $home_host ) {
			return array();
		}

		return array(
			$this->high(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'The WordPress siteurl and home URLs use different domains', 'durabl' ),
				sprintf(
					/* translators: 1: siteurl value, 2: home URL value */
					__( 'The siteurl is “%1$s”, but home is “%2$s”. Different domains may indicate a redirect injection or misconfiguration. Verify both URLs in Settings → General.', 'durabl' ),
					$siteurl,
					$home
				),
				array(
					'siteurl' => $siteurl,
					'home'    => $home,
				)
			),
		);
	}
}
