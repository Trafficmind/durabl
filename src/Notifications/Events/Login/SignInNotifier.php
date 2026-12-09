<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\DeviceRecognition;
use Durabl\Plugin\LoginSecurity\LoginMethod;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFacts;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;

defined( 'ABSPATH' ) || exit;

/**
 * `login.sign_in`: a user with a monitored role signed in, on a new device or on any.
 *
 * Source is `wp_login` — the sign-in form, a passkey, the shop's form; XML-RPC and application
 * passwords authenticate without it and are not covered. The administrator picks the roles and
 * the device rule ({@see EventCatalogue::param_schema()}); both are this producer's to apply.
 *
 * - **Not the account holder's email.** {@see \Durabl\Plugin\LoginSecurity\NewDeviceAlert} mails the
 *   administrator who signed in and has its own setting; this event goes to the notification
 *   recipients. Both read one device cookie through the shared {@see DeviceRecognition}.
 * - **Roles** are the account's on every blog of the network ({@see MethodPolicy::roles_of()}), and a
 *   super administrator counts as an administrator.
 * - **Never inline, never throws**: the email waits for the end of the request
 *   ({@see DeferredDispatch}) and a failure here must not fail the sign-in.
 */
final class SignInNotifier {

	/** Rows of the active sessions and of the recent attempts tables. */
	public const MAX_ROWS = 5;

	/** The methods the event names; any other, or none, is left out. */
	private const METHODS = array( LoginMethod::PASSWORD, LoginMethod::PASSWORD_2FA, LoginMethod::PASSKEY );

	/** @var DeviceRecognition */
	private $devices;

	/** @var LoginAttemptsRepository */
	private $attempts;

	public function __construct( DeviceRecognition $devices, LoginAttemptsRepository $attempts ) {
		$this->devices  = $devices;
		$this->attempts = $attempts;
	}

	/**
	 * `wp_login`.
	 *
	 * @param mixed $user_login
	 * @param mixed $user
	 */
	public function on_login( $user_login = '', $user = null ): void {
		unset( $user_login );

		if ( ! $user instanceof \WP_User || ! EventSettings::is_enabled( EventCatalogue::LOGIN_SIGN_IN ) ) {
			return;
		}

		try {
			$this->notify( $user );
		} catch ( \Throwable $throwable ) {
			Logger::log_warning( 'The sign-in notification could not be queued.', array( 'reason' => get_class( $throwable ) ) );
		}
	}

	private function notify( \WP_User $user ): void {
		$params = EventSettings::params( EventCatalogue::LOGIN_SIGN_IN );
		$role   = self::monitored_role( $user, isset( $params['roles'] ) && is_array( $params['roles'] ) ? $params['roles'] : array() );
		if ( '' === $role ) {
			return;
		}

		// Asked in both modes: the cookie is refreshed either way, and `new_device` is a fact of the event.
		$new_device = ! $this->devices->recognise( $user );
		if ( EventCatalogue::DEVICE_NEW === ( $params['device'] ?? EventCatalogue::DEVICE_NEW ) && ! $new_device ) {
			return;
		}

		$login = LoginEventFacts::login( $user );
		$data  = array_merge(
			array(
				'user_login' => $login,
				'role'       => ReportFacts::role_slug( $role ),
				'ip'         => LoginEventFacts::request_ip(),
			),
			LoginEventFacts::device_families(),
			array(
				'new_device' => $new_device,
				'user_id'    => (int) $user->ID,
			)
		);

		$name = LoginEventFacts::display_name( $user );
		if ( '' !== $name && $name !== $login ) {
			$data['name'] = $name;
		}
		// Looked up on the real address; the anonymised one names no country or network reliably.
		$ip      = Request::instance()->get_ip();
		$country = GeoIpResolver::country_for( $ip );
		if ( '' !== $country ) {
			$data['country'] = strtoupper( $country );
		}
		$network = ReportFormat::network( $ip );
		if ( '' !== $network ) {
			$data['network'] = $network;
		}
		$method = LoginMethod::current( (int) $user->ID );
		if ( in_array( $method, self::METHODS, true ) ) {
			$data['method'] = $method;
		}
		$addresses = array( '' => $ip );
		$sessions  = self::sessions( $user, $addresses );
		if ( array() !== $sessions ) {
			$data['sessions'] = $sessions;
		}
		$attempts = $this->attempts( $user, $addresses );
		if ( array() !== $attempts ) {
			$data['attempts'] = $attempts;
		}
		$data['occurred_at'] = LoginEventFacts::now();

		DeferredDispatch::queue( ( new NotificationEvent( EventCatalogue::LOGIN_SIGN_IN, $data ) )->with_addresses( $addresses ) );
	}

