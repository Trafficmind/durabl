<?php

namespace Durabl\Plugin\TwoFactor;

defined( 'ABSPATH' ) || exit;

/**
 * The second factor in `wp-login.php`'s own chrome: the code form, the expired screen,
 * and the enrolment steps {@see EnrollmentForms} draws. Every form posts back to a
 * `wp-login.php` action {@see LoginChallenge} handles.
 */
class LoginScreen implements ChallengeScreen {

	/** @var EnrollmentForms */
	private $forms;

	public function __construct( EnrollmentForms $forms ) {
		$this->forms = $forms;
	}

	public function code_form( string $token, bool $email, bool $interim, ?\WP_Error $notice ): void {
		if ( $interim ) {
			$GLOBALS['interim_login'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$action = add_query_arg( 'action', LoginChallenge::ACTION, wp_login_url() );

		$message = '<p class="message">' . esc_html(
			$email
				? __( 'Enter the 6-digit code we emailed you. If it does not arrive, enter one of your backup codes instead — each one works only once.', 'durabl' )
				: __( 'Enter the 6-digit code from your authenticator app. If you have lost access to it, enter one of your backup codes instead — each one works only once.', 'durabl' )
		) . '</p>';

		login_header( __( 'Two-Factor Authentication', 'durabl' ), $message, $notice );
		?>
		<form name="<?php echo esc_attr( LoginChallenge::ACTION ); ?>" id="loginform" action="<?php echo esc_url( $action ); ?>" method="post" autocomplete="off">
			<p>
				<?php // Named after the plugin: another 2FA plugin may ask for its own code. ?>
				<label for="<?php echo esc_attr( self::FIELD_CODE ); ?>"><?php esc_html_e( 'Durabl 2FA Code', 'durabl' ); ?></label>
				<input type="text" name="<?php echo esc_attr( self::FIELD_CODE ); ?>" id="<?php echo esc_attr( self::FIELD_CODE ); ?>" class="input" value="" size="20" maxlength="32" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required autofocus />
			</p>
			<?php if ( TwoFactorPolicy::remember_device() && ! $interim ) : ?>
				<?php // Not offered in an interim login: that is a session being re-opened in a modal, not a device being chosen. ?>
				<p>
					<label for="<?php echo esc_attr( self::FIELD_TRUST ); ?>">
						<input type="checkbox" name="<?php echo esc_attr( self::FIELD_TRUST ); ?>" id="<?php echo esc_attr( self::FIELD_TRUST ); ?>" value="1" />
						<?php
						printf(
							/* translators: %d: number of days a device stays remembered. */
							esc_html( _n( 'Do not ask again on this device for %d day', 'Do not ask again on this device for %d days', RememberedDevice::DAYS, 'durabl' ) ),
							absint( RememberedDevice::DAYS )
						);
						?>
					</label>
				</p>
			<?php endif; ?>
			<input type="hidden" name="<?php echo esc_attr( self::FIELD_TOKEN ); ?>" value="<?php echo esc_attr( $token ); ?>" />
			<?php if ( $interim ) : ?>
				<input type="hidden" name="interim-login" value="1" />
			<?php endif; ?>
			<p class="submit">
				<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Verify', 'durabl' ); ?>" />
				<?php if ( $email ) : ?>
					<button type="submit" name="<?php echo esc_attr( self::FIELD_RESEND ); ?>" value="1" class="button button-large" formnovalidate><?php esc_html_e( 'Resend code', 'durabl' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<?php if ( ! $interim ) : ?>
			<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Sign in again', 'durabl' ); ?></a></p>
		<?php endif; ?>
		<?php
		login_footer( self::FIELD_CODE );
	}

	public function expired( \WP_Error $error ): void {
		login_header( __( 'Two-Factor Authentication', 'durabl' ), '', $error );
		?>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Sign in again', 'durabl' ); ?></a></p>
		<?php
		login_footer();
	}

	public function choose( string $token, bool $interim, ?\WP_Error $error ): void {
		$this->forms->choose( self::setup_action(), $token, $interim, $error );
	}

	public function verify( string $token, string $method, string $secret, string $otpauth_uri, bool $interim, ?\WP_Error $error ): void {
		$this->forms->verify( self::setup_action(), $token, $method, $secret, $otpauth_uri, $interim, $error );
	}

	public function codes( string $token, array $codes, bool $interim ): void {
		$this->forms->codes( self::setup_action(), $token, $codes, $interim );
	}

	private static function setup_action(): string {
		return add_query_arg( 'action', LoginChallenge::ACTION_SETUP, wp_login_url() );
	}
}
