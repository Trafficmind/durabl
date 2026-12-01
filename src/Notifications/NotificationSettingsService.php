<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Tools\OptionCache;

defined( 'ABSPATH' ) || exit;

/**
 * Global, feature-agnostic email-notification settings: who receives plugin
 * notifications, how the account owner's copy is delivered and how many may go out
 * per hour. Which events are sent, and their parameters, are {@see Events\EventSettings}.
 *
 * Delivery is per address (spec D1/D6): the connected account's owner through the
 * Trafficmind panel unless "Send through WordPress" is on, everyone else through
 * `wp_mail()` ({@see DeliveryResolver}). There is no method to choose.
 *
 * Options under the `durabl_notify_*` namespace; recipients default to the
 * site admin email on first install so notifications work out of the box.
 */
class NotificationSettingsService {

	// Option keys.
	public const OPTION_RECIPIENTS           = 'durabl_notify_recipients';
	public const OPTION_SEND_THROUGH_WP      = 'durabl_notify_send_through_wordpress';
	public const OPTION_ALLOW_FALLBACK       = 'durabl_notify_allow_fallback';
	public const OPTION_ALERT_LIMIT_ENABLED  = 'durabl_notify_alert_limit_enabled';
	public const OPTION_ALERT_LIMIT_PER_HOUR = 'durabl_notify_alert_limit_per_hour';

	// The two transports, by name: `wp_mail()` and the Trafficmind panel.
	public const METHOD_WORDPRESS = 'wordpress';
	public const METHOD_SERVICE   = 'service';

	public const DEFAULT_SEND_THROUGH_WP      = false;
	public const DEFAULT_ALLOW_FALLBACK       = true;
	public const DEFAULT_ALERT_LIMIT_ENABLED  = true;
	public const DEFAULT_ALERT_LIMIT_PER_HOUR = 10;

	// Alert limit bounds: emails per hour, whatever the events.
	public const ALERT_LIMIT_MIN = 1;
	public const ALERT_LIMIT_MAX = 1000;

	// Recipient cap. The account owner is not counted: the panel takes no list, it mails the owner.
	public const MAX_RECIPIENTS = 10;

	/**
	 * Seed defaults on activation. Recipients start with the site admin email
	 * (unlike a blank default) so the first enabled feature can send right away.
	 */
	public static function create_defaults(): void {
		// autoload=false: these settings are read only when sending a
		// notification (admin/cron), never per front-end request — keep them out
		// of the alloptions cache (matches the scanner ScanNotify discipline).
		add_option( self::OPTION_RECIPIENTS, self::default_recipients(), '', false );
		add_option( self::OPTION_SEND_THROUGH_WP, (int) self::DEFAULT_SEND_THROUGH_WP, '', false );
		add_option( self::OPTION_ALLOW_FALLBACK, (int) self::DEFAULT_ALLOW_FALLBACK, '', false );
		add_option( self::OPTION_ALERT_LIMIT_ENABLED, (int) self::DEFAULT_ALERT_LIMIT_ENABLED, '', false );
		add_option( self::OPTION_ALERT_LIMIT_PER_HOUR, self::DEFAULT_ALERT_LIMIT_PER_HOUR, '', false );
	}

	/**
	 * Every stored option in this family, for one-query cache priming. They are all
	 * autoload=false, so each name otherwise costs its own SELECT on first read.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array(
			self::OPTION_RECIPIENTS,
			self::OPTION_SEND_THROUGH_WP,
			self::OPTION_ALLOW_FALLBACK,
			self::OPTION_ALERT_LIMIT_ENABLED,
			self::OPTION_ALERT_LIMIT_PER_HOUR,
		);
	}

	/**
	 * Full settings payload for the REST contract.
	 *
	 * @return array{recipients:string[],send_through_wordpress:bool,allow_fallback:bool,alert_limit:array{enabled:bool,per_hour:int}}
	 */
	public function get(): array {
		OptionCache::prime( self::option_names() );

		return array(
			'recipients'             => $this->recipients(),
			'send_through_wordpress' => $this->send_through_wordpress(),
			'allow_fallback'         => $this->allow_fallback(),
			'alert_limit'            => array(
				'enabled'  => $this->alert_limit_enabled(),
				'per_hour' => $this->alert_limit_per_hour(),
			),
		);
	}

