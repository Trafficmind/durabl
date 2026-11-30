<?php
/**
 * Two-factor authentication on the My Account page: the enrolment steps an account whose
 * role requires a second factor goes through when it signs in on the shop's login form.
 *
 * Shown in place of `myaccount/form-login.php` while such a sign-in is held. A theme may
 * override it by copying it to `yourtheme/woocommerce/durabl/two-factor.php`; the
 * step, the field names and the values come from `ShopScreen::view()`, and every field
 * and hidden input below has to be kept for the step to work. The markup is WooCommerce's
 * own form classes with no inline styles, so the theme's styling of the login form applies.
 *
 * @package Durabl
 * @version 1.0.0
 */

use Durabl\Plugin\LoginSecurity\WooCommerce\ShopScreen;

defined( 'ABSPATH' ) || exit;

$durabl_view = ShopScreen::view();

if ( null === $durabl_view ) {
	return;
}

$durabl_fields = $durabl_view['fields'];
$durabl_step   = (string) $durabl_view['step'];
$durabl_email  = ! empty( $durabl_view['email'] );
$durabl_theme  = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';
$durabl_button = 'woocommerce-button button' . ( '' !== $durabl_theme ? ' ' . $durabl_theme : '' );

switch ( $durabl_step ) {
	case 'codes':
		$durabl_title = __( 'Save your backup codes', 'durabl' );
		$durabl_intro = __( 'Two-factor authentication is on. Save these backup codes somewhere safe — each one works once, and they are the way back in if you lose your authenticator. They are not shown again.', 'durabl' );
		break;
	case 'verify':
		$durabl_title = __( 'Set up two-factor authentication', 'durabl' );
		$durabl_intro = $durabl_email
			? __( 'We emailed you a 6-digit code. Enter it to finish setting up two-factor authentication.', 'durabl' )
			: __( 'Add this key to your authenticator app, then enter the 6-digit code it shows', 'durabl' );
		break;
	default:
		$durabl_title = __( 'Set up two-factor authentication', 'durabl' );
		$durabl_intro = __( 'Your role requires a second step at sign-in, and this account does not have one yet. Set it up now to finish signing in.', 'durabl' );
}
?>
<div class="durabl-2fa durabl-2fa--<?php echo esc_attr( $durabl_step ); ?>">

	<?php
	if ( function_exists( 'wc_print_notices' ) ) {
		wc_print_notices();
	}
	?>

	<h2><?php echo esc_html( $durabl_title ); ?></h2>

	<p><?php echo esc_html( $durabl_intro ); ?></p>

	<?php if ( 'verify' === $durabl_step && '' !== $durabl_view['secret'] ) : ?>
		<?php // Grouped in fours, so it wraps between groups; left-to-right on a right-to-left page too. ?>
		<p class="durabl-2fa__key">
			<code dir="ltr" translate="no"><?php echo esc_html( (string) $durabl_view['secret'] ); ?></code>
		</p>
		<?php if ( '' !== $durabl_view['otpauth_uri'] ) : ?>
			<p>
				<a href="<?php echo esc_url( (string) $durabl_view['otpauth_uri'], array( 'otpauth' ) ); ?>"><?php esc_html_e( 'Open in your authenticator app', 'durabl' ); ?></a>
			</p>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( 'codes' === $durabl_step ) : ?>
		<ul class="durabl-2fa__codes">
			<?php foreach ( (array) $durabl_view['codes'] as $durabl_code ) : ?>
				<li><code dir="ltr" translate="no"><?php echo esc_html( (string) $durabl_code ); ?></code></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<form class="woocommerce-form durabl-2fa__form" method="post" action="<?php echo esc_url( (string) $durabl_view['action_url'] ); ?>" autocomplete="off">

		<?php if ( 'choose' === $durabl_step ) : ?>
			<p class="form-row">
				<label class="woocommerce-form__label woocommerce-form__label-for-radio">
					<input class="woocommerce-form__input woocommerce-form__input-radio" type="radio" name="<?php echo esc_attr( $durabl_fields['method'] ); ?>" value="totp" checked />
					<span><?php esc_html_e( 'Authenticator app', 'durabl' ); ?></span>
				</label>
				<br />
				<label class="woocommerce-form__label woocommerce-form__label-for-radio">
					<input class="woocommerce-form__input woocommerce-form__input-radio" type="radio" name="<?php echo esc_attr( $durabl_fields['method'] ); ?>" value="email" />
					<span><?php esc_html_e( 'Codes sent by email', 'durabl' ); ?></span>
				</label>
			</p>
		<?php endif; ?>

		<?php if ( 'verify' === $durabl_step ) : ?>
			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="<?php echo esc_attr( $durabl_fields['code'] ); ?>"><?php esc_html_e( 'Verification code', 'durabl' ); ?>&nbsp;<span class="required" aria-hidden="true">*</span></label>
				<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="<?php echo esc_attr( $durabl_fields['code'] ); ?>" id="<?php echo esc_attr( $durabl_fields['code'] ); ?>" value="" size="20" maxlength="32" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required aria-required="true" autofocus />
			</p>
		<?php endif; ?>

		<input type="hidden" name="<?php echo esc_attr( $durabl_fields['action'] ); ?>" value="<?php echo esc_attr( (string) $durabl_view['action'] ); ?>" />
		<input type="hidden" name="<?php echo esc_attr( $durabl_fields['token'] ); ?>" value="<?php echo esc_attr( (string) $durabl_view['token'] ); ?>" />
		<?php if ( 'codes' === $durabl_step ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $durabl_fields['done'] ); ?>" value="1" />
		<?php endif; ?>

		<p class="form-row">
			<?php if ( 'codes' === $durabl_step ) : ?>
				<button type="submit" class="<?php echo esc_attr( $durabl_button ); ?>"><?php esc_html_e( 'I have saved them — continue', 'durabl' ); ?></button>
			<?php elseif ( 'choose' === $durabl_step ) : ?>
				<button type="submit" class="<?php echo esc_attr( $durabl_button ); ?>"><?php esc_html_e( 'Continue', 'durabl' ); ?></button>
			<?php else : ?>
				<button type="submit" class="<?php echo esc_attr( $durabl_button ); ?>"><?php esc_html_e( 'Verify', 'durabl' ); ?></button>
				<?php if ( $durabl_email ) : ?>
					<button type="submit" name="<?php echo esc_attr( $durabl_fields['resend'] ); ?>" value="1" class="<?php echo esc_attr( $durabl_button ); ?>" formnovalidate><?php esc_html_e( 'Resend code', 'durabl' ); ?></button>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( 'codes' !== $durabl_step ) : ?>
				<?php // The way back to the login form: drops the held sign-in and its cookie. ?>
				<button type="submit" name="<?php echo esc_attr( $durabl_fields['cancel'] ); ?>" value="1" class="<?php echo esc_attr( $durabl_button ); ?>" formnovalidate><?php esc_html_e( 'Cancel', 'durabl' ); ?></button>
			<?php endif; ?>
		</p>

	</form>

</div>
