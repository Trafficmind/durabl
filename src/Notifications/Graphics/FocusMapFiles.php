<?php

namespace Durabl\Plugin\Notifications\Graphics;

use Durabl\Plugin\Client\PluginBuild;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Notifications\EmailAssets;

defined( 'ABSPATH' ) || exit;

/**
 * The focus map files (`contract/email-graphics/`, section 5.2), which the plugin does not ship:
 * each is downloaded from the image host the emails already link their images from
 * (`{@see EmailAssets::BASE_URL}focus/<cc>.png`), accepted only when its sha256 is the one
 * `meta.php` names, and kept a week in a site transient.
 *
 * Only a background send asks for one (a deferred dispatch or an account email sent after the
 * response), and none before the first-run setup is accepted. A failed download is remembered
 * for an hour, so a host that is down costs one short request an hour, and the email falls back
 * to the world map.
 */
class FocusMapFiles {

	/** Site transient per code: the file, base64. */
	public const CACHE_TRANSIENT = DURABL_PREFIX . 'email_focus_';

	/** Site transient per code: the last download failed. */
	public const MISS_TRANSIENT = DURABL_PREFIX . 'email_focus_miss_';

	public const CACHE_TTL = WEEK_IN_SECONDS;

	public const MISS_TTL = HOUR_IN_SECONDS;

	/** Seconds for the whole download. */
	public const TIMEOUT_SECONDS = 5;

	/** A focus map is at most about 12 KiB; anything far larger is not one. */
	private const MAX_BYTES = 131072;

	/**
	 * The file of a focus map whose sha256 is `$sha256`, or null.
	 *
	 * @param string $code   An uppercase ISO code with a focus map entry.
	 * @param string $sha256 The entry's lowercase hex sha256.
	 */
	public function get( string $code, string $sha256 ): ?string {
		if ( 1 !== preg_match( '/^[A-Z]{2}$/D', $code ) ) {
			return null;
		}

		$cached = get_site_transient( self::CACHE_TRANSIENT . $code );
		if ( is_string( $cached ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a binary PNG kept in a text transient, not obfuscation.
			$bytes = base64_decode( $cached, true );
			if ( false !== $bytes && hash_equals( $sha256, hash( 'sha256', $bytes ) ) ) {
				return $bytes;
			}
		}
		if ( false !== get_site_transient( self::MISS_TRANSIENT . $code ) ) {
			return null;
		}

		// Nothing is downloaded before the first-run setup is accepted (SetupConsent): the
		// email uses the world map, and no miss is remembered, so the next send after the
		// acceptance downloads the file.
		if ( SetupConsent::pending() ) {
			return null;
		}

		$bytes = $this->download( $code );
		if ( null === $bytes || ! hash_equals( $sha256, hash( 'sha256', $bytes ) ) ) {
			set_site_transient( self::MISS_TRANSIENT . $code, 1, self::MISS_TTL );

			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- as above.
		set_site_transient( self::CACHE_TRANSIENT . $code, base64_encode( $bytes ), self::CACHE_TTL );

		return $bytes;
	}

	/** The URL of a code's file on the image host. */
	public static function url( string $code ): string {
		return EmailAssets::BASE_URL . 'focus/' . strtolower( $code ) . '.png';
	}

	/**
	 * The body of a 200 answer within {@see self::MAX_BYTES}, or null.
	 */
	protected function download( string $code ): ?string {
		$response = wp_safe_remote_get(
			self::url( $code ),
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				// Its own, so the image host is not sent the site's address in WordPress's default.
				'user-agent'          => PluginBuild::user_agent(),
				'headers'             => array( 'Accept' => 'image/png' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );

		return '' !== $body && strlen( $body ) < self::MAX_BYTES ? $body : null;
	}
}