	/**
	 * The account's active sessions, newest first: when each began, its country and its device families.
	 * The address itself is not listed; the country is looked up on it, and it is added to
	 * `$addresses` for the city.
	 *
	 * @param array<string, string> $addresses
	 * @return array<int, array<string, string>>
	 */
	private static function sessions( \WP_User $user, array &$addresses ): array {
		$sessions = array_filter( \WP_Session_Tokens::get_instance( (int) $user->ID )->get_all(), 'is_array' );
		usort(
			$sessions,
			static function ( array $a, array $b ): int {
				return (int) ( $b['login'] ?? 0 ) <=> (int) ( $a['login'] ?? 0 );
			}
		);

		$rows = array();
		foreach ( array_slice( $sessions, 0, self::MAX_ROWS ) as $session ) {
			$login = (int) ( $session['login'] ?? 0 );
			if ( $login <= 0 ) {
				continue;
			}
			$row     = array( 'signed_in' => gmdate( 'Y-m-d H:i:s', $login ) );
			$address = (string) ( $session['ip'] ?? '' );
			$country = GeoIpResolver::country_for( $address );
			if ( '' !== $country ) {
				$row['country']                            = strtoupper( $country );
				$addresses[ 'sessions.' . count( $rows ) ] = $address;
			}
			$rows[] = array_merge( $row, LoginEventFacts::device_families_of( (string) ( $session['ua'] ?? '' ) ) );
		}

		return $rows;
	}

	/**
	 * The account's latest sign-in attempts on this network, newest first, this sign-in included:
	 * those made with its login and those made with its email address. The stored address of each is
	 * added to `$addresses` for the city.
	 *
	 * @param array<string, string> $addresses
	 * @return array<int, array<string, mixed>>
	 */
	private function attempts( \WP_User $user, array &$addresses ): array {
		$usernames = array_values(
			array_unique(
				array_filter(
					array(
						LoginAttemptsService::stored_name( (string) $user->user_login ),
						LoginAttemptsService::stored_name( (string) $user->user_email ),
					),
					static function ( string $name ): bool {
						return '' !== $name;
					}
				)
			)
		);

		$rows = array();
		foreach ( (array) $this->attempts->latest_for_usernames( $usernames, self::MAX_ROWS ) as $attempt ) {
			$ip = LoginEventFacts::ip( $attempt->ip );
			if ( '' === $ip ) {
				continue;
			}
			$row = array(
				'at'      => $attempt->created_at,
				'ip'      => $ip,
				'success' => LoginAttempt::STATUS_SUCCESS === $attempt->status,
			);
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $attempt->country ) ) {
				$row['country']                            = $attempt->country;
				$addresses[ 'attempts.' . count( $rows ) ] = (string) $attempt->ip;
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * The first of the chosen roles the account holds, '' when it holds none.
	 *
	 * @param array<int, mixed> $monitored
	 */
	private static function monitored_role( \WP_User $user, array $monitored ): string {
		$held = MethodPolicy::roles_of( $user );
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			$held[] = 'administrator';
		}

		foreach ( $monitored as $role ) {
			if ( is_string( $role ) && in_array( $role, $held, true ) ) {
				return $role;
			}
		}

		return '';
	}
}
