<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * The operator's own text on every block the plugin serves itself: the 403 and
 * 429 pages ({@see WafErrorPage::forbidden()}, {@see WafErrorPage::too_many_requests()})
 * and the login lockout refusal ({@see LoginLimit\LoginLimiter}). Crawler blocks
 * use their separate response policy. Never on the challenge page, which is an interactive check rather than a block.
 *
 * **Its own class, not a login-hardening option.** It is saved from the Brute Force
 * form, but what it describes is the WAF's block pages as a whole — six firewall
 * layers serve them — so it answers to no switch: neither the tab's master switch
 * nor any layer's. Keeping it beside {@see WafErrorPage} keeps that fact out of
 * {@see LoginLimit\LoginHardening}, whose every option the master switch gates.
 *
 * **Plain text.** Tags are stripped on save and the text is escaped again on every
 * render, so a row written by hand cannot inject markup either; line breaks are
 * the one formatting kept. Network-scoped like the firewalls that render it.
 *
 * **Free on the request path.** A block page can be served at flood rate, so the
 * read must not cost a SELECT per blocked request: autoloaded on single-site,
 * seeded by {@see self::create_defaults()} so an unsaved install has a row in
 * `alloptions`, and listed in `NetworkOptionsMigrator::prime_keys()` on multisite.
 */
class BlockMessage {

	public const OPTION = DURABL_PREFIX . 'block_message';

	public const DEFAULT_MESSAGE = '';

	/** Counted in characters, the way the route schema's `maxLength` counts. */
	public const MAX_CHARS = 1000;

	/**
	 * The stored text, '' when none is set. A row longer than the route allows
	 * (written by hand) is cut to the limit rather than widening it.
	 */
	public static function get(): string {
		$stored = NetworkOptions::get( self::OPTION, self::DEFAULT_MESSAGE );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		return mb_strlen( $stored, 'UTF-8' ) > self::MAX_CHARS ? mb_substr( $stored, 0, self::MAX_CHARS, 'UTF-8' ) : $stored;
	}

	/**
	 * Stands in for a `<` that opens no tag while the tags are stripped. A private-use
	 * code point: removed from the input first, so it cannot collide with the text.
	 */
	private const LESS_THAN_MARK = "\u{E000}";

	/**
	 * Plain text with its line breaks: invalid UTF-8 refused, every line ending folded
	 * to `\n`, tags stripped, surrounding whitespace trimmed — and nothing else changed.
	 * Never longer than its input, so a value the route schema accepted stays within
	 * {@see self::MAX_CHARS}.
	 *
	 * **Not `sanitize_textarea_field()`**, which stores text escaped for HTML: a `<`
	 * that opens no tag becomes `&lt;` — with every quote and `&` after it — and `%xx`
	 * sequences are deleted. The operator then reads entities back in the textarea,
	 * each save escapes them again, and the text outgrows the limit {@see self::get()}
	 * cuts at. Escaping is {@see self::html()}'s job, on every render. A bare
	 * `strip_tags()` is not enough either: it drops everything after a `<` that opens
	 * no tag (`x<y`, `<3`), so that `<` — found the way core's `wp_pre_kses_less_than()`
	 * finds it — is set aside while the tags go and put back afterwards.
	 */
	public static function sanitize( string $text ): string {
		$text = wp_check_invalid_utf8( str_replace( array( "\r\n", "\r", self::LESS_THAN_MARK ), array( "\n", "\n", '' ), $text ) );
		$text = (string) preg_replace_callback(
			'%<[^>]*?((?=<)|>|$)%',
			static function ( array $found ): string {
				return Str::contains( $found[0], '>' ) ? $found[0] : self::LESS_THAN_MARK . substr( $found[0], 1 );
			},
			$text
		);

		return str_replace( self::LESS_THAN_MARK, '<', wp_strip_all_tags( $text ) );
	}

	/**
	 * Autoloaded — see the class docblock.
	 */
	public static function save( string $text ): void {
		NetworkOptions::update( self::OPTION, self::sanitize( $text ), true );
	}

	/**
	 * Seed the empty default, autoloaded, so single-site never pays a SELECT for an
	 * absent row on a block page. Claim-shaped: a saved text is never overwritten.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, self::DEFAULT_MESSAGE, true );
	}

	/**
	 * The text as HTML: escaped, line breaks as `<br />`. '' when none is set.
	 */
	public static function html(): string {
		$text = self::get();

		return '' === $text ? '' : nl2br( esc_html( $text ), true );
	}
}
