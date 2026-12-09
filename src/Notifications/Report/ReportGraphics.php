<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Graphics\EmailGraphics;

defined( 'ABSPATH' ) || exit;

/**
 * The images of the scheduled reports and the sign-in alert, built beside the event and never put
 * in its `data`: the reports' country maps and stat-card sparklines, and the sign-in's map — zoomed
 * to its country with a pin on the city ({@see EmailGraphics::focus_map()}), or the world map with
 * the country highlighted when the focus map cannot be drawn.
 *
 * Only the slots the report declares through its `graphics()` method are drawn: a card that
 * is not in the email gets no line, and a country table that is not in the email gets no map.
 * The map fills only the countries the email's table shows: of the rows the table shows, those
 * whose code is a valid ISO 3166-1 alpha-2 code, in the order of the data. That is the panel's
 * rule, so both copies of a report show the same map whenever their tables show the same rows;
 * both traffic tables stop at {@see WeeklyTrafficReport::COUNTRIES} named rows and Other.
 * A sparkline is drawn only for a card with a measured series.
 *
 * Sparklines are drawn only here, and only for the two report events, which the hourly cron
 * sends. Nothing is thrown: a failure means no image.
 *
 * @phpstan-import-type Image from EmailGraphics
 */
class ReportGraphics {

	/**
	 * Per report event: the country list of its data, the figure the map is filled by, and how
	 * many leading rows the email's table shows (null: all of them). The map fills only the
	 * countries the table shows.
	 */
	private const MAP_ROWS = array(
		EventCatalogue::REPORT_FIREWALL => array( 'top_countries', 'blocks', null ),
		EventCatalogue::REPORT_TRAFFIC  => array( 'countries', 'requests', WeeklyTrafficReport::COUNTRIES ),
	);

	private const ADAPTERS = array(
		EventCatalogue::REPORT_FIREWALL => FirewallActivityReport::class,
		EventCatalogue::REPORT_TRAFFIC  => WeeklyTrafficReport::class,
	);

	private const COUNTRY_PATTERN = '/^[A-Z]{2}$/D';

	/** @var EmailGraphics */
	private $graphics;

	public function __construct( EmailGraphics $graphics ) {
		$this->graphics = $graphics;
	}

	/**
	 * The images of an event's email by slot; an empty array for an event without graphics,
	 * or when no image could be drawn.
	 *
	 * @param array<string,mixed> $data The event's data.
	 * @return array<string, Image>
	 */
	public function for_event( string $event_id, array $data ): array {
		if ( EventCatalogue::LOGIN_SIGN_IN === $event_id ) {
			$country = $data['country'] ?? null;
			if ( ! is_string( $country ) || 1 !== preg_match( self::COUNTRY_PATTERN, $country ) ) {
				return array();
			}

			try {
				$map = $this->graphics->focus_map( $country, $data['city_latitude'] ?? null, $data['city_longitude'] ?? null )
					?? $this->graphics->highlight_map( $country );
			} catch ( \Throwable $throwable ) {
				return array();
			}

			return null !== $map ? array( EmailGraphics::MAP_SLOT => $map ) : array();
		}

		if ( ! isset( self::MAP_ROWS[ $event_id ] ) ) {
			return array();
		}

		try {
			$class       = self::ADAPTERS[ $event_id ];
			$declaration = $class::graphics( $class::facts( $data ) );

			$images = array();
			if ( ! empty( $declaration['map'] ) ) {
				list( $list, $figure, $shown ) = self::MAP_ROWS[ $event_id ];
				$rows                          = $data[ $list ] ?? null;
				$entries                       = self::country_values( is_array( $rows ) && null !== $shown ? array_slice( $rows, 0, $shown ) : $rows, $figure );
				$map                           = array() !== $entries ? $this->graphics->choropleth_map( $entries ) : null;
				if ( null !== $map ) {
					$images[ EmailGraphics::MAP_SLOT ] = $map;
				}
			}

			foreach ( (array) ( $declaration['series'] ?? array() ) as $slot => $values ) {
				$series = self::integer_series( $values );
				if ( null === $series || isset( $images[ $slot ] ) ) {
					continue;
				}
				$sparkline = $this->graphics->sparkline( $slot, $series );
				if ( null !== $sparkline ) {
					$images[ $slot ] = $sparkline;
				}
			}

			return $images;
		} catch ( \Throwable $throwable ) {
			return array();
		}
	}

	/**
	 * A card's series with enough points to draw, or null.
	 *
	 * @param mixed $series
	 * @return array<int,int>|null
	 */
	private static function integer_series( $series ): ?array {
		$series = ReportSeries::integers( $series );

		return count( $series ) < 2 ? null : $series;
	}

	/**
	 * The `{country, value}` entries of the map: each row whose code is valid, in the order
	 * of the data, with its figure (0 when the row has none). The facade checks the values.
	 *
	 * @param mixed $rows
	 * @return array<int, array{country: string, value: mixed}>
	 */
	private static function country_values( $rows, string $figure ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$entries = array();
		foreach ( $rows as $row ) {
			$country = is_array( $row ) ? ( $row['country'] ?? null ) : null;
			if ( ! is_string( $country ) || 1 !== preg_match( self::COUNTRY_PATTERN, $country ) ) {
				continue;
			}
			$entries[] = array(
				'country' => $country,
				'value'   => $row[ $figure ] ?? 0,
			);
		}

		return $entries;
	}
}
