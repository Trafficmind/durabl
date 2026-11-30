<?php

namespace Durabl\Plugin\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of one notification on each channel it went out on (spec D1): `service` is the
 * account owner's copy through the Trafficmind panel (a `wp_mail()` fallback rescue flagged
 * `as_fallback()`), `wordpress` the copy for the other addresses. A channel with nobody to send
 * to is absent. Immutable.
 */
final class Delivery {

	public const CHANNEL_SERVICE   = NotificationSettingsService::METHOD_SERVICE;
	public const CHANNEL_WORDPRESS = NotificationSettingsService::METHOD_WORDPRESS;

	/** @var array<string,MailerResult> */
	private $channels;

	/**
	 * Hold the outcome per channel.
	 *
	 * @param array<string,MailerResult> $channels Outcome per channel, keyed by CHANNEL_*.
	 */
	public function __construct( array $channels ) {
		$this->channels = $channels;
	}

	/**
	 * The outcome per channel, keyed by CHANNEL_*.
	 *
	 * @return array<string,MailerResult>
	 */
	public function channels(): array {
		return $this->channels;
	}

	/**
	 * One outcome for a caller that keeps "already sent" memory: sent when any channel delivered
	 * (repeating would mail those addresses twice), otherwise the first error, otherwise skipped.
	 */
	public function summary(): MailerResult {
		$error = null;
		foreach ( $this->channels as $result ) {
			if ( $result->is_sent() ) {
				return $result;
			}
			if ( null === $error && $result->is_error() ) {
				$error = $result;
			}
		}

		return $error ?? MailerResult::skipped( self::CHANNEL_WORDPRESS, __( 'No recipients configured.', 'durabl' ) );
	}

	/** Whether every channel that tried delivered — what a test send reports. */
	public function all_sent(): bool {
		$tried = false;
		foreach ( $this->channels as $result ) {
			if ( $result->is_error() ) {
				return false;
			}
			$tried = $tried || $result->is_sent();
		}

		return $tried;
	}
}
