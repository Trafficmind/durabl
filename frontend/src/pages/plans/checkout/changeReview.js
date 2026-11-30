import { __, _n, sprintf } from 'lib/i18n';
import { Interval, PLAN_COPY, Plan } from '../lib/pricing';

// Every string translated once, unconditionally, and chosen by value (see
// frontend/CLAUDE.md → i18n).
const TEXT = {
	upgradeTitle: __( 'Review your upgrade' ),
	changeTitle: __( 'Review your plan change' ),
	yearlyTitle: __( 'Switch to yearly billing' ),
	monthlyTitle: __( 'Switch to monthly billing' ),
	monthlyEnds: __( 'Monthly billing ends' ),
	yearlyEnds: __( 'Yearly billing ends' ),
	yearlyStarts: __( 'Yearly billing starts' ),
	monthlyStarts: __( 'Monthly billing starts' ),
	switchYearly: __( 'Switch to yearly' ),
	switchMonthly: __( 'Switch to monthly' ),
	changePlan: __( 'Change plan' ),
	unusedMonthly: __( 'Credit for unused monthly billing time' ),
	unusedYearly: __( 'Credit for unused yearly billing time' ),
	unusedTime: __( 'Unused time' ),
	yearly: __( 'yearly' ),
	monthly: __( 'monthly' ),
};

// An interval switch's subtitle (Figma 13306:189853), by the new interval.
const SAME_PLAN = {
	[ Interval.YEAR ]: ( plan ) =>
		/* translators: %s: a plan, e.g. "Durabl Premium". */
		sprintf( __( 'Same %s, billed once a year' ), plan ),
	[ Interval.MONTH ]: ( plan ) =>
		/* translators: %s: a plan, e.g. "Durabl Premium". */
		sprintf( __( 'Same %s, billed every month' ), plan ),
};

// A plan's short name on a summary row (Figma 13306:127745): "Premium", not
// the box's "Durabl Premium".
const SHORT_NAME = {
	[ Plan.PREMIUM ]: __( 'Premium' ),
	[ Plan.FILE_SECURITY ]: __( 'File security' ),
	[ Plan.EDGE ]: __( 'Edge protection' ),
	[ Plan.CDN ]: __( 'CDN' ),
};

const DAY_MS = 24 * 60 * 60 * 1000;

const names = ( keys, map ) => keys.map( ( key ) => map[ key ] ).join( ' + ' );
const fullNames = ( keys ) =>
	names(
		keys,
		Object.fromEntries(
			Object.entries( PLAN_COPY ).map( ( [ key, copy ] ) => [
				key,
				copy.name,
			] )
		)
	);

/**
 * The days left in the paid period, or 0 when it is unknown or over.
 *
 * @param {?string} paidUntil the subscription's period end, ISO 8601
 * @param {number}  now       milliseconds
 * @return {number} whole days
 */
export const unusedDays = ( paidUntil, now ) => {
	const end = paidUntil ? Date.parse( paidUntil ) : NaN;
	return Number.isFinite( end )
		? Math.max( 0, Math.round( ( end - now ) / DAY_MS ) )
		: 0;
};

/**
 * What a plan change's review says (Figma 13306:127580, 13306:189843): the
 * card's heading, the "Plan change" rows — what ends, with the credit for its
 * unused time, and what starts — the summary's credit row and the button. A
 * switch of the interval alone is "Switch to yearly billing"; a change of plans
 * is an upgrade when it is charged at once.
 *
 * @param {Object}   change
 * @param {string[]} change.held       the plans the site holds
 * @param {string[]} change.plans      the plans after the change, Premium named as such
 * @param {string}   change.from       the subscription's `Interval`
 * @param {string}   change.to         the change's `Interval`
 * @param {boolean}  change.chargedNow the change is charged today
 * @param {?string}  change.credit     the credit for unused time, formatted ("−€2.90"), or null
 * @param {number}   change.days       the unused days that credit is for
 * @return {Object} `{ title, subtitle, steps, creditLabel, action, lineName }`
 */
