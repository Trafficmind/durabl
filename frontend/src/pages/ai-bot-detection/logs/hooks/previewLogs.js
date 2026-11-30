import dayjs from 'dayjs';
import { previewPage } from 'lib/premiumPreview';

/**
 * Sample payloads for a locked Bot Detection Logs tab.
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 *
 * `action_time_start`/`_end` are derived from `NOW` (below), evaluated once at
 * module-load time — not `dayjs()` at call time inside the builder, and not a
 * frozen calendar literal either. This is injected via `placeholderData`,
 * which can re-invoke the builder on every render while the query has no real
 * data, so a value computed fresh on each call would never settle; a
 * hardcoded past date has the same render-stability property but goes stale
 * on a later install date (see `lib/premiumPreview`'s rules, and
 * `previewCdnControl.js`'s docblock for the fuller rationale).
 */
const NOW = dayjs();

// 37 minutes apart, most recent first; every 3rd row is still "open" (no end).
const startAt = ( index ) => NOW.subtract( index * 37, 'minute' ).toISOString();
const endAt = ( index ) =>
	index % 3 === 0
		? null
		: NOW.subtract( index * 37 - 45, 'minute' ).toISOString();

// Documentation-range IPs (RFC 5737) rather than invented real-looking ones.
const ROWS = [
	{
		ip: '203.0.113.42',
		country: 'US',
		action: 'block',
		score: 94,
		start: startAt( 0 ),
		end: endAt( 0 ),
	},
	{
		ip: '198.51.100.17',
		country: 'DE',
		action: 'challenge',
		score: 71,
		start: startAt( 1 ),
		end: endAt( 1 ),
	},
	{
		ip: '192.0.2.88',
		country: 'CN',
		action: 'block',
		score: 88,
		start: startAt( 2 ),
		end: endAt( 2 ),
	},
	{
		ip: '203.0.113.155',
		country: 'GB',
		action: 'challenge',
		score: 63,
		start: startAt( 3 ),
		end: endAt( 3 ),
	},
	{
		ip: '198.51.100.203',
		country: 'BR',
		action: 'block',
		score: 97,
		start: startAt( 4 ),
		end: endAt( 4 ),
	},
	{
		ip: '192.0.2.219',
		country: 'NL',
		action: 'allow',
		score: 22,
		start: startAt( 5 ),
		end: endAt( 5 ),
	},
	{
		ip: '203.0.113.7',
		country: 'IN',
		action: 'challenge',
		score: 58,
		start: startAt( 6 ),
		end: endAt( 6 ),
	},
	{
		ip: '198.51.100.66',
		country: 'SG',
		action: 'block',
		score: 91,
		start: startAt( 7 ),
		end: endAt( 7 ),
	},
	{
		ip: '192.0.2.140',
		country: 'FR',
		action: 'allow',
		score: 18,
		start: startAt( 8 ),
		end: endAt( 8 ),
	},
	{
		ip: '203.0.113.98',
		country: 'CA',
		action: 'challenge',
		score: 66,
		start: startAt( 9 ),
		end: endAt( 9 ),
	},
	{
		ip: '198.51.100.31',
		country: 'JP',
		action: 'block',
		score: 85,
		start: startAt( 10 ),
		end: endAt( 10 ),
	},
	{
		ip: '192.0.2.77',
		country: 'AU',
		action: 'allow',
		score: 30,
		start: startAt( 11 ),
		end: endAt( 11 ),
	},
];

const PREVIEW_DOMAIN = 'example.com';

// The threshold the sample rows were decided against, and a documentation-range
// ASN (RFC 5398) with a made-up provider, so no real network is named.
const PREVIEW_THRESHOLD = 60;
const previewSource = ( index ) => ( {
	host: PREVIEW_DOMAIN,
	threshold: PREVIEW_THRESHOLD,
	asn: 64496 + ( index % 4 ),
	asn_organization: 'Example Networks',
	user_agent: 'python-requests/2.31.0',
} );

/**
 * `getBotDetectionDomain` envelope. Its `select` maps `data.name` into the
 * single-item domain array the logs table needs; without a name the actions
 * query stays disabled and the table would never populate.
 */
