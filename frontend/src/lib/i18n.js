import {
	__ as wpI18n,
	_n as wpN,
	setLocaleData,
	sprintf as wpSprintf,
} from '@wordpress/i18n';

const DOMAIN = 'durabl';

/*
 * Which @wordpress/i18n holds this page's catalogue: core's or the bundled one.
 *
 * The package is bundled (WordPress before 5.0 has no `wp-i18n` handle), but on 5.0+
 * the catalogue still goes where core puts it: wp_set_script_translations()
 * prints it into `wp.i18n` before the bundle runs, and adds `wp-i18n` to the
 * script's dependencies to make sure that global exists. Below 5.0 there is no
 * such function, so Admin::set_script_translations() reads the same JSON file and
 * queues its locale data on `window.durablL10n` instead — the queue is the
 * signal, because another plugin may well have put a `wp.i18n` on a pre-5.0 page that
 * knows nothing of ours. The queue is drained into the bundled instance on every
 * call (it is empty after the first), so a catalogue printed after this module
 * loaded is still picked up.
 *
 * @return {?Object} core's `wp.i18n`, or null for the bundled instance.
 */
const coreI18n = () => {
	const queued = window.durablL10n;

	if ( Array.isArray( queued ) ) {
		queued
			.splice( 0 )
			.forEach( ( localeData ) => setLocaleData( localeData, DOMAIN ) );
		return null;
	}

	return window.wp?.i18n ?? null;
};

/*
 * Call sites pass the text alone — the domain is this module's job.
 *
 * The trailing `domain` parameter is not for them: the build appends the literal
 * `'durabl'` to every call here (tools/babel-plugin-i18n-domain.js), because
 * a string extractor only sees a domain it can read next to the string. Declaring
 * the parameter is what keeps that argument in the minified output — Terser drops
 * an argument no parameter receives, which silently undid the whole thing.
 */
export const __ = ( text, domain = DOMAIN ) => {
	const core = coreI18n();

	if ( core ) {
		// eslint-disable-next-line @wordpress/i18n-text-domain -- forwards the caller's domain.
		return core.__( text, domain );
	}

	return wpI18n( text, domain );
};
export const _n = ( single, plural, number, domain = DOMAIN ) => {
	const core = coreI18n();

	if ( core ) {
		// eslint-disable-next-line @wordpress/i18n-text-domain -- forwards the caller's domain.
		return core._n( single, plural, number, domain );
	}

	return wpN( single, plural, number, domain );
};
export const sprintf = wpSprintf;

/**
 * Locale-aware formatters for dates, times and numbers.
 *
 * Reads the locale from <html lang>, which WordPress sets from
 * determine_locale() — the same source @wordpress/i18n uses for translations.
 * This keeps date/number formatting in sync with the UI language even when
 * the browser locale differs from the WP user locale.
 */

export const getLocale = () => {
	if ( typeof document !== 'undefined' && document.documentElement.lang ) {
		return document.documentElement.lang;
	}
	return 'en-US';
};

/**
 * Parse a backend timestamp into a Date representing the correct instant.
 *
 * @param {string|number|Date} value
 * @return {Date} A Date at the correct absolute instant.
 */
export const toUtcDate = ( value ) => {
	if ( typeof value !== 'string' ) {
		return new Date( value );
	}

	const iso = value.trim().replace( ' ', 'T' );

	return new Date( iso.length === 19 ? iso + 'Z' : iso );
};

export const formatDateTime = ( value, opts ) =>
	toUtcDate( value ).toLocaleString( getLocale(), opts );

export const formatDate = ( value, opts ) =>
	toUtcDate( value ).toLocaleDateString( getLocale(), opts );

export const formatTime = ( value, opts ) =>
	toUtcDate( value ).toLocaleTimeString( getLocale(), opts );

/**
 * A backend timestamp as "3 minutes ago" / "yesterday", in the UI language.
 *
 * `Intl.RelativeTimeFormat` does the words, so no string here needs translating and
 * no plural rule is hand-written. The unit is the largest one the gap fills; under a
 * minute reads as "now" rather than as a count that changes while it is being read,
 * and past about a month it falls back to the absolute date, which is what a person
 * actually wants at that distance.
 *
 * @param {string|number|Date} value A UTC timestamp as the backend stores it.
 * @param {Date}               [now] The instant to measure from; defaults to this one.
 * @return {string} The formatted gap, or '' for a value that is not a date.
 */
export const formatRelativeTime = ( value, now = new Date() ) => {
	const at = toUtcDate( value );

	if ( Number.isNaN( at.getTime() ) ) {
		return '';
	}

	const seconds = Math.round( ( at.getTime() - now.getTime() ) / 1000 );
	const rtf = new Intl.RelativeTimeFormat( getLocale(), { numeric: 'auto' } );

	if ( Math.abs( seconds ) < 60 ) {
		return rtf.format( 0, 'minute' );
	}

	// Unit, its length in seconds, and how many of it are still worth saying before
	// the next one up reads better.
	for ( const [ unit, size, limit ] of [
		[ 'week', 604800, 5 ],
		[ 'day', 86400, 7 ],
		[ 'hour', 3600, 24 ],
		[ 'minute', 60, 60 ],
	] ) {
		const count = Math.trunc( seconds / size );

		if ( Math.abs( count ) >= 1 && Math.abs( count ) < limit ) {
			return rtf.format( count, unit );
		}
	}

	return formatDate( value );
};
