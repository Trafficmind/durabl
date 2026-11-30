<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The rule sets the local file-content pass judges with, frozen for one run.
 *
 * Each engine has a fingerprint of what it matched with; a row stamped with an older
 * one is read again by that engine although its bytes did not change, so a new
 * signature, an operator pattern or a refreshed domain list reaches the files already
 * on the site. `null` means the engine does not run this time: a row is then
 * neither selected nor stamped for it, so it is read once the engine comes back.
 *
 * Every `FULL_PASS_INTERVAL` a run reads every eligible file whatever its stamps — the
 * safety net for a clean verdict no fingerprint can invalidate.
 */
class ContentRulesets {

	/**
	 * Part of both fingerprints. Bump it when the matching itself changes (windowing,
	 * URL extraction, signature normalisation): every file is then read again once.
	 */
	public const ENGINE_VERSION = 2;

	/** Hex characters a fingerprint keeps — change detection, not an integrity check. */
	public const FINGERPRINT_LENGTH = 16;

	/**
	 * When the last full content pass finished. Network-scoped like the index it
	 * describes; born there, read by the scan alone, so outside `keys()` and the prime.
	 */
	public const OPTION_FULL_PASS_AT = DURABL_PREFIX . 'scan_content_full_pass_at';

	public const FULL_PASS_INTERVAL = 7 * DAY_IN_SECONDS;

	/** @var string|null */
	public $signature;

	/** @var string|null */
	public $domain;

	/** @var bool */
	public $full_pass;

	public function __construct( ?string $signature, ?string $domain, bool $full_pass ) {
		$this->signature = $signature;
		$this->domain    = $domain;
		$this->full_pass = $full_pass;
	}

	/**
	 * Fingerprint of the signature pool and of the file classes it applies to: turning
	 * code or non-code scanning on is a new rule set for the files it now covers.
	 *
	 * Sorted by id, then pattern, first: the catalogue's order is not part of what it
	 * matches, and a reordered catalogue must not re-read every file on the site. The
	 * file kinds a signature is limited to are part of what it matches, and so is its
	 * `prefilter`: it only skips work, but a literal an infected file lacks is a silent miss
	 * that stamps the file `clean`, and correcting it must reach the files it was wrong for.
	 *
	 * @param array<int,array{id:string,pattern:string,file_kinds?:array<int,string>,prefilter?:string}> $signatures
	 */
	public static function signature_fingerprint( array $signatures, bool $code, bool $non_code ): string {
		$pairs = array();
		foreach ( $signatures as $signature ) {
			$kinds = isset( $signature['file_kinds'] ) && is_array( $signature['file_kinds'] ) ? $signature['file_kinds'] : array();
			sort( $kinds );
			$pairs[] = array( (string) ( $signature['id'] ?? '' ), (string) ( $signature['pattern'] ?? '' ), implode( ',', $kinds ), (string) ( $signature['prefilter'] ?? '' ) );
		}
		// Equal pairs hash the same in any order, so no stable sort is needed.
		usort(
			$pairs,
			static function ( array $a, array $b ): int {
				foreach ( array( 0, 1, 2, 3 ) as $index ) {
					$order = strcmp( $a[ $index ], $b[ $index ] );
					if ( 0 !== $order ) {
						return $order;
					}
				}
				return 0;
			}
		);

		$parts = array( 'signature', self::ENGINE_VERSION, $code ? 1 : 0, $non_code ? 1 : 0 );
		foreach ( $pairs as $pair ) {
			$parts[] = $pair[0];
			$parts[] = $pair[1];
			$parts[] = $pair[2];
			$parts[] = $pair[3];
		}

		return self::fingerprint( $parts );
	}

	/**
	 * Fingerprint of one downloaded domain blocklist snapshot, by what identifies its
	 * content (the download's ETag, or a digest of the file) — never by its mtime,
	 * which a 304 refresh touches every day without changing a byte.
	 */
	public static function domain_fingerprint( string $content_id, int $prefix_bytes, int $size ): string {
		return self::fingerprint( array( 'domain', self::ENGINE_VERSION, $content_id, $prefix_bytes, $size ) );
	}

	/** Whether this run is due to read every eligible file. */
	public static function full_pass_due(): bool {
		$at = (int) NetworkOptions::get( self::OPTION_FULL_PASS_AT, 0 );
		return $at <= 0 || time() - $at >= self::FULL_PASS_INTERVAL;
	}

	public static function record_full_pass(): void {
		NetworkOptions::update( self::OPTION_FULL_PASS_AT, time(), false );
	}

	/**
	 * The shape the run's plan stores.
	 *
	 * @return array{signature:?string,domain:?string,full_pass:bool}
	 */
	public function to_array(): array {
		return array(
			'signature' => $this->signature,
			'domain'    => $this->domain,
			'full_pass' => $this->full_pass,
		);
	}

	/**
	 * Reads a stored {@see self::to_array()} shape; null for anything else.
	 *
	 * @param mixed $value
	 */
	public static function from_array( $value ): ?self {
		if ( ! is_array( $value ) ) {
			return null;
		}

		return new self( self::stored( $value['signature'] ?? null ), self::stored( $value['domain'] ?? null ), ! empty( $value['full_pass'] ) );
	}

	/**
	 * A stored fingerprint, or null for an engine that did not run.
	 *
	 * @param mixed $value
	 */
	private static function stored( $value ): ?string {
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Hashes the parts length-prefixed, so no two different lists share an input.
	 *
	 * @param array<int,string|int> $parts
	 */
	private static function fingerprint( array $parts ): string {
		$input = '';
		foreach ( $parts as $part ) {
			$input .= strlen( (string) $part ) . ':' . $part;
		}

		return substr( hash( 'sha256', $input ), 0, self::FINGERPRINT_LENGTH );
	}
}
