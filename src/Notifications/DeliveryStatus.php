<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The last delivery attempt **per channel** (spec D1: "the result is recorded per channel and
 * shown on the settings page") — a lightweight diagnostic, not a delivery log. `service` is the
 * account owner's copy through the panel (`fallback` when `wp_mail()` rescued it), `wordpress`
 * the other addresses' copy. A channel the attempt did not use keeps its previous entry.
 *
 * One network option, `autoload=false`; read only by the settings page.
 */
final class DeliveryStatus {

	public const OPTION = DURABL_PREFIX . 'notify_last_delivery';

	public const STATUS_SENT  = 'sent';
	public const STATUS_ERROR = 'error';

	public const CHANNELS = array( Delivery::CHANNEL_SERVICE, Delivery::CHANNEL_WORDPRESS );

	// The stored error is a short human-readable hint only; capped so a stray long string can
	// never bloat the options table.
	public const ERROR_MAX_LENGTH = 500;

	/**
	 * The stored option, for cache priming and the network-option inventory.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array( self::OPTION );
	}

	/**
	 * Record each channel of a delivery that tried (`skipped` — "did not try" — never overwrites
	 * a meaningful earlier entry).
	 *
	 * @param Delivery $delivery The outcome.
	 * @param string   $event    The event id it carried (`test` for the test send).
	 */
	public static function record( Delivery $delivery, string $event ): void {
		$stored  = self::get();
		$changed = false;
		foreach ( $delivery->channels() as $channel => $result ) {
			if ( ! in_array( $channel, self::CHANNELS, true ) || ( ! $result->is_sent() && ! $result->is_error() ) ) {
				continue;
			}
			$stored[ $channel ] = array(
				'status'     => $result->is_sent() ? self::STATUS_SENT : self::STATUS_ERROR,
				'fallback'   => $result->is_fallback(),
				'error'      => $result->is_sent() ? '' : self::sanitize_error( $result->error_message() ),
				'at'         => current_time( 'mysql', true ),
				'report_url' => $result->is_sent() && null !== $result->report_url() ? esc_url_raw( (string) $result->report_url() ) : '',
				'event'      => sanitize_text_field( $event ),
			);
			$changed            = true;
		}

		if ( $changed ) {
			NetworkOptions::update( self::OPTION, $stored, false );
		}
	}

	/**
	 * The last attempt per channel for the REST/UI contract; `null` for a channel never used.
	 *
	 * @return array<string,array{status:string,fallback:bool,error:string,at:string,report_url:string,event:string}|null>
	 */
	public static function get(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		$out    = array();
		foreach ( self::CHANNELS as $channel ) {
			$entry           = is_array( $stored ) && isset( $stored[ $channel ] ) && is_array( $stored[ $channel ] ) ? $stored[ $channel ] : null;
			$out[ $channel ] = null === $entry ? null : array(
				'status'     => self::STATUS_SENT === ( $entry['status'] ?? '' ) ? self::STATUS_SENT : self::STATUS_ERROR,
				'fallback'   => ! empty( $entry['fallback'] ),
				'error'      => (string) ( $entry['error'] ?? '' ),
				'at'         => (string) ( $entry['at'] ?? '' ),
				'report_url' => (string) ( $entry['report_url'] ?? '' ),
				'event'      => (string) ( $entry['event'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Reduce an error hint to a single short line. Callers must never pass secrets, tokens or raw
	 * transport responses — this only guards shape, not sensitivity.
	 */
	public static function sanitize_error( string $error ): string {
		return mb_substr( sanitize_text_field( $error ), 0, self::ERROR_MAX_LENGTH );
	}
}
