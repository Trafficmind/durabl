import dayjs from './dayjs';
import { __, sprintf, getLocale, toUtcDate } from 'lib/i18n';

/** What an absent or unreadable timestamp renders as. */
export const EM_DASH = '—';

// "Oct 5, 2026, 09:14:32" in the UI language, on a 24-hour clock.
const DATE_TIME_STAMP = {
	month: 'short',
	day: 'numeric',
	year: 'numeric',
	hour: '2-digit',
	minute: '2-digit',
	second: '2-digit',
	hourCycle: 'h23',
};

// The same to the minute: "Sep 29, 2026, 10:42" (`Intl` reads an undefined
// field as absent).
const DATE_TIME_MINUTES = { ...DATE_TIME_STAMP, second: undefined };

/**
 * A timestamp outside a chart as the newer designs print it — "Oct 5, 2026,
 * 09:14:32" in the UI language, on a 24-hour clock and the reader's own zone
 * (every log and table), or to the minute with `seconds: false` (Login
 * Security → Activity, Tools → Database and Site Information). `timeZone`
 * prints it on another zone's clock instead of the reader's — SSL/TLS →
 * Health's check time, in UTC with the zone named beside it.
 *
 * Read through {@see toUtcDate}, not handed to dayjs raw, and that is the point
 * of the helper rather than a detail of it. This plugin's own tables store UTC
 * without saying so — `gmdate( 'Y-m-d H:i:s' )`, `current_time( 'mysql', true )`
 * — and dayjs reads a zone-less string as *local*, so such rows were once shown
 * shifted by the reader's offset. Timestamps from the panel carry a `Z` and were
 * always right, which is why the two looked identical until they did not.
 *
 * @param {string|number|Date} value              timestamp, with or without a zone.
 * @param {Object}             [options]
 * @param {boolean}            [options.seconds]  false: no seconds ("Sep 29, 2026, 10:42")
 * @param {string}             [options.timeZone] an IANA zone to print it in ('UTC')
 * @return {string} the text to show, or an em dash when there is nothing to show.
 */
export function formatDateTimeStamp(
	value,
	{ seconds = true, timeZone } = {}
) {
	const date = value ? toUtcDate( value ) : null;

	return date && ! Number.isNaN( date.getTime() )
		? new Intl.DateTimeFormat( getLocale(), {
				...( seconds ? DATE_TIME_STAMP : DATE_TIME_MINUTES ),
				...( timeZone ? { timeZone } : {} ),
		  } ).format( date )
		: EM_DASH;
}

// The UTC offset an ISO 8601 timestamp ends with ("+03:00", "-05:00", "Z").
const TRAILING_OFFSET = /(?:Z|([+-])(\d{2}):?(\d{2}))$/i;

/**
 * A timestamp on the clock of whoever wrote it, not the reader's: the
 * wall-clock time its own offset names. "2026-11-05T07:28:22+00:00" prints as
 * "Nov 5, 2026, 07:28:22" wherever the reader is, where
 * {@see formatDateTimeStamp} would move it to the reader's zone — Tools → Site
 * Information's Server time, which is a reading of the server's clock and is
 * labelled with the server's offset. A timestamp with no offset is UTC, as
 * {@see toUtcDate} reads it.
 *
 * The instant is moved by the offset and printed in UTC rather than handing
 * `Intl` the offset as a zone: offset zones ("+03:00") are recent in `Intl`,
 * UTC is everywhere.
 *
 * @param {string}  value             timestamp, with or without an offset.
 * @param {Object}  [options]
 * @param {boolean} [options.seconds] false: no seconds ("Nov 5, 2026, 07:28")
 * @return {string} the text to show, or an em dash when there is nothing to show.
 */
export function formatSourceClockStamp( value, { seconds = true } = {} ) {
	const date = value ? toUtcDate( value ) : null;
	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return EM_DASH;
	}

	const offset =
		'string' === typeof value ? TRAILING_OFFSET.exec( value.trim() ) : null;
	const minutes =
		offset && offset[ 1 ]
			? ( '-' === offset[ 1 ] ? -1 : 1 ) *
			  ( Number( offset[ 2 ] ) * 60 + Number( offset[ 3 ] ) )
			: 0;

	return new Intl.DateTimeFormat( getLocale(), {
		...( seconds ? DATE_TIME_STAMP : DATE_TIME_MINUTES ),
		timeZone: 'UTC',
	} ).format( new Date( date.getTime() + minutes * 60000 ) );
}

// "18:40" in the UI language, on a 24-hour clock.
const TIME_OF_DAY = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };

// The same with seconds: "13:42:07".
const TIME_OF_DAY_SECONDS = { ...TIME_OF_DAY, second: '2-digit' };

