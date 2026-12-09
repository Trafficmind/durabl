<?php
namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Service\CrawlerBlockResponse;

defined( 'ABSPATH' ) || exit;

class WafErrorPage {

	public const STYLE_BLOCK      = 'durabl-waf-block-page';
	public const STYLE_CHALLENGE  = 'durabl-waf-challenge-page';
	public const SCRIPT_ALTCHA    = 'durabl-altcha';
	public const SCRIPT_CHALLENGE = 'durabl-waf-challenge';

	/**
	 * Stylesheets by handle: path under `assets/`, dependencies. The challenge page
	 * shares the block pages' card, caption and font, and adds its own rules.
	 */
	private const STYLES = array(
		self::STYLE_BLOCK     => array( 'waf-block-page.css', array() ),
		self::STYLE_CHALLENGE => array( 'waf-challenge-page.css', array( self::STYLE_BLOCK ) ),
	);

	/** Scripts by handle: path under `assets/`, dependencies. */
	private const SCRIPTS = array(
		self::SCRIPT_ALTCHA    => array( 'js/altcha.min.js', array() ),
		self::SCRIPT_CHALLENGE => array( 'js/challenge.min.js', array( self::SCRIPT_ALTCHA ) ),
	);

	/** The stylesheet and scripts each template prints. */
	private const TEMPLATE_ASSETS = array(
		'forbidden'     => array( self::STYLE_BLOCK, array() ),
		'rate_limited'  => array( self::STYLE_BLOCK, array() ),
		'crawler_block' => array( self::STYLE_BLOCK, array() ),
		'challenge'     => array( self::STYLE_CHALLENGE, array( self::SCRIPT_CHALLENGE ) ),
	);

	public static function too_many_requests(): void {
		self::render( 'rate_limited', 429, self::block_values() );
	}

	public static function forbidden(): void {
		self::render( 'forbidden', 403, self::block_values() );
	}

	/**
	 * A request the WAF could not inspect completely (over an inspection limit), refused
	 * with the block page under 413. Nothing in the answer names the limit.
	 */
	public static function payload_too_large(): void {
		self::render( 'forbidden', 413, self::block_values() );
	}

	/** A content-encoded body the WAF cannot inspect, refused with the block page under 415. */
	public static function unsupported_encoding(): void {
		self::render( 'forbidden', 415, self::block_values() );
	}

	/** Crawler-only response: never changes other firewall verdicts. */
	public static function crawler_block(): void {
		$policy = CrawlerBlockResponse::get();
		self::render( 'crawler_block', $policy['response_code'], self::crawler_values( $policy['response_message'], $policy['response_code'] ) );
	}

	/**
	 * The crawler page's values: the configured response message, and the status
	 * text the edge titles the same page with — "Payment Required" for 402,
	 * "Access Denied" for every other code. The operator's block message is not
	 * among them: the crawler response has its own text.
	 *
	 * @param string $message The configured response message, raw.
	 * @param int    $code    The configured response code.
	 * @return array<string,string>
	 */
	public static function crawler_values( string $message, int $code ): array {
		return array(
			'status_text'      => 402 === $code ? 'Payment Required' : 'Access Denied',
			'response_message' => $message,
		);
	}

	/**
	 * The same 403 page for a refusal that is not a WAF block — a failed capability or
	 * nonce check on one of the plugin's own surfaces. The operator's block message is
	 * written for blocked traffic, so it is left out: an administrator whose nonce
	 * expired is not the visitor it addresses.
	 */
	public static function denied(): void {
		self::render( 'forbidden', 403, self::denial_values() );
	}

	/**
	 * What a block page adds to the shared values: the operator's own text
	 * ({@see BlockMessage}), '' when none is set. The challenge page never takes
	 * it — it is an interactive check, not a block.
	 *
	 * @return array<string,string>
	 */
	public static function block_values(): array {
		return array( 'block_message' => BlockMessage::get() );
	}

	/**
	 * What {@see self::denied()} adds to the shared values: no block message.
	 *
	 * @return array<string,string>
	 */
	public static function denial_values(): array {
		return array( 'block_message' => '' );
	}

	public static function challenge( string $return_url = '' ): void {
		self::render( 'challenge', 403, self::challenge_values( $return_url ) );
	}

