import { __, sprintf } from 'lib/i18n';

// A round trip from this far up reads as slow.
export const SLOW_PING_MS = 200;

const PENDING_TEXT = '…';
const MISSING_TEXT = '—';

const formatValue = ( value, pending ) => {
	if ( ! value || value.state === 'pending' ) {
		return { text: pending ? PENDING_TEXT : MISSING_TEXT, ms: null };
	}
	if ( value.state !== 'ok' || value.rtt_ms == null ) {
		return { text: MISSING_TEXT, ms: null };
	}
	const ms = Math.round( Number( value.rtt_ms ) );
	/* translators: %d: round trip time in milliseconds. */
	return { text: sprintf( __( '%dms' ), ms ), ms };
};

/**
 * Shape a `GET /site-latency` answer into TopCountries' `latency` prop, or null
 * when there is nothing to show.
 *
 * @param {?Object}  data    `{ available, pending, countries }`
 * @param {string[]} codes   the countries on the card; one the answer leaves
 *                           out reads as still measuring while `pending`
 * @param {boolean}  pending whether the values still missing may yet arrive
 * @return {?{ byCountry: Object, showPing: boolean, showCdn: boolean, reduction: number }} latency props;
 *                    `reduction` is the largest cut the edge makes to a country's
 *                    round trip, in whole percent (0 when none was measured)
 */
export const buildCountryLatency = ( data, codes, pending ) => {
	if ( ! data?.available ) {
		return null;
	}
	const missing = pending ? PENDING_TEXT : MISSING_TEXT;

	const byCountry = {};
	codes.forEach( ( code ) => {
		byCountry[ code ] = {
			ping: missing,
			slow: false,
			cdn: missing,
		};
	} );
	let showCdn = false;
	let reduction = 0;

	( Array.isArray( data.countries ) ? data.countries : [] ).forEach(
		( row ) => {
			const ping = formatValue( row.origin, pending );
			const cdn = row.edge ? formatValue( row.edge, pending ) : null;
			showCdn = showCdn || cdn !== null;
			if ( ping.ms > 0 && cdn?.ms != null && cdn.ms < ping.ms ) {
				reduction = Math.max(
					reduction,
					Math.round( ( ( ping.ms - cdn.ms ) / ping.ms ) * 100 )
				);
			}

			byCountry[ row.country ] = {
				ping: ping.text,
				slow: ping.ms !== null && ping.ms >= SLOW_PING_MS,
				cdn: cdn?.text ?? MISSING_TEXT,
			};
		}
	);

	return {
		byCountry,
		showPing: true,
		showCdn,
		reduction,
	};
};
