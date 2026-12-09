<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Service\IpLocationService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\OriginAuth;
use Durabl\Plugin\Tools\UserAgent\UserAgentFamilies;

defined( 'ABSPATH' ) || exit;

/**
 * "Notify administrators about sign-ins from new devices".
 *
 * On `wp_login`, for an administrator, a device cookie tells a browser this account has
 * signed in from before from one it has not. A new one queues the email for `shutdown` of
 * the same request, which completes the response first and then mails it
 * ({@see self::send_queued()}) — never through cron: an event booked in the cron of the
 * blog signed in to waits for that blog's next visit, which on a quiet subsite may never
 * come, and holds the account's email and IP meanwhile in the `cron` option, which the
 * personal-data eraser does not reach.
 *
 * The recipient is **captured at sign-in**: the address the account had when it was
 * signed in to, not whatever the session holder may have changed it to since.
 *
 * Covers what fires `wp_login` — the sign-in form, a passkey, the shop's form. XML-RPC and
 * application passwords authenticate without it and are not covered; the setting says so.
 */
class NewDeviceAlert {

	/** Last on `shutdown`, so every other handler has run before the response is completed. */
	public const SEND_PRIORITY = PHP_INT_MAX;

	/** The device cookie's name is this prefix and an HMAC of the account id ({@see DeviceRecognition}). */
	public const COOKIE_PREFIX = DeviceRecognition::COOKIE_PREFIX;

	/** One year: a device that has not signed in for longer is a new device again. */
	public const COOKIE_LIFETIME = DeviceRecognition::COOKIE_LIFETIME;

	/** @var AccountMail */
	private $mail;

	/**
	 * The device cookie logic, shared with the `login.sign_in` notification event.
	 *
	 * @var DeviceRecognition
	 */
	private $devices;

	/**
	 * Completes the response before the deferred send.
	 *
	 * @var callable(): void
	 */
	private $finish_response;

	/** @var IpLocationService|null */
	private $locations;

	/**
	 * The email queued in this request, `null` when none is.
	 *
	 * @var array<string, mixed>|null
	 */
	private $queued;

	/**
	 * Builds the alert around the account mailer.
	 *
	 * @param (callable(): void)|null $finish_response Defaults to the server's own finish call: PHP-FPM's or LiteSpeed's.
	 * @param DeviceRecognition|null  $devices         The container hands every consumer the same instance.
	 * @param IpLocationService|null  $locations       The city lookup; without it the email names the country only.
	 */
	public function __construct(
		AccountMail $mail,
		?callable $finish_response = null,
		?DeviceRecognition $devices = null,
		?IpLocationService $locations = null
	) {
		$this->mail            = $mail;
		$this->devices         = $devices ?? new DeviceRecognition();
		$this->locations       = $locations;
		$this->finish_response = $finish_response ?? static function (): void {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
		};
	}

	/**
	 * The static gate {@see \Durabl\Plugin\Plugin::record_user_login()} asks before
	 * resolving this class, so an installation with the setting off builds nothing.
	 */
	public static function enabled(): bool {
		return GeneralPolicy::new_device_alert();
	}

	/**
	 * An administrator holds `manage_options` on any blog the account belongs to, or is a
	 * super administrator. Not only the blog signed in to: core's auth cookie is valid
	 * across the network, so a sign-in on a blog the account does not administer still
	 * opens the ones it does, and must not skip the alert.
	 */
	public static function is_administrator( \WP_User $user ): bool {
		$capability = Scope::capability( Scope::SITE );

		if ( user_can( $user, $capability ) || is_super_admin( $user->ID ) ) {
			return true;
		}

		return PasswordScope::can_on_another_blog( $user->ID, $capability );
	}

	/**
	 * The `wp_login` half: refresh the device cookie and, for a device not seen before,
	 * queue the email.
	 */
	public function on_login( \WP_User $user ): void {
		if ( ! self::enabled() || ! self::is_administrator( $user ) ) {
			return;
		}

		// Written on every administrator sign-in, so a device in regular use never ages out.
		$known = $this->devices->recognise(
			$user,
			function ( string $name ): ?string {
				return $this->read_cookie( $name );
			},
			function ( string $name, string $value, int $expires, bool $secure ): void {
				$this->write_cookie( $name, $value, $expires, $secure );
			}
		);

		if ( ! $known ) {
			$this->queue( $user );
		}
	}

