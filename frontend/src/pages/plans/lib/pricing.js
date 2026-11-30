import { __, getLocale } from 'lib/i18n';
import { FeatureKeys } from 'lib/featureKeys';
import { cardLabel } from '../../../lib/paymentCard';

/** Plans for sale, by the catalog's product key. */
export const Plan = {
	PREMIUM: 'premium',
	FILE_SECURITY: 'file_security',
	EDGE: 'edge',
	CDN: 'cdn',
};

/** Billing intervals, as the catalog prices them. */
export const Interval = {
	MONTH: 'month',
	YEAR: 'year',
};

/** The plan cards and the comparison's columns, left to right. */
export const PLAN_ORDER = [
	Plan.PREMIUM,
	Plan.FILE_SECURITY,
	Plan.EDGE,
	Plan.CDN,
];

// The add-ons a checkout offers, in the order the design lists them (Figma
// 12120:117442: Edge protection over File security).
const ADDON_ORDER = [ Plan.EDGE, Plan.FILE_SECURITY, Plan.CDN ];

/**
 * Each plan's card (Plans design, Figma 12056:344835): the headline over the
 * name, a one-line description, the button and its features with the icon each one is drawn
 * with (a key of the Plans page's feature icon map). `badge` is the tag beside
 * a plan's name.
 */
export const PLAN_COPY = {
	[ Plan.PREMIUM ]: {
		name: __( 'Durabl Premium' ),
		headline: __( 'Complete Protection' ),
		description: __(
			'All included features with Trafficmind edge protection'
		),
		// The checkout's page header says this instead of the description.
		pitch: __(
			'Complete coverage across WordPress security, intelligence and performance'
		),
		cta: __( 'Get Premium' ),
		featured: true,
		features: [
			{
				icon: 'astroid',
				text: __( 'Automatic scans and remote malware analysis' ),
			},
			{ icon: 'wall', text: __( 'Edge WAF and DDoS protection' ) },
			{ icon: 'bot', text: __( 'AI bot detection' ) },
			{ icon: 'radar', text: __( 'Live threat intelligence' ) },
			{
				icon: 'zap',
				text: __( 'Edge caching and SSL certificate management' ),
			},
			{
				icon: 'history',
				text: __( 'Audit log backups retained for 30 days' ),
			},
			{
				icon: 'globe',
				text: __( 'Automatically synchronized CDN · 300 GB/month' ),
			},
		],
	},
	[ Plan.FILE_SECURITY ]: {
		name: __( 'File security' ),
		headline: __( 'WordPress Security' ),
		description: __( 'Monitor requests and file changes' ),
		cta: __( 'Choose file security' ),
		features: [
			{ icon: 'astroid', text: __( 'Deep file inspection' ) },
			{ icon: 'radar', text: __( 'Live threat intelligence' ) },
			{ icon: 'search', text: __( 'Full malware scans' ) },
			{
				icon: 'circleCheck',
				text: __( 'Domain and IP reputation checks' ),
			},
		],
	},
	[ Plan.EDGE ]: {
		name: __( 'Edge protection' ),
		headline: __( 'Cloud-Delivered Security' ),
		badge: __( 'Includes CDN' ),
		description: __( 'Filter malicious requests at the network edge' ),
		cta: __( 'Choose Edge Protection' ),
		features: [
			{ icon: 'zap', text: __( 'Edge caching' ) },
			{ icon: 'lock', text: __( 'Free SSL certificate' ) },
			{ icon: 'wall', text: __( 'Edge WAF and DDoS protection' ) },
			{ icon: 'bot', text: __( 'AI bot detection' ) },
			{
				icon: 'history',
				text: __( 'Audit log backups retained for 30 days' ),
			},
			{
				icon: 'globe',
				text: __( 'Automatically synchronized CDN · 300 GB/month' ),
			},
		],
	},
	[ Plan.CDN ]: {
		name: __( 'CDN' ),
		headline: __( 'Faster Load Times' ),
		description: __( 'Serve static assets closer to your visitors' ),
		cta: __( 'Get CDN' ),
		features: [
			{ icon: 'globe', text: __( 'Low-latency global CDN' ) },
			{ icon: 'refresh', text: __( 'Automatic file uploads and sync' ) },
			{ icon: 'gauge', text: __( '300 GB/month, then €0.02 per GB' ) },
		],
	},
};

