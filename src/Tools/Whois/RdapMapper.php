<?php

namespace Durabl\Plugin\Tools\Whois;

defined( 'ABSPATH' ) || exit;

/**
 * An RDAP response (RFC 9083) as a Whois record's values
 * (`contract/whois/rdap.json`, rules — the panel reads RDAP by the same rules).
 */
final class RdapMapper {

	/** The top-level members `raw` lists first, in order. */
	private const RAW_TOP_FIELDS = array( 'handle', 'ldhName', 'unicodeName', 'startAddress', 'endAddress', 'ipVersion', 'name', 'type', 'country', 'parentHandle' );

	/**
	 * The record's values from a decoded RDAP response.
	 *
	 * @param array<string, mixed> $doc
	 */
	public static function map( string $kind, array $doc ): WhoisRecord {
		$record     = new WhoisRecord();
		$entities   = self::list_of( $doc['entities'] ?? null );
		$registrant = self::find_entity( $entities, 'registrant' );
		$abuse      = self::find_entity( $entities, 'abuse' );

		if ( WhoisQuery::KIND_DOMAIN === $kind ) {
			$record->set( 'registrant', self::org_or_name( $registrant ) );
			$record->set( 'country', $registrant['country'] ?? '' );
			$record->set( 'abuse_contact', $abuse['email'] ?? '' );
			$registrar = self::find_entity( $entities, 'registrar' );
			$record->set( 'registrar', '' !== ( $registrar['fn'] ?? '' ) ? $registrar['fn'] : ( $registrar['org'] ?? '' ) );

			$servers = array();
			foreach ( self::list_of( $doc['nameservers'] ?? null ) as $server ) {
				$servers[] = WhoisRecord::host( self::text( $server['ldhName'] ?? null ) );
			}
			$record->set( 'name_servers', WhoisRecord::join( $servers ) );

			$signed = is_array( $doc['secureDNS'] ?? null ) ? ( $doc['secureDNS']['delegationSigned'] ?? null ) : null;
			if ( is_bool( $signed ) ) {
				$record->set( 'dnssec', $signed ? WhoisRecord::DNSSEC_SIGNED : WhoisRecord::DNSSEC_UNSIGNED );
			}
			$record->set( 'registered', self::event_date( $doc, 'registration' ) );
			$record->set( 'expires', self::event_date( $doc, 'expiration' ) );
			$record->set( 'last_updated', self::event_date( $doc, 'last changed' ) );
			$record->set( 'status', WhoisRecord::join( self::texts( $doc['status'] ?? null ) ) );
			return $record;
		}

		$record->set( 'organization', self::org_or_name( $registrant ) );
		$record->set( 'network_name', self::text( $doc['name'] ?? null ) );
		$country = WhoisRecord::country( self::text( $doc['country'] ?? null ) );
		$record->set( 'country', '' !== $country ? $country : ( $registrant['country'] ?? '' ) );
		$record->set( 'abuse_contact', $abuse['email'] ?? '' );
		$record->set( 'ip_range', WhoisRecord::ip_range( self::text( $doc['startAddress'] ?? null ), self::text( $doc['endAddress'] ?? null ) ) );

		$blocks = array();
		foreach ( self::list_of( $doc['cidr0_cidrs'] ?? null ) as $cidr ) {
			$prefix = WhoisRecord::address( self::text( $cidr['v4prefix'] ?? ( $cidr['v6prefix'] ?? null ) ) );
			if ( '' !== $prefix && is_int( $cidr['length'] ?? null ) ) {
				$blocks[] = $prefix . '/' . $cidr['length'];
			}
		}
		$record->set( 'cidr', WhoisRecord::join( $blocks ) );
		$record->set( 'registry', WhoisRecord::REGISTRIES[ strtolower( self::text( $doc['port43'] ?? null ) ) ] ?? '' );
		$record->set( 'registered', self::event_date( $doc, 'registration' ) );
		$record->set( 'last_updated', self::event_date( $doc, 'last changed' ) );
		$type = self::text( $doc['type'] ?? null );
		$record->set( 'status', '' !== $type ? $type : WhoisRecord::join( self::texts( $doc['status'] ?? null ) ) );
		return $record;
	}

