<?php
namespace Durabl\Plugin\Scanner\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shared naming for a scan-settings section: the one place option ids are turned
 * into wp_options names, so `ScanSettings::prime()` and the section's own reads
 * can never disagree about what is stored.
 *
 * Requires an `OPTION_PREFIX` constant on the using class (read via late static
 * binding — PHP 8.0 traits cannot declare constants).
 */
trait ScanOptionSection {

	/**
	 * The section's option ids, from whatever it uses as its single source of
	 * truth (its descriptor list where it has one).
	 *
	 * @return string[]
	 */
	abstract public static function option_ids(): array;

	/**
	 * Every wp_options name this section reads, prefix included.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array_map(
			static function ( string $id ): string {
				return static::OPTION_PREFIX . $id;
			},
			static::option_ids()
		);
	}
}