	/**
	 * The challenge page's values, read by `assets/js/challenge.js` from the
	 * widget's attributes, where the template escapes them.
	 *
	 * The worker is ALTCHA's SHA solver shipped as a same-origin file: ALTCHA's own
	 * solvers are `blob:` workers, which a CSP without `blob:` in
	 * `worker-src`/`default-src` refuses, and the widget then fails silently.
	 *
	 * @internal
	 *
	 * @param string $return_url Raw request URI.
	 * @return array<string,string>
	 */
	public static function challenge_values( string $return_url ): array {
		return array(
			'altcha_worker_url' => DURABL_PLUGIN_URL . 'assets/js/altcha-worker.js?ver=' . rawurlencode( DURABL_PLUGIN_VERSION ),
			'return_url'        => self::safe_return_url( $return_url ),
			'verify_url'        => WafExemptions::rest_url( '/altcha/v1/verify' ),
			'challenge_url'     => WafExemptions::rest_url( '/altcha/v1/challenge' ),
		);
	}

	/**
	 * Confine the post-challenge redirect to this site.
	 *
	 * Every dispatcher passes {@see \Durabl\Plugin\Http\Request::get_uri()},
	 * which is `$_SERVER['REQUEST_URI']` verbatim, and the challenge script assigns
	 * it to `window.location.href` once ALTCHA verifies — and the script starts the
	 * widget itself on load, so that needs no interaction at all. Escaping the value
	 * keeps it inside its attribute; it says nothing about where the URL points. A
	 * request to `https://example.com//evil.test/login` arrives with a REQUEST_URI
	 * of `//evil.test/login`, which a browser resolves protocol-relative — so any
	 * first-time visitor (no challenge cookie) could be sent off-site from a page
	 * carrying the site's own domain, with no privileges needed anywhere.
	 *
	 * `wp_validate_redirect()` is core's answer to exactly this: it rejects a foreign
	 * host and any scheme that is not http(s), and its `wp_sanitize_redirect()` strips
	 * the backslash forms browsers also read as protocol-relative. It is pluggable, so
	 * it is loaded at `wp-settings.php:612` — before `plugins_loaded`, where every one
	 * of these layers runs. The script re-checks the origin before navigating, since
	 * a redirect worth confining server-side is worth not trusting in the page either.
	 *
	 * A `#` is refused before that: no browser sends one in a request target, and
	 * `esc_url()` keeps numeric entities, which the attribute then decodes — so a
	 * percent-decoding server could hand over `/&#47;evil.test`, validated as a path
	 * and read by the script as `//evil.test`.
	 *
	 * @param string $return_url Raw request URI.
	 * @return string A same-origin URL, or the site root.
	 */
	private static function safe_return_url( string $return_url ): string {
		$home = home_url( '/' );

		if ( '' === $return_url || false !== strpos( $return_url, '#' ) ) {
			return $home;
		}

		return (string) wp_validate_redirect( $return_url, $home );
	}

	/**
	 * Serve a template from the templates/ directory and end the request.
	 *
	 * @param string               $template Template file basename (without .php).
	 * @param int                  $code     HTTP status code.
	 * @param array<string,string> $extra    Values the template needs beyond the shared ones.
	 */
	private static function render( string $template, int $code, array $extra = array() ): void {
		status_header( $code );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		if ( ! self::print_page( $template, $code, $extra ) ) {
			echo esc_html( (string) $code ) . ' ' . esc_html( get_status_header_desc( $code ) );
		}
		exit;
	}

	/**
	 * The page a template renders to, or `null` when the template is missing: what
	 * {@see self::render()} serves, without headers and without ending the request, so
	 * a test can read it.
	 *
	 * @internal
	 *
	 * @param string               $template Template file basename (without .php).
	 * @param int                  $code     HTTP status code.
	 * @param array<string,string> $extra    Values the template needs beyond the shared ones.
	 */
	public static function compose( string $template, int $code, array $extra = array() ): ?string {
		ob_start();
		try {
			$printed = self::print_page( $template, $code, $extra );
		} finally {
			$html = (string) ob_get_clean();
		}

		return $printed ? $html : null;
	}

