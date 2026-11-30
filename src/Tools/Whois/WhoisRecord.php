<?php

namespace Durabl\Plugin\Tools\Whois;

use Durabl\Plugin\Compat\Mb;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The record a Whois lookup answers with (`contract/whois/record.json`, shared
 * with the panel): values collected by row key, laid out in display order, and
 * the format every value is written in.
 */
final class WhoisRecord {

	public const PROTOCOL_WHOIS = 'whois';
	public const PROTOCOL_RDAP  = 'rdap';

	/** The cap on `raw`, in bytes of valid UTF-8. */
	public const MAX_RAW_BYTES = 65536;

	public const DNSSEC_SIGNED   = 'signed';
	public const DNSSEC_UNSIGNED = 'unsigned';

	/** Sections and their rows, in display order, per kind. */
	public const LAYOUT = array(
		WhoisQuery::KIND_IP     => array(
			'owner'        => array( 'organization', 'network_name', 'country', 'abuse_contact' ),
			'network'      => array( 'ip_range', 'cidr', 'asn', 'reverse_dns' ),
			'registration' => array( 'registry', 'registered', 'last_updated', 'status' ),
		),
		WhoisQuery::KIND_DOMAIN => array(
			'owner'        => array( 'registrant', 'country', 'abuse_contact' ),
			'domain'       => array( 'registrar', 'name_servers', 'dnssec' ),
			'registration' => array( 'registered', 'expires', 'last_updated', 'status' ),
		),
	);

	/** The regional registry behind each port 43 server. */
	public const REGISTRIES = array(
		'whois.afrinic.net' => 'AFRINIC',
		'whois.apnic.net'   => 'APNIC',
		'whois.arin.net'    => 'ARIN',
		'whois.lacnic.net'  => 'LACNIC',
		'whois.ripe.net'    => 'RIPE NCC',
	);

	private const RANGE_SEPARATOR = " \u{2013} ";

	/** Where `raw` values start at the least: RPSL's own layout. */
	private const RAW_MIN_COLUMN = 16;
	private const LIST_SEPARATOR = ', ';

	/** @var array<string, string> */
	private $values = array();

	/**
	 * Keep the first known value of a row; an empty one is unknown.
	 */
	public function set( string $key, string $value ): void {
		$value = trim( $value );
		if ( '' === $value || isset( $this->values[ $key ] ) ) {
			return;
		}
		$this->values[ $key ] = $value;
	}

	/**
	 * The values laid out; unknown rows and empty sections are left out.
	 *
	 * @return array<int, array{key: string, rows: array<int, array{key: string, value: string}>}>
	 */
	public function sections( string $kind ): array {
		$sections = array();
		foreach ( self::LAYOUT[ $kind ] ?? array() as $section => $keys ) {
			$rows = array();
			foreach ( $keys as $key ) {
				if ( isset( $this->values[ $key ] ) ) {
					$rows[] = array(
						'key'   => $key,
						'value' => $this->values[ $key ],
					);
				}
			}
			if ( array() !== $rows ) {
				$sections[] = array(
					'key'  => $section,
					'rows' => $rows,
				);
			}
		}
		return $sections;
	}

	/**
	 * An ISO 3166-1 alpha-2 code, or '' for anything else.
	 */
	public static function country( string $value ): string {
		$value = trim( $value );
		return 1 === preg_match( '/\A[A-Za-z]{2}\z/', $value ) ? strtoupper( $value ) : '';
	}

	/**
	 * The UTC date of a timestamp, or '' when it cannot be read. More than six
	 * fractional digits are cut first, which DateTimeImmutable refuses on PHP 7.
	 */
	public static function date( string $value ): string {
		$value = (string) preg_replace( '/(\.\d{6})\d+/', '$1', trim( $value ) );
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}(?:[T ][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?\z/i', $value ) ) {
			return '';
		}
		try {
			$date = new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return '';
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d' );
	}

	/**
	 * First and last address of a range, each in canonical form, or ''.
	 */
	public static function ip_range( string $first, string $last ): string {
		$first = self::address( $first );
		$last  = self::address( $last );
		return '' === $first || '' === $last ? '' : $first . self::RANGE_SEPARATOR . $last;
	}

	/**
	 * An address in canonical form, or '' when it is not a plain address.
	 */
	public static function address( string $value ): string {
		$value = trim( $value );
		return IpUtil::is_valid( $value ) ? IpUtil::normalize( $value ) : '';
	}

	/**
	 * A name server or PTR name: lowercase, no trailing dot.
	 */
	public static function host( string $value ): string {
		return rtrim( strtolower( trim( $value ) ), '.' );
	}

	/**
	 * The non-empty values once each, in order, joined.
	 *
	 * @param string[] $values
	 */
	public static function join( array $values ): string {
		$out = array();
		foreach ( $values as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
		}
		return implode( self::LIST_SEPARATOR, $out );
	}

	/**
	 * Records written as "key: value" lines whose values start at one column — the
	 * larger of 16 and the longest "key:" plus one, in bytes — with a blank line
	 * between records (`contract/whois/record.json`, fields.raw).
	 *
	 * @param array<int, array<int, array{0: string, 1: string}>> $records
	 */
	public static function align( array $records ): string {
		$width = self::RAW_MIN_COLUMN;
		foreach ( $records as $lines ) {
			foreach ( $lines as $line ) {
				$width = max( $width, strlen( $line[0] ) + 2 );
			}
		}

		$parts = array();
		foreach ( $records as $lines ) {
			$text = array();
			foreach ( $lines as $line ) {
				$text[] = str_pad( $line[0] . ':', $width ) . $line[1];
			}
			if ( array() !== $text ) {
				$parts[] = implode( "\n", $text );
			}
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * `raw` cut to MAX_RAW_BYTES of valid UTF-8.
	 */
	public static function raw( string $raw ): string {
		// WordPress does not require mbstring; without it the record is cut unscrubbed.
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$raw = Mb::scrub( $raw, 'UTF-8' );
		}
		if ( strlen( $raw ) <= self::MAX_RAW_BYTES ) {
			return $raw;
		}
		$cut = self::MAX_RAW_BYTES;
		// Step back over continuation bytes so no character is split.
		while ( $cut > 0 && 0x80 === ( ord( $raw[ $cut ] ) & 0xC0 ) ) {
			--$cut;
		}
		return (string) substr( $raw, 0, $cut );
	}
}
