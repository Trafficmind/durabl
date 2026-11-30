<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The emergency switch for the plugin's firewall, for an administrator the firewall
 * keeps out of wp-admin: a truthy DURABL_FIREWALL_DISABLED in wp-config.php, or
 * `wp durabl firewall disable`. Either one keeps {@see WafKernel} from registering any
 * firewall layer. The origin lock has its own switch, DURABL_ORIGIN_LOCK_DISABLED.
 */
final class FirewallOverride {

	public const OPTION_DISABLED = DURABL_PREFIX . 'firewall_disabled';

	public const DISABLE_CONSTANT = 'DURABL_FIREWALL_DISABLED';

	public const SOURCE_CONFIG = 'config';
	public const SOURCE_CLI    = 'cli';

	/** What switched the firewall off, or null while it is on. The constant wins. */
	public static function disabled_by(): ?string {
		if ( self::disabled_in_config() ) {
			return self::SOURCE_CONFIG;
		}

		return self::disabled_with_cli() ? self::SOURCE_CLI : null;
	}

	/** Whether `wp durabl firewall disable` switched the firewall off, whatever the constant says. */
	public static function disabled_with_cli(): bool {
		return (bool) NetworkOptions::get( self::OPTION_DISABLED, false );
	}

	public static function disabled(): bool {
		return null !== self::disabled_by();
	}

	public static function disabled_in_config(): bool {
		return defined( self::DISABLE_CONSTANT ) && (bool) constant( self::DISABLE_CONSTANT );
	}

	/**
	 * What switched the firewall off and how to switch it on again, for a $source from
	 * {@see self::disabled_by()}. Behind the constant, the command's switch is named too
	 * while it is on, since removing the constant alone leaves the firewall off.
	 */
	public static function explanation( string $source ): string {
		if ( self::SOURCE_CONFIG !== $source ) {
			return __( 'It was switched off with the WP-CLI command wp durabl firewall disable. Run wp durabl firewall enable to switch it on again.', 'durabl' );
		}

		return self::disabled_with_cli()
			/* translators: %s: name of the PHP constant. */
			? sprintf( __( 'It is switched off by %s in wp-config.php and with the WP-CLI command wp durabl firewall disable. Remove that line and run wp durabl firewall enable to switch it on again.', 'durabl' ), self::DISABLE_CONSTANT )
			/* translators: %s: name of the PHP constant. */
			: sprintf( __( 'It is switched off by %s in wp-config.php. Remove that line to switch it on again.', 'durabl' ), self::DISABLE_CONSTANT );
	}

	/**
	 * Store the switch: true when the stored value changed, false when it was already stored.
	 *
	 * @throws \RuntimeException When the value could not be stored.
	 */
	public static function set_disabled( bool $disabled ): bool {
		if ( self::disabled_with_cli() === $disabled ) {
			return false;
		}

		if ( NetworkOptions::update( self::OPTION_DISABLED, $disabled, true ) ) {
			return true;
		}

		// update() answers false for a failed write and for a value already stored.
		if ( self::disabled_with_cli() === $disabled ) {
			return false;
		}

		throw new \RuntimeException( 'The firewall switch could not be saved to the database.' );
	}

	/** Seed the switch, autoloaded, so the request path never pays a SELECT for it. */
	public static function create_defaults(): void {
		// Read first: claim() takes a network lock, and the row is almost always there.
		if ( null === NetworkOptions::get( self::OPTION_DISABLED, null ) ) {
			NetworkOptions::claim( self::OPTION_DISABLED, false, true );
		}
	}
}
