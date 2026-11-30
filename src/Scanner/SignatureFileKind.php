<?php

namespace Durabl\Plugin\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * The file kinds a catalogue signature can be limited to (`file_kinds`), and the
 * one decision that follows: does a signature apply to this file.
 *
 * A kind is known only from the file name. A file whose kind is not known (an
 * image, an archive, an extension-less dump) is `null` and takes every signature,
 * as it did before kinds existed — that is what keeps "scan non-code files as if
 * executable" meaning PHP rules over an `.jpg`. Kinds therefore only ever remove
 * work from a file that is positively known not to be the signature's target.
 *
 * A name is not proof of content, so a kind **reaches** more than itself: a PHP file
 * carries inline HTML and JS, and an HTML, JS or SVG file can be run as PHP by a server
 * mapping (`AddType`, `AddHandler`) — and so can `.htaccess` itself (`AddType
 * application/x-httpd-php .htaccess` plus PHP in a `#` comment). A PHP rule therefore
 * judges every kind; the `.htaccess` rules alone stay out of the other files.
 */
final class SignatureFileKind {

	public const PHP      = 'php';
	public const JS       = 'js';
	public const HTML     = 'html';
	public const HTACCESS = 'htaccess';

	/** @var array<int,string> */
	public const ALL = array( self::PHP, self::JS, self::HTML, self::HTACCESS );

	/**
	 * Extension segments that make a name PHP. Any segment counts, not only the
	 * last: `shell.php.jpg` runs as PHP on a server that maps `.php` by suffix.
	 */
	private const PHP_SEGMENT = '/^(?:php\d*|phtml|phar|inc)$/';

	/** Last-extension kinds that are not PHP. */
	private const BY_EXTENSION = array(
		'js'    => self::JS,
		'mjs'   => self::JS,
		'svg'   => self::JS,
		'html'  => self::HTML,
		'htm'   => self::HTML,
		'xhtml' => self::HTML,
	);

	/**
	 * The signature kinds that judge a file of each kind: the kind itself plus what its
	 * content may also be (see the class comment).
	 */
	private const REACH = array(
		self::PHP      => array( self::PHP, self::JS, self::HTML ),
		self::JS       => array( self::JS, self::HTML, self::PHP ),
		self::HTML     => array( self::HTML, self::JS, self::PHP ),
		self::HTACCESS => array( self::HTACCESS, self::PHP ),
	);

	/**
	 * The kind of $path, or null when its name does not say.
	 */
	public static function of( string $path ): ?string {
		$base = strtolower( basename( str_replace( '\\', '/', $path ) ) );
		if ( '.htaccess' === $base ) {
			return self::HTACCESS;
		}

		$segments = explode( '.', $base );
		array_shift( $segments ); // The name itself is not an extension.
		if ( empty( $segments ) ) {
			return null;
		}

		foreach ( $segments as $segment ) {
			if ( 1 === preg_match( self::PHP_SEGMENT, $segment ) ) {
				return self::PHP;
			}
		}

		return self::BY_EXTENSION[ end( $segments ) ] ?? null;
	}

	/**
	 * Whether $signature applies to a file of $kind: when one of its `file_kinds` is
	 * among the kinds that file's name reaches. No `file_kinds` (or an unknown file
	 * kind) applies to everything.
	 *
	 * @param array<string,mixed> $signature
	 */
	public static function applies( array $signature, ?string $kind ): bool {
		if ( null === $kind || empty( $signature['file_kinds'] ) || ! is_array( $signature['file_kinds'] ) ) {
			return true;
		}

		return array() !== array_intersect( self::REACH[ $kind ] ?? array( $kind ), $signature['file_kinds'] );
	}

	/**
	 * The part of $signatures that applies to the file at $path, in the same order.
	 *
	 * @template T of array<string,mixed>
	 * @param array<int,T> $signatures
	 * @return array<int,T>
	 */
	public static function filter( array $signatures, string $path ): array {
		$kind = self::of( $path );
		if ( null === $kind ) {
			return $signatures;
		}

		$applicable = array();
		foreach ( $signatures as $signature ) {
			if ( self::applies( $signature, $kind ) ) {
				$applicable[] = $signature;
			}
		}

		return $applicable;
	}
}
