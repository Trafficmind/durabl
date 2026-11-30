<?php

namespace Durabl\Plugin\Waf\Challenge;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Under Attack Mode: the gate, the cookie secret and the altcha HMAC key.
 *
 * All three are **network-scoped** ({@see NetworkOptions}). Under Attack Mode is one
 * switch the network admin throws — the WAF page is registered for that admin alone
 * ({@see \Durabl\Plugin\Admin\Admin::pages()}) and every route behind it demands
 * `manage_network_options` — while {@see ChallengeFirewall::inspect()} runs in whichever
 * blog serves the request. Per blog, the switch would write the main site's row and
 * every other blog would read its default: the screen would report a protected network
 * with the challenge off everywhere but one, and no page or route on a subsite could
 * turn it on. The two secrets follow it, because on a subfolder network every blog
 * shares one host, so a cookie solved under `/blog2/` must validate at `/` — per-blog
 * keys would re-challenge the same visitor on every hop.
 */
class ChallengeService {

	const COOKIE_NAME                 = '__tm_at';
	const COOKIE_TTL                  = 1800;
	const OPTION_CHALLENGE_ENABLED    = DURABL_PREFIX . 'challenge_enabled';
	const OPTION_CHALLENGE_SECRET     = DURABL_PREFIX . 'challenge_secret';
	const OPTION_CHALLENGE_ALTCHA_KEY = DURABL_PREFIX . 'challenge_altcha_key';

	public static function create_defaults(): void {
		// Autoload states the read frequency — honoured on single-site, where these keys
		// live in `wp_options` exactly as they always did: the gate and the cookie secret
		// are read on every front-end request, the altcha key only while serving a
		// challenge. Seeded through claim() rather than add(): this runs on every blog's
		// activation and `wp_sitemeta` has no unique index, so a bare insert could mint
		// two cookie secrets and leave the two halves of one challenge signing apart.
		NetworkOptions::claim( self::OPTION_CHALLENGE_ENABLED, 0, true );
		NetworkOptions::claim( self::OPTION_CHALLENGE_SECRET, wp_generate_password( 32, false ), true );
		NetworkOptions::claim( self::OPTION_CHALLENGE_ALTCHA_KEY, wp_generate_password( 32, false ), false );
	}

	public static function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_CHALLENGE_ENABLED, false );
	}

	/**
	 * Autoloaded on purpose: this is the gate ChallengeFirewall reads at
	 * `plugins_loaded` on every request, so on single-site it must come from the
	 * alloptions bundle rather than cost a SELECT of its own.
	 */
	public static function set_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_CHALLENGE_ENABLED, $enabled ? 1 : 0, true );
	}

	/**
	 * Puts the gate back into the autoloaded bundle on single-site. Sites that toggled
	 * the challenge while set_enabled() still wrote autoload=off have it excluded from
	 * alloptions, which costs the firewall a query on every request until repaired.
	 * Driven by {@see \Durabl\Plugin\Lifecycle\Upgrader}.
	 */
	public static function ensure_enabled_autoloaded(): void {
		NetworkOptions::ensure_autoloaded( self::OPTION_CHALLENGE_ENABLED );
	}

	public static function has_valid_cookie( Request $request ): bool {
		// `__tm_at[]=x` arrives as an array: it reads as no cookie, never as a TypeError.
		if ( ! isset( $_COOKIE[ self::COOKIE_NAME ] ) || ! is_string( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return false;
		}

		$cookie = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) );
		if ( '' === $cookie ) {
			return false;
		}

		$parts = explode( '.', $cookie, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}

		[ $hash, $raw_exp ] = $parts;
		$expiration         = (int) $raw_exp;

		if ( $expiration < time() ) {
			return false;
		}

		$data     = self::build_payload( $request->get_host(), $request->get_user_agent(), $request->get_ip(), $expiration );
		$expected = self::hmac( $data, self::get_secret() );

		return hash_equals( $expected, $hash );
	}

	public static function generate_token( string $host, string $ua, string $ip ): string {
		$expiration = time() + self::COOKIE_TTL;
		$data       = self::build_payload( $host, $ua, $ip, $expiration );
		$hash       = self::hmac( $data, self::get_secret() );

		return $hash . '.' . $expiration;
	}

	public static function get_altcha_key(): string {
		return self::key( self::OPTION_CHALLENGE_ALTCHA_KEY, false );
	}

	/**
	 * Created on first use, autoloaded as create_defaults() writes it.
	 */
	private static function get_secret(): string {
		return self::key( self::OPTION_CHALLENGE_SECRET, true );
	}

	/**
	 * A stored key, minted on first use.
	 *
	 * The mint goes through {@see NetworkOptions::claim()}, never a bare write: the two
	 * sides of a challenge are two requests (the widget fetches from `/altcha/v1/challenge`
	 * and posts to `/altcha/v1/verify`), so on a network where the key is absent two
	 * concurrent visitors racing a bare `add_network_option()` would each read their own
	 * mint back — one signing the challenge, the other verifying it, and the solved
	 * challenge rejected. Under the lock exactly one row is inserted and both read it.
	 *
	 * @param bool $autoload Single-site autoload flag; see {@see NetworkOptions::update()}.
	 */
	private static function key( string $option, bool $autoload ): string {
		$stored = (string) NetworkOptions::get( $option, '' );
		if ( '' !== $stored ) {
			return $stored;
		}

		$minted = wp_generate_password( 32, false );
		$key    = (string) NetworkOptions::claim( $option, $minted, $autoload )['value'];

		// A row holding an empty string is *stored*, so claim() leaves it alone and hands
		// it back — key material of no use to either half. Overwrite it outright; nothing
		// was ever signed with it.
		if ( '' === $key ) {
			NetworkOptions::update( $option, $minted, $autoload );

			return $minted;
		}

		return $key;
	}

	private static function build_payload( string $host, string $ua, string $ip, int $expiration ): string {
		return $host . '|' . $ua . '|' . $ip . '|' . $expiration;
	}

	private static function hmac( string $data, string $secret ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url-encoding an HMAC digest, not obfuscating code.
		return rtrim( strtr( base64_encode( hash_hmac( 'sha256', $data, $secret, true ) ), '+/', '-_' ), '=' );
	}
}
