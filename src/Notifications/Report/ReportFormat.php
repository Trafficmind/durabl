<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Ip\AsnResolver;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * How report values read: figures, changes against the previous period, UTC
 * times, durations, sizes, countries and block reasons.
 *
 * Every time in a report is UTC and says so, since a report may be read by a
 * recipient in any time zone and the platform renders it with no idea of the
 * site's.
 */
final class ReportFormat {

	public static function number( int $value ): string {
		return number_format_i18n( $value );
	}

	/**
	 * A count as prose writes it: a word from one to nine ("five"), digits above
	 * ({@see self::number()}). At the start of a sentence the word is capitalised
	 * ("Five"). The panel's `wpReportCountWord` writes the same words.
	 */
	public static function count_word( int $count, bool $sentence_start = false ): string {
		if ( $sentence_start ) {
			$words = array(
				1 => _x( 'One', 'a count written as a word at the start of a sentence', 'durabl' ),
				2 => _x( 'Two', 'a count written as a word at the start of a sentence', 'durabl' ),
				3 => _x( 'Three', 'a count written as a word at the start of a sentence', 'durabl' ),
				4 => _x( 'Four', 'a count written as a word at the start of a sentence', 'durabl' ),
				5 => _x( 'Five', 'a count written as a word at the start of a sentence', 'durabl' ),
				6 => _x( 'Six', 'a count written as a word at the start of a sentence', 'durabl' ),
				7 => _x( 'Seven', 'a count written as a word at the start of a sentence', 'durabl' ),
				8 => _x( 'Eight', 'a count written as a word at the start of a sentence', 'durabl' ),
				9 => _x( 'Nine', 'a count written as a word at the start of a sentence', 'durabl' ),
			);
		} else {
			$words = array(
				1 => _x( 'one', 'a count written as a word in a sentence', 'durabl' ),
				2 => _x( 'two', 'a count written as a word in a sentence', 'durabl' ),
				3 => _x( 'three', 'a count written as a word in a sentence', 'durabl' ),
				4 => _x( 'four', 'a count written as a word in a sentence', 'durabl' ),
				5 => _x( 'five', 'a count written as a word in a sentence', 'durabl' ),
				6 => _x( 'six', 'a count written as a word in a sentence', 'durabl' ),
				7 => _x( 'seven', 'a count written as a word in a sentence', 'durabl' ),
				8 => _x( 'eight', 'a count written as a word in a sentence', 'durabl' ),
				9 => _x( 'nine', 'a count written as a word in a sentence', 'durabl' ),
			);
		}

		return $words[ $count ] ?? self::number( $count );
	}

	/**
	 * A name for a subject line (a login or a blocklist): at most 60 characters, a longer one
	 * cut to 59 and ended with "…". The panel cuts its copy the same way.
	 */
	public static function subject_name( string $name ): string {
		$name = trim( $name );
		if ( mb_strlen( $name, 'UTF-8' ) <= 60 ) {
			return $name;
		}

		return rtrim( mb_substr( $name, 0, 59, 'UTF-8' ), ' ' ) . '…';
	}

	/**
	 * The change from `$previous` to `$current` as a stat note and trend:
	 * `['18%', 'up']`. Without a previous figure there is no change to show.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function change( int $current, int $previous ): array {
		if ( $previous <= 0 ) {
			return array( '', '' );
		}

		$percent = (int) round( abs( $current - $previous ) * 100 / $previous );
		if ( 0 === $percent ) {
			return array( '0%', '' );
		}

		return $current > $previous
			? array( '+' . $percent . '%', 'up' )
			: array( '−' . $percent . '%', 'down' );
	}

	/**
	 * A full UTC time: "Nov 10, 2026, 06:36 UTC".
	 */
	public static function datetime( int $timestamp ): string {
		/* translators: date and time format of an email, see https://www.php.net/manual/datetime.format.php */
		return self::utc( _x( 'M j, Y, H:i', 'email date and time format', 'durabl' ), $timestamp ) . ' UTC';
	}

	/**
	 * A date: "Nov 9, 2026".
	 */
	public static function date( int $timestamp ): string {
		/* translators: date format of an email, see https://www.php.net/manual/datetime.format.php */
		return self::utc( _x( 'M j, Y', 'email date format', 'durabl' ), $timestamp );
	}

	/**
	 * A date without its year, for a sentence about the coming days: "Nov 18".
	 */
	public static function short_date( int $timestamp ): string {
		/* translators: day format of a week's first day when the year is shown once, see https://www.php.net/manual/datetime.format.php */
		return self::utc( _x( 'M j', 'email day format', 'durabl' ), $timestamp );
	}

