<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\PasswordAuthGate;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * "Sign-in" on the Users screen: what each account signs in with, and who still owes a
 * required method.
 *
 * The one surface where an administrator rolling a requirement out can see where their
 * team actually is. The User Summary counts; this names.
 *
 * Unlike the Last login column beside it this is **not** behind a setting: it reports a
 * security state rather than offering a convenience, and switching it off would hide
 * exactly the rows an operator needs before the grace period ends.
 *
 * **One query for the whole page.** The passkey set is read once and kept for the
 * request (`enrolled_user_ids()`), because the alternative is a query per row; the
 * second factor and the grace stamp are user meta, which core has already primed for
 * every row the list table loaded.
 */
class LoginSecurityStatusColumn {

	private const COLUMN = DURABL_PREFIX . 'login_security';

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorService */
	private $two_factor;

	/**
	 * Accounts holding a credential, read once per request.
	 *
	 * @var int[]|null
	 */
	private $with_passkeys;

	public function __construct(
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	public function register(): void {
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'wpmu_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render' ), 10, 3 );
	}

	/**
	 * Append the column to a user list.
	 *
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$columns[ self::COLUMN ] = __( 'Sign-in', 'durabl' );

		return $columns;
	}

	/**
	 * One account's cell.
	 *
	 * @param string $output      What another handler already produced.
	 * @param string $column_name The column being rendered.
	 * @param int    $user_id
	 * @return string
	 */
	public function render( $output, $column_name = '', $user_id = 0 ) {
		if ( self::COLUMN !== $column_name ) {
			return $output;
		}

		$user = get_userdata( (int) $user_id );

		if ( ! $user instanceof \WP_User ) {
			return $output;
		}

		$has_passkey = in_array( (int) $user_id, $this->with_passkeys(), true );
		$method      = $this->two_factor->active_method( (int) $user_id );
		$requirement = MethodRequirement::for_user( $user, $has_passkey, null !== $method );

		$held = self::held( $has_passkey, $method );

		if ( ! $requirement->owed ) {
			return '' === $held
				? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">'
					. esc_html__( 'Password only', 'durabl' ) . '</span>'
				: esc_html( $held );
		}

		return sprintf( '<strong>%s</strong>', esc_html( self::demand( $requirement, $user, $has_passkey ) ) );
	}

	/**
	 * What the cell says about an account that still owes a method.
	 *
	 * Four states: locked out, setup due at the next sign-in, not started, and the date
	 * the requirement starts — which is also what a demand past its date that the login
	 * page cannot enforce reads as, since claiming a lockout there would be wrong. The
	 * one easy to miss during a rollout is "not started": every account that has not
	 * signed in since the policy was written, most of them at first.
	 *
	 * A demand past its date that *is* enforced is not a lockout either, for nearly every
	 * account: the next password sign-in on the login page leads into the setup form
	 * (`LoginChallenge::require_enrollment()`), and completing it finishes the sign-in.
	 * The one account it is a lockout for has turned password sign-in off ("passkeys
	 * only") on an installation that allows no password reset — its password is refused
	 * before the setup form is reached, its passkey sign-in is refused at the session
	 * gate, and the reset that would give it the password back is not offered.
	 */
	private static function demand( MethodRequirement $requirement, \WP_User $user, bool $has_passkey ): string {
		if ( $requirement->enforceable() ) {
			if ( ! PasskeyPolicy::password_auth_enabled( $user, $has_passkey )
				&& ! PasswordAuthGate::password_reset_available( $user ) ) {
				return __( 'Required — locked out', 'durabl' );
			}

			return __( 'Required — setup due at next sign-in', 'durabl' );
		}

		if ( $requirement->grace_ends_at <= 0 ) {
			return __( 'Required — not started', 'durabl' );
		}

		return sprintf(
			/* translators: %s: date the requirement starts, in the site's format. */
			__( 'Required from %s', 'durabl' ),
			Time::date( (string) get_option( 'date_format' ), $requirement->grace_ends_at )
		);
	}

	/**
	 * What the account actually signs in with today, or '' for a password alone.
	 *
	 * Both are listed where both exist: which one a person reaches for is theirs to
	 * choose, and a cell naming only one would read as the other being absent.
	 */
	private static function held( bool $has_passkey, ?string $method ): string {
		$parts = array();

		if ( $has_passkey ) {
			$parts[] = __( 'Passkey', 'durabl' );
		}

		if ( TwoFactorService::METHOD_EMAIL === $method ) {
			$parts[] = __( 'Two-factor authentication by email', 'durabl' );
		} elseif ( null !== $method ) {
			$parts[] = __( 'Two-factor authentication by app', 'durabl' );
		}

		return implode( ', ', $parts );
	}

	/**
	 * The passkey set, read on first use and kept for the rest of the request.
	 *
	 * @return int[]
	 */
	private function with_passkeys(): array {
		if ( null === $this->with_passkeys ) {
			$this->with_passkeys = $this->passkeys->enrolled_user_ids();
		}

		return $this->with_passkeys;
	}
}