export const changeReview = ( {
	held,
	plans,
	from,
	to,
	chargedNow,
	credit,
	days,
} ) => {
	const ending = held.filter( ( key ) => ! plans.includes( key ) );
	const starting = plans.filter( ( key ) => ! held.includes( key ) );
	const yearly = Interval.YEAR === to;
	const creditNote =
		credit && days > 0
			? sprintf(
					/* translators: %d: days left in the paid period. */
					_n(
						'Credit for %d unused day applied to this payment',
						'Credit for %d unused days applied to this payment',
						days
					),
					days
			  )
			: null;
	const lineName = sprintf(
		/* translators: 1: a plan, e.g. "Premium"; 2: its billing, e.g. "yearly". */
		__( '%1$s · %2$s' ),
		names( plans, SHORT_NAME ),
		yearly ? TEXT.yearly : TEXT.monthly
	);

	// The interval alone changes.
	if ( 0 === ending.length && 0 === starting.length && from !== to ) {
		const fromYearly = Interval.YEAR === from;
		return {
			title: yearly ? TEXT.yearlyTitle : TEXT.monthlyTitle,
			subtitle: SAME_PLAN[ to ]( fullNames( plans ) ),
			steps: [
				{
					key: 'ends',
					title: fromYearly ? TEXT.yearlyEnds : TEXT.monthlyEnds,
					amount: credit,
					note: creditNote,
				},
				{
					key: 'starts',
					title: yearly ? TEXT.yearlyStarts : TEXT.monthlyStarts,
					note: sprintf(
						/* translators: %s: a plan, e.g. "Premium". */
						__(
							'All %s features stay the same, nothing to set up'
						),
						names( plans, SHORT_NAME )
					),
				},
			],
			creditLabel: fromYearly ? TEXT.unusedYearly : TEXT.unusedMonthly,
			action: yearly ? TEXT.switchYearly : TEXT.switchMonthly,
			lineName,
		};
	}

	const steps = [];
	if ( ending.length ) {
		steps.push( {
			key: 'ends',
			title: sprintf(
				/* translators: %s: a plan, e.g. "CDN". */
				__( '%s ends' ),
				fullNames( ending )
			),
			amount: credit,
			note: creditNote,
		} );
	}
	if ( starting.length ) {
		steps.push( {
			key: 'starts',
			title: sprintf(
				/* translators: %s: a plan, e.g. "Durabl Premium". */
				__( '%s starts' ),
				fullNames( starting )
			),
			// Nothing ending, the credit is said on the one row.
			amount: ending.length ? null : credit,
			note: ending.length
				? sprintf(
						/* translators: %s: the plan that ends, e.g. "CDN". */
						__( '%s, settings and cache carry over — no downtime' ),
						fullNames( ending )
				  )
				: creditNote,
		} );
	}
	const upgradeTo = sprintf(
		/* translators: %s: the plan bought, e.g. "Durabl Premium". */
		__( 'Upgrade to %s' ),
		fullNames( plans )
	);
	return {
		title: chargedNow ? TEXT.upgradeTitle : TEXT.changeTitle,
		subtitle: sprintf(
			/* translators: 1: the plan held, e.g. "CDN"; 2: the plan after the change, e.g. "Durabl Premium". */
			__( 'Switching from %1$s to %2$s' ),
			fullNames( held ),
			fullNames( plans )
		),
		steps,
		creditLabel: ending.length
			? sprintf(
					/* translators: %s: the plan that ends, e.g. "CDN". */
					__( 'Credit for unused %s plan time' ),
					fullNames( ending )
			  )
			: TEXT.unusedTime,
		action: chargedNow && starting.length ? upgradeTo : TEXT.changePlan,
		lineName: from !== to ? lineName : names( plans, SHORT_NAME ),
	};
};
