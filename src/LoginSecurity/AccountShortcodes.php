<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * Registers durabl_passkeys and durabl_2fa, with an optional stacked attribute.
 *
 * Disabled tags render empty rather than exposing raw shortcode text. Singular pages with
 * an enabled tag in their content are uncached, unframeable and require sign-in. Other
 * placements (widgets, template parts, patterns) are not seen here: a visitor gets a
 * sign-in link and a signed-in account gets the controls, which the bundle itself refuses
 * to mount in another origin's frame.
 */
class AccountShortcodes {

	/** Tag => section. */
	private const TAGS = array(
		IntegrationPolicy::SHORTCODE_PASSKEYS   => CustomerSurface::SECTION_PASSKEYS,
		IntegrationPolicy::SHORTCODE_TWO_FACTOR => CustomerSurface::SECTION_TWO_FACTOR,
	);

	/** @var CustomerSurface */
	private $surface;

	public function __construct( CustomerSurface $surface ) {
		$this->surface = $surface;
	}

	public function register(): void {
		add_shortcode( IntegrationPolicy::SHORTCODE_PASSKEYS, array( $this, 'passkeys' ) );
		add_shortcode( IntegrationPolicy::SHORTCODE_TWO_FACTOR, array( $this, 'two_factor' ) );

		if ( IntegrationPolicy::shortcodes() ) {
			add_action( 'template_redirect', array( $this, 'guard_page' ), 10, 0 );
		}
	}

	/**
	 * `[durabl_passkeys]`.
	 *
	 * @param array<string, string>|string $atts
	 */
	public function passkeys( $atts = array() ): string {
		return $this->render( IntegrationPolicy::SHORTCODE_PASSKEYS, $atts );
	}

	/**
	 * `[durabl_2fa]`.
	 *
	 * @param array<string, string>|string $atts
	 */
	public function two_factor( $atts = array() ): string {
		return $this->render( IntegrationPolicy::SHORTCODE_TWO_FACTOR, $atts );
	}

	/**
	 * `template_redirect`: a singular page carrying a tag is the account's own — a visitor
	 * is sent to sign in, and the page is never stored by a page cache or the edge, nor
	 * framed by another site (its controls act without a code), as WooCommerce already
	 * refuses for My Account.
	 */
	public function guard_page(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post || ! self::holds_tag( (string) $post->post_content ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect();
			return;
		}

		nocache_headers();
		send_frame_options_header();

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared signal.
		}
	}

	/**
	 * The `stacked` attribute as a boolean, or null — the setting's default — where it is
	 * absent or not a boolean spelling.
	 *
	 * @param array<string, string>|string $atts
	 */
	public static function stacked( $atts ): ?bool {
		if ( ! is_array( $atts ) || ! isset( $atts['stacked'] ) || '' === trim( (string) $atts['stacked'] ) ) {
			return null;
		}

		return filter_var( $atts['stacked'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	/**
	 * The tag's section, `''` while the shortcodes are off.
	 *
	 * @param key-of<self::TAGS>           $tag
	 * @param array<string, string>|string $atts
	 */
	private function render( string $tag, $atts ): string {
		if ( ! IntegrationPolicy::shortcodes() ) {
			return '';
		}

		$atts = shortcode_atts( array( 'stacked' => '' ), is_array( $atts ) ? $atts : array(), $tag );

		return $this->surface->render( self::TAGS[ $tag ], self::stacked( $atts ) );
	}

	private static function holds_tag( string $content ): bool {
		foreach ( array_keys( self::TAGS ) as $tag ) {
			if ( has_shortcode( $content, $tag ) ) {
				return true;
			}
		}

		return false;
	}
}
