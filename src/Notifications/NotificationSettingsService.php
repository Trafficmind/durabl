<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\OptionCache;

defined( 'ABSPATH' ) || exit;

/**
 * Global, feature-agnostic email-notification settings: who receives plugin
 * notifications and how many may go out per hour. Which events are sent, and their
 * parameters, are {@see Events\EventSettings}.
 *
 * The channel of each address is decided by {@see DeliveryResolver::plan()} from the
 * site's state alone: there is no method or switch to choose.
 *
 * Options under the `durabl_notify_*` namespace. A saved address receives email
 * while it is verified locally ({@see NotificationRecipientVerification}), or while
 * it is the site's own address ({@see self::site_recipient()}): the WordPress
 * administrator email a fresh install saves without a code.
 */
class NotificationSettingsService {

	// Option keys.
	public const OPTION_RECIPIENTS           = 'durabl_notify_recipients';
	public const OPTION_ALERT_LIMIT_ENABLED  = 'durabl_notify_alert_limit_enabled';
	public const OPTION_ALERT_LIMIT_PER_HOUR = 'durabl_notify_alert_limit_per_hour';
	// The administrator email a fresh install saved: `{ email, shared }`, `shared` once it was sent to the platform.
	public const OPTION_SITE_RECIPIENT = 'durabl_notify_site_recipient';

	// The two transports, by name: `wp_mail()` and the Trafficmind panel.
	public const METHOD_WORDPRESS = 'wordpress';
	public const METHOD_SERVICE   = 'service';

	public const DEFAULT_ALERT_LIMIT_ENABLED  = true;
	public const DEFAULT_ALERT_LIMIT_PER_HOUR = 10;

	// Alert limit bounds: emails per hour, whatever the events.
	public const ALERT_LIMIT_MIN = 1;
	public const ALERT_LIMIT_MAX = 1000;

	// Recipient cap. The account owner is not counted in the locally saved list.
	public const MAX_RECIPIENTS = 10;

