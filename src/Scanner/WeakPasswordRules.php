<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Settings\ScanNotify;

defined( 'ABSPATH' ) || exit;

/**
 * What makes a password weak, in one place for both readers of it.
 *
 * The scheduled scan only ever holds a hash, so it can test a fixed candidate list
 * against it ({@see \Durabl\Plugin\Scanner\Checks\WeakPasswordsCheck}: the
 * account's own login and email plus {@see self::COMMON_PASSWORDS}). The check run when
 * a password is set ({@see \Durabl\Plugin\LoginSecurity\PasswordUpdateMonitor})
 * holds the plaintext for one moment and can afford the wider rules in
 * {@see self::reasons()}. Both share the dictionary and the role → severity mapping,
 * so a finding from either reads the same on the scan page.
 *
 * Pure: no options, no database, no globals. The caller supplies the account and site
 * identity, which is what keeps {@see self::reasons()} testable as a table. Nothing here
 * logs, stores or echoes the password; the answer is reason codes only.
 */
final class WeakPasswordRules {

	/** Shorter than this is weak whatever it contains. */
	public const MIN_LENGTH = 8;

	/** A digit run must be at least this long to count as a sequence. */
	private const MIN_SEQUENCE_LENGTH = 3;

	public const REASON_TOO_SHORT     = 'too_short';
	public const REASON_COMMON        = 'common_password';
	public const REASON_REPEATED      = 'repeated_character';
	public const REASON_SEQUENCE      = 'digit_sequence';
	public const REASON_MATCHES_LOGIN = 'matches_login';
	public const REASON_MATCHES_EMAIL = 'matches_email';
	public const REASON_MATCHES_NAME  = 'matches_name';
	public const REASON_MATCHES_SITE  = 'matches_site';

	/**
	 * Passwords an attacker tries first. Lowercase: {@see self::reasons()} compares
	 * case-insensitively, and the scan tries each entry as written.
	 */
	public const COMMON_PASSWORDS = array(
		'123456',
		'password',
		'12345678',
		'123456789',
		'12345',
		'1234',
		'1234567',
		'1234567890',
		'111111',
		'000000',
		'qwerty',
		'abc123',
		'password1',
		'admin',
		'admin123',
		'letmein',
		'welcome',
		'monkey',
		'dragon',
		'master',
		'pass',
		'pass123',
		'iloveyou',
		'login',
		'sunshine',
		'princess',
		'football',
		'shadow',
		'superman',
		'michael',
		'baseball',
		'trustno1',
		'qwerty123',
		'password123',
		'passw0rd',
		'p@ssword',
		'p@$$w0rd',
		'changeme',
		'secret',
		'test',
	);

	/**
	 * Severity by role. Roles not listed here (custom roles) count as high, and for a
	 * user holding several roles the most severe one wins.
	 */
	private const ROLE_SEVERITY = array(
		'administrator' => CheckFinding::SEVERITY_CRITICAL,
		'editor'        => CheckFinding::SEVERITY_CRITICAL,
		'author'        => CheckFinding::SEVERITY_HIGH,
		'contributor'   => CheckFinding::SEVERITY_MEDIUM,
		'subscriber'    => CheckFinding::SEVERITY_LOW,
	);

