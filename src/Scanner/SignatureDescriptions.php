<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * What each catalogue signature detects: part of Deep File Inspection
 * ({@see FeaturesState::FILE_INSPECTION}).
 *
 * The public catalogue carries a neutral text in place of each description, and the plugin
 * keeps none of it ({@see MalwareSignaturesProvider}). The descriptions come from their own
 * route, which the platform answers only for an installation holding the capability, and are
 * kept here only while it is held: a site without it neither receives nor stores them
 * (wordpress.org guideline 5). {@see SignatureDetailsGate} adds one to a finding on output,
 * by its `signature_id`, so a grant shows them with no new scan and a revocation hides them
 * at once.
 *
 * Refreshed by the hourly heartbeat and, on a grant, by a one-off event ({@see self::REFRESH_HOOK}):
 * the grant may arrive in the panel's webhook, which must not call the panel back. Forgotten on a
 * revocation and on any refresh without the capability. Network-scoped like the catalogue, not autoloaded:
 * read only when findings are shown.
 */
final class SignatureDescriptions {

	/** Public only so the network-key inventory can list it. */
	public const OPTION = DURABL_PREFIX . 'scan_signature_descriptions';

	/** One-off event booked on a grant; its handler is {@see self::refresh()}. */
	public const REFRESH_HOOK = DURABL_PREFIX . 'refresh_signature_descriptions';

	/** Seconds a stored copy is used before it is revalidated; the catalogue's own TTL. */
	private const TTL = 21600;

	/** Most descriptions kept, and the longest one; a payload past either is cut, not refused. */
	private const MAX_ENTRIES = 10000;
	private const MAX_CHARS   = 1000;

	/**
	 * The stored descriptions by signature id, read once per request.
	 *
	 * @var array<string,string>|null
	 */
	private static $memo;

	/** @var ScannerConnection */
	private $connection;

	public function __construct( ScannerConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * What the catalogue signature `$id` detects; `''` without the capability, or when no
	 * description of it is stored yet. Never a request.
	 */
	public static function for_id( string $id ): string {
		if ( '' === $id || ! AccessGate::feature( FeaturesState::FILE_INSPECTION ) ) {
			return '';
		}

		if ( null === self::$memo ) {
			self::$memo = self::stored()['descriptions'];
		}

		return self::$memo[ $id ] ?? '';
	}

	/**
	 * Downloads the descriptions when the stored copy is missing, older than the TTL or of
	 * another catalogue version, and forgets them without the capability. Never throws: a
	 * failed request keeps the stored copy.
	 */
	public function refresh(): void {
		if ( ! AccessGate::feature( FeaturesState::FILE_INSPECTION ) ) {
			self::forget();
			return;
		}

		$stored = self::stored();
		if ( self::is_current( $stored ) ) {
			return;
		}

		try {
			$remote = $this->connection->fetch_signature_descriptions( '' === $stored['version'] ? null : $stored['version'] );
		} catch ( ApiException $e ) {
			// The platform says the capability is not held: nothing may stay.
			if ( 403 === $e->status ) {
				self::forget();
				return;
			}
			Logger::log_warning(
				'Malware signature descriptions could not be downloaded; the stored copy is kept.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return;
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Malware signature descriptions could not be downloaded; the stored copy is kept.',
				array( 'exception' => get_class( $e ) )
			);
			return;
		}

		if ( null === $remote ) {
			$stored['fetched_at'] = time();
			self::store( $stored );
			return;
		}

		$normalized = self::normalize( $remote );
		if ( null === $normalized ) {
			Logger::log_warning( 'Malware signature descriptions skipped: unexpected payload shape.' );
			return;
		}

		self::store( $normalized + array( 'fetched_at' => time() ) );
	}

	/** Books {@see self::REFRESH_HOOK} now, unless one is already pending. */
	public static function schedule_refresh(): void {
		if ( false === wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::REFRESH_HOOK );
	}

	/** Drops the per-request copy, so the next read sees the stored option. */
	public static function reset_cache(): void {
		self::$memo = null;
	}

	/** Deletes the stored descriptions. */
	public static function forget(): void {
		NetworkOptions::delete( self::OPTION );
		self::$memo = null;
	}

	/**
	 * Whether the stored copy may be used as it is: inside the TTL and of the catalogue
	 * version the scanner holds, so a new signature gets its description with the catalogue.
	 * An empty set the platform answered is a copy too, or it would be downloaded every hour.
	 *
	 * @param array{version:string,fetched_at:int,descriptions:array<string,string>} $stored
	 */
	private static function is_current( array $stored ): bool {
		if ( '' === $stored['version'] || $stored['fetched_at'] <= 0 || ( time() - $stored['fetched_at'] ) >= self::TTL ) {
			return false;
		}

		$catalogue = MalwareSignaturesProvider::cached_version();

		return '' === $catalogue || $catalogue === $stored['version'];
	}

	/**
	 * The stored copy, empty when there is none or it is malformed.
	 *
	 * @return array{version:string,fetched_at:int,descriptions:array<string,string>}
	 */
	private static function stored(): array {
		$value = NetworkOptions::get( self::OPTION, array() );
		$value = is_array( $value ) ? $value : array();

		$descriptions = array();
		if ( isset( $value['descriptions'] ) && is_array( $value['descriptions'] ) ) {
			foreach ( $value['descriptions'] as $id => $text ) {
				if ( is_string( $text ) ) {
					$descriptions[ (string) $id ] = $text;
				}
			}
		}

		return array(
			'version'      => isset( $value['version'] ) && is_string( $value['version'] ) ? $value['version'] : '',
			'fetched_at'   => isset( $value['fetched_at'] ) ? (int) $value['fetched_at'] : 0,
			'descriptions' => $descriptions,
		);
	}

	/**
	 * Writes the copy and drops the per-request one.
	 *
	 * @param array{version:string,fetched_at:int,descriptions:array<string,string>} $value
	 */
	private static function store( array $value ): void {
		NetworkOptions::update( self::OPTION, $value, false );
		self::$memo = null;
	}

	/**
	 * The platform's answer as stored, or null when it is not `{ version, descriptions }`.
	 * Plain text, trimmed and cut to {@see self::MAX_CHARS}; React escapes it on display.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{version:string,descriptions:array<string,string>}|null
	 */
	private static function normalize( array $payload ): ?array {
		$version = isset( $payload['version'] ) && is_string( $payload['version'] ) ? trim( $payload['version'] ) : '';
		if ( '' === $version || ! isset( $payload['descriptions'] ) || ! is_array( $payload['descriptions'] ) ) {
			return null;
		}

		$descriptions = array();
		foreach ( $payload['descriptions'] as $id => $text ) {
			if ( count( $descriptions ) >= self::MAX_ENTRIES ) {
				break;
			}
			$id   = trim( (string) $id );
			$text = is_string( $text ) ? trim( wp_strip_all_tags( $text ) ) : '';
			if ( '' === $id || '' === $text ) {
				continue;
			}
			$descriptions[ $id ] = mb_substr( $text, 0, self::MAX_CHARS, 'UTF-8' );
		}

		return array(
			'version'      => $version,
			'descriptions' => $descriptions,
		);
	}
}
