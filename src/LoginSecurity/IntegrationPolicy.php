<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Stores network-wide WooCommerce integration and customer self-service settings.
 *
 * Front-end effects also require WooCommerce to be active on the blog serving the request.
 */
final class IntegrationPolicy {

	/** Protect the WooCommerce login and registration forms. Default off. */
	public const OPTION_WOOCOMMERCE = DURABL_PREFIX . 'login_security_woocommerce';

	/**
	 * Add the Passkeys and Two-factor authentication entries to My Account. Default off,
	 * and effective only while {@see self::OPTION_WOOCOMMERCE} is on; the stored choice
	 * survives that switch going off and on.
	 */
	public const OPTION_ACCOUNT_MENUS = DURABL_PREFIX . 'login_security_account_menus';

	/** Render the embedded settings in one column. Default on. */
	public const OPTION_STACKED_LAYOUT = DURABL_PREFIX . 'login_security_stacked_layout';

	/** Render the two shortcodes. Default off. */
	public const OPTION_SHORTCODES = DURABL_PREFIX . 'login_security_shortcodes';

	/**
	 * Bumped whenever the My Account endpoints may have appeared or gone, so each blog
	 * compares it with its own stamp and refreshes its rewrite rules once.
	 */
	public const OPTION_ENDPOINTS_GENERATION = DURABL_PREFIX . 'login_security_account_endpoints_generation';

	public const DEFAULT_WOOCOMMERCE    = false;
	public const DEFAULT_ACCOUNT_MENUS  = false;
	public const DEFAULT_STACKED_LAYOUT = true;
	public const DEFAULT_SHORTCODES     = false;

	public const SHORTCODE_PASSKEYS = 'durabl_passkeys';

	public const SHORTCODE_TWO_FACTOR = 'durabl_2fa';

	/**
	 * The settings {@see self::save()} accepts, mapped to their option and to whether
	 * the front-end request path reads them (the single-site autoload flag).
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	private const SETTINGS = array(
		'woocommerce'    => array( self::OPTION_WOOCOMMERCE, true ),
		'account_menus'  => array( self::OPTION_ACCOUNT_MENUS, true ),
		'stacked_layout' => array( self::OPTION_STACKED_LAYOUT, false ),
		'shortcodes'     => array( self::OPTION_SHORTCODES, true ),
	);

	/** The settings whose change adds or removes the My Account endpoints. */
	private const ENDPOINT_SETTINGS = array( 'woocommerce', 'account_menus' );

	public static function woocommerce(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_WOOCOMMERCE, (string) (int) self::DEFAULT_WOOCOMMERCE );
	}

	/** The stored choice for row 2, whatever row 1 says. */
	public static function account_menus_chosen(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_ACCOUNT_MENUS, (string) (int) self::DEFAULT_ACCOUNT_MENUS );
	}

	/** Whether the My Account entries are offered: chosen, and the integration is on. */
	public static function account_menus(): bool {
		return self::woocommerce() && self::account_menus_chosen();
	}

	public static function shortcodes(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_SHORTCODES, (string) (int) self::DEFAULT_SHORTCODES );
	}

	public static function stacked_layout(): bool {
		return '0' !== (string) NetworkOptions::get( self::OPTION_STACKED_LAYOUT, (string) (int) self::DEFAULT_STACKED_LAYOUT );
	}

	/** Whether accounts can manage their own methods anywhere outside wp-admin. */
	public static function customer_surface(): bool {
		return self::account_menus() || self::shortcodes();
	}

	/** Whether WooCommerce is loaded on the blog serving this request. */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	public static function endpoints_generation(): int {
		return max( 0, (int) NetworkOptions::get( self::OPTION_ENDPOINTS_GENERATION, 0 ) );
	}

	public static function bump_endpoints_generation(): bool {
		return NetworkOptions::put( self::OPTION_ENDPOINTS_GENERATION, self::endpoints_generation() + 1, true );
	}

	/**
	 * Store the settings given and leave the others alone.
	 *
	 * Every change is logged as a warning naming the setting; a change to either setting
	 * behind the My Account endpoints bumps {@see self::OPTION_ENDPOINTS_GENERATION}.
	 *
	 * @param array<string, mixed> $changes Setting name => value, read as a bool; unknown names are ignored.
	 * @return bool Whether every given setting now holds its value.
	 */
	public static function save( array $changes ): bool {
		$saved    = true;
		$endpoint = false;

		foreach ( self::SETTINGS as $setting => list( $option, $autoload ) ) {
			if ( ! array_key_exists( $setting, $changes ) ) {
				continue;
			}

			$value  = (bool) $changes[ $setting ];
			$before = self::stored( $setting );

			if ( ! NetworkOptions::put( $option, $value ? '1' : '0', $autoload ) ) {
				$saved = false;
				continue;
			}

			if ( $before === $value ) {
				continue;
			}

			Logger::log_warning(
				'[login-security] ' . $setting . ' changed',
				array(
					'value'  => $value,
					'source' => 'settings',
				)
			);

			$endpoint = $endpoint || in_array( $setting, self::ENDPOINT_SETTINGS, true );
		}

		if ( $endpoint && ! self::bump_endpoints_generation() ) {
			$saved = false;
		}

		return $saved;
	}

	private static function stored( string $setting ): bool {
		switch ( $setting ) {
			case 'woocommerce':
				return self::woocommerce();
			case 'account_menus':
				return self::account_menus_chosen();
			case 'stacked_layout':
				return self::stacked_layout();
			default:
				return self::shortcodes();
		}
	}
}