export const buildPreviewBotDetectionDomain = () => ( {
	data: { name: PREVIEW_DOMAIN },
} );

/**
 * A score breakdown for the expandable row, shaped exactly like the admin
 * panel's `score_details`: every module weighted, only some of them scoring, and
 * Coraza carrying the two inputs (`anomaly_total`, `requests`) its own
 * arithmetic is reconciled from. Derived from the row's score so the panel's
 * total agrees with the Score column beside it.
 *
 * @param {number} score the row's bot score
 */
const scoreDetails = ( score ) => {
	const modules = [
		{
			module: 'ja4',
			score,
			weight: 10,
			conditions: [ { name: 'ja4db_exact_bot_match', delta: score } ],
		},
		{
			module: 'ip_blacklist',
			score: Math.round( score * 0.6 ),
			weight: 8,
			conditions: [
				{
					name: 'Malicious',
					delta: Math.round( score * 0.6 ),
					providers: [ 'Spamhaus' ],
				},
			],
		},
		// Two modules that found nothing — the greyed-out rows whose weight
		// still counts towards the divisor.
		{ module: 'asn_blacklist', score: 0, weight: 4, conditions: [] },
		{ module: 'jsf', score: 0, weight: 6, conditions: [] },
		{
			module: 'coraza',
			score: Math.round( score * 0.4 ),
			weight: 6,
			conditions: [
				{
					name: 'coraza_anomaly_score',
					delta: Math.round( score * 0.4 ),
					anomaly_total: 15,
					requests: 4,
					rules: [
						{
							id: 942100,
							description:
								'SQL Injection Attack Detected via libinjection',
							severity: 'CRITICAL',
							score: 5,
							hits: 2,
						},
						{
							id: 913100,
							description:
								'Found User-Agent associated with security scanner',
							severity: 'CRITICAL',
							score: 5,
							hits: 1,
						},
					],
				},
			],
		},
	].map( ( module ) => ( {
		...module,
		weighted_score: module.score * module.weight,
	} ) );

	return {
		total_weight: modules.reduce(
			( sum, module ) => sum + module.weight,
			0
		),
		total_weighted_score: modules.reduce(
			( sum, module ) => sum + module.weighted_score,
			0
		),
		modules,
	};
};

/**
 * `getDomainBotDetectionActions` envelope — the paginated logs table. This
 * endpoint returns the REST body directly, so the shape is
 * `{ data, totalCount }` rather than a `{ data }` wrapper.
 *
 * `params.mode` picks which of the two listings is being previewed, exactly as
 * upstream does: `logs` rows are detections, so they carry no id, no
 * applied action and no lifecycle — which is what makes the rule-only columns
 * disappear and the remove button stay away. One actions row is flagged
 * `manual_bot_detection` so the "Manual" branch of the score column is
 * exercised, and only the detector's rows carry a breakdown (a manual action was
 * never scored).
 *
 * @param {Object} params { mode, _start, _end, … }
 */
export const buildPreviewBotDetectionActions = ( params = {} ) => {
	const isLogsMode = 'logs' === params.mode;

	const all = ROWS.map( ( row, index ) => {
		if ( isLogsMode ) {
			return {
				ip_address: row.ip,
				country_code: row.country,
				domain: PREVIEW_DOMAIN,
				action: 'processed',
				score: row.score,
				source: 'bot_detection',
				action_time_start: row.start,
				status: 'processed',
				score_details: scoreDetails( row.score ),
				...previewSource( index ),
			};
		}

		const isManual = index === 2;

		return {
			id: index + 1,
			ip_address: row.ip,
			country_code: row.country,
			domain: PREVIEW_DOMAIN,
			action: row.action,
			score: row.score,
			source: isManual ? 'manual_bot_detection' : 'bot_detection',
			// An open-ended action (`row.end === null`) shows "-" in the Ended column.
			action_time_start: row.start,
			action_time_end: row.end,
			status: 'active',
			score_details: isManual ? undefined : scoreDetails( row.score ),
			// A manual action was never scored, so it has no threshold or source.
			...( isManual ? {} : previewSource( index ) ),
		};
	} );

	return previewPage( all, params );
};
