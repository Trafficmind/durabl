import { __, _n, sprintf } from 'lib/i18n';

import {
	SummaryBotIcon,
	SummaryTrendIcon,
	SummaryCheckIcon,
	SummaryRouteIcon,
	SummaryCrawlerIcon,
	SummaryReferralIcon,
} from 'assets/icons';
import { formatShortCount } from 'lib/format';
import { getReasonPhrase } from 'lib/httpStatus';
import { wholeTrend } from 'lib/trend';
import { TREND_DIRECTION } from '../../../../constants';

// "174 · 200 OK", "/ca/ · 22 requests" — a figure and what it belongs to.
const joined = ( ...parts ) => parts.join( ' · ' );

// The value of a row the period has nothing for (no path, no crawler, no status).
const NO_VALUE = '—';

const requestsText = ( count ) =>
	sprintf(
		/* translators: %s: number of requests */
		_n( '%s request', '%s requests', count ),
		formatShortCount( count )
	);

// Each label in its own `__()` call: Terser folds `cond ? __( a ) : __( b )`
// into `__( cond ? a : b )`, which no extractor can read.
const LABEL_SUCCESSFUL = __( 'Successful requests' );
const LABEL_FAILED = __( 'Failed requests' );
const LOADING = __( 'Loading…' );

/**
 * The Summary's two boxes of label | value rows, and whether the card shows
 * its empty block instead. Every row stays at every stage: a period without
 * activity reads zero, or a dash for a row that names something (path,
 * crawler, status). The boxes give way to the empty block only while the reads
 * load, or when the total read failed with nothing to show.
 *
 * @param {Object}  root0
 * @param {number}  root0.totalRequests
 * @param {Object}  root0.trendTotal
 * @param {Object}  root0.topCrawlerCompany
 * @param {Object}  root0.topReferralCompany
 * @param {Object}  root0.mostCrawledPath
 * @param {Object}  root0.topStatusCode
 * @param {boolean} root0.isLoading
 * @param {boolean} root0.unavailable
 * @return {{cards: Array<Array<Object>>, showsEmpty: boolean, emptyLabel: ?string}} The rows per box.
 */
export const summaryView = ( {
	totalRequests,
	trendTotal,
	topCrawlerCompany,
	topReferralCompany,
	mostCrawledPath,
	topStatusCode,
	isLoading,
	unavailable,
} ) => {
	const requests = totalRequests > 0 ? totalRequests : 0;
	const leftRows = [
		{
			icon: SummaryBotIcon,
			label: __( 'AI crawler requests' ),
			value: formatShortCount( requests ),
		},
		getTrendRow( trendTotal ),
		getStatusCodeRow( topStatusCode ),
	];

	const hasPath = mostCrawledPath?.success_requests > 0;
	// Visitor referrals can exist without crawler requests in the same period.
	const company = requests > 0 ? topCrawlerCompany : topReferralCompany;
	const rightRows = [
		{
			icon: SummaryRouteIcon,
			label: __( 'Top crawled path' ),
			value: hasPath
				? joined(
						mostCrawledPath.path,
						requestsText( mostCrawledPath.success_requests )
				  )
				: NO_VALUE,
		},
		...getCrawlerRows( company ),
	];
	const hasData =
		requests > 0 || hasPath || Number( company?.total_referrals ) > 0;

	return {
		cards: [ leftRows, rightRows ],
		showsEmpty: !! isLoading || ( !! unavailable && ! hasData ),
		// The empty block's text while the reads load; NoData's own otherwise.
		emptyLabel: isLoading ? LOADING : undefined,
	};
};

// The label follows the code: the most common response can be an error. The
// code reads as every surface names one (`lib/httpStatus`, `404 Not Found`),
// the dash when the answer carries none.
const getStatusCodeRow = ( topStatusCode ) => {
	if ( ! topStatusCode || ! ( topStatusCode.requests > 0 ) ) {
		return {
			icon: SummaryCheckIcon,
			label: LABEL_SUCCESSFUL,
			value: NO_VALUE,
		};
	}
	const failed = topStatusCode.code >= 400;
	return {
		icon: SummaryCheckIcon,
		iconProps: { variant: failed ? 'error' : 'success' },
		label: failed ? LABEL_FAILED : LABEL_SUCCESSFUL,
		value: joined(
			formatShortCount( topStatusCode.requests ),
			Number( topStatusCode.code ) > 0
				? getReasonPhrase( topStatusCode.code )
				: NO_VALUE
		),
	};
};

// The arrow on the icon carries the direction; the value is the size of the
// change in a whole percent, as every trend on screen reads it. Figma draws
// "3.2%"; the whole percent keeps one rounding rule across the pages.
const getTrendRow = ( rawTrend ) => {
	const trend = rawTrend ? wholeTrend( rawTrend ) : null;
	if ( ! trend ) {
		return {
			icon: SummaryTrendIcon,
			iconProps: { direction: 'flat' },
			label: __( 'Change from previous period' ),
			value: NO_VALUE,
		};
	}
	const direction = {
		[ TREND_DIRECTION.UP ]: 'up',
		[ TREND_DIRECTION.DOWN ]: 'down',
	}[ trend.direction ];
	return {
		icon: SummaryTrendIcon,
		iconProps: { direction: direction ?? 'flat' },
		label: __( 'Change from previous period' ),
		value: `${ trend.percent }%`,
	};
};

// Keep visitor referrals visible independently of the company's crawler
// activity. Without a company the rows still stand: no top crawler (a dash,
// never a zero-request crawler) and no referral visits.
const getCrawlerRows = ( crawlerCompany ) => {
	const topCrawler = ( crawlerCompany?.crawlers ?? [] ).reduce(
		( max, c ) => ( c.total_requests > max.total_requests ? c : max ),
		{ total_requests: 0 }
	);
	const referrals = Number( crawlerCompany?.total_referrals ?? 0 ) || 0;
	const referralLabels = {
		company: sprintf(
			/* translators: %s: crawler company, e.g. "Meta" */
			__( 'Referrals from %s' ),
			crawlerCompany?.company ?? ''
		),
		none: __( 'Total referrals' ),
	};
	return [
		{
			icon: SummaryCrawlerIcon,
			label: __( 'Top crawler' ),
			value:
				topCrawler.total_requests > 0
					? joined(
							topCrawler.name,
							requestsText( topCrawler.total_requests )
					  )
					: NO_VALUE,
		},
		{
			icon: SummaryReferralIcon,
			label: referralLabels[
				crawlerCompany?.company ? 'company' : 'none'
			],
			value: sprintf(
				/* translators: %s: number of visits */
				_n( '%s visit', '%s visits', referrals ),
				formatShortCount( referrals )
			),
		},
	];
};
