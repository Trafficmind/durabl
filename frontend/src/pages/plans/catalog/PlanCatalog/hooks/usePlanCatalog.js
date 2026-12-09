import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useLicenseQuery, useReconnectRequired } from 'hooks/useLicense';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { reconnectUrl } from 'lib/installationState';
import { usePlanCatalogQuery } from '../../../hooks/usePlansApi';
import {
	Interval,
	PLAN_COPY,
	PLAN_ORDER,
	Plan,
	PlanAction,
	catalogFrom,
	downgradeFor,
	formatMoney,
	heldPlansFrom,
	monthlyPrice,
	planAction,
	priceOf,
	sells,
} from '../../../lib/pricing';

// The cards the setup drawer's Additional protection rows land on.
export const PLAN_ANCHORS = {
	[ Plan.EDGE ]: 'edge-protection',
	[ Plan.CDN ]: 'cdn',
	[ Plan.FILE_SECURITY ]: 'file-security',
};

// The button of a plan the site holds, or that its plan already covers (both
// inert), and of Premium over a smaller plan.
const ACTION_LABEL = {
	[ PlanAction.CURRENT ]: __( 'Current plan' ),
	[ PlanAction.INCLUDED ]: __( 'Included in your plan' ),
	[ PlanAction.UPGRADE ]: __( 'Upgrade to Premium' ),
};

// A held plan's button on the other interval's tab.
const SWITCH_INTERVAL_LABEL = {
	[ Interval.YEAR ]: __( 'Switch to yearly' ),
	[ Interval.MONTH ]: __( 'Switch to monthly' ),
};

const ctaLabel = ( action, copy, switches ) => {
	if ( switches && PlanAction.UPGRADE !== action ) {
		/* translators: %s: plan name, e.g. "File security" */
		return sprintf( __( 'Switch to %s' ), copy.name );
	}
	if ( PlanAction.ADD === action ) {
		/* translators: %s: add-on name, e.g. "Edge Protection". */
		return sprintf( __( 'Add %s' ), copy.name );
	}
	return ACTION_LABEL[ action ] ?? copy.cta;
};

// The line under a plan's price (Settings_Plans_Page_Monthly): per site, how
// it is billed and that VAT comes on top; a year names its whole price, with
// no cents when it is a whole amount ("€199").
const priceNote = ( catalog, key, interval ) => {
	if ( ! catalog ) {
		return null;
	}
	if ( Interval.MONTH === interval ) {
		return __( 'Per site, billed monthly. VAT may apply.' );
	}
	return sprintf(
		/* translators: %s: the yearly price, e.g. "€199" or "€93.12". */
		__( '%s + VAT per site, billed annually' ),
		formatMoney( priceOf( catalog, key, Interval.YEAR ), catalog.currency, {
			trim: true,
		} )
	);
};

// The button's look (Figma 12056:345781): Premium's in the accent, the others'
// dark; a held or covered plan's inert in the outline.
const ctaLook = ( held, featured ) => {
	if ( held ) {
		return { tone: 'neutral', look: 'outline' };
	}
	return { tone: featured ? 'accent' : 'neutral', look: 'main' };
};

/**
 * The plan list: one card per plan, priced at the chosen interval — a year's
 * price is shown a month at a time beside the monthly one struck through — and
 * the comparison below, folded until "Compare plans" opens it. With a plan
 * held (read off the licence) its button reads "Current plan" and is inert,
 * as is a plan it covers; Premium offers the upgrade and the others "Add …" —
 * all of which start the checkout like "Get …". Only the plans priced on the
 * chosen interval are shown. No price without the catalog: a dash, never €0.
 * With `canDowngrade` (the site's plan is the account's own) every other plan
 * offers "Switch to …" (Premium "Upgrade to Premium"), whose checkout replaces
 * the site's plans with it (`switches`), except one the site's plan does not
 * cover, which is only added to it ("Add …", `addable`, `addCta`); and a held
 * plan offers
 * Remove while another stays (`downgradeFor()`). On the tab of the other
 * interval than the plan's own (`heldInterval`) a held plan offers "Switch to
 * yearly" or "Switch to monthly", and nothing is added or removed there.
 *
 * @param {string}  interval               an `Interval`
 * @param {Object}  [options]
 * @param {boolean} [options.canDowngrade] the site's subscription can be changed here
 * @param {?string} [options.heldInterval] the interval it is billed on
 */
