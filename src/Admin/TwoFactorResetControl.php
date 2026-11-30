<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\TwoFactor\TwoFactorReset;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * "Reset two-factor authentication" on **another account's** edit screen — the
 * administrator's half of {@see TwoFactorReset}, for an account holder who has lost both
 * the authenticator and the backup codes.
 *
 * **Only on `user-edit.php`.** `show_user_profile` is not hooked, and core never fires
 * `edit_user_profile_update` for one's own profile: an account that can still sign in
 * turns its factor off on Login Security → My 2FA, with a code.
 *
 * **A checkbox inside core's profile form, applied when it is saved**, which is the shape
 * that fits that screen:
 * - the hook core offers there renders *inside* `<form id="your-profile">`, so a form of
 *   our own would be nested, which is invalid markup;
 * - a submit button there would be the first one in the form — `edit_user_profile` runs
 *   before core's "Update User" — and so the button an Enter key in any profile field
 *   presses, turning a typo fix into a reset;
 * - redirecting the button to `admin-post.php` (`formaction`) would carry core's own
 *   hidden `action=update` along with it, which is what `admin-post.php` dispatches on.
 *
 * Core verifies `update-user_{id}` and `edit_user` before `edit_user_profile_update`
 * fires; the row adds a nonce of its own for this one action, so a reset is never applied
 * by a profile submission that did not draw it. Every other condition is
 * {@see TwoFactorReset::authorize()}'s, re-checked on save and never inferred from the
 * row having been drawn. The outcome is handed to the next screen through a short-lived
 * transient keyed to the acting administrator, since core redirects after the save.
 */
class TwoFactorResetControl {

	public const FIELD_RESET  = 'durabl_2fa_reset';
	public const FIELD_NONCE  = 'durabl_2fa_reset_nonce';
	public const NONCE_ACTION = 'durabl_2fa_reset_';

	/** One notice per administrator, read once by the screen core redirects to. */
	public const NOTICE_TRANSIENT = DURABL_PREFIX . '2fa_reset_notice_';

	private const NOTICE_TTL = 5 * MINUTE_IN_SECONDS;

	/** @var TwoFactorReset */
	private $reset;
	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		TwoFactorReset $reset,
		TwoFactorService $two_factor
	) {
		$this->reset      = $reset;
		$this->two_factor = $two_factor;
	}

	public function register(): void {
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
		add_action( 'all_admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * The row, for an account with two-factor authentication on and an administrator
	 * allowed to reset it.
	 *
	 * @param \WP_User $user The account being edited.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || true !== $this->reset->authorize( wp_get_current_user(), $user ) ) {
			return;
		}

		$method = $this->two_factor->active_method( $user->ID );
		if ( null === $method ) {
			return;
		}

		?>
		<h2><?php esc_html_e( 'Durabl two-factor authentication', 'durabl' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Two-factor authentication', 'durabl' ); ?></th>
				<td>
					<p><strong><?php echo esc_html( self::method_label( $method ) ); ?></strong></p>
					<p>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( self::FIELD_RESET ); ?>" value="1" />
							<?php esc_html_e( 'Reset two-factor authentication for this account', 'durabl' ); ?>
						</label>
						<?php wp_nonce_field( self::NONCE_ACTION . $user->ID, self::FIELD_NONCE, false ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Use this when the account holder has lost both their authenticator and their backup codes. It removes the account’s two-factor authentication and backup codes, signs the account out everywhere and emails the account holder. The account can then sign in with its password and set up two-factor authentication again. Applied when you update the user.', 'durabl' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Applies the reset when it was asked for.
	 *
	 * @param int $user_id The account being saved.
	 */
	public function save( $user_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- core verifies `update-user_{id}` before this hook fires; this action's own nonce is checked below.
		if ( empty( $_POST[ self::FIELD_RESET ] ) ) {
			return;
		}

		$nonce = isset( $_POST[ self::FIELD_NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_NONCE ] ) ) : '';
		// phpcs:enable

		$target = get_userdata( (int) $user_id );
		if ( ! $target instanceof \WP_User ) {
			return;
		}

		$actor = wp_get_current_user();

		if ( ! (bool) wp_verify_nonce( $nonce, self::NONCE_ACTION . $target->ID ) ) {
			$this->store_notice(
				$actor->ID,
				'error',
				__( 'Two-factor authentication was not reset: the page had expired. Reload it and try again.', 'durabl' )
			);

			return;
		}

		$result = $this->reset->reset( $target, $actor );

		if ( is_wp_error( $result ) ) {
			$this->store_notice( $actor->ID, 'error', $result->get_error_message() );

			return;
		}

		$name = '' !== $target->display_name ? $target->display_name : $target->user_login;

		$this->store_notice(
			$actor->ID,
			$result['notified'] ? 'success' : 'warning',
			$result['notified']
				/* translators: %s: the account's display name. */
				? sprintf( __( 'Two-factor authentication was reset for %s. The account was signed out everywhere and the account holder was notified by email.', 'durabl' ), $name )
				/* translators: %s: the account's display name. */
				: sprintf( __( 'Two-factor authentication was reset for %s and the account was signed out everywhere, but the notification email could not be sent', 'durabl' ), $name )
		);
	}

	/**
	 * The outcome of this administrator's last reset, once.
	 */
	public function render_notice(): void {
		$actor_id = get_current_user_id();
		if ( $actor_id <= 0 ) {
			return;
		}

		$notice = get_transient( self::NOTICE_TRANSIENT . $actor_id );
		if ( ! is_array( $notice ) || ! isset( $notice['type'], $notice['message'] ) ) {
			return;
		}

		delete_transient( self::NOTICE_TRANSIENT . $actor_id );

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( (string) $notice['type'] ),
			esc_html( (string) $notice['message'] )
		);
	}

	private function store_notice( int $actor_id, string $type, string $message ): void {
		set_transient(
			self::NOTICE_TRANSIENT . $actor_id,
			array(
				'type'    => $type,
				'message' => $message,
			),
			self::NOTICE_TTL
		);
	}

	private static function method_label( string $method ): string {
		return TwoFactorService::METHOD_EMAIL === $method
			? __( 'On — codes sent by email', 'durabl' )
			: __( 'On — authenticator app', 'durabl' );
	}
}