/**
 * A time of day alone as the newer designs print it — "18:40", "09:00" — in the
 * UI language, on a 24-hour clock and the reader's own zone: the clock half of
 * {@see formatDayTimeStamp}, Tools → Database's schedule hours and Whois'
 * check time; with `seconds: true` "13:42:07" (Dashboard → Firewall events).
 * Read through {@see toUtcDate}, like the others.
 *
 * @param {string|number|Date} value             timestamp, with or without a zone, or a local `Date`.
 * @param {Object}             [options]
 * @param {boolean}            [options.seconds] true: with seconds ("13:42:07")
 * @return {string} the text to show, or an em dash when there is nothing to show.
 */
export function formatTimeOfDay( value, { seconds = false } = {} ) {
	const date = value ? toUtcDate( value ) : null;

	return date && ! Number.isNaN( date.getTime() )
		? new Intl.DateTimeFormat(
				getLocale(),
				seconds ? TIME_OF_DAY_SECONDS : TIME_OF_DAY
		  ).format( date )
		: EM_DASH;
}

/**
 * A moment near now as the newer designs print it: "Today, 18:40" while it falls
 * on the reader's own today, otherwise {@see formatDateTimeStamp} to the minute
 * ("Sep 29, 2026, 10:42") — Login Security → Activity's Blocked until. Read
 * through {@see toUtcDate}, like the other two.
 *
 * @param {string|number|Date} value timestamp, with or without a zone.
 * @param {Date}               [now] the reader's now (a test's fixed one).
 * @return {string} the text to show, or an em dash when there is nothing to show.
 */
export function formatDayTimeStamp( value, now = new Date() ) {
	const date = value ? toUtcDate( value ) : null;
	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return EM_DASH;
	}

	if ( date.toDateString() !== now.toDateString() ) {
		return formatDateTimeStamp( value, { seconds: false } );
	}

	return sprintf(
		/* translators: %s: a time of day, e.g. "18:40". */
		__( 'Today, %s' ),
		formatTimeOfDay( date )
	);
}

// "Nov 19, 11:20": the date without its year, to the minute.
const DAY_TIME_THIS_YEAR = { ...DATE_TIME_MINUTES, year: undefined };

/**
 * A moment of the recent past as the newer designs print it: "Today, 09:42",
 * "Yesterday, 17:03", "Nov 19, 11:20" earlier this year, and the full date to
 * the minute before that ("Sep 29, 2025, 10:42") — Login Security → Activity →
 * Logged-in users' Logged in. All on the reader's own clock, read through
 * {@see toUtcDate} like the others.
 *
 * @param {string|number|Date} value timestamp, with or without a zone.
 * @param {Date}               [now] the reader's now (a test's fixed one).
 * @return {string} the text to show, or an em dash when there is nothing to show.
 */
export function formatRecentDayTime( value, now = new Date() ) {
	const date = value ? toUtcDate( value ) : null;
	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return EM_DASH;
	}

	const yesterday = new Date( now );
	yesterday.setDate( now.getDate() - 1 );

	if ( date.toDateString() === now.toDateString() ) {
		return sprintf(
			/* translators: %s: a time of day, e.g. "18:40". */
			__( 'Today, %s' ),
			formatTimeOfDay( date )
		);
	}
	if ( date.toDateString() === yesterday.toDateString() ) {
		return sprintf(
			/* translators: %s: a time of day, e.g. "17:03". */
			__( 'Yesterday, %s' ),
			formatTimeOfDay( date )
		);
	}
	if ( date.getFullYear() === now.getFullYear() ) {
		return new Intl.DateTimeFormat(
			getLocale(),
			DAY_TIME_THIS_YEAR
		).format( date );
	}

	return formatDateTimeStamp( value, { seconds: false } );
}

/**
 * The zone chart buckets are labelled in: the one the panel was told to cut its
 * daily buckets by (`Client\SiteTimeZone`, handed over as
 * `window.durabl.siteTimeZone`), or UTC when none was sent — which is what
 * the panel buckets by without one.
 *
 * The site's clock rather than the browser's, so the date written under a column
 * names the day the panel actually put in it. A site on Asia/Tokyo read from a
 * UTC browser gets its 6 Oct bucket as `2026-10-05T15:00:00Z`; labelled in the
 * browser's zone that column would read 05.10.
 *
 * Read per call rather than once at import, and checked before use: dayjs throws
 * on a zone the browser's `Intl` does not know, and a broken label is a better
 * failure than a broken chart.
 *
 * @return {string} an IANA zone name.
 */
export function chartTimeZone() {
	const zone = window.durabl?.siteTimeZone;

	if ( ! zone || typeof zone !== 'string' ) {
		return 'UTC';
	}

	try {
		Intl.DateTimeFormat( undefined, { timeZone: zone } );
		return zone;
	} catch {
		return 'UTC';
	}
}

