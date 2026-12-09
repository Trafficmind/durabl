import { buildTopCountries } from 'components/TopCountries';
import { formatShortCount } from 'lib/format';

// A round trip from this far up reads as fair, and from the next as slow.
const FAIR_PING_MS = 100;
const SLOW_PING_MS = 150;

export const PingTones = {
	GOOD: 'good',
	FAIR: 'fair',
	SLOW: 'slow',
};

export const PingStates = {
	MEASURED: 'measured',
	PENDING: 'pending',
	MISSING: 'missing',
};

const toneOf = ( ms ) => {
	if ( ms >= SLOW_PING_MS ) {
		return PingTones.SLOW;
	}
	return ms >= FAIR_PING_MS ? PingTones.FAIR : PingTones.GOOD;
};

const lossTone = ( pct ) => {
	if ( pct >= 100 ) {
		return PingTones.SLOW;
	}
	return pct > 0 ? PingTones.FAIR : PingTones.GOOD;
};

// The share of packets lost and each packet's round trip (null for a lost
// one), or nulls when the panel did not report packets one by one.
const packetsOf = ( value ) => {
	if ( value?.loss_pct == null || ! Array.isArray( value.replies_ms ) ) {
		return { loss: null, replies: null };
	}
	const pct = Math.round( Number( value.loss_pct ) );
	return {
		loss: { pct, tone: lossTone( pct ) },
		replies: value.replies_ms.map( ( reply ) =>
			reply == null ? null : Math.round( Number( reply ) )
		),
	};
};

const measure = ( value, pending ) => {
	if ( value?.state === 'ok' && value.rtt_ms != null ) {
		return {
			state: PingStates.MEASURED,
			ms: Math.round( Number( value.rtt_ms ) ),
			...packetsOf( value ),
		};
	}
	const waiting = pending && ( ! value || value.state === 'pending' );
	return {
		state: waiting ? PingStates.PENDING : PingStates.MISSING,
		ms: null,
		...packetsOf( value ),
	};
};

// The countries one ping test measures, busiest first; the panel's own cap.
export const PING_COUNTRIES = 10;

// A country the panel can measure; leaves out the "other" bucket of a
// truncated breakdown.
const COUNTRY_CODE = /^[A-Z]{2}$/;

/**
 * The busiest visitor countries by visits, the Dashboard's Top Countries
 * metric.
 *
 * @param {?Array} list `GET analytics/traffic/volume-by-country` rows (`{ label, value }`)
 * @return {Array} `{ code, name, value, valueText }[]`, at most PING_COUNTRIES
 */
export const pingCountries = ( list ) =>
	buildTopCountries(
		( Array.isArray( list ) ? list : [] )
			.map( ( row ) => ( {
				code: String( row.label ?? '' ).toUpperCase(),
				value: row.value,
			} ) )
			.filter( ( row ) => COUNTRY_CODE.test( row.code ) ),
		{
			formatValue: formatShortCount,
			additive: false,
			limit: PING_COUNTRIES,
		}
	).rows;

/**
 * Join the countries with a `GET /site-latency` answer into the table rows
 * and the three figures above it. Only round trips actually measured count
 * towards the figures.
 *
 * @param {Array}   countries `pingCountries()` output
 * @param {?Object} latency   `{ available, pending, countries }`, or nothing
 *                            while the first answer is on its way
 * @param {boolean} pending   whether values still missing may yet arrive
 * @return {{ rows: Array, summary: Object }} rows and summary
 */
export const buildPingRows = ( countries, latency, pending ) => {
	const byCountry = {};
	if ( latency?.available ) {
		( Array.isArray( latency.countries ) ? latency.countries : [] ).forEach(
			( row ) => {
				byCountry[ String( row.country ).toUpperCase() ] = row;
			}
		);
	}
	// Before the first answer nothing says the values are unavailable, so a
	// read still in flight reads as measuring too.
	const waiting = pending && ( ! latency || Boolean( latency.available ) );

	const rows = countries.map( ( country ) => {
		const answer = byCountry[ country.code ];
		const origin = measure( answer?.origin, waiting );
		const edge = measure( answer?.edge, waiting );
		return {
			code: country.code,
			name: country.name,
			visitorsText: country.valueText,
			average: {
				state: origin.state,
				ms: origin.ms,
				tone: origin.ms === null ? null : toneOf( origin.ms ),
			},
			loss: origin.loss,
			replies: origin.replies,
			packetsState: origin.state,
			withCdn: edge,
		};
	} );

	const measured = rows.filter( ( row ) => row.average.ms !== null );
	const slowest = measured.reduce(
		( worst, row ) =>
			! worst || row.average.ms > worst.average.ms ? row : worst,
		null
	);

	return {
		rows,
		summary: {
			total: rows.length,
			measured: measured.length,
			slow: measured.filter(
				( row ) => row.average.tone === PingTones.SLOW
			).length,
			averageMs: measured.length
				? Math.round(
						measured.reduce(
							( sum, row ) => sum + row.average.ms,
							0
						) / measured.length
				  )
				: null,
			slowestMs: slowest?.average.ms ?? null,
			slowestName: slowest?.name ?? '',
		},
	};
};

/**
 * When the round trips to this site's server were measured: the newest
 * `measured_at` among the origin values, or null when the panel sent none.
 *
 * @param {?Object} latency `GET /site-latency` answer
 * @return {?string} ISO 8601 instant in UTC
 */
export const latestMeasuredAt = ( latency ) =>
	( Array.isArray( latency?.countries ) ? latency.countries : [] ).reduce(
		( latest, row ) => {
			const at = row?.origin?.measured_at;
			return typeof at === 'string' && ( ! latest || at > latest )
				? at
				: latest;
		},
		null
	);

/**
 * The rows whose country name or code matches a search, case-insensitively.
 *
 * @param {Array}  rows   `buildPingRows()` rows
 * @param {string} search what the admin typed
 * @return {Array} matching rows, in order
 */
export const filterPingRows = ( rows, search ) => {
	const query = search.trim().toLowerCase();
	if ( ! query ) {
		return rows;
	}
	return rows.filter(
		( row ) =>
			row.name.toLowerCase().includes( query ) ||
			row.code.toLowerCase() === query
	);
};

/** Why no round trip can be shown (`latencyUnavailableReason()`). */
export const LatencyReasons = {
	NOT_MEASURED: 'not_measured',
	NOT_CONSENTED: 'not_consented',
	KEY_PENDING: 'key_pending',
	KEY_REJECTED: 'key_rejected',
	HOST_NOT_VERIFIED: 'host_not_verified',
	HOST_NOT_MEASURABLE: 'host_not_measurable',
};

/**
 * Why the round trips cannot be shown, or null while nothing says they cannot.
 * The measurement needs no account: a site without one is measured under its
 * own key once Response time measurement is on, the key is registered and its
 * address verified, and the answer names the reason when it is not (`reason`).
 *
 * @param {Object}  facts
 * @param {boolean} facts.failed  the latency read failed
 * @param {?Object} facts.latency `GET /site-latency` answer
 * @return {?string} one of `LatencyReasons`, or null
 */
export const latencyUnavailableReason = ( { failed, latency } ) => {
	if ( failed ) {
		return LatencyReasons.NOT_MEASURED;
	}
	if ( false === latency?.available ) {
		return (
			Object.values( LatencyReasons ).find(
				( reason ) => reason === latency.reason
			) ?? LatencyReasons.NOT_MEASURED
		);
	}
	return null;
};