/** A plan's name on an order line and the receipt. */
export const ORDER_NAME = {
	[ Plan.PREMIUM ]: __( 'Durabl Premium' ),
	[ Plan.FILE_SECURITY ]: __( 'Durabl File security' ),
	[ Plan.EDGE ]: __( 'Durabl Edge protection' ),
	[ Plan.CDN ]: __( 'Durabl CDN' ),
};

const DELIVERY = [ Plan.PREMIUM, Plan.EDGE, Plan.CDN ];
const EDGE = [ Plan.PREMIUM, Plan.EDGE ];
const FILES = [ Plan.PREMIUM, Plan.FILE_SECURITY ];

/**
 * Compare plans: sections of rows, each row naming the plans that include it.
 * `value` replaces the check mark with a figure.
 */
export const COMPARE_SECTIONS = [
	{
		title: __( 'Delivery' ),
		rows: [
			{ label: __( 'Low-latency global CDN' ), plans: DELIVERY },
			{
				label: __( '300 GB a month, then €0.02 per GB' ),
				plans: DELIVERY,
			},
			{ label: __( 'Automatic file uploads and sync' ), plans: DELIVERY },
			{
				label: __( 'Edge caching and SSL certificate management' ),
				plans: EDGE,
			},
		],
	},
	{
		title: __( 'Protection' ),
		rows: [
			{ label: __( 'Edge WAF and DDoS protection' ), plans: EDGE },
			{ label: __( 'AI bot detection' ), plans: EDGE },
			{
				label: __( 'Audit log backups' ),
				plans: EDGE,
				value: __( '30 days' ),
			},
		],
	},
	{
		title: __( 'File security' ),
		rows: [
			{ label: __( 'Deep AI file inspection' ), plans: FILES },
			{ label: __( 'Live threat intelligence' ), plans: FILES },
			{ label: __( 'Full malware scans' ), plans: FILES },
			{ label: __( 'Domain and IP reputation checks' ), plans: FILES },
		],
	},
];

// The panel's add-on behind each plan. Premium is File security and Edge
// protection bought together, priced with the panel's discount for the two.
const ADDON_KEY = {
	[ Plan.FILE_SECURITY ]: 'deep_file_inspection',
	[ Plan.EDGE ]: 'edge_protection',
	[ Plan.CDN ]: 'trafficmind_cdn',
};

const toCents = ( amount ) => Math.round( ( Number( amount ) || 0 ) * 100 );

const sameIds = ( a, b ) =>
	a.length === b.length && a.every( ( id ) => b.includes( id ) );

// Each plan the panel sells on one interval: its add-on ids and price in cents.
const plansOn = ( checkout ) => {
	const addons = checkout?.addons ?? [];
	const plans = {};
	Object.entries( ADDON_KEY ).forEach( ( [ plan, key ] ) => {
		const addon = addons.find( ( a ) => a.key === key );
		// An add-on the panel lists without a price is not sold, never at 0.
		if ( Number( addon?.price ) > 0 ) {
			plans[ plan ] = {
				ids: [ addon.id ],
				price: toCents( addon.price ),
			};
		}
	} );
	const files = plans[ Plan.FILE_SECURITY ];
	const edge = plans[ Plan.EDGE ];
	const ids = files && edge ? [ ...files.ids, ...edge.ids ] : [];
	const bundles = ( checkout?.bundles ?? [] ).filter( ( b ) =>
		sameIds( b.feature_ids ?? [], ids )
	);
	// Premium is the two at the bundle's discount: without a bundle of the two in
	// this currency, it is not sold.
	if ( bundles.length ) {
		// The panel bills the largest discount for the two, so the card shows it.
		const discount = Math.max(
			...bundles.map( ( b ) => toCents( b.amount ) )
		);
		plans[ Plan.PREMIUM ] = {
			ids,
			price: files.price + edge.price - discount,
		};
	}
	return plans;
};

/**
 * The page's catalog from the panel's checkout of each interval: the plans it
 * sells with their prices (cents) and add-on ids per interval — a price is null
 * on an interval the panel does not price the plan on — the trial and where the
 * buyer was last taxed.
 *
 * @param {?{ month: Object, year: Object }} raw `getPlanCatalog()`'s answer.
 * @return {?Object} null until the panel answered
 */