	/**
	 * Persist a (partial) payload: only the keys the input names change. Values are
	 * sanitized defensively here too — the REST layer validates and rejects, this layer
	 * normalizes what lands in the database regardless of caller.
	 *
	 * @param array<string,mixed> $data
	 */
	public function update( array $data ): void {
		// Writers pay for reads too: update_option() reads the old value to decide
		// whether to write at all.
		OptionCache::prime( self::option_names() );

		// autoload=false on every write too: keeps the option out of the
		// alloptions cache even if update() runs before create_defaults() seeds it.
		if ( array_key_exists( 'recipients', $data ) ) {
			update_option( self::OPTION_RECIPIENTS, self::sanitize_recipients( $data['recipients'] ), false );
		}
		if ( array_key_exists( 'send_through_wordpress', $data ) ) {
			update_option( self::OPTION_SEND_THROUGH_WP, ! empty( $data['send_through_wordpress'] ), false );
		}
		if ( array_key_exists( 'allow_fallback', $data ) ) {
			update_option( self::OPTION_ALLOW_FALLBACK, ! empty( $data['allow_fallback'] ), false );
		}
		if ( isset( $data['alert_limit'] ) && is_array( $data['alert_limit'] ) ) {
			if ( array_key_exists( 'enabled', $data['alert_limit'] ) ) {
				update_option( self::OPTION_ALERT_LIMIT_ENABLED, ! empty( $data['alert_limit']['enabled'] ), false );
			}
			if ( array_key_exists( 'per_hour', $data['alert_limit'] ) ) {
				update_option( self::OPTION_ALERT_LIMIT_PER_HOUR, self::normalize_per_hour( $data['alert_limit']['per_hour'] ), false );
			}
		}
	}

	/**
	 * Validated recipient list. Always a clean array of valid, unique emails —
	 * downstream transports can use it without re-checking. Every address on it is
	 * mailed through `wp_mail()`; the account owner is not on it ({@see DeliveryResolver}).
	 *
	 * @return string[]
	 */
	public function recipients(): array {
		return self::sanitize_recipients( get_option( self::OPTION_RECIPIENTS, array() ) );
	}

	/** Whether the account owner's copy goes through `wp_mail()` too, not the panel. */
	public function send_through_wordpress(): bool {
		return (bool) get_option( self::OPTION_SEND_THROUGH_WP, self::DEFAULT_SEND_THROUGH_WP );
	}

	public function allow_fallback(): bool {
		return (bool) get_option( self::OPTION_ALLOW_FALLBACK, self::DEFAULT_ALLOW_FALLBACK );
	}

	public function alert_limit_enabled(): bool {
		return (bool) get_option( self::OPTION_ALERT_LIMIT_ENABLED, self::DEFAULT_ALERT_LIMIT_ENABLED );
	}

	public function alert_limit_per_hour(): int {
		return self::current_alert_limit_per_hour();
	}

	/** The stored hourly alert limit, for code that has no service instance (a static report renderer). */
	public static function current_alert_limit_per_hour(): int {
		return self::normalize_per_hour( get_option( self::OPTION_ALERT_LIMIT_PER_HOUR, self::DEFAULT_ALERT_LIMIT_PER_HOUR ) );
	}

	/**
	 * The hourly alert limit, clamped to its bounds; anything not a number is the default.
	 *
	 * @param mixed $value
	 */
	public static function normalize_per_hour( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_ALERT_LIMIT_PER_HOUR;
		}

		return max( self::ALERT_LIMIT_MIN, min( self::ALERT_LIMIT_MAX, (int) $value ) );
	}

	/**
	 * Reduce arbitrary input to a clean list of valid, unique email addresses.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function sanitize_recipients( $value ): array {
		if ( ! is_array( $value ) ) {
			$value = array();
		}

		$emails = array();
		foreach ( $value as $candidate ) {
			$email = sanitize_email( (string) $candidate );
			if ( '' !== $email && (bool) is_email( $email ) ) {
				$emails[ strtolower( $email ) ] = $email;
			}
		}

		return array_slice( array_values( $emails ), 0, self::MAX_RECIPIENTS );
	}

	/**
	 * The site admin email as a single-entry list, or empty when it is invalid.
	 *
	 * @return string[]
	 */
	private static function default_recipients(): array {
		$admin = get_option( 'admin_email' );
		return ( is_string( $admin ) && (bool) is_email( $admin ) ) ? array( $admin ) : array();
	}
}
