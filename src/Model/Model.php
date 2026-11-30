<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

abstract class Model implements \JsonSerializable {

	/** Network-scoped physical table name; see {@see Tables} for why `base_prefix`. */
	public static function table(): string {
		return Tables::name( static::table_suffix() );
	}

	abstract public static function table_suffix(): string;

	/**
	 * Hydrate a model instance from a database row.
	 *
	 * Each model returns its own class (`@return self`, built with `new self()`). The
	 * models are not final, so `static` would promise a subclass an instance of itself,
	 * which `new self()` does not give.
	 *
	 * @param array<string, mixed> $row
	 * @return Model
	 */
	abstract public static function from_row( array $row );

	/**
	 * Column → wpdb format map for safe dynamic UPDATE queries.
	 * Override in models that support partial updates.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array();
	}
}