	/**
	 * The UTC period a report covers (`[$start, $end)`), as its title names it: the day
	 * ("Nov 17, 2026"), the week ("Nov 9 – Nov 15, 2026", "Dec 28, 2026 – Jan 3, 2027") or
	 * the month ("November 2026").
	 */
	public static function period( string $frequency, int $start, int $end ): string {
		if ( 'monthly' === $frequency ) {
			/* translators: month and year format of a monthly report, see https://www.php.net/manual/datetime.format.php */
			return self::utc( _x( 'F Y', 'email month format', 'durabl' ), $start );
		}
		$last = max( $start, $end - DAY_IN_SECONDS );
		if ( 'weekly' !== $frequency || gmdate( 'Y-m-d', $start ) === gmdate( 'Y-m-d', $last ) ) {
			return self::date( $start );
		}

		return gmdate( 'Y', $start ) === gmdate( 'Y', $last )
			/* translators: day format of a week's first day when the year is shown once, see https://www.php.net/manual/datetime.format.php */
			? self::utc( _x( 'M j', 'email day format', 'durabl' ), $start ) . ' – ' . self::date( $last )
			: self::date( $start ) . ' – ' . self::date( $last );
	}

	/**
	 * The network an address belongs to as the event contract carries it: "AS13335 · Cloudflare,
	 * Inc.", or '' when the local ASN database does not know it. Filled by the producer, so both
	 * copies of an email name the same network (spec D2); at most 200 bytes.
	 */
	public static function network( string $ip ): string {
		$asn = '' === $ip ? array(
			'asn'          => 0,
			'organization' => '',
		) : AsnResolver::asn_for( $ip );
		if ( $asn['asn'] <= 0 ) {
			return '';
		}
		$number = 'AS' . $asn['asn'];

		return Utf8::cut( '' !== $asn['organization'] ? $number . ' · ' . $asn['organization'] : $number, 200 );
	}

	/**
	 * A short UTC time for a table whose header says UTC: "Nov 10, 06:12".
	 */
	public static function short_datetime( int $timestamp ): string {
		/* translators: short date and time format of an email table, see https://www.php.net/manual/datetime.format.php */
		return self::utc( _x( 'M j, H:i', 'email short date and time format', 'durabl' ), $timestamp );
	}

	/**
	 * A short weekday name of a UTC day: "Mon".
	 */
	public static function weekday( int $timestamp ): string {
		return self::utc( 'D', $timestamp );
	}

	/**
	 * A UTC timestamp in a date format, with month and weekday names in the current locale
	 * (the email's, inside {@see \Durabl\Plugin\Notifications\InstallationLocale::run()}).
	 */
	private static function utc( string $format, int $timestamp ): string {
		$date = Time::date( $format, $timestamp, new \DateTimeZone( 'UTC' ) );

		return is_string( $date ) ? $date : gmdate( $format, $timestamp );
	}

	/**
	 * A time of day for a table whose header says UTC: "06:36".
	 */
	public static function time( int $timestamp ): string {
		return gmdate( 'H:i', $timestamp );
	}

	/**
	 * A stored UTC `Y-m-d H:i:s` value as a timestamp, or 0 when it does not parse.
	 */
	public static function utc_timestamp( string $mysql ): int {
		$timestamp = strtotime( $mysql . ' UTC' );

		return false === $timestamp ? 0 : $timestamp;
	}