export const catalogFrom = ( raw ) => {
	if ( ! raw ) {
		return null;
	}
	const month = plansOn( raw.month );
	const year = plansOn( raw.year );
	const first = raw.month?.addons?.[ 0 ] ?? raw.year?.addons?.[ 0 ];
	return {
		currency: first?.currency ?? '',
		products: PLAN_ORDER.filter(
			( key ) => month[ key ] || year[ key ]
		).map( ( key ) => ( {
			key,
			price: {
				[ Interval.MONTH ]: month[ key ]?.price ?? null,
				[ Interval.YEAR ]: year[ key ]?.price ?? null,
			},
			ids: {
				[ Interval.MONTH ]: month[ key ]?.ids ?? [],
				[ Interval.YEAR ]: year[ key ]?.ids ?? [],
			},
		} ) ),
		trialDays: raw.month?.trial_eligible ? raw.month.trial_days : 0,
		publishableKey: raw.month?.publishable_key ?? '',
		country: raw.month?.country ?? '',
		postalCode: raw.month?.postal_code ?? '',
		vatId: raw.month?.vat_id ?? '',
		// The countries a VAT ID is accepted from; null from an older panel.
		vatIdCountries: raw.month?.vat_id_countries ?? null,
	};
};

/**
 * Whether the catalog sells a plan on an interval, or on any without one.
 *
 * @param {?Object} catalog    `catalogFrom()`'s answer.
 * @param {string}  key        a `Plan`.
 * @param {string}  [interval] an `Interval`.
 * @return {boolean} false until the catalog answered
 */
export const sells = ( catalog, key, interval ) => {
	const price = catalog?.products?.find( ( p ) => p.key === key )?.price;
	if ( ! price ) {
		return false;
	}
	return interval
		? null !== price[ interval ]
		: Object.values( price ).some( ( cents ) => null !== cents );
};

/**
 * The intervals the catalog sells at least one plan on.
 *
 * @param {?Object} catalog `catalogFrom()`'s answer.
 * @return {string[]} `Interval`s, yearly first as the switch shows them
 */
export const intervalsSold = ( catalog ) =>
	[ Interval.YEAR, Interval.MONTH ].filter( ( interval ) =>
		PLAN_ORDER.some( ( key ) => sells( catalog, key, interval ) )
	);

/**
 * A catalog price in cents.
 *
 * @param {?Object} catalog  `catalogFrom()`'s answer.
 * @param {string}  key      a `Plan`.
 * @param {string}  interval an `Interval`.
 * @return {number} cents, 0 for a plan the catalog does not sell
 */
export const priceOf = ( catalog, key, interval ) =>
	catalog?.products?.find( ( p ) => p.key === key )?.price?.[ interval ] ?? 0;

/**
 * The panel's add-on ids an order buys on an interval.
 *
 * @param {?Object}  catalog  `catalogFrom()`'s answer.
 * @param {string[]} cart     a normalized order.
 * @param {string}   interval an `Interval`.
 * @return {number[]} ids, each once
 */
export const featureIdsFor = ( catalog, cart, interval ) => [
	...new Set(
		cart.flatMap(
			( key ) =>
				catalog?.products?.find( ( p ) => p.key === key )?.ids?.[
					interval
				] ?? []
		)
	),
];

/**
 * Whether Stripe Tax needs a postal code to tax a buyer in a country.
 *
 * @param {string} country ISO code.
 * @return {boolean} true in the US and Canada
 */
export const needsPostalCode = ( country ) =>
	[ 'US', 'CA' ].includes( country );

/**
 * What a plan costs a month at an interval: the monthly price, or the year's
 * price spread over twelve months.
 *
 * @param {Object} catalog  `catalogFrom()`'s answer.
 * @param {string} key      a `Plan`.
 * @param {string} interval an `Interval`.
 * @return {number} cents
 */
export const monthlyPrice = ( catalog, key, interval ) =>
	Interval.YEAR === interval
		? Math.round( priceOf( catalog, key, interval ) / 12 )
		: priceOf( catalog, key, interval );

/**
 * The order's products, tidied: Premium stands alone, and Edge protection
 * replaces CDN, since it includes it.
 *
 * @param {string[]} cart product keys in the order
 * @return {string[]} the same, in `PLAN_ORDER`
 */
export const normalizeCart = ( cart ) => {
	if ( cart.includes( Plan.PREMIUM ) ) {
		return [ Plan.PREMIUM ];
	}
	return PLAN_ORDER.filter(
		( key ) =>
			cart.includes( key ) &&
			! ( Plan.CDN === key && cart.includes( Plan.EDGE ) )
	);
};

/** What a plan's button offers, given the plans the site holds. */
export const PlanAction = {
	GET: 'get',
	CURRENT: 'current',
	INCLUDED: 'included',
	UPGRADE: 'upgrade',
	ADD: 'add',
};

