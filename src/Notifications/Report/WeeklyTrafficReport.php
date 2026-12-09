<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Compat\Time;

defined( 'ABSPATH' ) || exit;

/**
 * The traffic report of the `report.traffic` event (daily, weekly or monthly): the period's
 * figures compared with the period before it. {@see self::summary()} builds them in the event's
 * own contract (typed fields, spec D2: the panel's copy says the same; a figure the source
 * cannot answer is left out and its block hidden), {@see self::facts()} reads an event's data
 * and {@see self::template()} words it.
 *
 * @phpstan-import-type Data from WeeklyTrafficData
 */
class WeeklyTrafficReport {

	/** Rows of a ranked section; {@see ReportGraphics} fills the map from as many country rows. */
	public const TOP = 5;

	/**
	 * Named countries before the Other row, in the summary and in the email's table (the design
	 * draws four and Other); {@see ReportGraphics} fills the map from as many rows.
	 */
	public const COUNTRIES = 4;

	/** The client types of {@see WeeklyTrafficData} as the facts name them. */
	private const CLIENT_TYPES = array(
		WeeklyTrafficData::CLIENT_BROWSERS     => 'people',
		WeeklyTrafficData::CLIENT_AI           => 'ai_crawlers',
		WeeklyTrafficData::CLIENT_SEARCH       => 'verified_bots',
		WeeklyTrafficData::CLIENT_OTHER_BOTS   => 'verified_bots',
		WeeklyTrafficData::CLIENT_UNKNOWN_BOTS => 'unverified_bots',
	);

	/** The card series of {@see WeeklyTrafficData} and the contract fields that carry them. */
	private const SERIES = array(
		'hourly_visitors' => 'hourly_visitors',
		'bytes_series'    => 'bytes_series',
		'blocked_series'  => 'blocked_series',
		'cache_series'    => 'cache_permille_series',
		'response_series' => 'response_ms_series',
	);

	/** The four rows of the design, in their display order. */
	private const CLIENT_TYPE_ORDER = array( 'people', 'verified_bots', 'ai_crawlers', 'unverified_bots' );

	/** @var WeeklyTrafficData */
	private $data;

	public function __construct( WeeklyTrafficData $data ) {
		$this->data = $data;
	}

