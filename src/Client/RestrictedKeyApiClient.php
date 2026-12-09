<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The transport that presents the installation's restricted key
 * ({@see RestrictedKey}) as the bearer credential in place of the installation
 * token. Used for the key's registration ({@see RestrictedKeyConnection}), the IP
 * blacklist calls without an account
 * ({@see BlocklistConnection::ip_blacklist_client()}), the performance benchmark
 * without an account ({@see PerformanceConnection}), the notification recipient
 * calls without an account ({@see PlatformConnection}), the breached-password lookup
 * without an account ({@see PwnedPasswordsConnection}), the response time read
 * without an account ({@see SiteLatencyConnection}), the premium plugin checksums
 * without an account ({@see \Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher}) and the VPN promo codes
 * ({@see VpnPromoCodesConnection}); never hand it to another connection.
 *
 * Its answers never touch the account's reconnect flag: a refused key is the
 * key's own state, and a working one says nothing about the account token.
 */
class RestrictedKeyApiClient extends ApiClient {

	/**
	 * Fired when a 401 handed the key back to registration
	 * ({@see RestrictedKey::refused()}), with the consumer whose request was
	 * refused, for the consumers that book it again. {@see PlatformConnection} also
	 * fires it, for {@see self::CONSUMER_NOTIFICATION_RECIPIENT}, when the panel
	 * refused the key sent as proof beside the account token.
	 */
	public const REFUSED_HOOK = DURABL_PREFIX . 'restricted_key_refused';

	public const CONSUMER_REGISTRATION           = 'registration';
	public const CONSUMER_IP_BLACKLIST           = 'ip_blacklist';
	public const CONSUMER_VPN                    = 'vpn';
	public const CONSUMER_PERFORMANCE            = 'performance';
	public const CONSUMER_NOTIFICATION_RECIPIENT = 'notification_recipient';
	public const CONSUMER_PWNED_PASSWORDS        = 'pwned_passwords';
	public const CONSUMER_CHECKSUMS              = 'checksums';
	public const CONSUMER_SITE_LATENCY           = 'site_latency';

	/**
	 * The consumer this client sends for, one of the `CONSUMER_*` values, passed
	 * with {@see self::REFUSED_HOOK}.
	 *
	 * @var string
	 */
	private $consumer;

	/**
	 * The registration this client's requests are sent under
	 * ({@see RestrictedKey::registered_at()}), taken when it is built, so a 401 is
	 * held against the registration it answers.
	 *
	 * @var int
	 */
	private $registered_at;

	public function __construct( string $consumer ) {
		$this->consumer      = $consumer;
		$this->registered_at = RestrictedKey::registered_at();
	}

	/** Calls may run on this credential: the panel registered the key. */
	public function has_credentials(): bool {
		return RestrictedKey::usable();
	}

	protected function installation_token(): string {
		return RestrictedKey::key();
	}

	/**
	 * A 401 means the panel does not know the key or retired it, so the key is
	 * handed back to registration, which reactivates a retired one
	 * ({@see RestrictedKey::refused()}), and {@see self::REFUSED_HOOK} fires with
	 * this client's consumer. Every
	 * other answer leaves both credentials' states alone; the account's reconnect
	 * flag is never touched.
	 */
	protected function inspect_connection_status( int $status, bool $requires_auth ): void {
		if ( ! $requires_auth || 401 !== $status || '' === $this->installation_token() ) {
			return;
		}
		if ( RestrictedKey::refused( $this->registered_at ) ) {
			Logger::log_warning( 'Restricted key: the service no longer accepts this installation\'s key; registering it again.' );
			/**
			 * Fires when a 401 handed the restricted key back to registration.
			 *
			 * @param string $consumer The consumer whose request was refused, a `CONSUMER_*` value.
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
			do_action( self::REFUSED_HOOK, $this->consumer );
		}
	}
}