// The plans each plan already covers: Premium holds the other three, Edge
// protection includes CDN.
const COVERS = {
	[ Plan.PREMIUM ]: [ Plan.FILE_SECURITY, Plan.EDGE, Plan.CDN ],
	[ Plan.EDGE ]: [ Plan.CDN ],
};

/**
 * The plans the site holds, read off the licence's capabilities — every one,
 * since a site may have bought several add-ons: `edge` with `file_inspection`
 * is Premium; otherwise each of File security (`file_inspection`), Edge
 * protection (`edge`) and CDN (`cdn`, unless Edge protection already carries
 * it). An inference from the entitlements until the panel names the plans.
 *
 * @param {string[]} features the licence's `features`
 * @return {string[]} `Plan`s, in `PLAN_ORDER`; empty without one
 */
export const heldPlansFrom = ( features ) => {
	const has = ( key ) =>
		Array.isArray( features ) && features.includes( key );
	const files = has( FeatureKeys.FILE_INSPECTION );
	const edge = has( FeatureKeys.EDGE );
	if ( files && edge ) {
		return [ Plan.PREMIUM ];
	}
	return [
		files && Plan.FILE_SECURITY,
		edge && Plan.EDGE,
		! edge && has( FeatureKeys.CDN ) && Plan.CDN,
	].filter( Boolean );
};

/**
 * What a plan's button offers (design: "Has File security · Compare plans"):
 * a plan to buy without one held; else a held plan is "Current plan", a plan a
 * held one covers is included, Premium is an upgrade and the rest add-ons.
 * Upgrade and Add start the same checkout as Get.
 *
 * @param {string}   key  a `Plan`
 * @param {string[]} held the plans the site holds (`heldPlansFrom()`)
 * @return {string} a `PlanAction`
 */
export const planAction = ( key, held = [] ) => {
	if ( ! held.length ) {
		return PlanAction.GET;
	}
	if ( held.includes( key ) ) {
		return PlanAction.CURRENT;
	}
	if ( held.some( ( plan ) => COVERS[ plan ]?.includes( key ) ) ) {
		return PlanAction.INCLUDED;
	}
	return Plan.PREMIUM === key ? PlanAction.UPGRADE : PlanAction.ADD;
};

/** What a downgrade of a held plan does: drop it. A switch is a checkout. */
export const Downgrade = {
	REMOVE: 'remove',
};

/**
 * The downgrade a plan's card offers: removing a held plan while the site holds
 * another. The plans are what the site holds after it, the full set a change
 * sends.
 *
 * @param {string}   key  a `Plan`
 * @param {string[]} held the plans the site holds (`heldPlansFrom()`)
 * @return {?{ kind: string, plans: string[] }} null when the card offers none
 */
export const downgradeFor = ( key, held = [] ) => {
	if ( held.includes( key ) && held.length > 1 ) {
		return {
			kind: Downgrade.REMOVE,
			plans: held.filter( ( plan ) => plan !== key ),
		};
	}
	return null;
};

/**
 * The add-ons a checkout still offers for an order: never one in the order or
 * covered by it, and never one the site already holds or has through a held
 * plan.
 *
 * @param {string[]} cart   a normalized order
 * @param {string[]} [held] the plans the site holds (`heldPlansFrom()`)
 * @return {string[]} product keys, in the design's order
 */
export const addOnsFor = ( cart, held = [] ) =>
	cart.includes( Plan.PREMIUM )
		? []
		: ADDON_ORDER.filter(
				( key ) =>
					! cart.includes( key ) &&
					! ( Plan.CDN === key && cart.includes( Plan.EDGE ) ) &&
					! [ PlanAction.CURRENT, PlanAction.INCLUDED ].includes(
						planAction( key, held )
					)
		  );

/**
 * The order summary from the panel's preview: a line per plan, the bundle
 * discount, the tax, what renews and what is due today. Premium is one line at
 * its price; the discount is shown only for add-ons put together by hand.
 *
 * @param {?Object}  preview  the panel's checkout preview.
 * @param {?Object}  catalog  `catalogFrom()`'s answer.
 * @param {string[]} cart     a normalized order.
 * @param {string}   interval an `Interval`.
 * @return {?{ lines: Array<{ key: string, amount: number }>, discount: number, discountName: string, net: number, rate: number, vat: number, total: number, trialDays: number }} cents; `discount` is negative or 0; null without a preview
 */