/**
 * The one place a chart bucket becomes a label: how much of the date a point
 * spells out, by how wide its window is, on the clock the buckets were cut by
 * ({@see chartTimeZone}).
 *
 * The *full* shape, not the axis one. A chart point is keyed by this string —
 * Recharts groups categories by `name`, and two sibling comparisons here align
 * the first and last ticks by it — so a 7-day window labelled `DD.MM` would give
 * its four six-hour buckets one shared key and collapse them into a single
 * point. The axis shortens what it draws instead, at render time; see
 * {@see formatAxisTickLabel}.
 *
 * @param {string} value  bucket timestamp, as the backend returns it.
 * @param {string} period selected range key, e.g. '24h'.
 * @return {string} the label to key and show the point by.
 */
export function formatChartTime( value, period ) {
	return dayjs( value )
		.tz( chartTimeZone() )
		.format( CHART_FORMATS[ period ] ?? CHART_FORMATS.default );
}

/**
 * A daily chart's label for a calendar day the server already cut on the site's
 * clock (`YYYY-MM-DD`, no time): the 30-day window's `DD.MM`. Read as UTC, so no
 * zone moves it to the day before.
 *
 * @param {string} day `YYYY-MM-DD`.
 * @return {string} the label.
 */
export function formatChartDay( day ) {
	return dayjs.utc( day ).format( CHART_FORMATS[ '30d' ] );
}

// One entry per member of `AnalyticsPeriod::ANALYTICS_PERIODS`; a range with no
// entry reads as an intraday one, which is the safe side — a date-only label
// over intraday buckets repeats itself across the whole chart. Times are on a
// 24-hour clock, like every timestamp outside a chart.
const CHART_FORMATS = {
	'30m': 'HH:mm',
	'6h': 'HH:mm',
	'12h': 'HH:mm',
	'24h': 'HH:mm',
	'7d': 'DD.MM HH:mm',
	'30d': 'DD.MM',
	default: 'HH:mm',
};

/**
 * Default X-axis tick label for a time-series chart. The 7-day period formats
 * each label as `DD.MM HH:mm`; on the axis the time is noise, so labels that
 * lead with a `DD.MM` date drop everything after it — showing just the date.
 * Its points are hours apart, so `AreaChartGraphic` leaves out a label that
 * repeats the one before it (`distinctLabelIndexes`). Time-only (`HH:mm`) and
 * date-only (`DD.MM`) labels have no `DD.MM ` + time shape and pass through
 * untouched. The tooltip keeps the full label with the time (it reads the raw
 * value, not this formatter).
 *
 * Applied as `AreaChartGraphic`'s default tick formatter, so every time-series
 * chart gets the 7-day behaviour without per-chart wiring; a chart can still
 * override with its own `xTickLabelFormatter`.
 *
 * @param {*} value the raw tick value (the formatted label string).
 * @return {string} the axis label to render.
 */
export function formatAxisTickLabel( value ) {
	const str = String( value );
	return /^\d{1,2}\.\d{1,2}\s/.test( str ) ? str.split( ' ' )[ 0 ] : str;
}

export const parseStepByPeriod = ( period ) => {
	switch ( period ) {
		case '30m':
			return { unit: 'minute', step: 1 };
		case '6h':
			return { unit: 'minute', step: 15 };
		case '12h':
			return { unit: 'minute', step: 30 };
		case '24h':
			return { unit: 'hour', step: 1 };
		case '7d':
		case '30d':
			return { unit: 'day', step: 1 };
		default:
			return { unit: 'hour', step: 1 };
	}
};

// A zero-valued `{ period, value }` series spanning the given period, one point
// per bucket (same unit/step as the analytics axes). Lets a sparkline show its
// time axis + tooltip times even when the backend returns no data (e.g. the
// crawl-control traffic and bot-detection cards before a subscription is
// active) — the same idea as the WAF rule tables' client-built hourly buckets.
export const buildEmptyPeriodSeries = ( period ) => {
	if ( ! period ) {
		return [];
	}
	const { unit, step } = parseStepByPeriod( period );
	const { start, end } = getPeriodBoundaries( period );
	if ( ! start?.isValid?.() || ! end?.isValid?.() ) {
		return [];
	}
	const points = [];
	let cursor = start;
	// The step yields a bounded count per period (30m→30, 24h→24, 30d→30); the
	// length guard is just a runaway backstop.
	while ( ! cursor.isAfter( end ) && points.length < 500 ) {
		points.push( { period: cursor.toISOString(), value: 0 } );
		cursor = cursor.add( step, unit );
	}
	return points;
};

export const getPeriodBoundaries = ( period ) => {
	const { unit, step } = parseStepByPeriod( period );

	const value = parseInt( period );
	const type = period.replace( /[0-9]/g, '' );

	let start = dayjs().subtract( value, type ).startOf( unit );
	const end = dayjs().startOf( unit );

	const minutes = start.minute();
	const roundedMinutes = Math.floor( minutes / step ) * step;
	start = start.minute( roundedMinutes ).second( 0 );

	return { start, end };
};
