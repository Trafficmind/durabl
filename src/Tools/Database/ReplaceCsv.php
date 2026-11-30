<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The lines of a preview's CSV download (Tools → Database, TM-3009): UTF-8 with a byte
 * order mark so a spreadsheet opens it as UTF-8, comma-separated, quoted per RFC 4180,
 * CRLF line ends. The columns are what the preview table shows, for every match, and
 * `before`/`after` are the same fragments, never whole cells — a `post_content` cell can
 * be megabytes, and a spreadsheet cuts a field at 32,767 characters.
 *
 * A field that starts with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed
 * with `'`: a spreadsheet would run it as a formula, and the data is anybody's text.
 */
final class ReplaceCsv {

	public const HEADER = array( 'table', 'column', 'row_id', 'matches', 'before', 'after' );

	/** What the file opens with. */
	public const BOM = "\xEF\xBB\xBF";

	/**
	 * One line of the file, line end included.
	 *
	 * @param array<int,string|int> $fields
	 */
	public static function line( array $fields ): string {
		return implode( ',', array_map( array( self::class, 'field' ), $fields ) ) . "\r\n";
	}

	/**
	 * A stored match as its line's fields.
	 *
	 * @param array<string,mixed> $found
	 * @return array<int,string|int>
	 */
	public static function fields( array $found ): array {
		return array(
			(string) ( $found['table'] ?? '' ),
			(string) ( $found['column'] ?? '' ),
			(string) ( $found['row'] ?? '' ),
			(int) ( $found['matches'] ?? 0 ),
			self::joined( (array) ( $found['before'] ?? array() ) ),
			self::joined( (array) ( $found['after'] ?? array() ) ),
		);
	}

	/**
	 * One field: guarded against formulas, quoted when it holds a quote, a comma or a line
	 * break.
	 *
	 * @param string|int $value
	 */
	public static function field( $value ): string {
		$text = (string) $value;
		if ( '' !== $text && false !== strpos( "=+-@\t\r", $text[0] ) && ! is_int( $value ) ) {
			$text = "'" . $text;
		}

		return 1 === preg_match( '/[",\r\n]/', $text ) ? '"' . str_replace( '"', '""', $text ) . '"' : $text;
	}

	/**
	 * A fragment's pieces as plain text.
	 *
	 * @param array<int,array{0:string,1:bool}> $pieces
	 */
	private static function joined( array $pieces ): string {
		$text = '';
		foreach ( $pieces as $piece ) {
			$text .= (string) ( $piece[0] ?? '' );
		}

		return $text;
	}
}