export const quoteFrom = ( preview, catalog, cart, interval ) => {
	if ( ! preview ) {
		return null;
	}
	const discount = toCents( preview.discount?.amount );
	const vat = toCents( preview.tax?.amount );
	const amounts = ( preview.lines ?? [] ).map( ( line ) => ( {
		id: line.feature_id,
		amount: toCents( line.amount ),
	} ) );
	const premium = cart.includes( Plan.PREMIUM );
	const planOf = ( id ) =>
		catalog?.products?.find(
			( p ) =>
				Plan.PREMIUM !== p.key && sameIds( p.ids[ interval ], [ id ] )
		)?.key ?? '';

	return {
		lines: premium
			? [
					{
						key: Plan.PREMIUM,
						amount:
							amounts.reduce( ( sum, l ) => sum + l.amount, 0 ) -
							discount,
					},
			  ]
			: amounts.map( ( l ) => ( {
					key: planOf( l.id ),
					amount: l.amount,
			  } ) ),
		discount: premium ? 0 : -discount,
		discountName: premium ? '' : preview.discount?.name ?? '',
		net: toCents( preview.recurring ) - vat,
		rate: ( Number( preview.tax?.percentage ) || 0 ) / 100,
		vat,
		// The account credit the first invoice uses before the card.
		credit: toCents( preview.credit_applied ),
		total: toCents( preview.due_today ),
		trialDays: preview.trial_days ?? 0,
	};
};

/**
 * The order summary from the catalog alone, for a buyer who has not signed up
 * yet: a line per plan at its catalog price and, for File security and Edge
 * protection put together by hand, Premium's bundle discount. No tax: Stripe
 * prices it once there is an account (`vat` is null), so the total is the net.
 *
 * @param {?Object}  catalog  `catalogFrom()`'s answer.
 * @param {string[]} cart     a normalized order.
 * @param {string}   interval an `Interval`.
 * @return {?Object} a quote shaped like `quoteFrom()`'s; null without a catalog
 */
export const catalogQuoteFrom = ( catalog, cart, interval ) => {
	if ( ! catalog ) {
		return null;
	}
	const lines = cart.map( ( key ) => ( {
		key,
		amount: priceOf( catalog, key, interval ),
	} ) );
	const sum = lines.reduce( ( total, line ) => total + line.amount, 0 );
	const bundled =
		cart.includes( Plan.FILE_SECURITY ) &&
		cart.includes( Plan.EDGE ) &&
		sells( catalog, Plan.PREMIUM, interval );
	const discount = bundled
		? priceOf( catalog, Plan.PREMIUM, interval ) -
		  priceOf( catalog, Plan.FILE_SECURITY, interval ) -
		  priceOf( catalog, Plan.EDGE, interval )
		: 0;
	return {
		lines,
		discount,
		discountName: '',
		net: sum + discount,
		rate: 0,
		vat: null,
		credit: 0,
		total: sum + discount,
		trialDays: 0,
	};
};

/**
 * The plans a site holds after a change that adds `cart` to `held`.
 *
 * @param {string[]} held plans the site holds.
 * @param {string[]} cart plans being added.
 * @return {string[]} a normalized order
 */
export const changedPlans = ( held, cart ) =>
	normalizeCart( [ ...held, ...cart ] );

/**
 * The order summary of a change: the plans the site will hold at their catalog
 * prices (File security with Edge protection as Premium), and what is charged
 * today — nothing when the change only reaches the next invoice. The panel's
 * change preview names no tax, so `vat` is null.
 *
 * A subscription of several seats is changed on all of them at prices the
 * catalog's single-seat ones do not give, so its lines carry no amount (null).
 *
 * A change charged at once is broken down from its invoice (`invoice_total`,
 * `tax`): the credit for unused time — what the invoice bills less the plans'
 * prices, so the rows add up —, the tax (negative on a credit), the account
 * credit it takes and what it leaves as account credit.
 *
 * `card` names the subscription's card the change is charged to, "Visa ••••
 * 4242", or '' when the panel does not know it.
 *
 * @param {?Object}  preview   the panel's change preview.
 * @param {?Object}  catalog   `catalogFrom()`'s answer.
 * @param {string[]} plans     `changedPlans()`'s answer.
 * @param {string}   interval  an `Interval`.
 * @param {number}   [seats=1] the subscription's seats.
 * @return {?Object} a quote shaped like `quoteFrom()`'s; null without a preview
 */
