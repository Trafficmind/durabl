<?php

namespace Durabl\Plugin\TwoFactor;

defined( 'ABSPATH' ) || exit;

/**
 * The three screens `wp-login.php` shows an account that must set up a second factor
 * before it may sign in: choose a method, prove it, keep the backup codes.
 *
 * Markup only — every decision is {@see LoginChallenge}'s, which owns the token these
 * forms post back. Kept apart from it so the one method that actually hands out a
 * session, `complete_sign_in()`, stays in a file nothing but sign-in logic touches.
 *
 * **There is no QR code, and that is a choice rather than a gap.** The React tab draws
 * one with `qrcode.react`; this page has no React, and a second encoder — vendored JS or
 * PHP — would be a dependency to ship and to credit for a convenience every authenticator
 * app already offers as manual entry. What is here instead reads better on the device
 * people actually hold while signing in: the key grouped in fours so it can be typed
 * without losing one's place, and the `otpauth://` link, which a phone opens straight
 * into the app.
 */
class EnrollmentForms {

	/**
	 * "Your role requires a second factor" — the method choice.
	 *
	 * @param string          $action Where the form posts.
	 * @param string          $token  The step token.
	 * @param bool            $interim
	 * @param \WP_Error|null  $error
	 */
	public function choose( string $action, string $token, bool $interim, ?\WP_Error $error ): void {
		$message = '<p class="message">' . esc_html__(
			'Your role requires a second step at sign-in, and this account does not have one yet. Set it up now to finish signing in.',
			'durabl'
		) . '</p>';

		login_header( __( 'Set up two-factor authentication', 'durabl' ), $message, $error );
		?>
		<form name="durabl_2fa_setup" id="loginform" action="<?php echo esc_url( $action ); ?>" method="post">
			<p>
				<label>
					<input type="radio" name="durabl_2fa_method" value="<?php echo esc_attr( TwoFactorService::METHOD_TOTP ); ?>" checked />
					<?php esc_html_e( 'Authenticator app', 'durabl' ); ?>
				</label>
				<br />
				<label>
					<input type="radio" name="durabl_2fa_method" value="<?php echo esc_attr( TwoFactorService::METHOD_EMAIL ); ?>" />
					<?php esc_html_e( 'Codes sent by email', 'durabl' ); ?>
				</label>
			</p>
			<?php $this->hidden( $token, $interim ); ?>
			<p class="submit">
				<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Continue', 'durabl' ); ?>" />
			</p>
		</form>
		<?php $this->sign_in_again( $interim ); ?>
		<?php
		login_footer();
	}

	/**
	 * The setup key (or the emailed code's notice) and the field that proves it.
	 *
	 * @param string         $action
	 * @param string         $token
	 * @param string         $method      `totp` or `email`
	 * @param string         $secret      The TOTP secret, '' for an email setup.
	 * @param string         $otpauth_uri
	 * @param bool           $interim
	 * @param \WP_Error|null $error
	 */
	public function verify(
		string $action,
		string $token,
		string $method,
		string $secret,
		string $otpauth_uri,
		bool $interim,
		?\WP_Error $error
	): void {
		$email = TwoFactorService::METHOD_EMAIL === $method;

		$message = '<p class="message">' . esc_html(
			$email
				? __( 'We emailed you a 6-digit code. Enter it to finish setting up two-factor authentication.', 'durabl' )
				: __( 'Add this key to your authenticator app, then enter the 6-digit code it shows', 'durabl' )
		) . '</p>';

		login_header( __( 'Set up two-factor authentication', 'durabl' ), $message, $error );

		if ( ! $email && '' !== $secret ) {
			?>
			<p>
				<code style="display:block;padding:8px;font-size:15px;letter-spacing:2px;word-break:break-all;"><?php echo esc_html( self::grouped( $secret ) ); ?></code>
			</p>
			<?php if ( '' !== $otpauth_uri ) : ?>
				<p>
					<?php // On a phone this opens the authenticator app directly. ?>
					<a href="<?php echo esc_url( $otpauth_uri, array( 'otpauth' ) ); ?>"><?php esc_html_e( 'Open in your authenticator app', 'durabl' ); ?></a>
				</p>
			<?php endif; ?>
			<?php
		}
		?>
		<form name="durabl_2fa_setup" id="loginform" action="<?php echo esc_url( $action ); ?>" method="post" autocomplete="off">
			<p>
				<label for="durabl_2fa_code"><?php esc_html_e( 'Durabl 2FA Code', 'durabl' ); ?></label>
				<input type="text" name="durabl_2fa_code" id="durabl_2fa_code" class="input" value="" size="20" maxlength="32" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required autofocus />
			</p>
			<?php $this->hidden( $token, $interim ); ?>
			<p class="submit">
				<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Verify', 'durabl' ); ?>" />
				<?php if ( $email ) : ?>
					<button type="submit" name="durabl_2fa_resend" value="1" class="button button-large" formnovalidate><?php esc_html_e( 'Resend code', 'durabl' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<?php $this->sign_in_again( $interim ); ?>
		<?php
		login_footer( 'durabl_2fa_code' );
	}

	/**
	 * The backup codes, shown once.
	 *
	 * The only screen here with no way past it but the button: these codes are the one
	 * way back in if the authenticator is lost, and this is the last moment they exist
	 * in readable form.
	 *
	 * @param string   $action
	 * @param string   $token
	 * @param string[] $codes
	 * @param bool     $interim
	 */
	public function codes( string $action, string $token, array $codes, bool $interim ): void {
		$message = '<p class="message">' . esc_html__(
			'Two-factor authentication is on. Save these backup codes somewhere safe — each one works once, and they are the way back in if you lose your authenticator. They are not shown again.',
			'durabl'
		) . '</p>';

		login_header( __( 'Save your backup codes', 'durabl' ), $message );
		?>
		<p>
			<code style="display:block;padding:8px;font-size:14px;line-height:1.8;word-break:break-all;">
				<?php echo esc_html( implode( "\n", $codes ) ); ?>
			</code>
		</p>
		<form name="durabl_2fa_setup" id="loginform" action="<?php echo esc_url( $action ); ?>" method="post">
			<?php $this->hidden( $token, $interim ); ?>
			<input type="hidden" name="durabl_2fa_done" value="1" />
			<p class="submit">
				<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'I have saved them — continue', 'durabl' ); ?>" />
			</p>
		</form>
		<?php
		login_footer();
	}

	private function hidden( string $token, bool $interim ): void {
		?>
		<input type="hidden" name="durabl_2fa_token" value="<?php echo esc_attr( $token ); ?>" />
		<?php if ( $interim ) : ?>
			<input type="hidden" name="interim-login" value="1" />
		<?php endif; ?>
		<?php
	}

	private function sign_in_again( bool $interim ): void {
		if ( $interim ) {
			return;
		}
		?>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Sign in again', 'durabl' ); ?></a></p>
		<?php
	}

	/** Base32 in groups of four, so a 32-character key can be typed without losing one's place. */
	private static function grouped( string $secret ): string {
		return trim( chunk_split( $secret, 4, ' ' ) );
	}
}
