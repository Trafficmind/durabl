<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\PublicSuffixList;

defined( 'ABSPATH' ) || exit;

/**
 * Where the Public Suffix List the passkey policy reads comes from: the full list last
 * downloaded from publicsuffix.org, or the built-in fallback until there is one.
 *
 * **One record, network-scoped.** The list describes domain names, not a blog, and the
 * relying party it feeds is read on every blog of the network, so it is stored once for
 * the installation, never autoloaded (it is ~150 KB and only a ceremony or the settings
 * screen needs it) and outside the request-path prime. List and checksum are one value,
 * so a partial write cannot leave a list paired with someone else's checksum.
 */
class PublicSuffixListService {

	/**
	 * The downloaded list: `{ rules, sha256, etag, list_version, updated_at }`. Born
	 * network-scoped, so it is in neither `NetworkOptionsMigrator::keys()` nor
	 * `prime_keys()`.
	 */
	public const OPTION_LIST = DURABL_PREFIX . 'passkeys_psl';

	/** {@see self::summary()}: no download is stored, the fallback is in use. */
	public const SOURCE_BUILT_IN = 'built-in';

	/** {@see self::summary()}: the downloaded list is in use. */
	public const SOURCE_DOWNLOADED = 'downloaded';

	/** @var PublicSuffixList|null */
	private $active;

	/**
	 * The list resolution uses: the stored download when it verifies, the built-in
	 * fallback otherwise. Parsed once per request.
	 */
	public function active(): PublicSuffixList {
		if ( null === $this->active ) {
			$stored       = $this->stored();
			$this->active = null === $stored ? PublicSuffixList::fallback() : PublicSuffixList::from_normalized( $stored['rules'] );
		}

		return $this->active;
	}

	/**
	 * Store a downloaded list as the one in use. One write, so rules, checksum and ETag
	 * can never come from different downloads.
	 *
	 * @param array{rules: string, version: ?string, private?: string} $parsed What {@see PublicSuffixList::parse()} returned.
	 */
	public function store( array $parsed, string $etag ): bool {
		$private = (string) ( $parsed['private'] ?? '' );
		$stored  = NetworkOptions::put(
			self::OPTION_LIST,
			array(
				'rules'          => $parsed['rules'],
				'sha256'         => hash( 'sha256', $parsed['rules'] ),
				// Its own checksum: `sha256` is what passkeys compare lists by, and the
				// private section changes nothing for them.
				'private'        => $private,
				'private_sha256' => hash( 'sha256', $private ),
				'etag'           => $etag,
				'list_version'   => $parsed['version'],
				'updated_at'     => time(),
			),
			false
		);

		$this->active = null;

		return $stored;
	}

	/**
	 * The list a Whois lookup reduces a name with: the ICANN section alone. The stored
	 * download less its private section, or the built-in list — every rule of which is
	 * an ICANN one — while there is no download, or one stored before the section was
	 * kept apart.
	 */
	public function icann(): PublicSuffixList {
		$stored = $this->stored();
		if ( null === $stored || null === $stored['private'] ) {
			return PublicSuffixList::fallback();
		}

		$private = array_flip( explode( "\n", $stored['private'] ) );
		$rules   = array_filter(
			explode( "\n", $stored['rules'] ),
			static function ( string $rule ) use ( $private ): bool {
				return ! isset( $private[ $rule ] );
			}
		);

		return PublicSuffixList::from_normalized( implode( "\n", $rules ) );
	}

	/** The checksum of the list in use, or `''` while the built-in fallback is. */
	public function active_sha256(): string {
		$stored = $this->stored();

		return null === $stored ? '' : $stored['sha256'];
	}

	/**
	 * What the settings card shows about the list in use — never the list itself.
	 *
	 * @return array{source: string, list_version: ?string, updated_at: ?string}
	 */
	public function summary(): array {
		$stored = $this->stored();

		if ( null === $stored ) {
			return array(
				'source'       => self::SOURCE_BUILT_IN,
				'list_version' => null,
				'updated_at'   => null,
			);
		}

		return array(
			'source'       => self::SOURCE_DOWNLOADED,
			'list_version' => $stored['list_version'],
			'updated_at'   => $stored['updated_at'] > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $stored['updated_at'] ) : null,
		);
	}

	/**
	 * The stored download, or null when there is none or it does not verify.
	 *
	 * A record whose checksum does not match its rules is ignored rather than trusted —
	 * the fallback is a list known to be right about the common registries, a damaged
	 * download is not known to be right about anything.
	 *
	 * `private` is null for a record stored before the private section was kept apart,
	 * or one whose section does not verify.
	 *
	 * @return array{rules: string, sha256: string, etag: string, list_version: ?string, updated_at: int, private: ?string}|null
	 */
	public function stored(): ?array {
		$record = NetworkOptions::get( self::OPTION_LIST, null );

		if ( null === $record || false === $record ) {
			return null;
		}

		if (
			! is_array( $record )
			|| ! isset( $record['rules'], $record['sha256'] )
			|| ! is_string( $record['rules'] )
			|| ! hash_equals( (string) $record['sha256'], hash( 'sha256', $record['rules'] ) )
		) {
			Logger::log_warning( 'Stored Public Suffix List ignored.', array( 'reason' => 'checksum mismatch' ) );

			return null;
		}

		return array(
			'rules'        => $record['rules'],
			'sha256'       => (string) $record['sha256'],
			'etag'         => is_string( $record['etag'] ?? null ) ? $record['etag'] : '',
			'list_version' => is_string( $record['list_version'] ?? null ) ? $record['list_version'] : null,
			'updated_at'   => (int) ( $record['updated_at'] ?? 0 ),
			'private'      => is_string( $record['private'] ?? null ) && hash_equals( (string) ( $record['private_sha256'] ?? '' ), hash( 'sha256', $record['private'] ) ) ? $record['private'] : null,
		);
	}
}
