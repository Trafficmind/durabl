<?php

namespace Durabl\Plugin\Notifications\Events\Site;

use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFacts;

defined( 'ABSPATH' ) || exit;

/**
 * `site.plugin_deactivated` and `site.plugin_updated`: both are about **Durabl itself**, not any plugin.
 *
 * - **Deactivated**: core's `deactivated_plugin` for Durabl's own file, from the Plugins screen, a bulk action,
 *   WP-CLI or another plugin's call (`actor` is empty when nobody is signed in). Durabl is network-active or not
 *   at all, so on a network `network_wide` is true. The request still runs Durabl's code, and the dispatcher
 *   re-reads the switches when it sends, so a plugin deleted in the same request (its options gone) sends nothing.
 *   A deactivation core does not announce — a missing main file, `deactivate_plugins()` called silent — is not seen.
 * - **Updated**: `upgrader_process_complete` for an update by **any method** — automatic, the Plugins screen's
 *   Update now, a bulk update, WP-CLI. Files replaced without the upgrader (FTP, `git pull`) do not fire the hook
 *   and are not seen. `from_version` is the version this process booted with (`DURABL_PLUGIN_VERSION`: the files
 *   are replaced after the code loaded), `to_version` is read from the new main file's header; an update that
 *   left the version unchanged is not an event.
 *
 * Both run in a request somebody may be waiting on, so the email waits for its end ({@see DeferredDispatch}).
 */
final class PluginStatusNotifier {

	public static function register(): void {
		add_action( 'deactivated_plugin', array( self::class, 'on_deactivated' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrader_complete' ), 10, 2 );
	}

	/**
	 * `deactivated_plugin`.
	 *
	 * @param mixed $plugin       The plugin file, relative to the plugins directory.
	 * @param mixed $network_wide Whether it was deactivated for the whole network.
	 */
	public static function on_deactivated( $plugin = '', $network_wide = false ): void {
		if ( DURABL_PLUGIN_BASENAME !== $plugin || ! EventSettings::is_enabled( EventCatalogue::SITE_PLUGIN_DEACTIVATED ) ) {
			return;
		}

		$user = wp_get_current_user();
		$data = array(
			'actor'      => '',
			'actor_name' => '',
			'ip'         => '',
		);
		if ( $user->ID > 0 ) {
			$data['actor']      = LoginEventFacts::login( $user );
			$name               = LoginEventFacts::display_name( $user );
			$data['actor_name'] = $name !== $data['actor'] ? $name : '';
			$data['ip']         = LoginEventFacts::request_ip();
		}
		$data['network_wide'] = (bool) $network_wide;
		$data['cli']          = defined( 'WP_CLI' ) && WP_CLI;
		$data['occurred_at']  = current_time( 'mysql', true );

		DeferredDispatch::queue( new NotificationEvent( EventCatalogue::SITE_PLUGIN_DEACTIVATED, $data ) );
	}

	/**
	 * `upgrader_process_complete`.
	 *
	 * @param mixed $upgrader   The upgrader that ran; not read, whatever its skin.
	 * @param mixed $hook_extra What it did.
	 */
	public static function on_upgrader_complete( $upgrader = null, $hook_extra = null ): void {
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) || ! self::covers( $hook_extra ) ) {
			return;
		}

		if ( ! EventSettings::is_enabled( EventCatalogue::SITE_PLUGIN_UPDATED ) ) {
			return;
		}

		// In the form the contract accepts Durabl's versions in (D2): no build suffix, no unknown pre-release.
		// Compared in that form too, so an update the email would word "from 1.4.0 to 1.4.0" is no event.
		$from_version = ReportFacts::durabl_version( DURABL_PLUGIN_VERSION );
		$to_version   = ReportFacts::durabl_version( self::installed_version() );
		if ( '' === $from_version || '' === $to_version || $from_version === $to_version ) {
			return;
		}

		DeferredDispatch::queue(
			new NotificationEvent(
				EventCatalogue::SITE_PLUGIN_UPDATED,
				array(
					'from_version' => $from_version,
					'to_version'   => $to_version,
					'occurred_at'  => current_time( 'mysql', true ),
				)
			)
		);
	}

	/**
	 * Whether the update names Durabl: a single item (`plugin`) or a bulk run (`plugins`).
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	private static function covers( array $hook_extra ): bool {
		if ( DURABL_PLUGIN_BASENAME === ( $hook_extra['plugin'] ?? null ) ) {
			return true;
		}

		return is_array( $hook_extra['plugins'] ?? null ) && in_array( DURABL_PLUGIN_BASENAME, $hook_extra['plugins'], true );
	}

	/** The version in the main file's header on disk now. */
	private static function installed_version(): string {
		$data = get_file_data( DURABL_PLUGIN_DIR . 'durabl.php', array( 'Version' => 'Version' ), 'plugin' );

		return is_array( $data ) ? trim( (string) ( $data['Version'] ?? '' ) ) : '';
	}
}