export const usePlanCatalog = (
	interval,
	{ canDowngrade = false, heldInterval = null } = {}
) => {
	const { data, isLoading, isError } = usePlanCatalogQuery();
	const catalog = catalogFrom( data );
	const { data: license } = useLicenseQuery();
	const heldPlans = heldPlansFrom( license?.features );
	// The panel rejects the token: the licence reads free, so no card may offer
	// to buy — the catalog is not read and every button stays off.
	const reconnect = useReconnectRequired();
	const [ comparing, setComparing ] = useState( true );
	const currency = catalog?.currency;
	const yearly = Interval.YEAR === interval;
	// The cards are drawn whether the catalog answered or not (a dash for a
	// price), so a landing waits only for the read to settle.
	const landingReady = ! isLoading;
	const landings = {
		[ Plan.EDGE ]: useScrollToHash(
			PLAN_ANCHORS[ Plan.EDGE ],
			landingReady
		),
		[ Plan.CDN ]: useScrollToHash( PLAN_ANCHORS[ Plan.CDN ], landingReady ),
		[ Plan.FILE_SECURITY ]: useScrollToHash(
			PLAN_ANCHORS[ Plan.FILE_SECURITY ],
			landingReady
		),
	};

	// Every card while the catalog loads; then only the plans the panel sells
	// on this interval.
	const offered = PLAN_ORDER.filter(
		( key ) => ! catalog || sells( catalog, key, interval )
	);
	const plans = offered.map( ( key ) => {
		const action = planAction( key, heldPlans );
		const current = PlanAction.CURRENT === action;
		const otherInterval =
			canDowngrade &&
			Boolean( heldInterval ) &&
			heldInterval !== interval;
		const switchesInterval = otherInterval && current;
		const addable =
			canDowngrade && ! otherInterval && PlanAction.ADD === action;
		const switches =
			canDowngrade && ( ! current || otherInterval ) && ! addable;
		const downgrade =
			canDowngrade && ! otherInterval
				? downgradeFor( key, heldPlans )
				: null;
		const held =
			! switches && ( current || PlanAction.INCLUDED === action );
		const { tone, look } = ctaLook( held, PLAN_COPY[ key ].featured );
		return {
			key,
			...PLAN_COPY[ key ],
			anchor: PLAN_ANCHORS[ key ] ?? null,
			landingRef: landings[ key ]?.ref,
			landed: Boolean( landings[ key ]?.landed ),
			cta: switchesInterval
				? SWITCH_INTERVAL_LABEL[ interval ]
				: ctaLabel( action, PLAN_COPY[ key ], switches ),
			held,
			// A switch of interval keeps every held plan: it adds to them, on
			// the tab's interval, rather than replacing them.
			switches: switches && ! switchesInterval,
			addable,
			// Its button still starts a checkout, not an inert one.
			switchesInterval,
			/* translators: %s: add-on name, e.g. "Edge Protection". */
			addCta: sprintf( __( 'Add %s' ), PLAN_COPY[ key ].name ),
			downgrade,
			ctaTone: tone,
			ctaLook: look,
			price: catalog
				? formatMoney(
						monthlyPrice( catalog, key, interval ),
						currency
				  )
				: '—',
			// Under the price: who it is for and how it is billed; a year
			// names its full price.
			note: priceNote( catalog, key, interval ),
			// The monthly price struck through, where the plan has one.
			was:
				yearly && sells( catalog, key, Interval.MONTH )
					? formatMoney(
							priceOf( catalog, key, Interval.MONTH ),
							currency
					  )
					: null,
		};
	} );

	return {
		// While the panel rejects the token the licence reads free whatever the
		// site holds: no card is drawn, so none offers its own plan as a purchase
		// or a price dash — the page is the reconnect note alone.
		plans: reconnect ? [] : plans,
		ready: Boolean( catalog ) && ! reconnect,
		reconnect,
		// Where the note's link fixes it: the one reconnect target.
		reconnectHref: reconnect ? reconnectUrl() : null,
		// The panel sells nothing in the account's currency.
		empty: Boolean( catalog ) && 0 === plans.length,
		isLoading,
		isError,
		comparing,
		toggleCompare: () => setComparing( ( open ) => ! open ),
	};
};
