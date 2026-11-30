<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * PHP 8's stable sort on every supported PHP version.
 *
 * Since PHP 8.0 every sort keeps elements that compare equal in their original
 * order. Before it, an array longer than sixteen elements came back with its ties
 * in an unspecified order. Call sites whose result depends on that order — a rule
 * evaluated first, a match taken first, ties settled by a preceding `ksort()` —
 * go through this class instead of the native functions. On PHP 8 it is the
 * native call; on PHP 7 ties are broken by the original position.
 */
final class StableSort {

	/**
	 * Stable usort(): sort the values with `$compare` and reindex them.
	 *
	 * @template T
	 * @param array<T>           $items   The array to sort, in place.
	 * @param callable(T, T):int $compare Comparator returning <0, 0 or >0.
	 * @param-out list<T>        $items
	 */
	public static function usort( array &$items, callable $compare ): void {
		$sorted = $items;
		self::uasort( $sorted, $compare );
		$items = array_values( $sorted );
	}

	/**
	 * Stable uasort(): sort the values with `$compare`, keeping their keys.
	 *
	 * @template TKey of array-key
	 * @template T
	 * @param array<TKey, T>     $items   The array to sort, in place.
	 * @param callable(T, T):int $compare Comparator returning <0, 0 or >0.
	 * @param-out array<TKey, T> $items
	 */
	public static function uasort( array &$items, callable $compare ): void {
		if ( PHP_VERSION_ID >= 80000 ) {
			uasort( $items, $compare );
			return;
		}

		self::decorated_uasort( $items, $compare );
	}

	/**
	 * The PHP 7 path of uasort(): ties broken by the original position.
	 *
	 * Public only so the tests exercise it on every PHP version — on PHP 8
	 * uasort() never reaches it.
	 *
	 * @internal
	 *
	 * @template TKey of array-key
	 * @template T
	 * @param array<TKey, T>     $items   The array to sort, in place.
	 * @param callable(T, T):int $compare Comparator returning <0, 0 or >0.
	 * @param-out array<TKey, T> $items
	 */
	public static function decorated_uasort( array &$items, callable $compare ): void {
		$position  = 0;
		$decorated = array();
		foreach ( $items as $key => $value ) {
			$decorated[ $key ] = array( $position++, $value );
		}

		uasort(
			$decorated,
			static function ( array $a, array $b ) use ( $compare ): int {
				$order = (int) $compare( $a[1], $b[1] );

				return 0 !== $order ? $order : $a[0] <=> $b[0];
			}
		);

		$items = array();
		foreach ( $decorated as $key => $pair ) {
			$items[ $key ] = $pair[1];
		}
	}

	/**
	 * Stable asort(): ascending by value, keeping keys.
	 *
	 * @param array<mixed> $items The array to sort, in place.
	 */
	public static function asort( array &$items ): void {
		self::uasort(
			$items,
			static function ( $a, $b ): int {
				return $a <=> $b;
			}
		);
	}

	/**
	 * Stable arsort(): descending by value, keeping keys.
	 *
	 * @param array<mixed> $items The array to sort, in place.
	 */
	public static function arsort( array &$items ): void {
		self::uasort(
			$items,
			static function ( $a, $b ): int {
				return $b <=> $a;
			}
		);
	}
}