	/**
	 * A duration in its largest whole unit: "4 hours", "30 minutes".
	 */
	public static function duration( int $seconds ): string {
		if ( $seconds >= DAY_IN_SECONDS && 0 === $seconds % DAY_IN_SECONDS ) {
			$days = intdiv( $seconds, DAY_IN_SECONDS );

			/* translators: %d: number of days. */
			return sprintf( _n( '%d day', '%d days', $days, 'durabl' ), $days );
		}
		if ( $seconds >= HOUR_IN_SECONDS && 0 === $seconds % HOUR_IN_SECONDS ) {
			$hours = intdiv( $seconds, HOUR_IN_SECONDS );

			/* translators: %d: number of hours. */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'durabl' ), $hours );
		}
		$minutes = max( 1, (int) round( $seconds / MINUTE_IN_SECONDS ) );

		/* translators: %d: number of minutes. */
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'durabl' ), $minutes );
	}

	/** "Chrome on Windows" from the parsed families, either alone when the other is unknown, '' with neither. */
	public static function device( string $browser, string $os ): string {
		if ( '' !== $browser && '' !== $os ) {
			/* translators: 1: browser, 2: operating system. */
			return sprintf( __( '%1$s on %2$s', 'durabl' ), $browser, $os );
		}

		return '' !== $browser ? $browser : $os;
	}

	/**
	 * A size: "3.4 GB".
	 */
	public static function bytes( int $bytes ): string {
		return (string) size_format( $bytes, $bytes >= 1024 * 1024 ? 1 : 0 );
	}

	/**
	 * The short form of a country cell's text: the country's ISO 3166-1 alpha-2 code ("DE"), or '' when the
	 * text is not that country's name — in English or the site's language — such as a city line, or is the
	 * code already (no `intl`).
	 */
	public static function short_country( string $code, string $name ): string {
		$code = strtoupper( trim( $code ) );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/D', $code ) || $code === $name ) {
			return '';
		}
		$names = array( self::country( $code ) );
		if ( function_exists( 'get_locale' ) ) {
			$names[] = self::country( $code, (string) get_locale() );
		}

		return in_array( $name, $names, true ) ? $code : '';
	}

	/**
	 * Where an address is, as both copies of an email write it (`contract/plugin-notification/`,
	 * "Location of an address"): the city, the region and the country's English name joined with
	 * ", ", each left out when empty, and '' without a country. A table cell passes no region.
	 */
	public static function location( string $country, string $city = '', string $region = '' ): string {
		return self::place( self::country( $country ), $city, $region );
	}

	/**
	 * A country's name with the city and region before it, joined with ", " and each left out when
	 * empty; '' without the name. For a name in another locale than {@see self::location()}'s.
	 */
	public static function place( string $country_name, string $city = '', string $region = '' ): string {
		if ( '' === $country_name ) {
			return '';
		}

		$parts = array();
		foreach ( array( $city, $region, $country_name ) as $part ) {
			if ( '' !== trim( $part ) ) {
				$parts[] = trim( $part );
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * A country's name from its ISO code in `$locale` (English by default), the code
	 * itself when the name is not known, and '' for no code. Hong Kong reads as the
	 * design names it ("Hong Kong", not intl's "Hong Kong SAR China"), translated.
	 */
	public static function country( string $code, string $locale = 'en' ): string {
		$code = strtoupper( trim( $code ) );
		if ( '' === $code ) {
			return '';
		}
		if ( 'HK' === $code ) {
			return __( 'Hong Kong', 'durabl' );
		}
		if ( class_exists( '\Locale' ) ) {
			$name = \Locale::getDisplayRegion( 'und-' . $code, $locale );
			if ( is_string( $name ) && '' !== $name && strtoupper( $name ) !== $code ) {
				return $name;
			}
		}

		return $code;
	}

	/**
	 * What made the firewall refuse a request, from its logged system type.
	 * An id-shaped type without a label reads as "Firewall rule"; any other
	 * value is taken to be a label already.
	 */
	public static function block_reason( string $system_type ): string {
		$labels = self::block_reason_labels();
		if ( isset( $labels[ $system_type ] ) ) {
			return $labels[ $system_type ];
		}

		return 1 === preg_match( '/^[a-z0-9_]+$/', $system_type ) ? __( 'Firewall rule', 'durabl' ) : $system_type;
	}

	/**
	 * The system types block_reason() labels (contract/plugin-notification/firewall-layers.json).
	 *
	 * @return string[]
	 */
	public static function block_reason_ids(): array {
		return array_keys( self::block_reason_labels() );
	}

	/**
	 * Labels by system type.
	 *
	 * @return array<string,string>
	 */
	private static function block_reason_labels(): array {
		return array(
			RequestLogType::SYSTEM_TYPE_CORAZA_WAF         => __( 'OWASP rules', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_IP        => __( 'IP address rule', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_COUNTRY   => __( 'Country rule', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE => __( 'Custom rule', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT => __( 'Rate limiting', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER => __( 'AI crawler blocking', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_LOGIN_LIMIT => __( 'Brute force protection', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_MISSING_HEADERS => __( 'Missing headers', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_RECAPTCHA => __( 'reCAPTCHA', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_CHALLENGE          => __( 'Global challenge', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_IP    => __( 'IP address challenge', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_COUNTRY => __( 'Country challenge', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE => __( 'Custom rule challenge', 'durabl' ),
			RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT => __( 'Rate limiting challenge', 'durabl' ),
			// Layers only the edge reports (the panel's system types).
			'block_by_bot_detection'                       => __( 'AI Bot Detection', 'durabl' ),
			'rate_limit_by_bot_detection'                  => __( 'AI Bot Detection rate limit', 'durabl' ),
			'block_by_global_ban'                          => __( 'Global ban list', 'durabl' ),
			'block_by_waf_autoban'                         => __( 'Automatic ban', 'durabl' ),
			'block_by_subnet'                              => __( 'Subnet rule', 'durabl' ),
			'block_by_coraza_waf_bot'                      => __( 'Bot rules', 'durabl' ),
			'block_by_ai_bot'                              => __( 'AI bot blocking', 'durabl' ),
			'rate_limit'                                   => __( 'Rate limiting', 'durabl' ),
		);
	}
}
