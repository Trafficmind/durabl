<?php

namespace Durabl\Plugin\Scanner\FileHash;

defined( 'ABSPATH' ) || exit;

/**
 * One path's official checksum entry, and the one place that decides whether a file
 * matches it.
 *
 * An entry has one of two shapes:
 *  - `string|string[]` — the MD5 (or several valid MD5s) from a source that publishes
 *    no SHA-256: the core feed (api.wordpress.org and the platform's copy of it) and the
 *    bundled-component lookups derived from it.
 *  - `array{md5: string[], sha256: string[]}` — any entry built by {@see self::from_feed()}
 *    for a path whose source publishes a SHA-256, or by {@see self::union()}. Its `md5`
 *    list holds only MD5s from sources that published **no** SHA-256 for that path: the
 *    MD5 a SHA-256 source sends beside its digest is never kept.
 *
 * So a path whose source has a SHA-256 can never match on an MD5 alone — a chosen-prefix
 * MD5 collision with an official file would otherwise mark a crafted file `known`, and
 * `known` files are skipped by both file-malware engines.
 */
final class ExpectedDigest {

	/**
	 * Normalises one entry of a `{path: {md5, sha256}}` feed, or of a flat
	 * `{path: md5}` map. Null when the entry carries neither digest.
	 *
	 * @param mixed $data
	 * @return string|string[]|array{md5: string[], sha256: string[]}|null
	 */
	public static function from_feed( $data ) {
		if ( is_string( $data ) ) {
			return '' === $data ? null : strtolower( $data );
		}
		if ( ! is_array( $data ) ) {
			return null;
		}

		$sha256 = self::digest_list( $data['sha256'] ?? null );
		if ( ! empty( $sha256 ) ) {
			return array(
				'md5'    => array(),
				'sha256' => $sha256,
			);
		}

		$md5 = $data['md5'] ?? null;
		if ( is_array( $md5 ) ) {
			$list = self::digest_list( $md5 );
			return empty( $list ) ? null : $list;
		}
		return is_string( $md5 ) && '' !== $md5 ? strtolower( $md5 ) : null;
	}

	/**
	 * Whether the file whose digests are given matches the entry: on SHA-256 for every
	 * digest a SHA-256 source supplied, on MD5 only for an MD5-only source.
	 *
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $expected
	 * @param string                                                   $md5    MD5 of the file, '' when unknown.
	 * @param string                                                   $sha256 SHA-256 of the file, '' when unknown.
	 */
	public static function matches( $expected, string $md5, string $sha256 ): bool {
		$sha256 = strtolower( $sha256 );
		$md5    = strtolower( $md5 );

		if ( self::is_digest_entry( $expected ) ) {
			return ( '' !== $sha256 && in_array( $sha256, (array) ( $expected['sha256'] ?? array() ), true ) )
				|| ( '' !== $md5 && in_array( $md5, (array) ( $expected['md5'] ?? array() ), true ) );
		}

		return '' !== $md5 && in_array( $md5, (array) $expected, true );
	}

	/**
	 * Whether matching the entry needs the file's SHA-256.
	 *
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $expected
	 */
	public static function has_sha256( $expected ): bool {
		return self::is_digest_entry( $expected ) && ! empty( $expected['sha256'] );
	}

	/**
	 * Accepts a file matching any of the entries — the official builds of one path
	 * published by several sources. Each entry keeps its own rule: an MD5-only source
	 * contributes MD5s, a SHA-256 source contributes its SHA-256s alone.
	 *
	 * @param string|string[]|array{md5?: string[], sha256?: string[]}|null ...$entries
	 * @return array{md5: string[], sha256: string[]}
	 */
	public static function union( ...$entries ): array {
		$md5    = array();
		$sha256 = array();
		foreach ( $entries as $entry ) {
			if ( null === $entry ) {
				continue;
			}
			if ( self::is_digest_entry( $entry ) ) {
				$md5    = array_merge( $md5, (array) ( $entry['md5'] ?? array() ) );
				$sha256 = array_merge( $sha256, (array) ( $entry['sha256'] ?? array() ) );
			} else {
				$md5 = array_merge( $md5, self::digest_list( $entry ) );
			}
		}

		return array(
			'md5'    => array_values( array_unique( $md5 ) ),
			'sha256' => array_values( array_unique( $sha256 ) ),
		);
	}

	/**
	 * The MD5s of an MD5-only entry, or null when the entry carries a SHA-256 (or is
	 * empty): a caller that can compare MD5s alone must not accept a SHA-256 source.
	 *
	 * @param string|string[]|array{md5?: string[], sha256?: string[]}|null $entry
	 * @return string[]|null
	 */
	public static function md5_only( $entry ): ?array {
		if ( null === $entry || self::has_sha256( $entry ) ) {
			return null;
		}
		$list = self::is_digest_entry( $entry ) ? (array) ( $entry['md5'] ?? array() ) : self::digest_list( $entry );
		return empty( $list ) ? null : array_values( $list );
	}

	/**
	 * Whether a stored value is an entry in one of the two shapes from_feed() and
	 * union() build: a non-empty string, a non-empty list of strings, or
	 * `{md5: string[], sha256: string[]}`. For a value read back from a cache, which
	 * from_feed() cannot check: it reads a list of MD5s as no digest.
	 *
	 * @param mixed $value
	 * @phpstan-assert-if-true string|string[]|array{md5: string[], sha256: string[]} $value
	 */
	public static function is_entry( $value ): bool {
		if ( is_string( $value ) ) {
			return '' !== $value;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( array_key_exists( 'md5', $value ) || array_key_exists( 'sha256', $value ) ) {
			return isset( $value['md5'], $value['sha256'] ) && self::is_string_list( $value['md5'] ) && self::is_string_list( $value['sha256'] );
		}

		return array() !== $value && self::is_string_list( $value );
	}

	/**
	 * Whether `$value` is an array holding strings only.
	 *
	 * @param mixed $value
	 */
	private static function is_string_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the entry is the `{md5, sha256}` shape rather than a bare MD5 value.
	 *
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $entry
	 */
	private static function is_digest_entry( $entry ): bool {
		return is_array( $entry ) && ( array_key_exists( 'sha256', $entry ) || array_key_exists( 'md5', $entry ) );
	}

	/**
	 * Lowercased, non-empty string digests from a string or a list.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function digest_list( $value ): array {
		$list = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $digest ) {
			if ( is_string( $digest ) && '' !== $digest ) {
				$list[] = strtolower( $digest );
			}
		}
		return $list;
	}
}
