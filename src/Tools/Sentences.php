<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Joins texts into one text of separate sentences.
 *
 * A translatable single sentence carries no closing period, so a text built from
 * several of them needs one at every junction.
 */
final class Sentences {

	/**
	 * A text that already ends a sentence: `.`, `!`, `?`, `…` or `:`, also inside a
	 * closing bracket or quotation mark. Matched as bytes, so it needs neither
	 * mbstring nor valid UTF-8.
	 */
	private const ENDS_SENTENCE = '/(?:[.!?:]|…)(?:[)\]"\']|”|’)*\z/';

	/**
	 * The text as a closed sentence: a closing period added unless it already ends
	 * a sentence. An empty text stays empty.
	 */
	public static function close( string $text ): string {
		$text = trim( $text );
		if ( '' === $text || 1 === preg_match( self::ENDS_SENTENCE, $text ) ) {
			return $text;
		}

		return $text . '.';
	}

	/**
	 * The parts as one text, separated by a space. Every part but the last gets a
	 * closing period unless it already ends a sentence; the last part is left as it
	 * ends. Empty parts are skipped.
	 */
	public static function join( string ...$parts ): string {
		$sentences = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' !== $part ) {
				$sentences[] = $part;
			}
		}

		$last = count( $sentences ) - 1;
		foreach ( $sentences as $index => $sentence ) {
			if ( $index < $last && 1 !== preg_match( self::ENDS_SENTENCE, $sentence ) ) {
				$sentences[ $index ] = $sentence . '.';
			}
		}

		return implode( ' ', $sentences );
	}
}
