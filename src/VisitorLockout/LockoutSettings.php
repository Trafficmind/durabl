<?php

namespace Durabl\Plugin\VisitorLockout;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Visitor Lockout: whether the site is closed to visitors, and the message
 * they are shown while it is.
 *
 * Network-scoped: the tab is the network administrator's, and one switch closes
 * every blog of the network. The switch is read on every front-end request, so it
 * is its own small option — autoloaded on single-site, primed on multisite; the
 * message is read only while the site is locked and stays out of both.
 */
final class LockoutSettings {

	/** Whether visitors are locked out. Read by {@see VisitorLockout::register_hooks()}. */
	public const OPTION_ENABLED = DURABL_PREFIX . 'visitor_lockout';

	/** The message's HTML, cleaned by {@see self::clean()} before it is stored. */
	public const OPTION_MESSAGE = DURABL_PREFIX . 'visitor_lockout_message';

	/** When the message last changed, a Unix timestamp. */
	public const OPTION_MESSAGE_UPDATED_AT = DURABL_PREFIX . 'visitor_lockout_message_updated_at';

	public const DEFAULT_ENABLED = false;

	/**
	 * The tags the admin screen's editor produces, and the attributes each keeps.
	 * The screen cleans a message to the same set (`pages/tools/lib/lockoutMessage.js`);
	 * this is the copy every visitor is served, so it is cleaned again here.
	 */
	private const ALLOWED_TAGS = array( 'p', 'h2', 'h3', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li', 'blockquote', 'a', 'img', 'br', 'div', 'span' );

	/** The URL schemes a link or an image of the message may use. */
	public const ALLOWED_PROTOCOLS = array( 'http', 'https', 'mailto' );

	public static function enabled(): bool {
		return ! empty( NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED ) );
	}

	/**
	 * The stored message, or the default one while none was saved.
	 */
	public static function message(): string {
		$stored = NetworkOptions::get( self::OPTION_MESSAGE, null );
		return is_string( $stored ) ? $stored : self::default_message();
	}

	public static function default_message(): string {
		return '<h2>' . esc_html__( 'We’ll be right back', 'durabl' ) . '</h2><p>'
			. esc_html__( 'This site is temporarily unavailable for maintenance. Please try again shortly.', 'durabl' ) . '</p>';
	}

	public static function set_enabled( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION_ENABLED, $enabled ? 1 : 0, true );
	}

	public static function message_updated_at(): ?int {
		$stamp = (int) NetworkOptions::get( self::OPTION_MESSAGE_UPDATED_AT, 0 );
		return $stamp > 0 ? $stamp : null;
	}

	public static function set_message( string $message ): bool {
		$message = self::clean( $message );
		if ( NetworkOptions::get( self::OPTION_MESSAGE, null ) === $message ) {
			return true;
		}
		if ( ! NetworkOptions::put( self::OPTION_MESSAGE, $message, false ) ) {
			return false;
		}
		NetworkOptions::put( self::OPTION_MESSAGE_UPDATED_AT, time(), false );
		return true;
	}

	/**
	 * The message reduced to the editor's own tags, with links and images on
	 * http(s) only (`mailto:` for links) and no attribute but an alignment.
	 *
	 * Script and style elements are removed together with their contents first, by
	 * the same pattern `wp_strip_all_tags()` uses: kses drops a tag it does not allow
	 * but keeps the text inside it, so their code would otherwise reach visitors as
	 * visible text.
	 */
	public static function clean( string $message ): string {
		$message = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $message );

		$clean = wp_kses( $message, self::allowed_html(), self::ALLOWED_PROTOCOLS );

		// Of the inline styles kses allows, only an alignment is the editor's.
		return (string) preg_replace_callback(
			'/\sstyle="([^"]*)"/i',
			static function ( array $found ): string {
				return 1 === preg_match( '/text-align:\s*(left|center|right|justify)/i', $found[1], $align )
					? ' style="text-align: ' . strtolower( $align[1] ) . ';"'
					: '';
			},
			$clean
		);
	}

	/**
	 * The editor's tags and the attributes each keeps, in the shape `wp_kses()` takes:
	 * an inline style everywhere (reduced to an alignment by {@see self::clean()}), a
	 * link's `href` and an image's `src` and `alt`.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$allowed = array();
		foreach ( self::ALLOWED_TAGS as $tag ) {
			$allowed[ $tag ] = array( 'style' => true );
		}
		$allowed['a']   = array(
			'href'  => true,
			'style' => true,
		);
		$allowed['img'] = array(
			'src' => true,
			'alt' => true,
		);

		return $allowed;
	}

	/**
	 * Whether a message would show visitors nothing: no text and no image.
	 */
	public static function is_blank( string $message ): bool {
		if ( 1 === preg_match( '/<img\b/i', $message ) ) {
			return false;
		}
		$text = str_replace( array( '&nbsp;', "\xC2\xA0" ), ' ', wp_strip_all_tags( $message ) );
		return '' === trim( $text );
	}

	/**
	 * Seed the switch autoloaded and off, so single-site does not pay a SELECT per
	 * request for an option that was never saved. Never overwrites a stored value.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_ENABLED, (int) self::DEFAULT_ENABLED, true );
	}
}