	/**
	 * Seed defaults on activation. Additional recipients start empty because
	 * each one must be verified explicitly before it becomes active. The verified
	 * set is seeded empty too, so a fresh install never treats its saved list as
	 * the pre-verification set.
	 */
	public static function create_defaults(): void {
		// autoload=false: these settings are read only when sending a
		// notification (admin/cron), never per front-end request — keep them out
		// of the alloptions cache (matches the scanner ScanNotify discipline).
		add_option( self::OPTION_RECIPIENTS, array(), '', false );
		add_option( NotificationRecipientVerification::OPTION_VERIFIED, array(), '', false );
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
			self::OPTION_ALERT_LIMIT_ENABLED,
			self::OPTION_ALERT_LIMIT_PER_HOUR,
			self::OPTION_SITE_RECIPIENT,
		);
	}

	/**
	 * Save the WordPress administrator email as the first recipient of a fresh install, on
	 * the main site, and remember it as the site's own address. Create-only: a saved list
	 * is left alone. The empty verified set goes first, or the saved list would read as the
	 * pre-verification set and the address as verified by the platform.
	 */
	public static function seed_site_recipient(): void {
		$email = sanitize_email( (string) ( is_multisite() ? get_site_option( 'admin_email', '' ) : get_option( 'admin_email', '' ) ) );
		if ( '' === $email || ! (bool) is_email( $email ) ) {
			return;
		}

		ScanSites::within(
			ScanSites::main_site_id(),
			static function () use ( $email ): void {
				if ( array() !== self::sanitize_recipients( get_option( self::OPTION_RECIPIENTS, array() ) ) ) {
					return;
				}
				add_option( NotificationRecipientVerification::OPTION_VERIFIED, array(), '', false );
				update_option( self::OPTION_RECIPIENTS, array( $email ), false );
				update_option(
					self::OPTION_SITE_RECIPIENT,
					array(
						'email'  => $email,
						'shared' => false,
					),
					false
				);
			}
		);
	}

	/**
	 * Remember that the site's own address was sent to the platform (a code was requested
	 * or checked for it), so its removal is sent there too.
	 */
	public static function mark_site_recipient_shared( string $email ): void {
		$stored = self::stored_site_recipient();
		if ( null === $stored || $stored['shared'] || strtolower( $stored['email'] ) !== strtolower( trim( $email ) ) ) {
			return;
		}

		update_option(
			self::OPTION_SITE_RECIPIENT,
			array(
				'email'  => $stored['email'],
				'shared' => true,
			),
			false
		);
	}

	/**
	 * Whether `$email` is the site's own address and was never sent to the platform: the
	 * panel does not know it, so removing it there would only send it.
	 */
	public static function is_unshared_site_recipient( string $email ): bool {
		$stored = self::stored_site_recipient();

		return null !== $stored && ! $stored['shared'] && strtolower( $stored['email'] ) === strtolower( trim( $email ) );
	}

	/**
	 * Full settings payload for the REST contract. `recipients` is the whole saved
	 * list, verified or not: the screen marks the unverified ones, and a settings
	 * import writes the list back unchanged.
	 *
	 * @return array{recipients:string[],alert_limit:array{enabled:bool,per_hour:int}}
	 */
	public function get(): array {
		OptionCache::prime( self::option_names() );

		return array(
			'recipients'  => $this->saved_recipients(),
			'alert_limit' => array(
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
			$recipients = self::sanitize_recipients( $data['recipients'] );
			update_option( self::OPTION_RECIPIENTS, $recipients, false );
			// A removed site address loses its trust: added again, it needs a code like any other.
			$site = self::stored_site_recipient();
			if ( null !== $site && ! in_array( strtolower( $site['email'] ), array_map( 'strtolower', $recipients ), true ) ) {
				delete_option( self::OPTION_SITE_RECIPIENT );
			}
		}
		if ( isset( $data['alert_limit'] ) && is_array( $data['alert_limit'] ) ) {
			if ( array_key_exists( 'enabled', $data['alert_limit'] ) ) {
				update_option( self::OPTION_ALERT_LIMIT_ENABLED, (int) ! empty( $data['alert_limit']['enabled'] ), false );
			}
			if ( array_key_exists( 'per_hour', $data['alert_limit'] ) ) {
				update_option( self::OPTION_ALERT_LIMIT_PER_HOUR, self::normalize_per_hour( $data['alert_limit']['per_hour'] ), false );
			}
		}
	}

	/**
	 * Active recipients: valid, unique addresses verified by the platform. Addresses
	 * saved before verification was introduced remain active and join the verified
	 * set on its first write. The delivery resolver assigns each to the panel or
	 * `wp_mail()` without duplicating the account owner.
	 *
	 * @return string[]
	 */
	public function recipients(): array {
		return NotificationRecipientVerification::verified_only( $this->saved_recipients() );
	}

	/**
	 * The whole saved list, verified or not: what the screen shows and edits. Only
	 * {@see self::recipients()} receives email.
	 *
	 * @return string[]
	 */
	public function saved_recipients(): array {
		return self::sanitize_recipients( get_option( self::OPTION_RECIPIENTS, array() ) );
	}

	/**
	 * Saved addresses without a local verification: the panel reported them as not
	 * verified under the site's restricted key, or they were never verified here. They stay on
	 * the list and receive nothing until they are verified again.
	 *
	 * @return string[]
	 */
	public function unverified_recipients(): array {
		$saved    = $this->saved_recipients();
		$verified = array();
		foreach ( NotificationRecipientVerification::verified_only( $saved ) as $email ) {
			$verified[ strtolower( $email ) ] = true;
		}
		$unverified = array();
		foreach ( $saved as $email ) {
			if ( ! isset( $verified[ strtolower( $email ) ] ) ) {
				$unverified[] = $email;
			}
		}

		return $unverified;
	}

	/**
	 * The site's own address while it is on the saved list and not verified by the platform
	 * (compared without letter case; the saved spelling), otherwise `''`. It is the
	 * administrator email a fresh install saved, never followed after a change of
	 * `admin_email`. Whether it receives email depends on the site's state
	 * ({@see DeliveryResolver::plan()}).
	 */
	public function site_recipient(): string {
		OptionCache::prime( self::option_names() );
		$stored = self::stored_site_recipient();
		if ( null === $stored ) {
			return '';
		}

		$key = strtolower( $stored['email'] );
		foreach ( $this->saved_recipients() as $saved ) {
			if ( strtolower( $saved ) === $key ) {
				return array() === NotificationRecipientVerification::verified_only( array( $saved ) ) ? $saved : '';
			}
		}

		return '';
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
	 * The stored site address, `null` when absent or not an address.
	 *
	 * @return array{email:string,shared:bool}|null
	 */
	private static function stored_site_recipient(): ?array {
		$stored = get_option( self::OPTION_SITE_RECIPIENT, null );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$email = sanitize_email( (string) ( $stored['email'] ?? '' ) );
		if ( '' === $email || ! (bool) is_email( $email ) ) {
			return null;
		}

		return array(
			'email'  => $email,
			'shared' => ! empty( $stored['shared'] ),
		);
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
}
