<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the six Login Security sources of the notification catalogue.
 *
 * Every source checks its event's switch first, so a switched-off event costs one read of the
 * (primed) settings option and, for the cheap hooks, nothing before it.
 */
final class LoginNotifications {

	/**
	 * Builds a service through the container.
	 *
	 * @var (callable(class-string): object)|null
	 */
	private static $resolve;

	/**
	 * Hook every source.
	 *
	 * @param callable(class-string): object $resolve Builds a service through the container.
	 */
	public static function register( callable $resolve ): void {
		self::$resolve = $resolve;

		add_action( 'wp_login', array( self::class, 'on_login' ), 20, 2 );

		LockoutNotifier::register();
		TwoFactorNotifier::register( $resolve );
		CompromisedPasswordNotifier::register();
		NewAdminNotifier::register();
		PasswordResetNotifier::register();
	}

	/**
	 * `wp_login`: nothing is built while `login.sign_in` is off.
	 *
	 * @param mixed $user_login
	 * @param mixed $user
	 */
	public static function on_login( $user_login = '', $user = null ): void {
		if ( null === self::$resolve || ! EventSettings::is_enabled( EventCatalogue::LOGIN_SIGN_IN ) ) {
			return;
		}

		$notifier = ( self::$resolve )( SignInNotifier::class );
		if ( $notifier instanceof SignInNotifier ) {
			$notifier->on_login( $user_login, $user );
		}
	}
}
