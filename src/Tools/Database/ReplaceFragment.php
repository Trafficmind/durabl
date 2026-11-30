<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Compat\Mb;

defined( 'ABSPATH' ) || exit;

/**
 * The part of a cell the preview shows (Tools → Database, TM-3009): the first match with
 * {@see self::CONTEXT} characters on each side, before and after the replacement, as
 * `[text, marked]` pieces — what goes struck through on the left, what comes in on the
 * right, and for a serialized value the string length that changed with it. A cell can
 * be megabytes; the preview, the match list and the CSV only ever carry this much of it.
 */
final class ReplaceFragment {

	/** Characters of context on each side of the match. */
	public const CONTEXT = 60;

	/** Longest match or replacement shown in full. */
	private const MARK_MAX = 200;

	private const ELLIPSIS = "\u{2026}";

	/**
	 * Both sides of a replaced cell.
	 *
	 * @param array{old_offset:int,old_length:int,new_offset:int,new_length:int,header:array{0:int,1:int}|null} $first
	 * @return array{before:array<int,array{0:string,1:bool}>,after:array<int,array{0:string,1:bool}>}
	 */
	public static function of( string $before_value, string $after_value, array $first ): array {
		$before = self::side( $before_value, (int) $first['old_offset'], (int) $first['old_length'], null );
		$after  = self::side( $after_value, (int) $first['new_offset'], (int) $first['new_length'], $first['header'] );

		return array(
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * The pieces of one side: the context, the mark, and an earlier mark (a serialized
	 * length) when it falls inside the context.
	 *
	 * @param array{0:int,1:int}|null $header
	 * @return array<int,array{0:string,1:bool}>
	 */
	private static function side( string $text, int $offset, int $length, ?array $header ): array {
		$left_start = self::start_of_tail( $text, $offset, self::CONTEXT );
		$pieces     = array();
		$lead       = $left_start > 0 ? self::ELLIPSIS : '';

		if ( null !== $header && $header[0] >= $left_start && $header[1] <= $offset ) {
			$pieces[] = array( $lead . self::text( (string) substr( $text, $left_start, $header[0] - $left_start ) ), false );
			$pieces[] = array( self::text( (string) substr( $text, $header[0], $header[1] - $header[0] ) ), true );
			$pieces[] = array( self::text( (string) substr( $text, $header[1], $offset - $header[1] ) ), false );
		} else {
			$pieces[] = array( $lead . self::text( (string) substr( $text, $left_start, $offset - $left_start ) ), false );
		}

		$pieces[] = array( self::capped( (string) substr( $text, $offset, $length ) ), true );

		$rest     = $offset + $length;
		$right    = self::head( (string) substr( $text, $rest, 4 * self::CONTEXT ), self::CONTEXT );
		$trail    = $rest + strlen( $right ) < strlen( $text ) ? self::ELLIPSIS : '';
		$pieces[] = array( self::text( $right ) . $trail, false );

		return array_values(
			array_filter(
				$pieces,
				static function ( array $piece ): bool {
					return '' !== $piece[0] || $piece[1];
				}
			)
		);
	}

	/**
	 * Where the last `$chars` characters before `$offset` start, on a character boundary.
	 */
	private static function start_of_tail( string $text, int $offset, int $chars ): int {
		$start = $offset;
		$count = 0;
		while ( $start > 0 && $count < $chars ) {
			--$start;
			// A UTF-8 continuation byte belongs to the character before it.
			if ( 0x80 !== ( ord( $text[ $start ] ) & 0xC0 ) ) {
				++$count;
			}
		}

		return $start;
	}

	/** The first `$chars` characters of `$text`, cut on a character boundary. */
	private static function head( string $text, int $chars ): string {
		$end   = 0;
		$count = 0;
		$size  = strlen( $text );
		while ( $end < $size && $count < $chars ) {
			++$end;
			while ( $end < $size && 0x80 === ( ord( $text[ $end ] ) & 0xC0 ) ) {
				++$end;
			}
			++$count;
		}

		return (string) substr( $text, 0, $end );
	}

	/** A match or a replacement, cut short past {@see self::MARK_MAX} characters. */
	private static function capped( string $text ): string {
		$head = self::head( $text, self::MARK_MAX );

		return self::text( $head ) . ( strlen( $head ) < strlen( $text ) ? self::ELLIPSIS : '' );
	}

	/** Text as JSON can carry it: invalid UTF-8 replaced, never dropped silently. */
	private static function text( string $text ): string {
		return Mb::scrub( $text, 'UTF-8' );
	}
}