	/**
	 * The facts of the document: the event's data, which is the contract itself.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return $data;
	}

	/**
	 * The event facts as the `weekly-report` template reads them.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$frequency = (string) ( $facts['frequency'] ?? 'weekly' );
		$start     = ReportFacts::timestamp( $facts['period_start'] ?? null );
		$period    = ReportFormat::period(
			$frequency,
			$start,
			ReportFacts::timestamp( $facts['period_end'] ?? null )
		);
		$heading   = sprintf( self::frequency_title( $frequency ), $period );
		$total     = (int) ( $facts['requests']['current'] ?? 0 );
		$kpis      = array(
			'requests'         => ReportFacts::template_figure( $facts['requests'] ?? null ),
			'blocked_requests' => ReportFacts::template_figure( $facts['blocked'] ?? null ),
		);
		if ( isset( $facts['visitors'] ) ) {
			$kpis['visitors'] = ReportFacts::template_figure( $facts['visitors'] );
		}
		if ( isset( $facts['bytes'] ) ) {
			$kpis['bandwidth'] = ReportFacts::template_figure( $facts['bytes'] );
		}
		if ( isset( $facts['cache_permille'] ) ) {
			$kpis['cache_ratio'] = self::cache_figure( (int) $facts['cache_permille'], isset( $facts['cache_permille_previous'] ) ? (int) $facts['cache_permille_previous'] : null );
		}
		if ( isset( $facts['response_ms']['current'] ) ) {
			$current  = (int) $facts['response_ms']['current'];
			$previous = isset( $facts['response_ms']['previous'] ) ? (int) $facts['response_ms']['previous'] : null;
			$response = array( 'value' => $current );
			if ( null !== $previous ) {
				$response['change_text'] = self::milliseconds( abs( $current - $previous ) );
				if ( $current !== $previous ) {
					$response['trend'] = $current > $previous ? 'up' : 'down';
				}
			}
			$kpis['response_time'] = $response;
		}

		$daily = array();
		foreach ( ReportFacts::rows( $facts, 'days' ) as $day ) {
			$date = ReportFacts::timestamp( $day['date'] ?? null );
			$row  = array(
				'day'      => ReportFormat::weekday( $date ),
				'date'     => gmdate( 'j', $date ),
				// Monday 0 … Sunday 6: the column of the day in the monthly calendar.
				'weekday'  => (int) gmdate( 'N', $date ) - 1,
				'label'    => self::utc_date( _x( 'M j', 'email day format', 'durabl' ), $date ),
				'requests' => (int) ( $day['requests'] ?? 0 ),
			);
			if ( isset( $day['visitors'] ) ) {
				$row['visitors'] = (int) $day['visitors'];
			}
			$daily[] = $row;
		}

		// No page load column: the design's Top pages has none (`load_ms` stays in the data).
		$pages = array();
		foreach ( ReportFacts::rows( $facts, 'top_pages' ) as $page ) {
			$pages[] = array(
				'path'     => (string) ( $page['path'] ?? '' ),
				'requests' => (int) ( $page['views'] ?? 0 ),
			);
		}

		// Four named countries and Other, as the design draws it: a row past the fourth is counted in Other.
		$countries = array();
		$other     = (int) ( $facts['other_requests'] ?? 0 );
		foreach ( ReportFacts::rows( $facts, 'countries' ) as $index => $country ) {
			$requests = (int) ( $country['requests'] ?? 0 );
			if ( $index >= self::COUNTRIES ) {
				$other += $requests;
				continue;
			}
			$code        = strtoupper( (string) ( $country['country'] ?? '' ) );
			$countries[] = array(
				'country_code' => $code,
				'country'      => ReportFormat::country( $code ),
				'requests'     => $requests,
				'share'        => $total > 0 ? (int) round( $requests * 100 / $total ) : 0,
			);
		}
		if ( $other > 0 ) {
			$countries[] = array(
				'country_code' => '',
				'country'      => '',
				'requests'     => $other,
				'share'        => $total > 0 ? (int) round( $other * 100 / $total ) : 0,
			);
		}

		$visitor_types = array();
		foreach ( ReportFacts::rows( $facts, 'visitor_types' ) as $client ) {
			$requests        = (int) ( $client['requests'] ?? 0 );
			$visitor_types[] = array(
				'type'     => (string) ( $client['type'] ?? '' ),
				'requests' => $requests,
				'share'    => $total > 0 ? (int) round( $requests * 100 / $total ) : 0,
			);
		}

		return array(
			'site'                  => (string) ( $facts['site_name'] ?? ReportLinks::host() ),
			'site_host'             => ReportLinks::host(),
			'period'                => $period,
			'subject'               => sprintf( self::subject( $frequency ), ReportLinks::host(), $period ),
			'heading'               => $heading,
			'intro'                 => self::intro( $frequency ),
			'footer_reason'         => ReportLinks::report_footer(),
			'hourly_chart_subtitle' => self::hourly_subtitle( $frequency, $start ),
			'kpis'                  => $kpis,
			'daily'                 => 'daily' === $frequency ? array() : $daily,
			'hourly'                => array_map( 'intval', is_array( $facts['hourly'] ?? null ) ? $facts['hourly'] : array() ),
			'top_pages'             => $pages,
			'top_countries'         => $countries,
			'top_referrers'         => ReportFacts::rows( $facts, 'referrers' ),
			'visitors_bots'         => $visitor_types,
			'traffic_url'           => ReportLinks::page( ReportLinks::ANALYTICS ),
			'settings_url'          => ReportLinks::notifications(),
			'top_pages_url'         => ReportLinks::page( ReportLinks::ANALYTICS, 'realtime' ),
			'top_referrers_url'     => ReportLinks::page( ReportLinks::ANALYTICS, 'realtime' ),
			'manage_url'            => ReportLinks::notifications(),
		);
	}

	private static function frequency_title( string $frequency ): string {
		switch ( $frequency ) {
			case 'daily':
				/* translators: %s: the report period. */
				return __( 'Daily report for %s', 'durabl' );
			case 'monthly':
				/* translators: %s: the report period. */
				return __( 'Monthly report for %s', 'durabl' );
			default:
				/* translators: %s: the report period. */
				return __( 'Weekly report for %s', 'durabl' );
		}
	}

	private static function hourly_subtitle( string $frequency, int $start ): string {
		switch ( $frequency ) {
			case 'daily':
				return sprintf(
					/* translators: %s: the reported day, e.g. "Nov 9". */
					__( 'Requests per hour on %s, UTC', 'durabl' ),
					self::utc_date( _x( 'M j', 'email day format', 'durabl' ), $start )
				);
			default:
				return __( 'Average requests by hour.', 'durabl' );
		}
	}

	/**
	 * The figures of the period `[$from, $until)` compared with the previous calendar period
	 * `[$previous_from, $previous_until)`, or null when there is nothing to report: the traffic
	 * figures are not available, or neither period saw a request. A previous period past its
	 * source's retention at `$now` is not compared ({@see ReportRetention}).
	 *
	 * @param int      $from           Start of the period (Unix time, inclusive).
	 * @param int      $until          End of the period (Unix time, exclusive).
	 * @param int      $previous_from  Start of the previous calendar period.
	 * @param int      $previous_until End of the previous calendar period.
	 * @param int|null $now            The time of the read; null is the current time.
	 * @return array<string,mixed>|null
	 */
	public function summary( int $from, int $until, int $previous_from, int $previous_until, ?int $now = null ): ?array {
		$data = $this->data->collect( $from, $until, $previous_from, $previous_until, $now );
		if ( null === $data || ( 0 === $data['requests'][0] && 0 === (int) $data['requests'][1] ) ) {
			return null;
		}

		return self::period_facts( $data );
	}

	/**
	 * The figures of the period in the event contract: each against the period before, and
	 * the rows of each table the source answers. An unknown figure is left out (no null).
	 *
	 * @phpstan-param Data $data
	 * @return array<string,mixed>
	 */
	private static function period_facts( array $data ): array {
		$total = $data['requests'][0];

		$days = array();
		foreach ( $data['days'] as list( $start, $count, $visitors ) ) {
			$days[] = array(
				'date'     => ReportFacts::mysql( $start ),
				'requests' => $count,
			) + ( null === $visitors ? array() : array( 'visitors' => $visitors ) );
		}

		$pages = array();
		foreach ( array_slice( $data['pages'] ?? array(), 0, self::TOP ) as list( $path, $views ) ) {
			$pages[] = array(
				'path'  => (string) $path,
				'views' => (int) $views,
			) + ( isset( $data['page_times'][ $path ] ) ? array( 'load_ms' => (int) round( $data['page_times'][ $path ][0] ) ) : array() );
		}

		$countries = array();
		$other     = 0;
		if ( null !== $data['countries'] && $total > 0 ) {
			$named = 0;
			foreach ( array_slice( $data['countries'], 0, self::COUNTRIES ) as list( $code, $count ) ) {
				$named      += $count;
				$countries[] = array(
					'country'  => strtoupper( (string) $code ),
					'requests' => (int) $count,
				);
			}
			$other = array() !== $countries && $total > $named ? $total - $named : 0;
		}

		$referrers = array();
		foreach ( array_slice( $data['referrers'] ?? array(), 0, self::TOP ) as list( $host, $visits ) ) {
			$referrers[] = array(
				'host'   => (string) $host,
				'visits' => (int) $visits,
			);
		}

		$visitor_types = array();
		if ( null !== $data['clients'] && $total > 0 ) {
			$counts = array_fill_keys( self::CLIENT_TYPE_ORDER, 0 );
			foreach ( self::CLIENT_TYPES as $client => $type ) {
				$counts[ $type ] += $data['clients'][ $client ] ?? 0;
			}
			foreach ( self::CLIENT_TYPE_ORDER as $type ) {
				if ( $counts[ $type ] > 0 ) {
					$visitor_types[] = array(
						'type'     => $type,
						'requests' => $counts[ $type ],
					);
				}
			}
		}

		$responses = null;
		if ( null !== $data['statuses'] && array_sum( $data['statuses'] ) > 0 ) {
			$responses = array();
			foreach ( WeeklyTrafficData::STATUS_CLASSES as $class ) {
				$responses[ $class ] = $data['statuses'][ $class ] ?? 0;
			}
		}

		$times = $data['page_times'];
		uasort(
			$times,
			static function ( array $a, array $b ): int {
				return $b[0] <=> $a[0];
			}
		);
		$slowest = array();
		foreach ( array_slice( $times, 0, self::TOP, true ) as $path => $time ) {
			$slowest[] = array(
				'path'    => (string) $path,
				'load_ms' => (int) round( $time[0] ),
			);
		}

		$facts = array(
			'requests'      => ReportFacts::wire_comparison( $data['requests'][0], $data['requests'][1] ),
			'bytes'         => ReportFacts::wire_comparison( $data['bytes'][0], $data['bytes'][1] ),
			'days'          => $days,
			'top_pages'     => $pages,
			'countries'     => $countries,
			'referrers'     => $referrers,
			'visitor_types' => $visitor_types,
			'slowest_pages' => $slowest,
		);
		if ( null !== $data['visitors'] ) {
			$facts['visitors'] = ReportFacts::wire_comparison( $data['visitors'][0], $data['visitors'][1] );
		}
		if ( array() !== $data['hourly'] ) {
			$facts['hourly'] = array_values( $data['hourly'] );
		}
		foreach ( self::SERIES as $key => $field ) {
			if ( null !== $data[ $key ] ) {
				$facts[ $field ] = $data[ $key ];
			}
		}
		if ( null !== $data['cache_ratio'] ) {
			// Per mille: the contract carries integers only.
			$facts['cache_permille'] = (int) round( $data['cache_ratio'] * 10 );
			if ( null !== $data['cache_ratio_previous'] ) {
				$facts['cache_permille_previous'] = (int) round( $data['cache_ratio_previous'] * 10 );
			}
		}
		if ( null !== $data['blocked'] ) {
			$facts['blocked'] = ReportFacts::wire_comparison( $data['blocked'][0], $data['blocked'][1] );
		}
		if ( null !== $data['response_time'] ) {
			$facts['response_ms'] = ReportFacts::wire_comparison( $data['response_time'][0], $data['response_time'][1] );
		}
		if ( $other > 0 ) {
			$facts['other_requests'] = $other;
		}
		if ( null !== $responses ) {
			$facts['responses'] = $responses;
		}

		return $facts;
	}

	/**
	 * The cache card: the share in percent and, with the previous period's share, its change in
	 * percentage points ("31%", up 3%), as the design draws it.
	 *
	 * @return array{value:int,change?:int,trend?:string}
	 */
	private static function cache_figure( int $permille, ?int $previous ): array {
		$figure = array( 'value' => (int) round( $permille / 10 ) );
		if ( null === $previous ) {
			return $figure;
		}
		$change = $figure['value'] - (int) round( $previous / 10 );
		if ( 0 !== $change ) {
			$figure['change'] = abs( $change );
			$figure['trend']  = $change > 0 ? 'up' : 'down';
		}

		return $figure;
	}

	/**
	 * The map and sparkline series the report declares for {@see ReportGraphics}.
	 *
	 * @param array<string,mixed> $facts
	 * @return array{map:bool,series:array<string,array<int,int>>}
	 */
	public static function graphics( array $facts ): array {
		$series = array(
			'sparkline_requests'  => self::card_series( $facts, 'requests' ),
			'sparkline_bytes'     => self::card_series( $facts, 'bytes_series' ),
			'sparkline_cache'     => self::card_series( $facts, 'cache_permille_series' ),
			'sparkline_blocked'   => self::card_series( $facts, 'blocked_series' ),
			'sparkline_page_load' => self::card_series( $facts, 'response_ms_series' ),
		);
		if ( isset( $facts['visitors'] ) ) {
			$series['sparkline_visitors'] = self::card_series( $facts, 'visitors' );
		}
		if ( ! isset( $facts['cache_permille'] ) ) {
			unset( $series['sparkline_cache'] );
		}
		if ( ! isset( $facts['blocked'] ) ) {
			unset( $series['sparkline_blocked'] );
		}
		if ( ! isset( $facts['response_ms']['current'] ) ) {
			unset( $series['sparkline_page_load'] );
		}

		return array(
			'map'    => array() !== ReportFacts::rows( $facts, 'countries' ),
			'series' => $series,
		);
	}

	/**
	 * The measured series of a stat card, current period only: the 24 UTC hours of a daily
	 * report, one point per UTC day of a weekly or monthly one. Requests read the hourly
	 * counts or the days, visitors the hourly visitors or every day's visitors, the other
	 * cards their own series field. Anything missing, malformed or of another length is no
	 * series, and the card has no line.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<int,int>
	 */
	public static function card_series( array $facts, string $card ): array {
		$daily = 'daily' === (string) ( $facts['frequency'] ?? '' );
		$size  = $daily ? 24 : ReportSeries::size( ReportFacts::timestamp( $facts['period_start'] ?? null ), ReportFacts::timestamp( $facts['period_end'] ?? null ) );
		if ( ! $daily && in_array( $card, array( 'requests', 'visitors' ), true ) ) {
			$values = array();
			foreach ( ReportFacts::rows( $facts, 'days' ) as $day ) {
				if ( ! isset( $day[ $card ] ) ) {
					return array();
				}
				$values[] = $day[ $card ];
			}
		} elseif ( 'requests' === $card ) {
			$values = $facts['hourly'] ?? null;
		} elseif ( 'visitors' === $card ) {
			$values = $facts['hourly_visitors'] ?? null;
		} else {
			$values = $facts[ $card ] ?? null;
		}

		return $size > 1 ? ReportSeries::integers( $values, $size ) : array();
	}

	/** The subject for the period the report covers. */
	private static function subject( string $frequency ): string {
		switch ( $frequency ) {
			case 'daily':
				/* translators: 1: the site's host, 2: the reported day. */
				return __( '[%1$s] Daily traffic report — %2$s', 'durabl' );
			case 'monthly':
				/* translators: 1: the site's host, 2: the reported month. */
				return __( '[%1$s] Monthly traffic report — %2$s', 'durabl' );
			default:
				/* translators: 1: the site's host, 2: the reported week. */
				return __( '[%1$s] Weekly traffic report — %2$s', 'durabl' );
		}
	}

	/** The intro sentence for the period the report covers, as the design words it. */
	private static function intro( string $frequency ): string {
		switch ( $frequency ) {
			case 'daily':
				return __( 'Overview of website traffic, performance and day-over-day trends', 'durabl' );
			case 'monthly':
				return __( 'Overview of website traffic, performance and month-over-month trends', 'durabl' );
			default:
				return __( 'Overview of website traffic, performance and week-over-week trends', 'durabl' );
		}
	}

	/** A UTC timestamp in a date format, with month names in the email's locale. */
	private static function utc_date( string $format, int $timestamp ): string {
		$date = Time::date( $format, $timestamp, new \DateTimeZone( 'UTC' ) );

		return is_string( $date ) ? $date : gmdate( $format, $timestamp );
	}

	private static function milliseconds( float $value ): string {
		return $value < 1000
			/* translators: %s: a duration in milliseconds. */
			? sprintf( __( '%s ms', 'durabl' ), number_format_i18n( $value ) )
			/* translators: %s: a duration in seconds. */
			: sprintf( __( '%s s', 'durabl' ), number_format_i18n( $value / 1000, 1 ) );
	}
}
