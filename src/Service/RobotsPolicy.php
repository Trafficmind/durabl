<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/** Bounded RFC 9309 access-rule evaluation for reports only; never enforces policy. */
class RobotsPolicy {

	private const MAX_RULES = 256;
	private const MAX_WORK  = 50000;

	/**
	 * Groups plus the User-agent lines of one group. Above the rule cap: a site blocking
	 * a whole crawler category names hundreds of agents in one group (Durabl's own
	 * Managed robots.txt does), and agents cost the evaluation one comparison each.
	 */
	private const MAX_AGENTS = 4096;

	/** @var array<int, array{agents: string[], rules: array<int, array{type: string, pattern: string, source: string}>, open: bool, uncertain: bool}>|null */
	private $groups;

	/** @var bool */
	private $content_signal = false;

	public function __construct( string $body, string $content_type ) {
		$this->groups = $this->parse( $body, $content_type );
	}

	/**
	 * Unknown is distinct from an evaluated request that matched no disallow rule.
	 *
	 * @return array{decision: string, directive: string}
	 */
	public function evaluate( string $product, string $path, bool $uncertain = false ): array {
		$unknown = array(
			'decision'  => 'unknown',
			'directive' => '',
		);
		if ( $uncertain || null === $this->groups || '' === $product || ! Utf8::valid( $path ) || strlen( $path ) > 500 || ! Str::starts_with( $path, '/' ) ) {
			return $unknown;
		}
		$path = self::octets( $path );
		if ( null === $path ) {
			return $unknown;
		}
		// RFC 9309: a group names a crawler by its product token, matched whole and
		// case-insensitively; `*` applies only where no group names the crawler.
		$product     = strtolower( $product );
		$selected    = array();
		$specificity = -1;
		$doubtful    = false;
		foreach ( $this->groups as $group ) {
			$score = -1;
			foreach ( $group['agents'] as $agent ) {
				$score = max( $score, '*' === $agent ? 0 : ( $product === $agent ? 1 : -1 ) );
			}
			if ( $score > $specificity ) {
				$selected    = array();
				$doubtful    = false;
				$specificity = $score;
			}
			if ( $score >= 0 && $score === $specificity ) {
				$selected = array_merge( $selected, $group['rules'] );
				$doubtful = $doubtful || $group['uncertain'];
			}
		}
		// A rule this parser could not read sits in the group that decides: whether it
		// would have matched is unknown, so the verdict is too.
		if ( $doubtful ) {
			return $unknown;
		}
		$work   = 0;
		$best   = -1;
		$result = array(
			'decision'  => 'allowed',
			'directive' => '',
		);
		foreach ( $selected as $rule ) {
			$match = self::matches( $rule['pattern'], $path, $work );
			if ( null === $match ) {
				return $unknown;
			}
			$specific = Str::ends_with( $rule['pattern'], '$' ) ? (string) substr( $rule['pattern'], 0, -1 ) : $rule['pattern'];
			$length   = strlen( (string) preg_replace( '/%[A-F0-9]{2}/', 'x', str_replace( '*', '', $specific ) ) );
			if ( $match && ( $length > $best || ( $length === $best && 'allow' === $rule['type'] ) ) ) {
				$best   = $length;
				$result = array(
					'decision'  => 'allow' === $rule['type'] ? 'allowed' : 'disallowed',
					'directive' => ucfirst( $rule['type'] ) . ': ' . $rule['source'],
				);
			}
		}
		return $result;
	}

	/** Whether a `User-agent: *` group declares Content-Signal; null when the body is not a policy. */
	public function content_signal(): ?bool {
		return null === $this->groups ? null : $this->content_signal;
	}

