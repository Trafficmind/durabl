<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Admin\DeferredScript;
use Durabl\Plugin\Api\PasskeyLoginController;

defined( 'ABSPATH' ) || exit;

/**
 * The passkey button under `wp-login.php`'s form.
 *
 * **No table is queried, on either hook.** This runs on every render of the login page,
 * including the ones a flood produces, so it asks nothing about whether this site has a
 * passkey at all — the browser decides: `navigator.credentials` is what knows whether it
 * holds one for this origin, and the script removes the button when the browser cannot
 * run a ceremony. A "does anyone here have a passkey" query would be one `SELECT` per
 * login attempt to hide a button that is harmless when nobody answers it.
 *
 * The one value it does read is {@see PasskeyPolicy::passkeys_enabled()}, and an option
 * is not that query: autoloaded on single-site, primed with the rest of `sitemeta` on a
 * network, so the answer is already in memory. Without it the button would be offered on
 * an installation whose routes refuse it.
 *
 * **The markup is printed, not enqueued as a template**: `login_form` is the hook that
 * puts something *inside* core's form, and everything here is static except the two URLs.
 * That hook fires between the password field and the "Remember Me"/submit row, so what it
 * prints lands in the middle of the form's controls and splits them — **the script moves
 * the block under the submit row**, the first moment core has finished printing the form.
 * The stylesheet rides the same enqueue, so nothing but the block itself reaches core's
 * markup.
 *
 * The script, its configuration and the block are shared with the shop's login form
 * ({@see \Durabl\Plugin\LoginSecurity\WooCommerce\ShopPasskeyButton}) through
 * {@see self::enqueue_assets()} and {@see self::print_button()}; only the styling and the
 * button's classes differ.
 */
class LoginPage {

	public const HANDLE = 'durabl-passkey-login';

	/**
	 * The button's own styling, inlined on a registered-but-sourceless handle: a divider,
	 * a full-width button and a message line are not worth a file request on the login
	 * page, and `wp_add_inline_style()` puts them in `<head>` rather than inside the form.
	 *
	 * The submit row the block is moved under is made to contain its own floats: core
	 * floats "Remember Me" left and the button right, so `p.submit` otherwise has no
	 * height and the block rides up beside them with the divider drawn through the row.
	 * Clearing the block instead would not do — a cleared element's top margin lands in
	 * the floats' space, so the divider's margin above would vanish behind the button.
	 */
	private const STYLE = '
		#loginform p.submit::after { content: ""; display: table; clear: both; }
		.tm-passkey-login__divider { position: relative; margin: 12px 0; text-align: center; }
		.tm-passkey-login__divider::before { content: ""; position: absolute; top: 50%; left: 0; right: 0; border-top: 1px solid #dcdcde; }
		.tm-passkey-login__divider span { position: relative; padding: 0 8px; background: #fff; color: #646970; font-size: 12px; }
		.tm-passkey-login__button { width: 100%; }
		.tm-passkey-login__message { margin: 8px 0 0; color: #b32d2e; font-size: 13px; min-height: 1em; }
		.tm-passkey-login__message:empty { display: none; }
	';

	public function register(): void {
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'login_form', array( $this, 'render_button' ) );
	}

	public function enqueue(): void {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return;
		}

		self::enqueue_assets( self::STYLE );
	}

	/**
	 * The script, its configuration and `$style` as the block's inline stylesheet.
	 *
	 * @param string $style The rules for the page the block is printed on.
	 */
	public static function enqueue_assets( string $style ): void {
		wp_enqueue_script(
			self::HANDLE,
			DURABL_PLUGIN_URL . 'assets/js/passkey-login.min.js',
			array(),
			DURABL_PLUGIN_VERSION,
			DeferredScript::args()
		);

		// No source of its own: the handle exists so the rules above have something to
		// hang on, which is how inline-only CSS is enqueued.
		wp_register_style( self::HANDLE, false, array(), DURABL_PLUGIN_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, $style );

		wp_localize_script(
			self::HANDLE,
			'tmPasskeyLogin',
			array(
				'begin'    => rest_url( ltrim( PasskeyLoginController::ROUTE_BEGIN, '/' ) ),
				'complete' => rest_url( ltrim( PasskeyLoginController::ROUTE_COMPLETE, '/' ) ),
				// Where a sign-in goes if the answer names no address: the admin wherever it lives.
				'admin'    => admin_url(),
				'i18n'     => array(
					// Every sentence the script can show, resolved here: the login page
					// loads no translation catalogue for a plain script.
					'button'      => __( 'Sign in with a passkey', 'durabl' ),
					'or'          => __( 'or', 'durabl' ),
					'working'     => __( 'Waiting for your device…', 'durabl' ),
					'unsupported' => __( 'This browser does not support passkeys', 'durabl' ),
					'insecure'    => __( 'Passkeys need a secure connection. Open this site over HTTPS.', 'durabl' ),
					'failed'      => __( 'That passkey could not be used to sign in', 'durabl' ),
					'rateLimited' => __( 'Too many attempts. Please wait a moment and try again.', 'durabl' ),
					'unreachable' => __( 'The site could not be reached. Please try again.', 'durabl' ),
				),
			)
		);
	}

	/**
	 * The button, the divider above it, and the message slot the script writes into.
	 *
	 * Hidden until the script decides otherwise — a browser with JavaScript off, or one
	 * that cannot run a ceremony, must not be shown a control that does nothing. The same
	 * script also moves this out from between the form's controls; see the class note.
	 */
	public function render_button(): void {
		if ( ! PasskeyPolicy::passkeys_enabled() ) {
			return;
		}

		self::print_button( 'button button-secondary button-large', '' );
	}

	/**
	 * The block itself.
	 *
	 * Only `wp-login.php`'s block carries ids: that page has one form. A themed page can hold
	 * several shop login forms (a header or off-canvas one beside My Account's), so the shop's
	 * block is found by its classes and each one is bound to its own form.
	 *
	 * @param string $button_class The button's classes, in the markup of the form it sits in.
	 * @param string $context      `''` for `wp-login.php`; `shop` marks the block (a modifier
	 *                             class and `data-tm-context`) so the script and the
	 *                             stylesheet can tell the shop's form from core's.
	 */
	public static function print_button( string $button_class, string $context ): void {
		$modifier = '' === $context ? '' : ' tm-passkey-login--' . sanitize_html_class( $context );
		$ids      = '' === $context;

		?>
		<div <?php echo $ids ? 'id="tm-passkey-login" ' : ''; ?>class="tm-passkey-login<?php echo esc_attr( $modifier ); ?>"<?php echo '' === $context ? '' : ' data-tm-context="' . esc_attr( $context ) . '"'; ?> hidden>
			<div class="tm-passkey-login__divider" aria-hidden="true">
				<span><?php echo esc_html__( 'or', 'durabl' ); ?></span>
			</div>
			<button type="button" <?php echo $ids ? 'id="tm-passkey-login-button" ' : ''; ?>class="<?php echo esc_attr( $button_class ); ?> tm-passkey-login__button">
				<?php echo esc_html__( 'Sign in with a passkey', 'durabl' ); ?>
			</button>
			<p <?php echo $ids ? 'id="tm-passkey-login-message" ' : ''; ?>class="tm-passkey-login__message" role="status" aria-live="polite"></p>
		</div>
		<?php
	}
}
