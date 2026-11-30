<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The clock this site keeps, sent to the panel as the `timeZone` query parameter.
 *
 * The panel buckets a chart's daily columns by it and answers UTC days without
 * one, so a site east of Greenwich would get columns beginning at its 2am under
 * an axis labelled with local dates — two halves of the same chart describing
 * different windows.
 *
 * **The site's zone, not the browser's.** WordPress shows admin screens on the
 * clock set in Settings → General, and a report about this site's traffic belongs
 * on the same one; an administrator reading it from another country is reading
 * about the site, not about their afternoon. That also keeps the answer derivable
 * in PHP, so nothing has to travel from the page to get it — the page is handed
 * the answer instead ({@see self::name()}), so its labels read the same clock.
 *
 * **Only on an authenticated call.** The unauthenticated routes — the GeoIP
 * databases, the signature catalogue, the proxy presets — serve the same bytes to
 * every installation and ask nothing about time; naming a zone on those would only
 * split one shared object into a variant per site for whatever caches the URL.
 * That is a property of the call rather than a list of routes to maintain: this
 * layer has been bitten by such a list before, see {@see PanelScope}.
 */
final class SiteTimeZone {

	/** The name the panel reads it under (`dto.ChartTimeZone`). */
	private const PARAM = 'timeZone';

	/**
	 * IANA names only, matching the panel's own gate: anything else is dropped rather
	 * than inlined into a URL the panel would reject anyway.
	 */
	private const NAME = '#^[A-Za-z][A-Za-z0-9+_-]*(?:/[A-Za-z0-9+_.-]+)*$#';

	/**
	 * The zone as a query fragment, empty when the site names none.
	 *
	 * @return array<string, string>
	 */
	public static function query(): array {
		$zone = self::name();

		return '' === $zone ? array() : array( self::PARAM => $zone );
	}

	/**
	 * The zone the panel is told, or `''` when it is told none and therefore buckets
	 * by UTC. Also what the admin screens label chart buckets in
	 * (`window.durabl.siteTimeZone`), so the date written under a column is
	 * read on the same clock the panel cut that column on — one answer for both
	 * halves, which is why both read it here.
	 *
	 * The option rather than `wp_timezone_string()`: that helper falls back to
	 * synthesising an offset (`+03:00`) for a site configured without a city, which
	 * is a string the panel would reject. The option holds the name or nothing.
	 *
	 * A site configured without a city keeps its clock in `gmt_offset` instead, and
	 * a whole-hour offset has an IANA name of its own: `Etc/GMT-3` is UTC+3, the
	 * sign inverted by POSIX convention. A fractional offset (`+05:30`) has none and
	 * is dropped, as is a zero offset, which is UTC — what both sides assume anyway.
	 *
	 * On a network this is the blog the request is being served for, the same one
	 * {@see PanelScope} takes `site_url()` from.
	 */
	public static function name(): string {
		$zone = trim( (string) get_option( 'timezone_string', '' ) );

		if ( '' === $zone ) {
			return self::from_offset( (float) get_option( 'gmt_offset', 0 ) );
		}

		return 1 === preg_match( self::NAME, $zone ) ? $zone : '';
	}

	/**
	 * `Etc/GMT∓N` for a whole-hour offset inside the range tzdata names
	 * (`Etc/GMT-14` … `Etc/GMT+12`), `''` otherwise.
	 *
	 * @param float $hours offset from UTC in hours, east positive.
	 */
	private static function from_offset( float $hours ): string {
		if ( 0.0 === $hours || 0.0 !== fmod( $hours, 1.0 ) || $hours < -12 || $hours > 14 ) {
			return '';
		}

		$whole = (int) $hours;

		return sprintf( 'Etc/GMT%s%d', $whole > 0 ? '-' : '+', abs( $whole ) );
	}
}
