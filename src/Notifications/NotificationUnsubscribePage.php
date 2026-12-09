<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Api\NotificationUnsubscribeController;
use Durabl\Plugin\LoginSecurity\ScriptOptimizerExclusions;
use Durabl\Plugin\Notifications\Report\ReportLinks;

defined( 'ABSPATH' ) || exit;

/**
 * The public email-and-code form linked from additional recipients' emails
 * ({@see Report\ReportLinks::unsubscribe()}), served on `?durabl_notification_unsubscribe=1`.
 * Its requests go to `durabl-unsubscribe/v1` ({@see NotificationUnsubscribe} has the answer model).
 *
 * A standalone document with no inline `<script>`, `<style>`, `style=` or event handler, so a
 * strict Content Security Policy (`default-src 'self'`) lets it work:
 *
 * - Its styles are `assets/notification-unsubscribe.css` (after `assets/fonts.css`) and its script
 *   {@see self::SCRIPT_PATH}, printed last in `<body>`. Each address is `DURABL_PLUGIN_URL` with
 *   `?ver=` the plugin version, never one that a `script_loader_src`/`style_loader_src` filter
 *   moved to a CDN (content delivery network) host the policy blocks. The script tag is printed by
 *   `wp_print_script_tag()`, which applies no such filter. The stylesheets go through the style
 *   API ({@see self::print_styles()}) with the style hooks cleared first, so no other plugin can
 *   move them or turn their tags into an `onload` loader.
 * - The script tag carries `ScriptOptimizerExclusions::ATTRIBUTES`, and its file is in that class's
 *   patterns, or an optimiser or Rocket Loader puts a blocked inline loader in its place.
 * - The settings are separate `data-` attributes on `<main>` (addresses through `esc_url()`, texts
 *   through `esc_attr()`; never one JSON attribute), and the translatable texts come only that way.
 * - The forms are `method="post"` and the fields have no `name`, so without the script nothing
 *   reaches the URL or the body. The next step and the success message follow only a JSON object;
 *   a challenge or any other HTML answer reads as the generic error.
 *
 * Owner decisions: there is no `admin-ajax.php` fallback for a site with REST closed, and Visitor
 * Lockout closes this page too (503 before it renders), as it closes the whole site.
 */
class NotificationUnsubscribePage {

	public const QUERY_ARG = 'durabl_notification_unsubscribe';

	/** The form's script, minified by `npm run build:notification-unsubscribe`. */
	public const SCRIPT_PATH = 'assets/js/notification-unsubscribe.min.js';