export const changeQuoteFrom = (
	preview,
	catalog,
	plans,
	interval,
	seats = 1
) => {
	if ( ! preview ) {
		return null;
	}
	const bundled =
		plans.includes( Plan.FILE_SECURITY ) && plans.includes( Plan.EDGE );
	const shown = bundled
		? [
				Plan.PREMIUM,
				...plans.filter(
					( key ) =>
						! [ Plan.FILE_SECURITY, Plan.EDGE ].includes( key )
				),
		  ]
		: plans;
	const lines = shown.map( ( key ) => ( {
		key,
		amount: seats > 1 ? null : priceOf( catalog, key, interval ),
	} ) );
	const net =
		seats > 1
			? null
			: lines.reduce( ( sum, line ) => sum + line.amount, 0 );
	const total = preview.charged_now
		? toCents( preview.upcoming_invoice_total )
		: 0;
	const invoiced =
		preview.charged_now &&
		null !== ( preview.invoice_total ?? null ) &&
		Boolean( preview.tax );
	const invoiceTotal = invoiced ? toCents( preview.invoice_total ) : 0;
	const vat = invoiced ? toCents( preview.tax.amount ) : null;
	return {
		lines,
		discount: 0,
		discountName: '',
		net,
		seats,
		rate: invoiced ? ( Number( preview.tax.percentage ) || 0 ) / 100 : 0,
		vat,
		// Without every plan's price the rows cannot add up: no credit row then.
		unused:
			invoiced && lines.every( ( line ) => null !== line.amount )
				? invoiceTotal - vat - net
				: 0,
		credit: invoiceTotal > total ? invoiceTotal - total : 0,
		creditAdded: invoiceTotal < 0 ? -invoiceTotal : 0,
		total,
		trialDays: 0,
		nextPaymentAt: preview.next_payment_at
			? new Date( preview.next_payment_at * 1000 ).toISOString()
			: null,
		card: cardLabel( preview.card_brand, preview.card_last4 ),
		// Stripe's brand, e.g. `visa`: the saved card's logo.
		cardBrand: preview.card_last4 ? preview.card_brand || '' : '',
		// A switch to monthly billing waits for the end of the paid year, then.
		scheduled: Boolean( preview.scheduled ),
	};
};

/**
 * The receipt the page shows from the panel's: the order as it was priced, with
 * what was actually paid and its tax, the card and the next payment.
 *
 * @param {Object}   paid           the panel's receipt.
 * @param {Object}   order          the purchase.
 * @param {string[]} order.cart     its plans.
 * @param {string}   order.interval an `Interval`.
 * @param {Object}   order.quote    `quoteFrom()`'s answer it was bought at.
 * @param {string}   order.email    the buyer's email.
 * @return {Object} what `usePlanReceipt` reads
 */
export const receiptFrom = ( paid, { cart, interval, quote, email } ) => ( {
	email,
	cart,
	interval,
	currency: paid.currency,
	payment_method: cardLabel( paid.card_brand, paid.card_last4 ),
	next_payment: paid.next_payment_at,
	receipt_url: paid.receipt_url || null,
	quote: {
		...quote,
		vat: toCents( paid.tax?.amount ),
		rate: ( Number( paid.tax?.percentage ) || 0 ) / 100,
		// The account credit Stripe took before the card, so the rows add up.
		credit: toCents( paid.credit_applied ),
		total: toCents( paid.amount_paid ),
	},
} );

/**
 * An amount as money, "€21.20"; with `trim` a whole amount drops its cents
 * ("€199").
 *
 * @param {number}  cents       the amount
 * @param {string}  currency    ISO currency code
 * @param {Object}  [opts]      options
 * @param {boolean} [opts.trim] drop ".00" from a whole amount
 * @return {string} the formatted amount
 */
export const formatMoney = ( cents, currency, { trim = false } = {} ) => {
	const whole = 0 === cents % 100;
	return new Intl.NumberFormat( getLocale(), {
		style: 'currency',
		currency: currency || 'EUR',
		minimumFractionDigits: trim && whole ? 0 : 2,
		maximumFractionDigits: 2,
	} ).format( cents / 100 );
};

/**
 * A VAT rate as a percentage, "8.1%".
 *
 * @param {number} rate the rate, 0.081
 * @return {string} the formatted rate
 */
export const formatRate = ( rate ) =>
	new Intl.NumberFormat( getLocale(), {
		style: 'percent',
		maximumFractionDigits: 2,
	} ).format( rate );
