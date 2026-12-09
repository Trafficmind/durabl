<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Service\IpLocationService;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the city of an event's addresses (`city`, `region`, and `city_latitude`/`city_longitude` where
 * the contract has them) from {@see IpLocationService}, once the dispatcher has decided to send it.
 *
 * The addresses come from the event's side channel ({@see NotificationEvent::addresses()}), all of
 * one email in one lookup. A city is written only where the data already names the same country:
 * the country comes from the local database, the city from the panel's, and a location they
 * disagree on is shown as the country alone. The region is written beside a city only, and only for
 * {@see IpLocationService::REGION_COUNTRIES}; the coordinates only for an event that draws a pin.
 */
class EventLocations {

	/** The list fields whose items carry a city, per event. */
	private const LIST_FIELDS = array(
		EventCatalogue::LOGIN_SIGN_IN    => array( 'sessions', 'attempts' ),
		EventCatalogue::LOGIN_TWO_FACTOR => array( 'attempts' ),
	);

	/** @var IpLocationService */
	private $locations;

	public function __construct( IpLocationService $locations ) {
		$this->locations = $locations;
	}

	/**
	 * The event with the cities of its addresses filled; the event itself when it carries none, is a
	 * test, has no city in its contract or the lookup is not available.
	 */
	public function fill( NotificationEvent $event ): NotificationEvent {
		$addresses = $event->addresses();
		$contract  = EventCatalogue::data_contract( $event->id() );
		if ( array() === $addresses || $event->is_test() || ! array_key_exists( 'city', $contract ) || ! $this->locations->available() ) {
			return $event;
		}

		$found = $this->locations->locate( array_values( $addresses ) );
		if ( array() === $found ) {
			return $event;
		}

		$data        = $event->data();
		$coordinates = array_key_exists( 'city_latitude', $contract ) && array_key_exists( 'city_longitude', $contract );
		$lists       = self::LIST_FIELDS[ $event->id() ] ?? array();
		foreach ( $addresses as $path => $ip ) {
			$location = $found[ IpUtil::normalize( (string) $ip ) ] ?? null;
			if ( null === $location ) {
				continue;
			}

			if ( '' === $path ) {
				$data = self::placed( $data, $location, $coordinates );
				continue;
			}

			$parts = explode( '.', (string) $path );
			if ( 2 !== count( $parts ) || ! in_array( $parts[0], $lists, true ) || ! ctype_digit( $parts[1] ) ) {
				continue;
			}
			$index = (int) $parts[1];
			if ( ! isset( $data[ $parts[0] ][ $index ] ) || ! is_array( $data[ $parts[0] ][ $index ] ) ) {
				continue;
			}
			$item = $data[ $parts[0] ][ $index ];
			if ( ( $item['country'] ?? '' ) === $location['country'] ) {
				$item['city']                = $location['city'];
				$data[ $parts[0] ][ $index ] = $item;
			}
		}

		return $event->with_data( $data );
	}

	/**
	 * The event's own fields with the location written, when the countries agree.
	 *
	 * @param array<string,mixed>                                                                          $data
	 * @param array{country:string, city:string, region:string, latitude_e4:?int, longitude_e4:?int} $location
	 * @return array<string,mixed>
	 */
	private static function placed( array $data, array $location, bool $coordinates ): array {
		if ( ( $data['country'] ?? '' ) !== $location['country'] ) {
			return $data;
		}

		$data['city'] = $location['city'];
		if ( '' !== $location['region'] ) {
			$data['region'] = $location['region'];
		}
		if ( $coordinates && null !== $location['latitude_e4'] && null !== $location['longitude_e4'] ) {
			$data['city_latitude']  = $location['latitude_e4'];
			$data['city_longitude'] = $location['longitude_e4'];
		}

		return $data;
	}
}
