<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\ActionLog\UserEvents;
use Durabl\Plugin\Container;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Repository\ActionLogsRepository;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;

defined( 'ABSPATH' ) || exit;

/**
 * `login.password_compromised`: a sign-in was held because the password was found in a data breach.
 *
 * Source is Login Security's own {@see AuthEvents::HOOK}, type {@see AuthEvents::PASSWORD_COMPROMISED}
 * with `source: sign_in` — what `CompromisedPasswordSignInGuard` reports once it has stored the
 * reset requirement (not the check at password change, which blocks nothing at sign-in). The hook
 * carries every Login Security change, so anything else returns at the first comparison. One email
 * per account and hour: the account is held until its password changes, and each further attempt
 * would otherwise repeat the message.
 */
final class CompromisedPasswordNotifier {

	/** One message per account in this many seconds. */
	private const WINDOW = HOUR_IN_SECONDS;

	public static function register(): void {
		add_action( AuthEvents::HOOK, array( self::class, 'on_event' ), 20, 3 );
	}

	/**
	 * {@see AuthEvents::HOOK}.
	 *
	 * @param mixed $type
	 * @param mixed $account
	 * @param mixed $data
	 */
	public static function on_event( $type = '', $account = null, $data = array() ): void {
		if ( AuthEvents::PASSWORD_COMPROMISED !== $type || ! $account instanceof \WP_User ) {
			return;
		}
		if ( ! is_array( $data ) || 'sign_in' !== ( $data['source'] ?? '' ) ) {
			return;
		}
		if ( ! EventSettings::is_enabled( EventCatalogue::LOGIN_PASSWORD_BREACH ) ) {
			return;
		}
		if ( ! LoginEventFacts::first_in_window( 'password_compromised', (string) $account->ID, self::WINDOW ) ) {
			return;
		}

		$data = array_merge(
			array(
				'user_id'     => (int) $account->ID,
				'user_login'  => LoginEventFacts::login( $account ),
				'roles'       => array_values( array_map( 'strval', (array) $account->roles ) ),
				'super_admin' => is_multisite() && is_super_admin( (int) $account->ID ),
				'ip'          => LoginEventFacts::request_ip(),
			),
			LoginEventFacts::device_families(),
			array( 'occurred_at' => LoginEventFacts::now() )
		);
		$name = LoginEventFacts::display_name( $account );
		if ( '' !== $name && $name !== $data['user_login'] ) {
			$data['name'] = $name;
		}

		$now    = time();
		$failed = ( new Container() )->make( LoginAttemptsRepository::class )->count_failed_for_usernames(
			array(
				LoginAttemptsService::stored_name( (string) $account->user_login ),
				LoginAttemptsService::stored_name( (string) $account->user_email ),
			),
			gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', $now )
		);
		if ( null !== $failed ) {
			$data['failed_last_day'] = $failed;
		}
		$changed = ( new Container() )->make( ActionLogsRepository::class )->latest_for_subject(
			ActionLogsService::CATEGORY_USERS,
			array( UserEvents::PASSWORD_CHANGED, UserEvents::PASSWORD_RESET ),
			(string) $account->user_login
		);
		if ( is_string( $changed ) && '' !== $changed ) {
			$data['credentials_changed_at'] = $changed;
		}

		// Looked up on the real address; the anonymised one names no country reliably.
		$address = Request::instance()->get_ip();
		$country = GeoIpResolver::country_for( $address );
		if ( '' !== $country ) {
			$data['country'] = strtoupper( $country );
		}

		DeferredDispatch::queue( ( new NotificationEvent( EventCatalogue::LOGIN_PASSWORD_BREACH, $data ) )->with_addresses( array( '' => $address ) ) );
	}
}
