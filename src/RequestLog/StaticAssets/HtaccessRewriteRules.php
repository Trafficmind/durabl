<?php

namespace Durabl\Plugin\RequestLog\StaticAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Detects rewrite and redirect directives and recognizes a few complete, audited forms.
 *
 * A mod_alias redirect can send the real URL to a login page or answer it 403 or
 * 410, which the proxy URL never triggers, so it vetoes delivery like a rewrite.
 */
final class HtaccessRewriteRules {

	/**
	 * A deny-only rule in the exact shape {@see \Durabl\Plugin\Service\ScanBlockAccessService::rules()}
	 * writes: an anchored, literally quoted path and the `[F]` flag. It can refuse a
	 * request but never route or grant one, so the proxy applies it as a deny.
	 */
	private const DENY_RULE = '%^RewriteRule[ \t]+((?:\(\^\|/\)|\^)(?:[A-Za-z0-9_~#]|\\\\[.#/-])+(?:\(/\|\$\)|\$))[ \t]+-[ \t]+\[F\]$%';

	/** LiteSpeed Cache's default protection for its debug logs and configuration files. */
	private const LITESPEED_DENIALS = array(
		'RewriteRule litespeed/debug/.*\.log$ - [F,L]' => '~litespeed/debug/.*\.log$~',
		'RewriteRule (^|/)\.litespeed_conf\. - [F,L]'  => '~(^|/)\.litespeed_conf\.~',
	);

