/*
 * Core's `wp.i18n`: the build reads @wordpress/i18n from the page (`wp-i18n`,
 * frontend/webpack.config.js), and wp_set_script_translations() prints this
 * page's catalogue into that same instance before the bundle runs — see
 * Admin::set_script_translations().
 */
import { __ as wpI18n, _n as wpN, sprintf as wpSprintf } from '@wordpress/i18n';

const DOMAIN = 'durabl';

/*
 * Call sites pass the text alone — the domain is this module's job.
 *
 * The trailing `domain` parameter is not for them: the build appends the literal
 * `'durabl'` to every call here (tools/babel-plugin-i18n-domain.js), because
 * a string extractor only sees a domain it can read next to the string. Declaring
 * the parameter is what keeps that argument in the minified output — Terser drops
 * an argument no parameter receives, which silently undid the whole thing.
 */
export const __ = ( text, domain = DOMAIN ) => wpI18n( text, domain );
export const _n = ( single, plural, number, domain = DOMAIN ) =>
	wpN( single, plural, number, domain );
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