	/** The page's stylesheets in print order: style handle => path under the plugin directory. */
	public const STYLES = array(
		'durabl-unsubscribe-fonts' => 'assets/fonts.css',
		'durabl-unsubscribe'       => 'assets/notification-unsubscribe.css',
	);

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'render' ), 0, 0 );
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query flag; no state is changed.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) || '1' !== (string) sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) ) {
			return;
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		$this->output();
		exit;
	}

	/** Print the standalone page document. */
	public function output(): void {
		$request_url = rest_url( NotificationUnsubscribeController::PUBLIC_NAMESPACE . '/request' );
		$verify_url  = rest_url( NotificationUnsubscribeController::PUBLIC_NAMESPACE . '/verify' );
		$version     = DURABL_PLUGIN_VERSION;
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( __( 'Unsubscribe from security alerts', 'durabl' ) ); ?></title>
		<?php $this->print_styles( $version ); ?>
</head>
<body>
<main
	data-request-url="<?php echo esc_url( $request_url ); ?>"
	data-verify-url="<?php echo esc_url( $verify_url ); ?>"
	data-error="<?php echo esc_attr( __( 'The request could not be completed. Try again.', 'durabl' ) ); ?>"
	data-code-error="<?php echo esc_attr( __( 'Enter the six-digit code.', 'durabl' ) ); ?>"
	data-code-intro="<?php /* translators: %s: email address. */ echo esc_attr( __( 'Enter the code sent to %s to confirm you want to stop receiving security alerts', 'durabl' ) ); ?>"
	data-success="<?php /* translators: %s: email address. */ echo esc_attr( __( '%s will no longer get security alerts or reports from this site', 'durabl' ) ); ?>"
>
	<img class="logo" src="<?php echo esc_url( DURABL_PLUGIN_URL . 'assets/durabl.svg' ); ?>" alt="Durabl">
	<div class="card">
		<section id="email-step">
			<h1><?php echo esc_html( __( 'Unsubscribe from security alerts', 'durabl' ) ); ?></h1>
			<p>
				<?php
				/* translators: %s: site host. */
				echo esc_html( sprintf( __( 'Enter your email address to stop receiving security alerts and reports for %s', 'durabl' ), ReportLinks::host() ) );
				?>
			</p>
			<form id="email-form" method="post">
				<label for="email"><?php echo esc_html( __( 'Email address', 'durabl' ) ); ?></label>
				<input id="email" type="email" autocomplete="email" required maxlength="254">
				<button class="submit" type="submit"><?php echo esc_html( __( 'Send code', 'durabl' ) ); ?></button>
			</form>
		</section>
		<section id="code-step" hidden>
			<h1><?php echo esc_html( __( 'Confirm unsubscribe', 'durabl' ) ); ?></h1>
			<p id="code-intro" class="code-intro"></p>
			<form id="code-form" method="post">
				<div class="code-inputs" role="group" aria-label="<?php echo esc_attr( __( 'Verification code', 'durabl' ) ); ?>">
					<?php
					for ( $digit = 1; $digit <= 6; $digit++ ) :
						/* translators: %d: position of the digit in the six-digit code. */
						$digit_label = sprintf( __( 'Code digit %d', 'durabl' ), $digit );
						?>
						<input class="code-digit" type="text" inputmode="numeric" <?php echo 1 === $digit ? 'autocomplete="one-time-code"' : 'autocomplete="off"'; ?> pattern="[0-9]" required aria-label="<?php echo esc_attr( $digit_label ); ?>">
					<?php endfor; ?>
				</div>
				<p class="resend">
					<?php echo esc_html( __( 'Didn’t receive a code?', 'durabl' ) ); ?>
					<button id="resend" type="button"><?php echo esc_html( __( 'Resend email', 'durabl' ) ); ?></button>
				</p>
				<div class="actions">
					<button id="back" class="back" type="button"><?php echo esc_html( __( 'Back', 'durabl' ) ); ?></button>
					<button type="submit"><?php echo esc_html( __( 'Unsubscribe', 'durabl' ) ); ?></button>
				</div>
			</form>
		</section>
		<section id="success-step" hidden>
			<div class="success-icon" aria-hidden="true">
				<svg viewBox="0 0 24 24" fill="none"><path d="M5 12.5 9.2 17 19 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
			</div>
			<h1><?php echo esc_html( __( 'You’ve been unsubscribed', 'durabl' ) ); ?></h1>
			<p id="success-text" class="success-text"></p>
		</section>
		<div id="error" class="error" role="alert" aria-live="polite"></div>
	</div>
	<footer>
		<?php
		/* translators: %s: site host. */
		echo esc_html( sprintf( __( 'Email notifications for %s', 'durabl' ), ReportLinks::host() ) );
		?>
	</footer>
</main>
		<?php
		wp_print_script_tag(
			array_merge(
				array( 'src' => esc_url( DURABL_PLUGIN_URL . self::SCRIPT_PATH . '?ver=' . $version ) ),
				ScriptOptimizerExclusions::ATTRIBUTES
			)
		);
		?>
</body>
</html>
		<?php
	}

	/**
	 * Print the page's stylesheets through WordPress's style API, as core builds their tags.
	 *
	 * Each handle is deregistered and registered again, so no inline style or other extra data that
	 * another plugin attached to it is printed. Then every callback on `style_loader_src`,
	 * `style_loader_tag` and `print_styles_array` is removed, after the registration (which can
	 * create the style registry and fire `wp_default_styles`) and right before the print. So no
	 * other plugin can change an address, rewrite a tag (an async-CSS `onload` loader) or add a
	 * handle. Core's own callback on these hooks only handles admin colour schemes. The page
	 * exits once it is printed, so the removal affects this document alone. Only the named
	 * handles are printed: `wp_print_styles()` with handles fires no `wp_print_styles` action.
	 */
	private function print_styles( string $version ): void {
		foreach ( self::STYLES as $handle => $path ) {
			wp_deregister_style( $handle );
			wp_register_style( $handle, DURABL_PLUGIN_URL . $path, array(), $version );
		}
		remove_all_filters( 'style_loader_src' );
		remove_all_filters( 'style_loader_tag' );
		remove_all_filters( 'print_styles_array' );
		wp_print_styles( array_keys( self::STYLES ) );
	}
}
