<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Serves `phpinfo()` for Tools → Site Information: a native POST to admin-ajax.php
 * carries the action and nonce in its body.
 *
 * The network administrator's alone (the shared {@see FilePostRequest} gate: a session,
 * POST, the body nonce and {@see Scope::NETWORK}, like the backup download). The copied
 * report never includes it, but the downloadable, emailed and support-request PDF includes
 * the same sanitized page. Only the general, configuration
 * and module sections are printed: the environment and the request variables can carry
 * database passwords and this request's own cookies. Under mod_php the module section
 * carries both again (`apache2handler`'s "Apache Environment" and "HTTP Headers
 * Information"), so those two tables are cut out, and a page still holding a cookie value
 * of this request is replaced by the general and configuration sections alone — the page
 * is meant to be saved and sent to support, and a session cookie in it is a session.
 *
 * The configuration itself can hold credentials too: a default database password
 * (`mysqli.default_pw`), an extension's license key or token, a session store URL with a
 * password in it. The values of those directives are replaced by a placeholder
 * ({@see self::without_credentials()}). That covers only the directive names and URL
 * shapes listed there: a secret in an unrecognized name or shape, such as a DSN without
 * a password component, can remain. The page and any PDF containing it are still sensitive.
 *
 * The page is printed through wp_kses() with the markup phpinfo() itself uses
 * ({@see self::ALLOWED_HTML}), so a tag or attribute an extension adds to its section
 * is removed and its text kept.
 */
final class PhpInfoHandler {

	public const ACTION = DURABL_PREFIX . 'phpinfo';

	/** What a credential's value is replaced with. */
	public const MASK = '[hidden]';

	/**
	 * Directive names whose value is a credential: a name ending in one of these words after a
	 * dot or an underscore (`pw`, `pwd`, `pass`, `passwd`, `password`, `secret`, `token`, `license`, `license_key`,
	 * `api_key`, `username`, `auth`; for example `mysqli.default_pw`, `newrelic.license`,
	 * `memcached.sess_sasl_password`, `datadog.api_key`, `redis.clusters.auth`), or a database login
	 * preset (`mysqli.default_user`, `mysqli.default_host`).
	 * A bare `_user` is not a credential (`opcache.preload_user` is a system account support reads).
	 */
	private const SECRET_NAME = '/(?:[._](?:pw|pwd|pass|passwd|password|secret|token|license|license_key|api_key|username|auth)|\.default_(?:user|host))$/';

	/**
	 * Value shapes that carry a credential, tested on the raw cell HTML of any directive:
	 * a parameter named `auth`, `password`, `pass`, `pwd`, `secret` or `token`, with an optional
	 * bracket index of any content (`auth[]`, `auth[0]`, `auth[user]`, or the encoded form
	 * `auth%5B0%5D`, as PHP's `parse_str()` reads them), followed by `=`, at the start of the value or after
	 * `?`, `&`, `;` (the end of
	 * `&amp;`), whitespace or `>` (the end of the cell's opening tag); or a `//user:password@`
	 * userinfo part of a URL. Case-insensitive.
	 */
	private const SECRET_VALUE = '/(?:^|[?&;>\s])(?:auth|password|pass|pwd|secret|token)(?:\[[^\]=&<]*\]|%5B[^=&<]*?%5D)?=|\/\/[^\/@\s<]*:[^\/@\s<]*@/i';

	/**
	 * The markup phpinfo() prints, PHP 7.1 to 8.5: the document, its stylesheet, the tables,
	 * the logos (a `data:` image or an inline SVG), the inline colors of the highlighting
	 * settings (`<font style>` up to PHP 8.3, `<span style>` from 8.4) and of Xdebug's
	 * section. {@see self::printable()} keeps these and removes any other tag or attribute
	 * an extension adds, leaving its text.
	 */
	private const ALLOWED_HTML = array(
		'html'   => array( 'xmlns' => true ),
		'head'   => array(),
		'style'  => array( 'type' => true ),
		'title'  => array(),
		'meta'   => array(
			'name'    => true,
			'content' => true,
		),
		'body'   => array(),
		'div'    => array( 'class' => true ),
		'table'  => array(),
		'tr'     => array( 'class' => true ),
		'th'     => array( 'colspan' => true ),
		'td'     => array(
			'class'   => true,
			'colspan' => true,
			'style'   => true,
		),
		'h1'     => array( 'class' => true ),
		'h2'     => array(),
		'p'      => array(),
		'a'      => array(
			'href'  => true,
			'name'  => true,
			'style' => true,
		),
		'img'    => array(
			'src'    => true,
			'alt'    => true,
			'border' => true,
		),
		'i'      => array(),
		'br'     => array(),
		'hr'     => array(),
		'font'   => array( 'style' => true ),
		'span'   => array( 'style' => true ),
		'svg'    => array(
			'xmlns'   => true,
			'width'   => true,
			'height'  => true,
			'viewbox' => true,
		),
		'g'      => array(
			'fill'         => true,
			'fill-rule'    => true,
			'stroke'       => true,
			'stroke-width' => true,
			'transform'    => true,
		),
		'path'   => array(
			'd'               => true,
			'fill'            => true,
			'fill-rule'       => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'stroke-opacity'  => true,
		),
		'circle' => array(
			'cx'             => true,
			'cy'             => true,
			'r'              => true,
			'stroke-opacity' => true,
			'stroke-width'   => true,
		),
	);

	/** The URL schemes of phpinfo()'s links and logos. */
	private const ALLOWED_PROTOCOLS = array( 'http', 'https', 'data' );

	/**
	 * Hooks `$handler` to this handler's admin-ajax action.
	 *
	 * @param callable(): void $handler
	 */
	public static function register_hooks( callable $handler ): void {
		add_action( 'wp_ajax_' . self::ACTION, $handler );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( FilePostRequest::class, 'require_network' ) );
	}

	public function handle(): void {
		FilePostRequest::require_network();

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );

		$page = self::sanitized_page();
		if ( '' !== $page ) {
			// wp_kses() removes the document type declaration, so it is printed as phpinfo() prints it.
			echo '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "DTD/xhtml1-transitional.dtd">';
			echo wp_kses( self::printable( $page ), self::ALLOWED_HTML, self::ALLOWED_PROTOCOLS );
		}
		exit;
	}

	/**
	 * The page as {@see self::handle()} filters it: the stylesheet's child combinators
	 * (`h2 > a`) are written as descendant selectors (`h2 a`), which match the same
	 * elements in phpinfo()'s markup, because wp_kses() encodes a `>` in text as `&gt;`
	 * and the rule would no longer apply. The text outside `<style>` is left as it is.
	 */
	public static function printable( string $page ): string {
		return (string) preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#s',
			static function ( array $style ): string {
				return $style[1] . (string) preg_replace( '/\s*>\s*/', ' ', $style[2] ) . $style[3];
			},
			$page
		);
	}

	/**
	 * The page this handler serves: the general, configuration and module sections without
	 * the request tables, with the general and configuration sections alone when the page
	 * still holds a cookie of this request, and with credential values replaced. An empty
	 * string when phpinfo() is disabled on the server.
	 *
	 * @param bool $modules_omitted Set to whether the module section was dropped for a cookie.
	 */
	public static function sanitized_page( bool &$modules_omitted = false ): string {
		$modules_omitted = false;
		if ( ! self::available() ) {
			return '';
		}

		$page = self::without_request( self::capture( INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES ) );
		if ( self::holds_cookie( $page, $_COOKIE ) ) {
			$page            = self::capture( INFO_GENERAL | INFO_CONFIGURATION );
			$modules_omitted = true;
		}

		return self::without_credentials( $page );
	}

	/**
	 * Whether phpinfo() can be called: before PHP 8 a function listed in `disable_functions` still exists.
	 */
	private static function available(): bool {
		if ( ! function_exists( 'phpinfo' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );

		return ! in_array( 'phpinfo', $disabled, true );
	}

	/**
	 * What phpinfo() prints for these sections.
	 */
	private static function capture( int $sections ): string {
		ob_start();
		phpinfo( $sections ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_phpinfo -- the network administrator's own server, without the environment and request sections.

		return (string) ob_get_clean();
	}

	/**
	 * The page without the two tables mod_php adds to the module section: the environment
	 * Apache hands PHP and this request's headers, cookies included.
	 */
	public static function without_request( string $page ): string {
		return (string) preg_replace( '#<h2>(?:<a [^>]*>)?(?:Apache Environment|HTTP Headers Information)(?:</a>)?</h2>\s*<table>.*?</table>#s', '', $page );
	}

	/**
	 * The page with the values of credential-bearing directives replaced by
	 * {@see self::MASK}: every directive whose name matches {@see self::SECRET_NAME},
	 * and every directive whose value matches {@see self::SECRET_VALUE} (a credential
	 * parameter such as `auth=`, `auth[]=` or `password=`, or a `user:password@` part,
	 * as in a Redis or Memcached store URL). A value phpinfo() prints as "no value" is left as it is.
	 */
	public static function without_credentials( string $page ): string {
		return (string) preg_replace_callback(
			'#(<tr><td class="e">\s*([^<]+?)\s*</td>)((?:<td class="v">.*?</td>)+)(</tr>)#s',
			static function ( array $row ): string {
				if ( ! self::holds_credential( $row[2], $row[3] ) ) {
					return $row[0];
				}
				$values = (string) preg_replace_callback(
					'#<td class="v">(.*?)</td>#s',
					static function ( array $cell ): string {
						return '<i>no value</i>' === $cell[1] ? $cell[0] : '<td class="v">' . self::MASK . '</td>';
					},
					$row[3]
				);

				return $row[1] . $values . $row[4];
			},
			$page
		);
	}

	/**
	 * Whether a configuration row's value is a credential: its directive's name matches
	 * {@see self::SECRET_NAME}, or any of its cells (raw `<td class="v">` HTML) matches
	 * {@see self::SECRET_VALUE}.
	 */
	private static function holds_credential( string $directive, string $values ): bool {
		$directive = strtolower( $directive );
		if ( 1 === preg_match( self::SECRET_NAME, $directive ) ) {
			return true;
		}

		return 1 === preg_match( self::SECRET_VALUE, $values );
	}

	/**
	 * Whether the page still shows the value of one of this request's cookies.
	 *
	 * @param array<string, mixed> $cookies
	 */
	public static function holds_cookie( string $page, array $cookies ): bool {
		foreach ( $cookies as $value ) {
			if ( is_string( $value ) && strlen( $value ) >= 8 && ( false !== strpos( $page, $value ) || false !== strpos( $page, htmlspecialchars( $value, ENT_QUOTES ) ) || false !== strpos( $page, rawurlencode( $value ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
