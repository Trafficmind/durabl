<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The request-path half of four Security headers policies — essential headers, HSTS
 * (HTTP Strict Transport Security), Permissions Policy and the cross-origin policy —
 * on front-end pages, in the order of the cards. Their only sender.
 *
 * - Front-end pages only (`send_headers`). wp-admin and `wp-login.php` get core's own
 *   headers; REST, `admin-ajax.php` and `xmlrpc.php` do not run `send_headers`.
 * - A header already on the response (theme, another plugin) is kept and this one is
 *   not sent: the value set closer to the site wins.
 * - An oEmbed `/embed/` page is framed by other sites by design, so it loses the
 *   `X-Frame-Options` and `Cross-Origin-Resource-Policy` this plugin sent. Whether a page
 *   is an embed is known only once the main query ran, so they are removed on
 *   `template_redirect`.
 * - `Strict-Transport-Security` is sent over HTTPS only, as browsers ignore it otherwise.
 */
final class StandardHeaders {

	/** Each policy this class sends and the class holding its rows and headers. */
	public const POLICIES = array(
		SecurityHeaderSettings::POLICY_ESSENTIAL    => EssentialHeadersPolicy::class,
		SecurityHeaderSettings::POLICY_HSTS         => HstsPolicy::class,
		SecurityHeaderSettings::POLICY_PERMISSIONS  => PermissionsPolicy::class,
		SecurityHeaderSettings::POLICY_CROSS_ORIGIN => CrossOriginPolicy::class,
	);

	/** The headers an embed loses when this plugin sent them. */
	public const EMBED_EXEMPT = array( 'X-Frame-Options', 'Cross-Origin-Resource-Policy' );

	/**
	 * The embed-exempt headers this request sent, `{ name: value }`.
	 *
	 * @var array<string, string>
	 */
	private static $sent_embed_exempt = array();

	public static function register_hooks(): void {
		$enabled = false;
		foreach ( array_keys( self::POLICIES ) as $name ) {
			$enabled = $enabled || SecurityHeaderSettings::enabled( $name );
		}

		if ( ! $enabled || ! self::sends( SecurityHeaderSettings::all() ) ) {
			return;
		}

		add_action( 'send_headers', array( self::class, 'send_front_headers' ) );
		add_action( 'template_redirect', array( self::class, 'send_embed_headers' ) );
	}

	/**
	 * Whether the policies send a header at all: one of them switched on with a header to
	 * send. HSTS counts although it is sent over HTTPS only.
	 *
	 * @param array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}> $policies
	 *        The policies by name, as {@see SecurityHeaderSettings::all()} answers them.
	 */
	public static function sends( array $policies ): bool {
		return array() !== self::headers( $policies, true );
	}

	/**
	 * Whether an HSTS policy sends `Strict-Transport-Security` on pages served over HTTPS.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 */
	public static function sends_hsts( array $policy ): bool {
		return array() !== HstsPolicy::headers( $policy, true );
	}

	/**
	 * `send_headers`: every header the policies send on an ordinary page that the
	 * response does not carry yet.
	 */
	public static function send_front_headers(): void {
		self::$sent_embed_exempt = array();

		if ( ResponseHeaders::sent() ) {
			return;
		}

		$headers = self::plan( self::headers( SecurityHeaderSettings::all(), is_ssl() ), ResponseHeaders::present() );

		foreach ( $headers as $name => $value ) {
			ResponseHeaders::send( $name, $value );
		}

		self::$sent_embed_exempt = array_intersect_key( $headers, array_flip( self::EMBED_EXEMPT ) );
	}

	/**
	 * `template_redirect`, once the main query decided the page: an embed loses the
	 * embed-exempt headers this plugin sent. One another component set is left alone.
	 */
	public static function send_embed_headers(): void {
		if ( array() === self::$sent_embed_exempt || ResponseHeaders::sent() || ! is_embed() ) {
			return;
		}

		foreach ( self::$sent_embed_exempt as $name => $value ) {
			if ( ResponseHeaders::swap( $name, $value, '' ) ) {
				unset( self::$sent_embed_exempt[ $name ] );
			}
		}
	}

	/**
	 * The headers the policies send, `{ name: value }`: each policy's headers in the
	 * order of the cards ({@see self::POLICIES}). A policy missing from `$policies`, or
	 * switched off, sends nothing. `Strict-Transport-Security` is sent only when `$https`.
	 *
	 * @param array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}> $policies
	 *        The policies by name, as {@see SecurityHeaderSettings::all()} answers them.
	 * @return array<string, string>
	 */
	public static function headers( array $policies, bool $https ): array {
		$headers = array();
		foreach ( self::POLICIES as $name => $model ) {
			if ( isset( $policies[ $name ] ) ) {
				$headers += $model::headers( $policies[ $name ], $https );
			}
		}

		return $headers;
	}

	/**
	 * The headers to send: those the response does not carry yet, by name compared
	 * case-insensitively.
	 *
	 * @param array<string, string>   $headers What {@see self::headers()} built.
	 * @param array<string, string[]> $present The headers already set, values by lowercase name.
	 * @return array<string, string>
	 */
	public static function plan( array $headers, array $present ): array {
		$plan = array();
		foreach ( $headers as $name => $value ) {
			if ( ! isset( $present[ strtolower( $name ) ] ) ) {
				$plan[ $name ] = $value;
			}
		}

		return $plan;
	}
}