	/**
	 * An RDAP response as the record's `raw` lines (`contract/whois/rdap.json`,
	 * rules.raw).
	 *
	 * @param array<string, mixed> $doc
	 */
	public static function raw( array $doc ): string {
		$lines = array();
		$add   = function ( string $key, $value ) use ( &$lines ): void {
			if ( '' !== $key && is_string( $value ) && '' !== trim( $value ) ) {
				$lines[] = array( $key, trim( $value ) );
			}
		};

		foreach ( self::RAW_TOP_FIELDS as $key ) {
			$add( $key, $doc[ $key ] ?? null );
		}
		foreach ( self::list_of( $doc['cidr0_cidrs'] ?? null ) as $cidr ) {
			$prefix = is_string( $cidr['v4prefix'] ?? null ) ? trim( $cidr['v4prefix'] ) : '';
			if ( '' === $prefix && is_string( $cidr['v6prefix'] ?? null ) ) {
				$prefix = trim( $cidr['v6prefix'] );
			}
			if ( '' !== $prefix && is_int( $cidr['length'] ?? null ) ) {
				$add( 'cidr', $prefix . '/' . $cidr['length'] );
			}
		}
		foreach ( is_array( $doc['status'] ?? null ) ? $doc['status'] : array() as $status ) {
			$add( 'status', $status );
		}
		foreach ( self::list_of( $doc['nameservers'] ?? null ) as $server ) {
			$add( 'nameserver', $server['ldhName'] ?? null );
		}
		$signed = is_array( $doc['secureDNS'] ?? null ) ? ( $doc['secureDNS']['delegationSigned'] ?? null ) : null;
		if ( is_bool( $signed ) ) {
			$add( 'delegationSigned', $signed ? 'true' : 'false' );
		}
		foreach ( self::list_of( $doc['events'] ?? null ) as $event ) {
			$action = is_string( $event['eventAction'] ?? null ) ? trim( $event['eventAction'] ) : '';
			if ( 'last update of RDAP database' !== $action ) {
				$add( $action, $event['eventDate'] ?? null );
			}
		}
		$lines = array_merge( $lines, self::entity_lines( self::list_of( $doc['entities'] ?? null ) ) );
		$add( 'port43', $doc['port43'] ?? null );

		return array() === $lines ? '' : WhoisRecord::align( array( $lines ) );
	}

	/**
	 * One raw line per entity, walked depth first in document order: its roles,
	 * then its name (with the organisation when it differs), else the organisation,
	 * else its handle, and its email.
	 *
	 * @param array<int, array<string, mixed>> $entities
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function entity_lines( array $entities ): array {
		$lines = array();
		foreach ( $entities as $entity ) {
			$roles = implode( '/', self::texts( $entity['roles'] ?? null ) );
			$card  = self::vcard( $entity['vcardArray'] ?? null );
			if ( '' !== $card['fn'] && '' !== $card['org'] && $card['fn'] !== $card['org'] ) {
				$value = $card['fn'] . ' (' . $card['org'] . ')';
			} else {
				$value = '' !== $card['fn'] ? $card['fn'] : $card['org'];
			}
			if ( '' === $value ) {
				$value = self::text( $entity['handle'] ?? null );
			}
			if ( '' !== $card['email'] ) {
				$value = '' === $value ? $card['email'] : $value . ' <' . $card['email'] . '>';
			}
			if ( '' !== $roles && '' !== $value ) {
				$lines[] = array( $roles, $value );
			}
			$lines = array_merge( $lines, self::entity_lines( self::list_of( $entity['entities'] ?? null ) ) );
		}
		return $lines;
	}

	/**
	 * The UTC date of the first event with that action. 'last update of RDAP
	 * database' is never read: it dates the server's copy.
	 *
	 * @param array<string, mixed> $doc
	 */
	private static function event_date( array $doc, string $action ): string {
		foreach ( self::list_of( $doc['events'] ?? null ) as $event ) {
			if ( ( $event['eventAction'] ?? null ) === $action ) {
				return WhoisRecord::date( self::text( $event['eventDate'] ?? null ) );
			}
		}
		return '';
	}

