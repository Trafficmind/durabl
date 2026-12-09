<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

defined( 'ABSPATH' ) || exit;

/**
 * The two configuration files the site can export, and the fixed names they download as.
 *
 * Nothing a client sends ever becomes a path: a request names one of these two
 * identifiers, and every location is resolved on the server ({@see ConfigFiles}).
 */
final class ConfigFileKind {

	public const HTACCESS  = 'htaccess';
	public const WP_CONFIG = 'wp-config';

	/** Every identifier, for an exact comparison with a request value. */
	public const ALL = array( self::HTACCESS, self::WP_CONFIG );

	/**
	 * Whether a request value is exactly one of the two identifiers.
	 *
	 * @param mixed $value Raw request value; arrays, numbers and other types are refused.
	 */
	public static function is_valid( $value ): bool {
		return in_array( $value, self::ALL, true );
	}

	/**
	 * The fixed filename of a valid identifier.
	 *
	 * @param string $kind A valid identifier.
	 */
	public static function filename( string $kind ): string {
		return self::HTACCESS === $kind ? '.htaccess' : 'wp-config.php';
	}
}
