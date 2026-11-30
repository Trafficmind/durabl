<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFacts;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Waf\LoginLimit\ResetRequestAccount;

defined( 'ABSPATH' ) || exit;

/**
 * `login.password_reset`: a password reset was requested for an existing account.
 *
 * Core fires `retrieve_password` from `get_password_reset_key()`, i.e. for **every** reset key: the
 * new-user email, an administrator's "Send password reset", Durabl's own required-reset link. Only a
 * key a reset *request* asked for is this event, so `lostpassword_post` (core's form and WooCommerce's
 * both fire it, last of all at `PHP_INT_MAX`) arms the account, and the key the same request then
 * generates for it raises the event. A request another check refused (a locked-out address, an
 * unknown name) generates no key, so it never raises it, and the form's answer stays masked. A
 * signed-in user who may edit users is sending a reset on someone's behalf: not this event.
 *
 * It is the *request*, not the completed reset (the design's wording: "A password reset is requested
 * for an existing account"); the completed one is the action log's `after_password_reset`. No key,
 * link or address goes into the event. One email per account and hour: anyone can submit the form
 * for a known name, and a flood must not spend the alert limit.
 */
final class PasswordResetNotifier {

	/** One message per account in this many seconds. */
	private const WINDOW = HOUR_IN_SECONDS;

	/** @var array<string,true> Logins a reset request of this request armed. */
	private static $armed = array();

	public static function register(): void {
		add_action( 'lostpassword_post', array( self::class, 'arm' ), PHP_INT_MAX, 2 );
		add_action( 'retrieve_password', array( self::class, 'on_request' ), 10, 1 );
	}

	/**
	 * `lostpassword_post`: a reset request names this account.
	 *
	 * @param mixed $errors    The request's errors so far; a refused request generates no key anyway.
	 * @param mixed $user_data The account (WordPress 5.4+; resolved from the form below it).
	 */
	public static function arm( $errors = null, $user_data = false ): void {
		if ( ( $errors instanceof \WP_Error && array() !== $errors->get_error_codes() ) || current_user_can( 'edit_users' ) ) {
			return;
		}

		$user = ResetRequestAccount::resolve( $user_data );
		if ( $user instanceof \WP_User ) {
			self::$armed[ (string) $user->user_login ] = true;
		}
	}

	/**
	 * `retrieve_password`: a reset key for this account was generated.
	 *
	 * @param mixed $user_login The login of the account the key is for.
	 */
	public static function on_request( $user_login = '' ): void {
		if ( ! is_string( $user_login ) || ! isset( self::$armed[ $user_login ] ) ) {
			return;
		}
		unset( self::$armed[ $user_login ] );
		if ( ! EventSettings::is_enabled( EventCatalogue::LOGIN_PASSWORD_RESET ) ) {
			return;
		}

		$user = get_user_by( 'login', $user_login );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		if ( ! LoginEventFacts::first_in_window( 'password_reset', (string) $user->ID, self::WINDOW ) ) {
			return;
		}

		$data = array(
			'user_login' => LoginEventFacts::login( $user ),
			'ip'         => LoginEventFacts::request_ip(),
		);
		$role = reset( $user->roles );
		if ( is_string( $role ) && '' !== $role ) {
			$data['role'] = ReportFacts::role_slug( $role );
		}
		$country = GeoIpResolver::country_for( Request::instance()->get_ip() );
		if ( '' !== $country ) {
			$data['country'] = strtoupper( $country );
		}
		$data['occurred_at'] = LoginEventFacts::now();

		DeferredDispatch::queue( new NotificationEvent( EventCatalogue::LOGIN_PASSWORD_RESET, $data ) );
	}

	/** Forget what this request armed. For tests. */
	public static function reset(): void {
		self::$armed = array();
	}
}