	/**
	 * `shutdown` at {@see self::SEND_PRIORITY}: complete the response, then mail the
	 * queued alert. A throw here has no caller to report to, so it is logged.
	 */
	public function send_queued(): void {
		if ( null === $this->queued ) {
			return;
		}

		$payload      = $this->queued;
		$this->queued = null;

		( $this->finish_response )();

		try {
			$this->send( $payload );
		} catch ( \Throwable $e ) {
			// The class only: a mailer exception's message can carry the recipient's address.
			Logger::log_error( '[login-security] new-device alert not sent', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * Sends to the address captured at sign-in, in the account's locale; an account
	 * deleted since is skipped.
	 *
	 * @param array<string, mixed> $payload What {@see self::queue()} captured.
	 */
	private function send( array $payload ): void {
		$email = (string) ( $payload['email'] ?? '' );
		$user  = get_user_by( 'id', (int) ( $payload['user_id'] ?? 0 ) );

		if ( ! $user instanceof \WP_User || ! (bool) is_email( $email ) ) {
			return;
		}

		$payload += $this->place( (string) ( $payload['country'] ?? '' ), (string) ( $payload['ip'] ?? '' ) );

		$this->mail->send_template(
			$user,
			$email,
			'new-device',
			function () use ( $user, $payload ): array {
				return $this->message( $user, $payload );
			},
			'new_device_alert'
		);
	}

	/** An HMAC of the account id, so the name says nothing about whose cookie it is. */
	public static function cookie_name( int $user_id ): string {
		return DeviceRecognition::cookie_name( $user_id );
	}

	/** The cookie's value: see {@see DeviceRecognition::cookie_value()}. */
	public static function cookie_value( \WP_User $user ): string {
		return DeviceRecognition::cookie_value( $user );
	}

	/** The `$_COOKIE` read. Protected so a test can stand in for the browser. */
	protected function read_cookie( string $name ): ?string {
		return $this->devices->read_cookie( $name );
	}

	/**
	 * The cookie write. Protected because `setcookie()` is an internal function no test can
	 * stand in for.
	 */
	protected function write_cookie( string $name, string $value, int $expires, bool $secure ): void {
		$this->devices->write_cookie( $name, $value, $expires, $secure );
	}

	private function queue( \WP_User $user ): void {
		$email = (string) $user->user_email;

		if ( ! (bool) is_email( $email ) ) {
			return;
		}

		$request  = Request::instance();
		$now      = time();
		$families = UserAgentFamilies::of( UserAgentFamilies::normalize_raw( $request->get_user_agent() ) );

		if ( null === $this->queued ) {
			add_action( 'shutdown', array( $this, 'send_queued' ), self::SEND_PRIORITY, 0 );
		}

		$this->queued = array(
			'user_id' => $user->ID,
			'email'   => $email,
			'ip'      => $request->get_ip(),
			'country' => $request->get_country(),
			'browser' => DeviceRecognition::printable_family( $families->browser ),
			'os'      => DeviceRecognition::printable_family( $families->os ),
			'at'      => $now,
		);
	}

	/**
	 * Data for the new-device template.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string,string>
	 */
	private function message( \WP_User $user, array $payload ): array {
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$ip      = (string) ( $payload['ip'] ?? '' );
		$country = strtoupper( (string) ( $payload['country'] ?? '' ) );
		$browser = DeviceRecognition::printable_family( (string) ( $payload['browser'] ?? '' ) );
		$os      = DeviceRecognition::printable_family( (string) ( $payload['os'] ?? '' ) );
		$unknown = __( 'unknown', 'durabl' );

		return array(
			'site'        => $site,
			'time'        => ReportFormat::datetime( (int) ( $payload['at'] ?? time() ) ),
			'ip'          => '' !== $ip ? $ip : $unknown,
			'country'     => 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '',
			'city'        => (string) ( $payload['city'] ?? '' ),
			'region'      => (string) ( $payload['region'] ?? '' ),
			'browser'     => '' !== $browser ? $browser : $unknown,
			'os'          => '' !== $os ? $os : $unknown,
			'site_url'    => OriginAuth::saved_host_url( home_url( '/' ) ),
			// The blog signed in to when the account is a member of it, its primary blog
			// otherwise: profile.php needs only `read`, which a member always has.
			'profile_url' => self::profile_url( $user ),
		);
	}

	/**
	 * The city and region of the sign-in's address, empty when the lookup is not available or found
	 * no city in the request's country.
	 *
	 * @return array{city: string, region: string}
	 */
	private function place( string $country, string $ip ): array {
		$none = array(
			'city'   => '',
			'region' => '',
		);
		if ( null === $this->locations || '' === $country || '' === $ip ) {
			return $none;
		}

		try {
			$location = $this->locations->locate( array( $ip ) )[ IpUtil::normalize( $ip ) ] ?? null;
		} catch ( \Throwable $throwable ) {
			return $none;
		}
		if ( null === $location || strtoupper( $country ) !== $location['country'] ) {
			return $none;
		}

		return array(
			'city'   => $location['city'],
			'region' => $location['region'],
		);
	}

	/**
	 * The account's profile screen when its host is one the blog it lies on has saved, otherwise ''.
	 *
	 * `get_dashboard_url()` links a member to the blog signed in to, and a non-member to its primary
	 * blog (the `primary_blog` user meta), which in a network may have a domain of its own. So the link
	 * is checked against the saved hosts of the current blog, then of the primary blog, and of no other:
	 * a host one of the account's other blogs has saved is not where core sends it.
	 */
	private static function profile_url( \WP_User $user ): string {
		$url     = (string) get_dashboard_url( $user->ID, 'profile.php' );
		$checked = OriginAuth::saved_host_url( $url );
		if ( '' !== $checked || ! is_multisite() ) {
			return $checked;
		}

		$primary = (int) get_user_meta( $user->ID, 'primary_blog', true );

		return $primary > 0 ? OriginAuth::blog_saved_host_url( $url, $primary ) : '';
	}
}
