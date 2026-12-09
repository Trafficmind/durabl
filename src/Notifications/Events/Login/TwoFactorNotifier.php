<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\TwoFactor\EmailCode;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * `login.two_factor_failed`: sign-ins to an account are paused after repeated incorrect codes.
 *
 * Source is {@see TwoFactorService::LOCKED_HOOK}: the wrong code that used up the account's attempt
 * budget, so once per exhausted window and never for the refusals after it — and only when that code
 * was a **sign-in** code. The budget is the account's, shared by every purpose, but a wrong code typed
 * into the account's own 2FA settings (setup, an address change, recovery codes) is its owner, signed
 * in, not someone trying to sign in. A flood against one account is one event per window, and the
 * window grows with each exhaustion.
 */
final class TwoFactorNotifier {

	/**
	 * Builds a service through the container.
	 *
	 * @var (callable(class-string): object)|null
	 */
	private static $resolve;

	/**
	 * Hooks the event source.
	 *
	 * @param callable(class-string): object $resolve Builds a service through the container.
	 */
	public static function register( callable $resolve ): void {
		self::$resolve = $resolve;
		add_action( TwoFactorService::LOCKED_HOOK, array( self::class, 'on_locked' ), 10, 2 );
	}

	/**
	 * `LOCKED_HOOK`.
	 *
	 * @param mixed $user_id The account whose budget ran out.
	 * @param mixed $purpose The purpose of the code that ran it out (`EmailCode::PURPOSE_*`).
	 */
	public static function on_locked( $user_id = 0, $purpose = EmailCode::PURPOSE_SIGN_IN ): void {
		if ( EmailCode::PURPOSE_SIGN_IN !== $purpose || ! EventSettings::is_enabled( EventCatalogue::LOGIN_TWO_FACTOR ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$data = array(
			'user_id'     => (int) $user->ID,
			'user_login'  => LoginEventFacts::login( $user ),
			'ip'          => LoginEventFacts::request_ip(),
			'occurred_at' => LoginEventFacts::now(),
		);

		$address   = Request::instance()->get_ip();
		$addresses = array( '' => $address );
		$country   = GeoIpResolver::country_for( $address );
		if ( '' !== $country ) {
			$data['country'] = strtoupper( $country );
		}

		if ( null !== self::$resolve ) {
			$service = ( self::$resolve )( TwoFactorService::class );
			if ( $service instanceof TwoFactorService ) {
				$paused_until = $service->paused_until( (int) $user->ID );
				if ( $paused_until > 0 ) {
					$data['paused_until'] = gmdate( 'Y-m-d H:i:s', $paused_until );
				}
				$attempts = self::attempts( $service, (int) $user->ID, $addresses );
				if ( array() !== $attempts ) {
					$data['attempts'] = $attempts;
				}
			}
		}

		DeferredDispatch::queue( ( new NotificationEvent( EventCatalogue::LOGIN_TWO_FACTOR, $data ) )->with_addresses( $addresses ) );
	}

	/**
	 * Formats the stored attempts for the event, newest first, adding each stored address to
	 * `$addresses` for the city.
	 *
	 * @param array<string, string> $addresses
	 * @return array<int, array<string, string>>
	 */
	private static function attempts( TwoFactorService $service, int $user_id, array &$addresses ): array {
		$rows = array();
		foreach ( $service->recent_failure_attempts( $user_id ) as $attempt ) {
			$ip = LoginEventFacts::ip( $attempt['ip'] );
			if ( '' === $ip ) {
				continue;
			}
			$row = array(
				'at' => gmdate( 'Y-m-d H:i:s', $attempt['at'] ),
				'ip' => $ip,
			);
			if ( isset( $attempt['country'] ) ) {
				$row['country']                            = $attempt['country'];
				$addresses[ 'attempts.' . count( $rows ) ] = (string) $attempt['ip'];
			}
			$rows[] = $row;
		}

		return $rows;
	}
}