	/**
	 * Print the page a template renders to; false, with nothing printed, when the
	 * template is missing.
	 *
	 * The template is handed raw values and escapes each one where it prints it. Its
	 * stylesheet and scripts are not values: `styles` and `scripts` name the handles,
	 * and the template prints them through {@see self::print_styles()} and
	 * {@see self::print_scripts()}, where WordPress's registries write the tags.
	 *
	 * `branding` is {@see BlockPageBranding::enabled()}, read here and nowhere else on
	 * the request path: with it off the templates leave out the Durabl logo, the caption
	 * and the plugin's name, and keep the card, its styles and the visitor's text.
	 *
	 * @param string               $template Template file basename (without .php).
	 * @param int                  $code     HTTP status code.
	 * @param array<string,string> $extra    Values the template needs beyond the shared ones.
	 */
	private static function print_page( string $template, int $code, array $extra ): bool {
		$path = __DIR__ . '/templates/' . $template . '.php';
		if ( ! is_readable( $path ) ) {
			return false;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $domain ) || '' === $domain ) {
			$domain = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		}

		$assets = isset( self::TEMPLATE_ASSETS[ $template ] ) ? self::TEMPLATE_ASSETS[ $template ] : array( '', array() );

		$page = array_merge(
			array(
				'domain'        => $domain,
				'branding'      => BlockPageBranding::enabled(),
				'logo_url'      => DURABL_PLUGIN_URL . 'assets/durabl.svg',
				'status_code'   => $code,
				'block_message' => '',
				'styles'        => '' === $assets[0] ? array() : array( $assets[0] ),
				'scripts'       => $assets[1],
			),
			$extra
		);

		include $path;

		return true;
	}

	/**
	 * Print the page's stylesheet tags through WordPress's style registry. Called by
	 * the templates with `$page['styles']`.
	 *
	 * Through the registry object rather than `wp_register_style()`/`wp_print_styles()`:
	 * most of these pages are served at `plugins_loaded`, before `init`, where those
	 * wrappers report a `_doing_it_wrong()` notice, and there by {@see PageStyles},
	 * since building `wp_styles()` that early reports one too. Only the named handles
	 * and their dependencies are printed, never the queue. The registry escapes every
	 * attribute it writes.
	 *
	 * @param string[] $handles Keys of {@see self::STYLES}.
	 */
	public static function print_styles( array $handles ): void {
		if ( array() === $handles ) {
			return;
		}

		self::print_items( did_action( 'init' ) > 0 ? wp_styles() : new PageStyles(), self::STYLES, $handles );
	}

	/**
	 * Print the page's script tags through WordPress's script registry like
	 * {@see self::print_styles()}, with ALTCHA's widget marked as a module. Called by
	 * the templates with `$page['scripts']`.
	 *
	 * @param string[] $handles Keys of {@see self::SCRIPTS}.
	 */
	public static function print_scripts( array $handles ): void {
		if ( array() === $handles ) {
			return;
		}

		add_filter( 'script_loader_tag', array( self::class, 'module_tag' ), 10, 2 );
		try {
			self::print_items( wp_scripts(), self::SCRIPTS, $handles );
		} finally {
			remove_filter( 'script_loader_tag', array( self::class, 'module_tag' ), 10 );
		}
	}

	/**
	 * `script_loader_tag` callback: `type="module"` on ALTCHA's tag only, which is
	 * an ES module. Any `type` WordPress wrote is replaced.
	 *
	 * @param string $tag    The script tag.
	 * @param string $handle The script handle.
	 */
	public static function module_tag( $tag, $handle = '' ): string {
		$tag = (string) $tag;
		if ( self::SCRIPT_ALTCHA !== $handle ) {
			return $tag;
		}

		$tag = (string) preg_replace( '/(<script\b[^>]*?)\s+type=(["\'])[^"\']*\2/i', '$1', $tag, 1 );

		return (string) preg_replace( '/<script(?=[\s>])/i', '<script type="module"', $tag, 1 );
	}

	/**
	 * Registers the plugin's handles not registered yet and prints `$handles` through
	 * the registry.
	 *
	 * @param \WP_Dependencies                            $registry A style or script registry.
	 * @param array<string, array{0: string, 1: string[]}> $assets   Path under `assets/` and dependencies, by handle.
	 * @param string[]                                     $handles  Handles to print.
	 */
	private static function print_items( $registry, array $assets, array $handles ): void {
		foreach ( $assets as $handle => $asset ) {
			if ( false === $registry->query( $handle, 'registered' ) ) {
				$registry->add( $handle, DURABL_PLUGIN_URL . 'assets/' . $asset[0], $asset[1], DURABL_PLUGIN_VERSION );
			}
		}

		$registry->do_items( $handles );
	}
}
