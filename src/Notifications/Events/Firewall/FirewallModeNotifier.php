<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Service\OWASPSettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Turns "the firewall was switched off" into the `firewall.disabled` event.
 *
 * The source is {@see OWASPSettingsService::MODE_CHANGED_HOOK}, fired by the service after a
 * successful write and by `wp durabl firewall disable`; the wp-config constant
 * `DURABL_FIREWALL_DISABLED` is not an event (nothing runs when it is added). The mode lives in the
 * panel while a zone is bound and only this plugin changes it, so the hook is the whole source:
 * nothing here polls the panel.
 *
 * - **Only a change to Off, from something else.** `settings`: the mode must have been another
 *   one (an unknown previous mode counts as another one, since the answer cannot be shown to be
 *   Off), so saving Off over Off says nothing. `cli`: always, because the emergency switch stops
 *   every layer, which the OWASP mode does not show — a firewall already in Off mode loses its IP
 *   and rate rules with it.
 * - **Never inline.** The save is an administrator's request and the command a shell; the email
 *   waits for the end of the request ({@see DeferredDispatch}).
 */
final class FirewallModeNotifier {

	public const SOURCE_SETTINGS = 'settings';
	public const SOURCE_CLI      = 'cli';

	public static function register(): void {
		add_action( OWASPSettingsService::MODE_CHANGED_HOOK, array( self::class, 'on_mode_changed' ), 10, 3 );
	}

	/**
	 * `MODE_CHANGED_HOOK`: queue `firewall.disabled` for a change to Off.
	 *
	 * @param string|null $previous The mode before the change, null when it could not be read.
	 * @param mixed       $mode     The mode now.
	 * @param mixed       $source   `settings` or `cli`.
	 */
	public static function on_mode_changed( $previous, $mode = '', $source = self::SOURCE_SETTINGS ): void {
		if ( OWASPSettingsService::OWASP_MODE_OFF !== $mode ) {
			return;
		}
		if ( self::SOURCE_CLI !== $source && OWASPSettingsService::OWASP_MODE_OFF === $previous ) {
			return;
		}
		if ( ! EventSettings::is_enabled( EventCatalogue::FIREWALL_DISABLED ) ) {
			return;
		}

		$actor = '';
		$name  = '';
		$ip    = '';
		if ( self::SOURCE_CLI !== $source ) {
			$user = wp_get_current_user();
			if ( $user->ID > 0 ) {
				$actor = LoginEventFacts::login( $user );
				$name  = LoginEventFacts::display_name( $user );
				$name  = $name !== $actor ? $name : '';
				$ip    = LoginEventFacts::request_ip();
			}
		}

		$data = array(
			'mode'        => OWASPSettingsService::OWASP_MODE_OFF,
			'source'      => self::SOURCE_CLI === $source ? self::SOURCE_CLI : self::SOURCE_SETTINGS,
			'actor'       => $actor,
			'actor_name'  => $name,
			'ip'          => $ip,
			'occurred_at' => current_time( 'mysql', true ),
		);
		// An unknown previous mode is left out: the contract has no empty value for it.
		if ( is_string( $previous ) && '' !== $previous ) {
			$data = array( 'previous_mode' => $previous ) + $data;
		}

		DeferredDispatch::queue( new NotificationEvent( EventCatalogue::FIREWALL_DISABLED, $data ) );
	}
}