	/**
	 * The groups of a robots.txt body, or null when it is not an access policy.
	 *
	 * @return array<int, array{agents: string[], rules: array<int, array{type: string, pattern: string, source: string}>, open: bool, uncertain: bool}>|null
	 */
	private function parse( string $body, string $content_type ): ?array {
		if ( 'text/plain' !== $content_type || strlen( $body ) > 512 * 1024 || ! Utf8::valid( $body ) || false !== strpos( $body, "\0" ) ) {
			return null;
		}
		$body = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $body );
		// HTML/challenge responses are not access policies even under a text/plain header.
		if ( 1 === preg_match( '/<\s*(?:!doctype|html|head|body|script|form)\b/i', $body ) ) {
			return null;
		}
		// A line this parser cannot read costs only what it governs: an unreadable line
		// outside a group is ignored, and one inside a group leaves that group's verdict
		// unknown ({@see self::evaluate()}) while every other group still answers.
		$groups     = array();
		$group      = self::group();
		$count      = 0;
		$in_rules   = false;
		$saw_record = false;
		$saw_agent  = false;
		$lines      = preg_split( '/\r\n|\n|\r/', $body );
		if ( false === $lines ) {
			return null;
		}
		foreach ( $lines as $line ) {
			$long = strlen( $line ) > 2048;
			$line = trim( explode( '#', $line, 2 )[0] );
			if ( '' === $line ) {
				continue;
			}
			$saw_record = true;
			if ( $long || false === strpos( $line, ':' ) ) {
				$group['uncertain'] = $group['uncertain'] || $group['open'];
				continue;
			}
			list( $field, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$field                 = strtolower( $field );
			if ( 'user-agent' === $field ) {
				$saw_agent = true;
				if ( $in_rules ) {
					$groups[] = $group;
					$group    = self::group();
					$in_rules = false;
				}
				$group['open'] = true;
				// The product token is the leading run of letters, `_` and `-` (as in
				// Google's parser): "iaskspider/2.0" names iaskspider, and a value with
				// no such run ("2Bot") names no crawler this plugin reports on.
				if ( '*' === $value ) {
					$group['agents'][] = '*';
				} elseif ( 1 === preg_match( '/^[a-z_-]+/i', $value, $token ) ) {
					$group['agents'][] = strtolower( $token[0] );
				}
			} elseif ( in_array( $field, array( 'allow', 'disallow' ), true ) ) {
				if ( ! $group['open'] ) {
					// A rule before any User-agent line belongs to no group.
					continue;
				}
				$in_rules = true;
				if ( '' === $value ) {
					continue;
				}
				if ( ++$count > self::MAX_RULES ) {
					return null;
				}
				// `*` matches the leading slash, so "*.pdf" is the same rule as "/*.pdf".
				$pattern = ( Str::starts_with( $value, '/' ) || Str::starts_with( $value, '*' ) ) && strlen( $value ) <= 500
					? self::octets( $value )
					: null;
				if ( null === $pattern ) {
					$group['uncertain'] = true;
					continue;
				}
				$group['rules'][] = array(
					'type'    => $field,
					'pattern' => $pattern,
					'source'  => $value,
				);
			} elseif ( 'content-signal' === $field && '' !== $value && in_array( '*', $group['agents'], true ) ) {
				$this->content_signal = true;
			}
			if ( count( $groups ) + count( $group['agents'] ) > self::MAX_AGENTS ) {
				return null;
			}
		}
		if ( $saw_record && ! $saw_agent ) {
			return null;
		}
		$groups[] = $group;
		return $groups;
	}

	/**
	 * An empty group: `open` once a User-agent line started it, `uncertain` once it
	 * holds a line that could not be read.
	 *
	 * @return array{agents: string[], rules: array<int, array{type: string, pattern: string, source: string}>, open: bool, uncertain: bool}
	 */
	private static function group(): array {
		return array(
			'agents'    => array(),
			'rules'     => array(),
			'open'      => false,
			'uncertain' => false,
		);
	}

	/** Percent-normalize unreserved octets; reserved escapes remain distinct. */
	private static function octets( string $value ): ?string {
		$out = '';
		for ( $i = 0, $n = strlen( $value ); $i < $n; ++$i ) {
			$byte = ord( $value[ $i ] );
			if ( '%' === $value[ $i ] ) {
				if ( $i + 2 >= $n || ! ctype_xdigit( substr( $value, $i + 1, 2 ) ) ) {
					return null;
				}
				$byte = (int) hexdec( substr( $value, $i + 1, 2 ) );
				$char = chr( $byte );
				$out .= 1 === preg_match( '/[a-z0-9._~-]/i', $char ) ? $char : sprintf( '%%%02X', $byte );
				$i   += 2;
			} elseif ( $byte >= 128 ) {
				$out .= sprintf( '%%%02X', $byte );
			} elseif ( $byte < 32 || 127 === $byte ) {
				return null;
			} else {
				$out .= $value[ $i ];
			}
		}
		return $out;
	}

	/** Greedy wildcard matcher with a shared, explicit work ceiling; no policy regex. */
	private static function matches( string $pattern, string $path, int &$work ): ?bool {
		$anchored       = Str::ends_with( $pattern, '$' );
		$pattern        = $anchored ? (string) substr( $pattern, 0, -1 ) : $pattern . '*';
		$i              = 0;
		$j              = 0;
		$star           = -1;
		$retry          = 0;
		$path_length    = strlen( $path );
		$pattern_length = strlen( $pattern );
		while ( $j < $path_length ) {
			if ( ++$work > self::MAX_WORK ) {
				return null;
			}
			if ( $i < $pattern_length && '*' === $pattern[ $i ] ) {
				$star  = $i++;
				$retry = $j;
			} elseif ( $i < $pattern_length && $pattern[ $i ] === $path[ $j ] ) {
				++$i;
				++$j;
			} elseif ( $star >= 0 ) {
				$i = $star + 1;
				$j = ++$retry;
			} else {
				return false;
			}
		}
		while ( $i < $pattern_length && '*' === $pattern[ $i ] ) {
			++$i;
		}
		return $pattern_length === $i;
	}
}
