<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * More time for an account a role has newly started to require a method from: a row on
 * **another account's** edit screen letting an administrator start its grace period over.
 *
 * **Not a recovery tool for a lost authenticator.** `MethodRequirement::for_user()` reads
 * `owed` as "meets none of the required methods" — an account that already enrolled a
 * factor is never `owed`, whatever has since happened to the device it enrolled with, so
 * this row does not even render for one. That is not an oversight: the grace meta it
 * writes is read only by `LoginChallenge::require_enrollment()`, which the sign-in gate
 * reaches only while the account holds **no** factor at all
 * (`LoginChallenge::intercept()`); an account with one on file goes straight to the
 * ordinary code step, which this mechanism has no hook into. Waving that step through for
 * one sign-in would be a second factor that an administrator can quietly skip; recovering
 * a lost authenticator is instead an explicit, logged reset of the whole factor, with the
 * account's sessions ended and its holder told ({@see TwoFactorResetControl}), after which
 * the account holds nothing and this row applies to it. What this does is postpone the
 * **start** of a requirement that has not been enrolled into yet, which is the one case
 * where "sign in with the password and set a method up" is actually something the account
 * can do.
 *
 * Without it the only cure for that one case is `wp user meta delete` over SSH, which an
 * installation on shared hosting does not have.
 *
 * **Only on `user-edit.php`.** `show_user_profile` is deliberately not hooked: on a
 * single-site install the administrator is their own, and a reset button on one's own
 * profile is a locked-out person handing themselves another period — a requirement that
 * can be postponed by the person it applies to is not a requirement. Their own screen is
 * Login Security → My 2FA, which shows the state without offering a way round it.
 *
 * **Inside the profile form, saved with it.** No nested form (invalid markup inside
 * core's), no inline script, and no nonce of its own — core's `update-user_{id}` already
 * covers the submission this rides on.
 */
class GracePeriodControl {

	private const FIELD_ACTION = 'durabl_grace_action';
	private const FIELD_DAYS   = 'durabl_grace_days';

	private const ACTION_GRANT  = 'grant';
	private const ACTION_REVOKE = 'revoke';

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	public function register(): void {
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * The row, when there is something to say about this account.
	 *
	 * @param \WP_User $user The account being edited.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || ! $this->may_manage() ) {
			return;
		}

		$requirement = $this->requirement( $user );

		if ( ! $requirement->owed ) {
			// Nothing is being demanded of this account, so there is no period to move —
			// including an account that already enrolled a method, whatever has since
			// happened to it (see the class docblock: this is not where that is handled).
			return;
		}

		$revokable = MethodRequirement::revokable( $user->ID );
		?>
		<h2><?php esc_html_e( 'Durabl sign-in requirement', 'durabl' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Grace period', 'durabl' ); ?></th>
				<td>
					<p><strong><?php echo esc_html( self::status( $requirement ) ); ?></strong></p>
					<p>
						<label>
							<input type="radio" name="<?php echo esc_attr( self::FIELD_ACTION ); ?>" value="" checked />
							<?php esc_html_e( 'Leave as it is', 'durabl' ); ?>
						</label>
					</p>
					<p>
						<label>
							<input type="radio" name="<?php echo esc_attr( self::FIELD_ACTION ); ?>" value="<?php echo esc_attr( self::ACTION_GRANT ); ?>" />
							<?php esc_html_e( 'Start the grace period again, for', 'durabl' ); ?>
						</label>
						<input type="number" name="<?php echo esc_attr( self::FIELD_DAYS ); ?>" value="<?php echo esc_attr( (string) GeneralPolicy::grace_days() ); ?>" min="0" max="<?php echo esc_attr( (string) GeneralPolicy::MAX_GRACE_DAYS ); ?>" class="small-text" />
						<?php esc_html_e( 'days', 'durabl' ); ?>
					</p>
					<?php if ( $revokable ) : ?>
						<p>
							<label>
								<input type="radio" name="<?php echo esc_attr( self::FIELD_ACTION ); ?>" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>" />
								<?php esc_html_e( 'Take back the grace period granted here, requiring the method now', 'durabl' ); ?>
							</label>
						</p>
					<?php endif; ?>
					<p class="description">
						<?php esc_html_e( 'This only moves the deadline. The account sets up its own sign-in method; nobody else can do it for them.', 'durabl' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Apply the choice, if one was made.
	 *
	 * The capability is re-checked here and not trusted from the render: a POST reaches
	 * this hook whether or not the field was ever drawn.
	 *
	 * @param int $user_id The account being saved.
	 */
	public function save( $user_id ): void {
		$user = get_userdata( (int) $user_id );

		if ( ! $user instanceof \WP_User || ! $this->may_manage() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- core verifies `update-user_{id}` before this hook fires.
		$action = isset( $_POST[ self::FIELD_ACTION ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD_ACTION ] ) ) : '';
		$days   = isset( $_POST[ self::FIELD_DAYS ] ) ? (int) $_POST[ self::FIELD_DAYS ] : GeneralPolicy::grace_days();
		// phpcs:enable

		if ( self::ACTION_GRANT === $action ) {
			MethodRequirement::grant( $user, $days );
			self::log( 'A Login Security grace period was granted.', $user->ID, $days );

			return;
		}

		// Nothing to take back unless this administrator's own grant is still standing.
		if ( self::ACTION_REVOKE === $action && MethodRequirement::revokable( $user->ID ) ) {
			MethodRequirement::revoke( $user );
			self::log( 'A Login Security grace period was taken back.', $user->ID, 0 );
		}
	}

	/**
	 * Both keys are already in `LogSanitizer::ALLOWED_KEYS`, and the account is named by
	 * **id** rather than login: the line has to say whose deadline moved to be worth
	 * writing, and an id is the identifier this plugin already stores and exports for a
	 * person, where a login is the name they sign in with.
	 */
	private static function log( string $message, int $user_id, int $days ): void {
		Logger::log_info(
			$message,
			array(
				'id'     => $user_id,
				'period' => $days,
			)
		);
	}

	/**
	 * What the row reports before offering to change it.
	 *
	 * Whether the account is actually held at sign-in is `enforceable()`, not a raw
	 * comparison against `grace_ends_at` — a requirement past its deadline but holding
	 * only a passkey is never enforced (a passkey cannot be registered from the login
	 * screen), and saying otherwise here would tell an administrator the account is
	 * locked out when it is not.
	 */
	private static function status( MethodRequirement $requirement ): string {
		if ( $requirement->enforceable() ) {
			return __( 'Required now — this account cannot sign in until it sets up a method', 'durabl' );
		}

		if ( $requirement->grace_ends_at <= 0 ) {
			return __( 'Required, but the countdown has not started: it begins the next time this account signs in', 'durabl' );
		}

		if ( time() >= $requirement->grace_ends_at ) {
			return __( 'Past its deadline, but not enforced at sign-in: a passkey cannot be registered from the login screen, so this account can still sign in without one', 'durabl' );
		}

		return sprintf(
			/* translators: %s: date and time the requirement starts, in the site's format. */
			__( 'Required from %s', 'durabl' ),
			Time::date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $requirement->grace_ends_at )
		);
	}

	private function requirement( \WP_User $user ): MethodRequirement {
		return MethodRequirement::for_user(
			$user,
			$this->passkeys->count_for_user( $user->ID ) > 0,
			$this->two_factor->is_enabled( $user->ID )
		);
	}

	/**
	 * Who may move someone else's deadline.
	 *
	 * `manage_network_options` on a network and `manage_options` on a single site, through
	 * the one seam that knows which: a factor belongs to the account and an account is the
	 * installation's, so a subsite administrator postponing it would be relaxing a
	 * requirement on an account that signs in to their neighbours' blogs too.
	 */
	private function may_manage(): bool {
		return current_user_can( Scope::capability( Scope::NETWORK ) );
	}
}