	/**
	 * Why a plaintext password is weak; an empty list means it passed every rule.
	 *
	 * The password is trimmed and compared case-insensitively. Identity rules are
	 * **equality**, never containment: a long passphrase that merely includes the
	 * login is not refused for it.
	 *
	 * @param array{login?: string, email?: string, names?: string[], site_names?: string[], site_hosts?: string[]} $identity
	 *        The account (`login`, `email`, display names) and the site (names, hosts)
	 *        the password must not repeat. The email's local part is derived here.
	 * @return string[] `REASON_*` codes, in rule order, without duplicates.
	 */
	public static function reasons( string $password, array $identity ): array {
		$candidate = self::fold( $password );
		$reasons   = array();

		if ( mb_strlen( $candidate ) < self::MIN_LENGTH ) {
			$reasons[] = self::REASON_TOO_SHORT;
		}
		if ( in_array( $candidate, self::COMMON_PASSWORDS, true ) ) {
			$reasons[] = self::REASON_COMMON;
		}
		if ( '' !== $candidate && 1 === preg_match( '/^(.)\1*$/us', $candidate ) ) {
			$reasons[] = self::REASON_REPEATED;
		}
		if ( self::is_digit_sequence( $candidate ) ) {
			$reasons[] = self::REASON_SEQUENCE;
		}

		if ( '' === $candidate ) {
			return $reasons;
		}

		$email = self::fold( (string) ( $identity['email'] ?? '' ) );
		$local = false !== strpos( $email, '@' ) ? (string) strstr( $email, '@', true ) : '';

		$matches = array(
			self::REASON_MATCHES_LOGIN => array( (string) ( $identity['login'] ?? '' ) ),
			self::REASON_MATCHES_EMAIL => array( $email, $local ),
			self::REASON_MATCHES_NAME  => (array) ( $identity['names'] ?? array() ),
			self::REASON_MATCHES_SITE  => array_merge(
				(array) ( $identity['site_names'] ?? array() ),
				self::host_variants( (array) ( $identity['site_hosts'] ?? array() ) )
			),
		);

		foreach ( $matches as $reason => $values ) {
			foreach ( $values as $value ) {
				$value = self::fold( (string) $value );
				if ( '' !== $value && $value === $candidate ) {
					$reasons[] = $reason;
					break;
				}
			}
		}

		return $reasons;
	}

	/**
	 * The most severe severity among a user's roles. Unknown (custom) roles count as
	 * high, and so does a user with no role at all.
	 *
	 * @param string[] $roles Role slugs.
	 * @return string One of the `CheckFinding::SEVERITY_*` values.
	 */
	public static function severity_for_roles( array $roles ): string {
		$best      = CheckFinding::SEVERITY_HIGH;
		$best_rank = -1;

		foreach ( $roles as $role ) {
			$severity = self::ROLE_SEVERITY[ $role ] ?? CheckFinding::SEVERITY_HIGH;
			$rank     = ScanNotify::SEVERITY_RANK[ $severity ];
			if ( $rank > $best_rank ) {
				$best_rank = $rank;
				$best      = $severity;
			}
		}

		return $best;
	}

	/** Trimmed and lowercased, the form every comparison here is made in. */
	private static function fold( string $value ): string {
		return mb_strtolower( trim( $value ) );
	}

	/**
	 * Digits only, each one a step of +1 or -1 from the last in a single direction,
	 * wrapping between 9 and 0 (`12345`, `54321`, `7890`).
	 */
	private static function is_digit_sequence( string $candidate ): bool {
		$length = strlen( $candidate );
		if ( $length < self::MIN_SEQUENCE_LENGTH || 1 !== preg_match( '/^\d+$/', $candidate ) ) {
			return false;
		}

		$step = ( (int) $candidate[1] - (int) $candidate[0] + 10 ) % 10;
		if ( 1 !== $step && 9 !== $step ) {
			return false;
		}

		for ( $i = 2; $i < $length; $i++ ) {
			if ( ( (int) $candidate[ $i ] - (int) $candidate[ $i - 1 ] + 10 ) % 10 !== $step ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Each host as given and without a leading `www.`, since a password copied from
	 * the address bar may carry either.
	 *
	 * @param array<int, mixed> $hosts
	 * @return string[]
	 */
	private static function host_variants( array $hosts ): array {
		$variants = array();
		foreach ( $hosts as $host ) {
			$host       = self::fold( (string) $host );
			$variants[] = $host;
			if ( 0 === strpos( $host, 'www.' ) ) {
				$variants[] = (string) substr( $host, 4 );
			}
		}

		return $variants;
	}
}
