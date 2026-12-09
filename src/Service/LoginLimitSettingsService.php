<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\LoginSecurity\LoginSecurityMenu;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\BlockPageBranding;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Brute force protection settings — the whole Brute Force Protection card on
 * Login Security → Settings: the master switch, the lockout
 * ({@see LoginLimiter}), the eight hardening options ({@see LoginHardening}), sharing failed
 * sign-ins with the panel ({@see LoginFailuresReporter}), the block message every plugin
 * block page shows ({@see BlockMessage}), whether those pages carry the Durabl branding
 * ({@see BlockPageBranding}) and whether subsites keep the Login Security menu entry
 * with nothing to show ({@see LoginSecurityMenu}), saved together. The last three are
 * the fields the master switch does not gate: the block message and the branding
 * belong to the WAF's block pages as much as to the lockout, and the menu entry has
 * nothing to do with either.
 *
 * Local only, whatever the connection state: unlike the other WAF settings the
 * panel has no counterpart to write to — the edge cannot tell a failed login
 * from a successful one, so the limit is enforced by WordPress's own
 * authentication here ({@see LoginLimiter}) on bound and unbound sites alike.
 */
class LoginLimitSettingsService {

	/**
	 * The effective settings, defaults and clamping applied.
	 *
	 * @return array{enabled: bool, max_attempts: int, max_resets: int, count_window_minutes: int, lockout_minutes: int, lock_invalid_usernames: bool, blocked_usernames: string[], mask_login_errors: bool, prevent_user_enumeration: bool, reserve_admin_username: bool, disable_application_passwords: bool, block_missing_headers: bool, check_passwords_on_update: bool, block_compromised_passwords: string, enforce_strong_passwords: string, check_compromised_on_login: string, share_login_failures: bool, block_message: string, block_page_branding: bool, always_show_login_security: bool}
	 */
	public function get(): array {
		return array(
			'enabled'                       => LoginLimiter::is_enabled(),
			'max_attempts'                  => LoginLimiter::max_attempts(),
			'max_resets'                    => LoginLimiter::max_resets(),
			'count_window_minutes'          => LoginLimiter::count_window_minutes(),
			'lockout_minutes'               => LoginLimiter::lockout_minutes(),
			'lock_invalid_usernames'        => LoginLimiter::lock_invalid_usernames(),
			'blocked_usernames'             => LoginLimiter::blocked_usernames(),
			// Stored values, not what is in force: the master switch above gates them.
			'mask_login_errors'             => LoginHardening::mask_login_errors(),
			'prevent_user_enumeration'      => LoginHardening::prevent_user_enumeration(),
			'reserve_admin_username'        => LoginHardening::reserve_admin_username(),
			'disable_application_passwords' => LoginHardening::disable_application_passwords(),
			'block_missing_headers'         => LoginHardening::block_missing_headers(),
			'check_passwords_on_update'     => LoginHardening::check_passwords_on_update(),
			'block_compromised_passwords'   => LoginHardening::block_compromised_passwords(),
			'enforce_strong_passwords'      => LoginHardening::enforce_strong_passwords(),
			'check_compromised_on_login'    => LoginHardening::check_compromised_on_login(),
			'share_login_failures'          => LoginFailuresReporter::is_enabled(),
			'block_message'                 => BlockMessage::get(),
			'block_page_branding'           => BlockPageBranding::enabled(),
			'always_show_login_security'    => LoginSecurityMenu::always_show(),
		);
	}

	/**
	 * Store the settings.
	 *
	 * @param array{enabled: bool, max_attempts: int, max_resets: int, count_window_minutes: int, lockout_minutes: int, lock_invalid_usernames: bool, blocked_usernames: string[], mask_login_errors: bool, prevent_user_enumeration: bool, reserve_admin_username: bool, disable_application_passwords: bool, block_missing_headers: bool, check_passwords_on_update: bool, block_compromised_passwords: string, enforce_strong_passwords: string, check_compromised_on_login: string, share_login_failures: bool, block_message: string, block_page_branding: bool, always_show_login_security: bool} $data Validated by the route schema.
	 */
	public function update( array $data ): void {
		// Failures are recorded while the master switch is off; none of them is shared.
		if ( $data['enabled'] && ! LoginLimiter::is_enabled() ) {
			LoginFailuresReporter::skip_recorded();
		}

		LoginLimiter::save_settings(
			array(
				'enabled'                => (bool) $data['enabled'],
				'max_attempts'           => (int) $data['max_attempts'],
				'max_resets'             => (int) $data['max_resets'],
				'count_window_minutes'   => (int) $data['count_window_minutes'],
				'lockout_minutes'        => (int) $data['lockout_minutes'],
				'lock_invalid_usernames' => (bool) $data['lock_invalid_usernames'],
				'blocked_usernames'      => (array) $data['blocked_usernames'],
			)
		);
		LoginHardening::save_settings(
			array(
				'mask_login_errors'             => (bool) $data['mask_login_errors'],
				'prevent_user_enumeration'      => (bool) $data['prevent_user_enumeration'],
				'reserve_admin_username'        => (bool) $data['reserve_admin_username'],
				'disable_application_passwords' => (bool) $data['disable_application_passwords'],
				'block_missing_headers'         => (bool) $data['block_missing_headers'],
				'check_passwords_on_update'     => (bool) $data['check_passwords_on_update'],
				'block_compromised_passwords'   => (string) $data['block_compromised_passwords'],
				'enforce_strong_passwords'      => (string) $data['enforce_strong_passwords'],
				'check_compromised_on_login'    => (string) $data['check_compromised_on_login'],
			)
		);
		LoginFailuresReporter::save_enabled( (bool) $data['share_login_failures'] );
		BlockMessage::save( (string) $data['block_message'] );
		BlockPageBranding::save( (bool) $data['block_page_branding'] );
		LoginSecurityMenu::save_always_show( (bool) $data['always_show_login_security'] );
	}

	/**
	 * Switch the master switch on and leave every other setting as stored — the
	 * Getting started step on Settings → General. Like {@see self::update()}, the
	 * failures recorded while it was off are never shared.
	 */
	public function enable(): void {
		if ( LoginLimiter::is_enabled() ) {
			return;
		}

		LoginFailuresReporter::skip_recorded();
		LoginLimiter::save_enabled( true );
	}
}
