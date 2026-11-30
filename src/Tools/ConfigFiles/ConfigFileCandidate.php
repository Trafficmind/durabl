<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Service\ScanBlockAccessService;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Pure validator of a configuration file an administrator uploads to restore.
 *
 * It performs no file or network I/O and executes nothing: `wp-config.php` is only
 * tokenised. Every refusal is a fixed `WP_Error`; no file content, running value, path
 * or parser text ever reaches a message or the error data.
 */
final class ConfigFileCandidate {

	private const CONSTANTS = array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' );

	/** `.htaccess` directives that choose a handler for whatever they match, PHP included. */
	private const HANDLER_ANY = array( 'sethandler', 'forcetype', 'removehandler', 'removetype' );

	/** `.htaccess` directives that choose a handler for the extension or type they name: counted when they name PHP. */
	private const HANDLER_NAMED = array( 'addhandler', 'addtype', 'action' );

	/** The PHP module's switches, counted for the `engine` setting only. */
	private const PHP_SETTINGS = array( 'php_flag', 'php_value', 'php_admin_flag', 'php_admin_value' );

	/** The authentication keys and salts: compared only when the candidate defines one as a plain literal. */
	private const KEYS = array(
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
	);

	/**
	 * Why a candidate must not be written, or null when it may be.
	 *
	 * @param string                $kind    A {@see ConfigFileKind} identifier.
	 * @param string                $bytes   The uploaded candidate.
	 * @param string                $current        The live file's bytes, '' when there is none.
	 * @param array<string, string> $running        The running values: DB_NAME, DB_USER, DB_PASSWORD, DB_HOST, table_prefix and the keys and salts.
	 * @param bool                  $current_exists Whether the live file exists: a missing `.htaccess` gets refusals that name no current file.
	 */
	public static function refusal( string $kind, string $bytes, string $current, array $running, bool $current_exists = true ): ?\WP_Error {
		if ( strlen( $bytes ) > ConfigFiles::MAX_BYTES ) {
			return ApiError::too_large( 'config_file_too_large', __( 'The selected file exceeds the 1 MiB limit', 'durabl' ) );
		}
		if ( $bytes === $current ) {
			return ApiError::precondition( 'config_file_unchanged', __( 'The selected file is identical to the current one', 'durabl' ) );
		}

		return ConfigFileKind::WP_CONFIG === $kind
			? self::wp_config_refusal( $bytes, $current, $running )
			: self::htaccess_refusal( $bytes, $current, $current_exists );
	}

	/**
	 * The running values of this request: the database constants, the table prefix and the keys and salts.
	 *
	 * @return array<string, string>
	 */
	public static function running(): array {
		global $wpdb;

		$values = array();
		foreach ( array_merge( self::CONSTANTS, self::KEYS ) as $name ) {
			$values[ $name ] = defined( $name ) ? (string) constant( $name ) : '';
		}
		$values['table_prefix'] = (string) $wpdb->base_prefix;

		return $values;
	}

	private static function htaccess_refusal( string $bytes, string $current, bool $current_exists ): ?\WP_Error {
		if ( false !== strpos( $bytes, "\0" ) ) {
			return ApiError::unprocessable( 'config_file_invalid', __( 'The selected file is not a valid .htaccess file', 'durabl' ) );
		}
		// Without a live file there is nothing to match or export: the copy itself has to change.
		if ( ! $current_exists && null !== self::block( $bytes ) ) {
			return ApiError::precondition(
				'config_file_protection_changed',
				Sentences::join(
					__( 'The selected file contains the blocked-file rules of Durabl, and the server has no .htaccess file', 'durabl' ),
					__( 'Remove those rules from the selected file, restore it, then block the files again from the scan results', 'durabl' )
				)
			);
		}
		if ( ! $current_exists && array() !== self::handler_lines( $bytes ) ) {
			return ApiError::precondition(
				'config_file_handler_changed',
				Sentences::join(
					__( 'The selected file contains rules that choose how this server runs PHP, and the server has no .htaccess file', 'durabl' ),
					__( 'Remove those lines from the selected file, restore it, then select the PHP version again in your hosting control panel', 'durabl' )
				)
			);
		}
		if ( self::block( $bytes ) !== self::block( $current ) ) {
			return ApiError::precondition(
				'config_file_protection_changed',
				Sentences::join(
					__( 'The blocked-file rules of Durabl in the selected file differ from the current file', 'durabl' ),
					__( 'Export a fresh copy of the file, or update the rules, and try again', 'durabl' )
				)
			);
		}
		// A handler this server lacks makes Apache serve PHP files, wp-config.php included, as plain
		// text, and the file is live for the whole site check before a rollback could remove it.
		if ( self::handler_lines( $bytes ) !== self::handler_lines( $current ) ) {
			return ApiError::precondition(
				'config_file_handler_changed',
				Sentences::join(
					__( 'The rules that choose how this server runs PHP differ between the selected file and the current file', 'durabl' ),
					__( 'Make those lines match the current file, or restore the file through your hosting provider', 'durabl' )
				)
			);
		}

		return null;
	}

