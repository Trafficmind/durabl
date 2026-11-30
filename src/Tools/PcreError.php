<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Names for `preg_last_error()` codes, for diagnostics.
 *
 * Shared by the two WAF engines that have to record *why* a pattern could not be
 * evaluated (TM-2569) — the expression compiler behind Custom Rules and Rate
 * Limits, and the OWASP anomaly engine. The distinction matters operationally:
 * BAD_UTF8 is attacker-supplied bytes, while a BACKTRACK/RECURSION/JIT limit is
 * how a pathological pattern or an under-provisioned host announces itself.
 *
 * A name is never a control-flow input. Unmapped codes are returned as their
 * integer so a PCRE error added by a future PHP release can never read as
 * "no error".
 */
class PcreError {

	public static function name( int $code ): string {
		switch ( $code ) {
			case PREG_NO_ERROR:
				return 'NO_ERROR';
			case PREG_INTERNAL_ERROR:
				return 'INTERNAL_ERROR';
			case PREG_BACKTRACK_LIMIT_ERROR:
				return 'BACKTRACK_LIMIT';
			case PREG_RECURSION_LIMIT_ERROR:
				return 'RECURSION_LIMIT';
			case PREG_BAD_UTF8_ERROR:
				return 'BAD_UTF8';
			case PREG_BAD_UTF8_OFFSET_ERROR:
				return 'BAD_UTF8_OFFSET';
			case PREG_JIT_STACKLIMIT_ERROR:
				return 'JIT_STACKLIMIT';
			default:
				return (string) $code;
		}
	}
}