	/**
	 * The first entity holding `$role`, walked depth first in document order, as its
	 * vCard values; null when none holds it.
	 *
	 * @param array<int, array<string, mixed>> $entities
	 * @return array{fn: string, org: string, email: string, country: string}|null
	 */
	private static function find_entity( array $entities, string $role ): ?array {
		foreach ( $entities as $entity ) {
			if ( in_array( $role, self::texts( $entity['roles'] ?? null ), true ) ) {
				return self::vcard( $entity['vcardArray'] ?? null );
			}
			$nested = self::find_entity( self::list_of( $entity['entities'] ?? null ), $role );
			if ( null !== $nested ) {
				return $nested;
			}
		}
		return null;
	}

	/**
	 * The properties of a jCard (RFC 7095) the record reads. A property without the
	 * [name, params, type, value] shape is skipped.
	 *
	 * @param mixed $card
	 * @return array{fn: string, org: string, email: string, country: string}
	 */
	private static function vcard( $card ): array {
		$values = array(
			'fn'      => '',
			'org'     => '',
			'email'   => '',
			'country' => '',
		);
		if ( ! is_array( $card ) || ! is_array( $card[1] ?? null ) ) {
			return $values;
		}

		$address_seen = false;
		foreach ( $card[1] as $property ) {
			if ( ! is_array( $property ) || count( $property ) < 4 || ! is_string( $property[0] ) ) {
				continue;
			}
			$name = strtolower( $property[0] );
			if ( 'fn' === $name || 'org' === $name || 'email' === $name ) {
				if ( '' === $values[ $name ] ) {
					$values[ $name ] = self::text( $property[3] );
				}
			} elseif ( 'adr' === $name && ! $address_seen ) {
				$address_seen      = true;
				$values['country'] = self::address_country( $property[1], $property[3] );
			}
		}
		return $values;
	}

	/**
	 * The cc parameter of an adr property, else the country component of its value,
	 * when either is a two-letter code.
	 *
	 * @param mixed $params
	 * @param mixed $value
	 */
	private static function address_country( $params, $value ): string {
		if ( is_array( $params ) && array_key_exists( 'cc', $params ) ) {
			return WhoisRecord::country( self::text( $params['cc'] ) );
		}
		if ( ! is_array( $value ) || count( $value ) < 7 ) {
			return '';
		}
		return WhoisRecord::country( self::text( $value[6] ) );
	}

	/**
	 * A contact's organisation, else its name.
	 *
	 * @param array{fn: string, org: string}|null $card
	 */
	private static function org_or_name( ?array $card ): string {
		if ( null === $card ) {
			return '';
		}
		return '' !== $card['org'] ? $card['org'] : $card['fn'];
	}

	/**
	 * A string value, or the first element of a list of them.
	 *
	 * @param mixed $value
	 */
	private static function text( $value ): string {
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		if ( is_array( $value ) && array_key_exists( 0, $value ) ) {
			return self::text( $value[0] );
		}
		return '';
	}

	/**
	 * The strings of a list.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function texts( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( array( self::class, 'text' ), $value ),
				static function ( string $text ): bool {
					return '' !== $text;
				}
			)
		);
	}

	/**
	 * The object members of a list.
	 *
	 * @param mixed $value
	 * @return array<int, array<string, mixed>>
	 */
	private static function list_of( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}
}