	/**
	 * The lines of a `.htaccess` that can change how PHP files are handled, in order, each with its
	 * whitespace collapsed and its directive lowercased: `SetHandler`, `ForceType`, `RemoveHandler`
	 * and `RemoveType` always; `AddHandler`, `AddType` and `Action` when they name PHP; the PHP
	 * module's `engine` setting. Comments and blank lines are not compared, and neither is a leading
	 * UTF-8 byte-order mark, so a handler on the first line of a file saved with one is still counted.
	 *
	 * Best effort, one physical line at a time: a directive continued on the next line (a trailing
	 * backslash) and the section that encloses a line (`<FilesMatch>`, `<IfModule>`) are not compared.
	 *
	 * @return string[]
	 */
	private static function handler_lines( string $content ): array {
		if ( 0 === strncmp( $content, "\xEF\xBB\xBF", 3 ) ) {
			$content = (string) substr( $content, 3 );
		}
		$found = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $content ) ) as $line ) {
			$words = preg_split( '/\s+/', trim( $line ), -1, PREG_SPLIT_NO_EMPTY );
			if ( ! is_array( $words ) || array() === $words || '#' === $words[0][0] ) {
				continue;
			}
			$directive = strtolower( $words[0] );
			$rest      = implode( ' ', array_slice( $words, 1 ) );
			$counted   = in_array( $directive, self::HANDLER_ANY, true )
				|| ( in_array( $directive, self::HANDLER_NAMED, true ) && false !== stripos( $rest, 'php' ) )
				|| ( in_array( $directive, self::PHP_SETTINGS, true ) && 'engine' === strtolower( $words[1] ?? '' ) );
			if ( $counted ) {
				$found[] = $directive . ' ' . $rest;
			}
		}

		return $found;
	}

	/**
	 * The lines between the Durabl markers, or null when the block is absent.
	 */
	private static function block( string $content ): ?string {
		$lines = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $content ) );
		$begin = '# BEGIN ' . ScanBlockAccessService::MARKER;
		$end   = '# END ' . ScanBlockAccessService::MARKER;
		$start = null;
		foreach ( $lines as $index => $line ) {
			$line = trim( $line );
			if ( null === $start && $begin === $line ) {
				$start = $index + 1;
			} elseif ( null !== $start && $end === $line ) {
				return implode( "\n", array_slice( $lines, $start, $index - $start ) );
			}
		}

		return null;
	}

	/**
	 * Why a wp-config.php candidate must not be written, or null when it may be.
	 *
	 * @param string                $bytes   The uploaded candidate.
	 * @param string                $current The live file's bytes.
	 * @param array<string, string> $running The running values.
	 */
	private static function wp_config_refusal( string $bytes, string $current, array $running ): ?\WP_Error {
		$invalid = ApiError::unprocessable( 'config_file_invalid', __( 'The selected file is not a valid wp-config.php file', 'durabl' ) );
		if ( '' === $bytes ) {
			return $invalid;
		}

		try {
			$raw = token_get_all( $bytes, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return ApiError::unprocessable(
				'config_file_invalid',
				Sentences::join(
					__( 'The selected file is not a valid wp-config.php file', 'durabl' ),
					/* translators: %d: line number of the first PHP syntax error. */
					sprintf( __( 'PHP found a syntax error near line %d', 'durabl' ), $e->getLine() )
				)
			);
		}

		if ( T_OPEN_TAG !== ( $raw[0][0] ?? null ) ) {
			return $invalid;
		}

		// Drop whitespace and comments; keep the rest as [ id|char, text ].
		$tokens = array();
		foreach ( $raw as $token ) {
			if ( is_array( $token ) ) {
				if ( T_INLINE_HTML === $token[0] ) {
					return $invalid;
				}
				if ( in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$tokens[] = array( $token[0], $token[1] );
			} else {
				$tokens[] = array( $token, $token );
			}
		}

		$found    = self::scan( $tokens );
		$settings = $found['settings'];
		$defines  = $found['defines'];
		$prefix   = $found['prefix'];
		$keys     = $found['keys'];

		$missing = ! $settings || ! $found['has_prefix'];
		foreach ( self::CONSTANTS as $name ) {
			$missing = $missing || ! array_key_exists( $name, $defines );
		}
		if ( $missing ) {
			return ApiError::unprocessable(
				'config_file_incompatible',
				__( 'The selected file does not look like a complete wp-config.php file', 'durabl' )
			);
		}

		$expected                 = $defines;
		$expected['table_prefix'] = $prefix;
		foreach ( $expected as $name => $value ) {
			if ( null !== $value && ( $running[ $name ] ?? '' ) !== $value ) {
				return ApiError::unprocessable(
					'config_file_incompatible',
					__( 'The selected file belongs to another site or database', 'durabl' )
				);
			}
		}

		// A restore must not bring back keys and salts that were replaced, nor sign everyone out.
		// A key the file does not define falls back inside core, and a non-literal value is not compared.
		foreach ( $keys as $name => $value ) {
			if ( null !== $value && ( $running[ $name ] ?? '' ) !== $value ) {
				return ApiError::precondition(
					'config_file_keys_changed',
					Sentences::join(
						__( 'The security keys and salts in the selected file differ from the current ones', 'durabl' ),
						__( 'Restoring them would sign everyone out and could bring back keys that were replaced', 'durabl' )
					)
				);
			}
		}

		// The plugin's own constants: the firewall and origin lock switches, the panel and CDN
		// overrides, the backup folder. A restore must not turn a protection off or on, or move
		// them, as a side effect.
		if ( self::durabl_defines( $bytes ) !== self::durabl_defines( $current ) ) {
			return ApiError::precondition(
				'config_file_protection_changed',
				Sentences::join(
					__( 'The Durabl constants in the selected file differ from the current file', 'durabl' ),
					__( 'Change them in the current file first, or export a fresh copy, and try again', 'durabl' )
				)
			);
		}

		return null;
	}

	/**
	 * Every `define()` of a `DURABL_*` constant, as its tokens without whitespace and comments,
	 * keyed by the constant and sorted, so that only a change of what is defined counts.
	 *
	 * @return array<string, string>
	 */
	private static function durabl_defines( string $php ): array {
		$tokens = array();
		foreach ( token_get_all( $php ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = is_array( $token ) ? array( $token[0], $token[1] ) : array( $token, $token );
		}

		$defines = array();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_STRING !== $tokens[ $i ][0] || 'define' !== strtolower( $tokens[ $i ][1] ) || self::is_member_call( $tokens, $i )
				|| '(' !== ( $tokens[ $i + 1 ][0] ?? null ) || T_CONSTANT_ENCAPSED_STRING !== ( $tokens[ $i + 2 ][0] ?? null ) ) {
				continue;
			}
			$name = self::unquote( $tokens[ $i + 2 ][1] );
			if ( null === $name || 0 !== strpos( $name, 'DURABL_' ) ) {
				continue;
			}

			$depth = 0;
			$text  = '';
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$text  .= $tokens[ $j ][1];
				$depth += '(' === $tokens[ $j ][0] ? 1 : ( ')' === $tokens[ $j ][0] ? -1 : 0 );
				if ( 0 === $depth ) {
					break;
				}
			}
			$defines[ $name ] = ( $defines[ $name ] ?? '' ) . $text;
		}
		ksort( $defines );

		return $defines;
	}

	/**
	 * Find the `wp-settings.php` reference, the four database `define()` calls, the key and salt
	 * `define()` calls and `$table_prefix`.
	 *
	 * Each define value is the literal string, or null when it is not one plain literal.
	 *
	 * @param array<int, array{0: int|string, 1: string}> $tokens
	 * @return array{settings: bool, defines: array<string, string|null>, keys: array<string, string|null>, has_prefix: bool, prefix: string|null}
	 */
	private static function scan( array $tokens ): array {
		$settings = false;
		$defines  = array();
		$keys     = array();
		$prefix   = null;
		$has      = false;
		$count    = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			list( $id, $text ) = $tokens[ $i ];

			if ( T_CONSTANT_ENCAPSED_STRING === $id && false !== strpos( $text, 'wp-settings.php' ) ) {
				$settings = true;
			}

			if ( T_STRING === $id && 'define' === strtolower( $text ) && ! self::is_member_call( $tokens, $i )
				&& '(' === ( $tokens[ $i + 1 ][0] ?? null ) && T_CONSTANT_ENCAPSED_STRING === ( $tokens[ $i + 2 ][0] ?? null )
				&& ',' === ( $tokens[ $i + 3 ][0] ?? null ) ) {
				$name   = self::unquote( $tokens[ $i + 2 ][1] );
				$is_db  = in_array( $name, self::CONSTANTS, true );
				$is_key = in_array( $name, self::KEYS, true );
				if ( $is_db || $is_key ) {
					$literal = T_CONSTANT_ENCAPSED_STRING === ( $tokens[ $i + 4 ][0] ?? null ) && ')' === ( $tokens[ $i + 5 ][0] ?? null );
					$value   = $literal ? self::unquote( $tokens[ $i + 4 ][1] ) : null;
					if ( $is_db ) {
						$defines[ $name ] = $value;
					} else {
						$keys[ $name ] = $value;
					}
				}
			}

			if ( T_VARIABLE === $id && '$table_prefix' === $text && '=' === ( $tokens[ $i + 1 ][0] ?? null ) ) {
				$literal = T_CONSTANT_ENCAPSED_STRING === ( $tokens[ $i + 2 ][0] ?? null ) && ';' === ( $tokens[ $i + 3 ][0] ?? null );
				$has     = true;
				$prefix  = $literal ? self::unquote( $tokens[ $i + 2 ][1] ) : null;
			}
		}

		return array(
			'settings'   => $settings,
			'defines'    => $defines,
			'keys'       => $keys,
			'has_prefix' => $has,
			'prefix'     => $prefix,
		);
	}

	/**
	 * Whether the token at $i follows `->`, `::` or `function`, so it is not the global call.
	 *
	 * @param array<int, array{0: int|string, 1: string}> $tokens
	 */
	private static function is_member_call( array $tokens, int $i ): bool {
		$before = $tokens[ $i - 1 ][0] ?? null;

		return in_array( $before, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true );
	}

	/**
	 * The value of a quoted PHP string literal, or null when it is not a plain literal.
	 *
	 * Single quotes honour only `\\` and `\'`. A double-quoted string with a backslash,
	 * `$` or `{` is not plain and is not compared.
	 */
	private static function unquote( string $literal ): ?string {
		$body = (string) substr( $literal, 1, -1 );
		if ( "'" === $literal[0] ) {
			return strtr(
				$body,
				array(
					'\\\\' => '\\',
					"\\'"  => "'",
				)
			);
		}
		if ( 1 === preg_match( '/[\\\\${]/', $body ) ) {
			return null;
		}

		return $body;
	}
}
