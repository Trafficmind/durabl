<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\LoginSecurity\CustomerSurface;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Tells an account with an email factor what a change of its email address means for its
 * codes — which is nothing until the owner moves them: codes keep going to the address
 * the factor was proven with ({@see TwoFactorService::email_factor_address()}).
 *
 * Nothing here gates or reverts a change. Core, plugins, WP-CLI and direct writes all
 * change `user_email`, and the factor does not depend on which did; the mismatch itself
 * is read from the two values ({@see TwoFactorService::address_mismatch()}), so a change
 * these hooks never see still shows on the account's screens.
 *
 * - Core's "Email Changed" notice to the old address gets one more paragraph when that
 *   address is also where codes go (`email_change_email`). A site that turns the notice
 *   off (`send_email_change_email`) turns this off with it.
 * - When codes go somewhere else, that address is told separately (`profile_update`,
 *   which every change through `wp_update_user()` fires).
 * - Once the owner has moved the factor, both the old and the new address are told.
 */
class EmailAddressNotices {

	/** @var TwoFactorService */
	private $service;
	/** @var AccountMail */
	private $mail;

	public function __construct(
		TwoFactorService $service,
		AccountMail $mail
	) {
		$this->service = $service;
		$this->mail    = $mail;
	}

	public function register(): void {
		add_filter( 'email_change_email', array( $this, 'annotate_core_notice' ), 10, 3 );
		add_action( 'profile_update', array( $this, 'notify_code_address' ), 10, 3 );
		add_action( TwoFactorService::ADDRESS_UPDATED_HOOK, array( $this, 'notify_address_updated' ), 10, 3 );
	}

	/**
	 * Adds the 2FA paragraph to core's notice when the old address is where codes go.
	 *
	 * @param array<string, mixed> $email    core's notice: `to`, `subject`, `message`, `headers`
	 * @param array<string, mixed>|null $user     the account as it was
	 * @param array<string, mixed>      $userdata the account as it is now
	 * @return array<string, mixed>
	 */
	public function annotate_core_notice( $email, $user = null, $userdata = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_array( $email ) || ! is_array( $user ) || ! isset( $email['message'] ) ) {
			return $email;
		}

		$bound = $this->service->email_factor_address( (int) ( $user['ID'] ?? 0 ) );
		if ( '' === $bound || 0 !== strcasecmp( $bound, (string) ( $user['user_email'] ?? '' ) ) ) {
			return $email;
		}

		// Only a shop can send the account elsewhere than its profile; spare the lookup otherwise.
		$account = IntegrationPolicy::woocommerce_active() ? get_userdata( (int) ( $user['ID'] ?? 0 ) ) : false;

		$email['message'] = rtrim( (string) $email['message'] ) . "\n\n" . implode(
			"\n",
			array_filter(
				array(
					__( 'Your two-factor verification codes are still sent to this address.', 'durabl' ),
					self::not_you(),
					OriginAuth::saved_host_url( $account instanceof \WP_User ? CustomerSurface::manage_url( $account, CustomerSurface::SECTION_PROFILE ) : admin_url( 'profile.php' ) ),
				),
				static function ( string $line ): bool {
					return '' !== $line;
				}
			)
		) . "\n";

		return $email;
	}

	/**
	 * Tells the code address about a change of the account email it is not part of.
	 *
	 * `profile_update` fires on every profile save, right after core has purged the user's
	 * cache, so an unchanged email is answered from the update's own data: no query and no
	 * meta read. The stored account is loaded only once a notice may be due, and decides.
	 * WordPress < 5.8 passes no update data, so there every save loads the account and the
	 * stored address alone decides — the same answer, for one user read per save.
	 *
	 * @param int|string $user_id
	 * @param mixed      $old_user_data the account as it was (a `WP_User`)
	 * @param mixed      $userdata      the raw data of the update (WordPress 5.8+)
	 */
	public function notify_code_address( $user_id, $old_user_data = null, $userdata = array() ): void {
		if ( ! $old_user_data instanceof \WP_User ) {
			return;
		}

		$before = (string) $old_user_data->user_email;
		if ( WpVersion::at_least( '5.8' ) ) {
			$requested = is_array( $userdata ) ? trim( (string) ( $userdata['user_email'] ?? '' ) ) : '';
			if ( '' === $requested || 0 === strcasecmp( $before, $requested ) ) {
				return;
			}
		}

		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$after = (string) $user->user_email;
		if ( 0 === strcasecmp( $before, $after ) ) {
			return;
		}

		// Core's own notice reaches the old address; only a third one needs telling.
		$bound = $this->service->email_factor_address( $user->ID );
		if ( '' === $bound || 0 === strcasecmp( $bound, $before ) || 0 === strcasecmp( $bound, $after ) ) {
			return;
		}

		$this->mail->send_template(
			$user,
			$bound,
			'account-email-changed',
			static function () use ( $user, $after ): array {
				$uses_account_page = CustomerSurface::uses_account_page( $user );

				return array(
					'site'        => TwoFactorService::issuer(),
					'new_address' => $after,
					'setup_text'  => $uses_account_page
						? __( 'If you made this change, you can send your codes to the new address from Durabl 2FA in My Account.', 'durabl' )
						: __( 'If you made this change, you can send your codes to the new address from Login Security → My 2FA.', 'durabl' ),
					'setup_url'   => $uses_account_page ? OriginAuth::saved_host_url( CustomerSurface::manage_url( $user, CustomerSurface::SECTION_TWO_FACTOR ) ) : '',
					'warning'     => self::not_you(),
					'profile_url' => OriginAuth::saved_host_url( CustomerSurface::manage_url( $user, CustomerSurface::SECTION_PROFILE ) ),
				);
			},
			'email_changed'
		);
	}

	/**
	 * Tells both addresses that the codes have moved.
	 *
	 * @param mixed $user     the account (a `WP_User`)
	 * @param mixed $previous where codes went
	 * @param mixed $current  where codes go now
	 */
	public function notify_address_updated( $user, $previous, $current ): void {
		if ( ! $user instanceof \WP_User || ! is_string( $previous ) || ! is_string( $current ) ) {
			return;
		}

		$this->mail->send_template(
			$user,
			$previous,
			'code-address-old',
			static function () use ( $user, $current ): array {
				return array(
					'site'        => TwoFactorService::issuer(),
					'new_address' => $current,
					'warning'     => self::not_you(),
					'profile_url' => OriginAuth::saved_host_url( CustomerSurface::manage_url( $user, CustomerSurface::SECTION_PROFILE ) ),
				);
			},
			'code_address_moved'
		);

		$this->mail->send_template(
			$user,
			$current,
			'code-address-new',
			array( 'site' => TwoFactorService::issuer() ),
			'code_address_moved'
		);
	}

	private static function not_you(): string {
		return __( 'If this was not you, someone may be signed in to your account. Change your password and log out of all other sessions on your profile:', 'durabl' );
	}
}