	/**
	 * Whether the deny-only rules of verified directives refuse a path relative to
	 * their directory. A null path stands for every file below it.
	 *
	 * @param string      $directives Output of {@see self::verified_directives()}.
	 * @param string|null $path       Slash-separated path relative to the config's directory.
	 */
	public static function forbids( string $directives, ?string $path ): bool {
		foreach ( explode( "\n", $directives ) as $line ) {
			$pattern = self::LITESPEED_DENIALS[ $line ] ?? null;
			if ( null === $pattern && 1 === preg_match( self::DENY_RULE, $line, $match ) ) {
				// The grammar above excludes the `%` delimiter.
				$pattern = '%' . $match[1] . '%';
			}
			if ( null === $pattern ) {
				continue;
			}
			if ( null === $path || 0 !== preg_match( $pattern, $path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Locate top-level deny groups: `<IfModule mod_rewrite.c>`, `RewriteEngine On`,
	 * one {@see self::DENY_RULE} line and `</IfModule>`.
	 *
	 * @param list<string> $lines  Normalized logical lines.
	 * @param list<int>    $depths Section depth before each line.
	 * @return array<int, true> Indexes belonging to the groups.
	 */
	private static function deny_indexes( array $lines, array $depths ): array {
		$indexes = array();
		$count   = count( $lines );
		for ( $index = 0; $index + 3 < $count; $index++ ) {
			if ( 0 === $depths[ $index ] && '<IfModule mod_rewrite.c>' === $lines[ $index ] && 'RewriteEngine On' === $lines[ $index + 1 ]
				&& 1 === preg_match( self::DENY_RULE, $lines[ $index + 2 ] ) && '</IfModule>' === $lines[ $index + 3 ] ) {
				$indexes += array_fill( $index, 4, true );
				$index   += 3;
			}
		}

		return $indexes;
	}

	/**
	 * Locate complete, top-level compatibility blocks. Never trust plugin comments
	 * or skip a condition independently of the rule it belongs to.
	 *
	 * @param list<string> $lines Normalized logical lines.
	 * @param list<int>    $depths Section depth before each line.
	 * @param bool         $direct_https Whether the server confirms direct HTTPS.
	 * @return array<int, true> Recognized line indexes.
	 */
	private static function compatibility_indexes( array $lines, array $depths, bool $direct_https ): array {
		$indexes = array();
		$start   = null;
		foreach ( $lines as $index => $line ) {
			if ( 0 === $depths[ $index ] ) {
				$start = in_array( $line, array( '<IfModule mod_rewrite.c>', '<IfModule LiteSpeed>' ), true ) ? $index : null;
				continue;
			}
			if ( null === $start || 1 !== $depths[ $index ] || '</IfModule>' !== $line ) {
				continue;
			}

			$body = array_slice( $lines, $start + 1, $index - $start - 1 );
			if ( '<IfModule LiteSpeed>' === $lines[ $start ] ? self::is_litespeed_cache_block( $body ) : self::is_compatible_rewrite_block( $body, $direct_https ) ) {
				$indexes += array_fill( $start, $index - $start + 1, true );
			}
			$start = null;
		}
		return $indexes;
	}

	/**
	 * Accept LiteSpeed rules that only set known cache hints or control request aborts.
	 * Every condition in the block must end in one of those non-routing rules.
	 *
	 * @param list<string> $lines Lines inside an IfModule LiteSpeed block.
	 */
	private static function is_litespeed_cache_block( array $lines ): bool {
		$conditions_pending = false;
		foreach ( $lines as $line ) {
			if ( 1 === preg_match( '~^RewriteCond %{(?:REQUEST_URI|QUERY_STRING|HTTP:Authorization|HTTP_COOKIE|HTTP_USER_AGENT|HTTP_ACCEPT)} (?:[^ "\'\\\\\x00-\x1f]|\\\\[^\x00-\x1f])+(?: \[(?:NC|OR|NC,OR)\])?$~i', $line ) ) {
				$conditions_pending = true;
				continue;
			}
			// OpenLiteSpeed prefixes the final wp-postpass cookie with an extra comma.
			if ( 1 === preg_match( '~^RewriteRule \.\* - \[E=(?:noabort:1|Cache-Control:(?:no-autoflush|no-cache|vary=%{ENV:LSCACHE_VARY_VALUE}\+(?:ismobile|webp)))\]$~i', $line )
				|| 1 === preg_match( '~^RewriteRule \.\? - \[E="Cache-Vary:(?:[a-z0-9_-]+(?:,[a-z0-9_-]+)*(?:,,wp-postpass_[a-z0-9_-]+)?|,wp-postpass_[a-z0-9_-]+)"\]$~i', $line ) ) {
				$conditions_pending = false;
				continue;
			}
			if ( $conditions_pending || 1 !== preg_match( '~^(?:CacheLookup on|CacheKeyModify -qs:[a-z0-9_*-]+)$~i', $line ) ) {
				return false;
			}
		}
		return ! $conditions_pending;
	}

	/**
	 * Recognize LiteSpeed's deny-only wrapper and the direct HTTPS redirect with
	 * the same host and path. The redirect is exempt only when TLS is already active.
	 *
	 * @param list<string> $lines Lines inside an IfModule mod_rewrite.c block.
	 * @param bool         $direct_https Whether the server confirms direct HTTPS.
	 */
	private static function is_compatible_rewrite_block( array $lines, bool $direct_https ): bool {
		if ( 0 !== strcasecmp( $lines[0] ?? '', 'RewriteEngine On' ) ) {
			return false;
		}
		$rules = array_slice( $lines, 1 );
		if ( array_keys( self::LITESPEED_DENIALS ) === $rules ) {
			return true;
		}
		if ( ! $direct_https || ! in_array( $rules[0] ?? '', array( 'RewriteCond %{HTTPS} !=on [NC]', 'RewriteCond %{HTTPS} !=on', 'RewriteCond %{HTTPS} off' ), true ) ) {
			return false;
		}
		$last = array_pop( $rules );
		if ( 'RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]' !== $last ) {
			return false;
		}
		return array() === array_diff(
			array_slice( $rules, 1 ),
			array( 'RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/', 'RewriteCond %{REQUEST_URI} !wp-content\/cache\/(all|wpfc-mobile-cache)' )
		);
	}

	/**
	 * Locate a complete stock stanza at top level.
	 *
	 * @param list<string>     $lines       Normalized logical lines.
	 * @param list<int>        $depths      Section depth before each line.
	 * @param string           $base        Expected `RewriteBase`.
	 * @param string|null      $core_prefix Network path to the core directory, or null for single-site only.
	 * @param array<int, true> $skip        Indexes of deny groups that may precede the stanza.
	 * @return int[] Indexes belonging to the stanza, or an empty array.
	 */
	private static function stock_indexes( array $lines, array $depths, string $base, ?string $core_prefix, array $skip ): array {
		$prefix       = array( 'RewriteEngine On', 'RewriteBase ' . $base, 'RewriteRule ^index\\.php$ - [L]' );
		$single       = array_merge( $prefix, array( 'RewriteCond %{REQUEST_FILENAME} !-f', 'RewriteCond %{REQUEST_FILENAME} !-d', 'RewriteRule . ' . $base . 'index.php [L]' ) );
		$network_tail = array( 'RewriteCond %{REQUEST_FILENAME} -f [OR]', 'RewriteCond %{REQUEST_FILENAME} -d', 'RewriteRule ^ - [L]' );
		$subfolder    = array_merge( $prefix, array( 'RewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]' ), $network_tail, array( 'RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) ' . $core_prefix . '$2 [L]', 'RewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)$ ' . $core_prefix . '$2 [L]', 'RewriteRule . index.php [L]' ) );
		$subdomain    = array_merge( $prefix, array( 'RewriteRule ^wp-admin$ wp-admin/ [R=301,L]' ), $network_tail, array( 'RewriteRule ^(wp-(content|admin|includes).*) ' . $core_prefix . '$1 [L]', 'RewriteRule ^(.*\\.php)$ ' . $core_prefix . '$1 [L]', 'RewriteRule . index.php [L]' ) );
		$first        = null;
		foreach ( $lines as $index => $line ) {
			if ( ! isset( $skip[ $index ] ) && 1 === preg_match( '/^rewrite/i', $line ) ) {
				$first = $index;
				break;
			}
		}
		if ( null === $first ) {
			return array();
		}
		foreach ( null === $core_prefix ? array( $single ) : array( $single, $subfolder, $subdomain ) as $template ) {
			foreach ( array( false, true ) as $authorization ) {
				$stock = $template;
				if ( $authorization ) {
					array_splice( $stock, 1, 0, array( 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]' ) );
				}
				foreach ( array( false, true ) as $wrapped ) {
					$candidate = $wrapped ? array_merge( array( '<IfModule mod_rewrite.c>' ), $stock, array( '</IfModule>' ) ) : $stock;
					$start     = $first - ( $wrapped ? 1 : 0 );
					if ( $start >= 0 && 0 === $depths[ $start ] && array_slice( $lines, $start, count( $candidate ) ) === $candidate ) {
						return range( $start, $start + count( $candidate ) - 1 );
					}
				}
			}
		}
		return array();
	}

	/**
	 * Return logical directive lines for the access checks, or null for unverified rewrites or syntax.
	 *
	 * The caller supplies a bounded file snapshot. Preserve argument spacing for the
	 * filename checks, which may match literal spaces inside a quoted pattern.
	 *
	 * @param string      $contents     Contents of the local configuration file.
	 * @param string|null $stock_base   Rewrite base of the verified public home, or null outside it.
	 * @param string|null $core_prefix  Relative path to the WordPress core, or null for single-site rules only.
	 * @param bool        $direct_https Whether the original server inputs confirm a direct TLS connection.
	 */
	public static function verified_directives( string $contents, ?string $stock_base = null, ?string $core_prefix = '', bool $direct_https = false ): ?string {
		// Match Apache line endings but reject control whitespace that the access
		// checks would not recognize as an argument separator.
		if ( 0 !== preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\r(?!\n)/', $contents ) ) {
			return null;
		}

		$logical    = '';
		$continued  = false;
		$directives = array();
		$lines      = array();
		$depths     = array();
		$sections   = array();
		foreach ( explode( "\n", str_replace( "\r\n", "\n", $contents ) ) as $line ) {
			if ( $continued && '' === $line ) {
				return null;
			}
			$continued = false;
			$logical  .= $line;
			if ( '' !== $logical && '\\' === substr( $logical, -1 ) ) {
				$logical   = substr( $logical, 0, -1 );
				$continued = true;
				continue;
			}
			$line    = trim( $logical );
			$logical = '';
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$normalized = preg_replace( '/[ \t]+/', ' ', $line );
			if ( null === $normalized ) {
				return null;
			}
			$directives[] = $line;
			$depths[]     = count( $sections );
			$lines[]      = $normalized;
			if ( '<' === $line[0] ) {
				if ( 1 !== preg_match( '~^</?[a-z][a-z0-9]*(?:\s+(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|[^"\'<>])*)?\s*>$~i', $line ) ) {
					return null;
				}
				if ( 1 === preg_match( '/^<\/([a-z][a-z0-9]*)\s*>$/i', $line, $match ) ) {
					if ( strtolower( (string) array_pop( $sections ) ) !== strtolower( $match[1] ) ) {
						return null;
					}
				} elseif ( 1 === preg_match( '/^<([a-z][a-z0-9]*)\b/i', $line, $match ) ) {
					$sections[] = $match[1];
				} else {
					return null;
				}
			} elseif ( 1 !== preg_match( '/^[a-z][a-z0-9_]*(?:\s|$)/i', $line ) ) {
				return null;
			}
		}
		if ( $continued || '' !== $logical || ! empty( $sections ) ) {
			return null;
		}

		$denials       = self::deny_indexes( $lines, $depths );
		$compatibility = null === $stock_base ? array() : self::compatibility_indexes( $lines, $depths, $direct_https );
		$recognized    = $denials + $compatibility;
		$stock         = null === $stock_base ? array() : self::stock_indexes( $lines, $depths, $stock_base, $core_prefix, $recognized );
		foreach ( $lines as $index => $line ) {
			if ( isset( $recognized[ $index ] ) || in_array( $index, $stock, true ) ) {
				if ( isset( self::LITESPEED_DENIALS[ $line ] ) ) {
					$directives[ $index ] = $line;
				}
				continue;
			}
			if ( 0 !== preg_match( '/^(?:rewriterule|rewritecond|rewriteoptions|include|includeoptional|redirect|redirectmatch|redirectpermanent|redirecttemp)(?:\s|$)/i', $line )
				|| ( ( ! empty( $stock ) || ! empty( $compatibility ) ) && 0 !== preg_match( '/^rewrite/i', $line ) ) ) {
				return null;
			}
		}
		return implode( "\n", $directives );
	}
}
