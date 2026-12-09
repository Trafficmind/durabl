import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, formatDate, sprintf } from 'lib/i18n';
import { getCountryOptions } from 'lib/countries';
import {
	useLicenseQuery,
	useSubscriptionsQuery,
	useSyncLicenseMutation,
} from 'hooks/useLicense';
import { ErrorKind, errorKind, errorMessage } from 'lib/apiError';
import {
	useChangePreviewQuery,
	useChangeStatusQuery,
	useChangeSubscriptionMutation,
	useCheckoutPreviewQuery,
	useCheckoutReceiptQuery,
	useCheckoutStatusQuery,
	useCompleteCheckoutMutation,
	useCreateCheckoutMutation,
	usePlanCatalogQuery,
} from '../../../hooks/usePlansApi';
import { PlansStage } from '../../../hooks/usePlans';
import {
	Interval,
	ORDER_NAME,
	PLAN_COPY,
	Plan,
	addOnsFor,
	asPremium,
	catalogFrom,
	changeQuoteFrom,
	changedPlans,
	featureIdsFor,
	heldPlansFrom,
	formatMoney,
	formatRate,
	needsPostalCode,
	normalizeCart,
	priceOf,
	quoteFrom,
	catalogQuoteFrom,
	receiptFrom,
	sells,
} from '../../../lib/pricing';
import { PRIVACY_URL, TERMS_URL } from '../../../lib/links';
import { loadStripe } from 'lib/stripe';
import {
	PaymentField,
	PaymentNotice,
	paymentNotice,
	refusedFields,
} from '../../paymentProblems';
import { DEFAULT_COUNTRY, UNBILLED_COUNTRIES } from '../../../lib/country';
import { useCardFields } from 'hooks/useCardFields';
import { PAY_METHODS, PayMethod } from '../../paymentMethods';
import { useExpressCheckout } from './useExpressCheckout';
import { changeReview, unusedDays } from '../../changeReview';
import { useUpdateCard } from '../../../../settings/general/components/SubscriptionCard/hooks/useUpdateCard';
// Relative, not the alias: the hook's tests load it for real.
import { ENDED_PURCHASE_STATUSES } from '../../../../../lib/purchaseStatus';

// The countries the panel bills.
const COUNTRY_OPTIONS = getCountryOptions().filter(
	( option ) => ! UNBILLED_COUNTRIES.has( option.value )
);

// A day in milliseconds, for the trial's first-payment date.
const DAY_MS = 24 * 60 * 60 * 1000;

// The renewal sentence and an add-on's price, by interval: each string stays a
// literal in its own call (see frontend/CLAUDE.md → i18n).
const RENEWAL = {
	[ Interval.MONTH ]: ( price ) =>
		sprintf(
			/* translators: %s: the price, e.g. "€16.80". */
			__(
				'Renews automatically every month at %s + VAT. Cancel anytime in Settings.'
			),
			price
		),
	[ Interval.YEAR ]: ( price ) =>
		sprintf(
			/* translators: %s: the price, e.g. "€199.00". */
			__(
				'Renews automatically every year at %s + VAT. Cancel anytime in Settings.'
			),
			price
		),
};

// The tax row's label: "VAT (Switzerland, 8.1%)" (Figma 13258:129125), the
// rate alone without a country, and no rate before the order is priced ("VAT
// 0%" would promise none).
// Each translated once, unconditionally (see frontend/CLAUDE.md → i18n).
const VAT = __( 'VAT' );
/* translators: 1: a country, e.g. "Switzerland"; 2: the VAT rate, e.g. "8.1%". */
const VAT_IN_COUNTRY = __( 'VAT (%1$s, %2$s)' );
/* translators: %s: the VAT rate, e.g. "8.1%". */
const VAT_AT_RATE = __( 'VAT %s' );
const vatLabelFor = ( quote, countryName ) => {
	if ( ! quote ) {
		return VAT;
	}
	const rate = formatRate( quote.rate ?? 0 );
	if ( countryName ) {
		return sprintf( VAT_IN_COUNTRY, countryName, rate );
	}
	return sprintf( VAT_AT_RATE, rate );
};

// The plan box's price suffix (Figma 13258:129107), by interval; a change's
// review names the tax beside it (Figma 13306:127733).
const PER_INTERVAL = {
	[ Interval.MONTH ]: __( '/ month' ),
	[ Interval.YEAR ]: __( '/ year' ),
};
const PER_INTERVAL_TAXED = {
	[ Interval.MONTH ]: __( '/ month + VAT' ),
	[ Interval.YEAR ]: __( '/ year + VAT' ),
};

// A change's renewal (Figma 13306:127758): the next payment's date, then the
// price by interval.
const RENEWAL_ON = {
	[ Interval.MONTH ]: ( date, price ) =>
		sprintf(
			/* translators: 1: a date, e.g. "27 December 2026"; 2: the price, e.g. "€21.20". */
			__(
				'Renews automatically on %1$s, then monthly at %2$s + VAT. Cancel anytime in Settings.'
			),
			date,
			price
		),
	[ Interval.YEAR ]: ( date, price ) =>
		sprintf(
			/* translators: 1: a date, e.g. "27 November 2027"; 2: the price, e.g. "€212.00". */
			__(
				'Renews automatically on %1$s, then yearly at %2$s + VAT. Cancel anytime in Settings.'
			),
			date,
			price
		),
};

// The review's billing row (Figma 13306:128084): the country, and the VAT ID
// where the account has one.
const billingLine = ( country, vatId ) =>
	vatId
		? sprintf(
				/* translators: 1: a country, e.g. "Switzerland"; 2: a VAT ID, e.g. "CHE-123.456.789 MWST". */
				__( '%1$s · VAT no. %2$s' ),
				country,
				vatId
		  )
		: country;

// The order's features in the summary: every plan's, each named once.
const orderFeatures = ( keys ) => {
	const seen = new Set();
	return keys
		.flatMap( ( key ) => PLAN_COPY[ key ]?.features ?? [] )
		.filter( ( feature ) => {
			if ( seen.has( feature.text ) ) {
				return false;
			}
			seen.add( feature.text );
			return true;
		} );
};

// A switch to monthly billing that waits for the end of the paid year.
const scheduledNote = ( date ) =>
	sprintf(
		/* translators: %s: a date, e.g. "Mar 1, 2027". */
		__(
			'Your plan switches to monthly billing on %s. Nothing is charged today, and the paid year is kept.'
		),
		date
	);

// A change of several seats has no single-seat price to name.
const RENEWAL_UNPRICED = {
	[ Interval.MONTH ]: __(
		'Renews automatically every month. Cancel anytime in Settings.'
	),
	[ Interval.YEAR ]: __(
		'Renews automatically every year. Cancel anytime in Settings.'
	),
};

const ADDON_PRICE = {
	[ Interval.MONTH ]: ( price ) =>
		/* translators: %s: the add-on's price, e.g. "€9.70". */
		sprintf( __( '+%s / month' ), price ),
	[ Interval.YEAR ]: ( price ) =>
		/* translators: %s: the add-on's price, e.g. "€93.12". */
		sprintf( __( '+%s / year' ), price ),
};

// An add-on's button (Figma 12120:117442, 12120:368842): Add; once in the
// order Added, which reads Remove under the pointer or focus. Translated one by
// one (see frontend/CLAUDE.md → i18n).
const ADD_ON_ACTION = {
	add: __( 'Add' ),
	added: __( 'Added' ),
	remove: __( 'Remove' ),
};

// Edge protection's order line when it took the place of the CDN the checkout
// began with (Figma 12120:116900).
const EDGE_WITH_CDN = __( 'Edge protection + CDN' );

// What a refused VAT ID says in its bubble (Figma 12224:119778).
const VAT_REFUSED = __(
	'The VAT ID could not be verified. Check the number and try again.'
);

// What an empty postal code says in its bubble, once the buyer left the field.
const POSTAL_NEEDED = __( 'Enter your postal code to calculate the tax.' );

const PURCHASE_FAILED = __( 'The purchase could not be completed. Try again.' );
const PREVIEW_FAILED = __( 'The order could not be priced. Try again.' );
const PRICE_CHANGED = __(
	'The amount due today changed. Check the order and try again.'
);

// Why a free order was not bought: its price changed, or the panel's words.
const freeRefusal = ( error ) =>
	'price_changed' === error?.code
		? PRICE_CHANGED
		: errorMessage( error, PURCHASE_FAILED );
const STRIPE_FAILED = __(
	'The payment form could not be loaded. Check your connection and reload the page.'
);
const STILL_WAITING = __(
	'Your payment went through. The plan switches on in a few minutes; reload the page later.'
);

// What Stripe said of a purchase once it was confirmed here: paid, still with
// the bank (`processing`: the plan waits for it, and it may yet fail), or a
// trial's card saved — nothing paid.
const PaidOutcome = {
	PAID: 'paid',
	PROCESSING: 'processing',
	TRIAL: 'trial',
};
const paidOutcome = ( intent ) =>
	'processing' === intent?.status ? PaidOutcome.PROCESSING : PaidOutcome.PAID;

// The plan not live after the wait, said by that outcome: only a payment Stripe
// confirmed is said to have gone through. Translated one by one (see
// frontend/CLAUDE.md → i18n).
const WAITING = {
	[ PaidOutcome.PAID ]: STILL_WAITING,
	[ PaidOutcome.PROCESSING ]: __(
		'Your bank is still processing the payment. The plan switches on once it completes; reload the page later.'
	),
	[ PaidOutcome.TRIAL ]: __(
		'Your card was confirmed. The trial starts in a few minutes; reload the page later.'
	),
};

const LIVE = [ 'active', 'trialing' ];
const NOT_OWNED = __(
	'This site’s plan belongs to another Trafficmind account. Change it from that account.'
);
const NOT_OFFERED = __(
	'This plan is not offered on your subscription’s billing period.'
);
const CARD_REFUSED = __(
	'The card on your subscription was refused. Update the card in Settings, then try again.'
);
const CHANGE_NOT_APPLIED = __(
	'The change was not applied because its payment was not completed. Try again.'
);
// The panel's answer to a change to the plan the subscription already has.
const NOTHING_TO_CHANGE = 'nothing_to_change';
const PLAN_MATCHES = __( 'Your plan already matches this choice.' );

// What the payment step says over the payment form (Figma 12224:120195), by
// `PaymentNotice`: a tone, the design's glyph where it is not the tone's, the
// title and the line under it. Already active names the site, so it is built
// with the host below. Translated one by one (see frontend/CLAUDE.md → i18n).
const NOTICE = {
	[ PaymentNotice.DECLINED ]: {
		tone: 'critical',
		title: __( 'Your card was declined' ),
		description: __( 'Try another card or payment method' ),
	},
	[ PaymentNotice.INSUFFICIENT_FUNDS ]: {
		tone: 'critical',
		title: __( 'Insufficient funds' ),
		description: __(
			'Your card doesn’t have enough funds. Try another card'
		),
	},
	[ PaymentNotice.AUTHENTICATION_FAILED ]: {
		tone: 'critical',
		title: __( 'We couldn’t verify your payment' ),
		description: __(
			'Authentication was cancelled or failed. Try again or use another card'
		),
	},
	[ PaymentNotice.FAILED ]: {
		tone: 'critical',
		title: __( 'Something went wrong' ),
		description: __(
			'We couldn’t process your payment. Your card wasn’t charged. Try again'
		),
	},
	[ PaymentNotice.TOO_MANY_ATTEMPTS ]: {
		tone: 'critical',
		icon: 'clock',
		title: __( 'Too many attempts' ),
		description: __( 'Please wait a few minutes and try again' ),
	},
	[ PaymentNotice.METHOD_UNAVAILABLE ]: {
		tone: 'critical',
		title: __( 'This payment method isn’t available' ),
		description: __( 'Choose Card and try again' ),
	},
	[ PaymentNotice.ALREADY_ACTIVE ]: {
		tone: 'info',
		description: __( 'You can manage it in settings' ),
	},
};

// Stripe's and the panel's refusals in the codes `paymentProblems` reads. A
// form Stripe refused before anything was sent says so in its own fields.
const STRIPE_CODES = {
	payment_intent_authentication_failure: PaymentNotice.AUTHENTICATION_FAILED,
	setup_intent_authentication_failure: PaymentNotice.AUTHENTICATION_FAILED,
	subscription_exists: PaymentNotice.ALREADY_ACTIVE,
};
const purchaseRefusal = ( error ) => {
	if ( ! error || 'validation_error' === error.type ) {
		return null;
	}
	let code = STRIPE_CODES[ error.code ] ?? error.code;
	if (
		PaymentNotice.DECLINED === error.code &&
		PaymentNotice.INSUFFICIENT_FUNDS === error.decline_code
	) {
		code = PaymentNotice.INSUFFICIENT_FUNDS;
	}
	return { code, data: error.data, message: error.message };
};

// Where PayPal or Klarna returns the buyer after the approval: Settings,
// marked with the purchase's subscription id (never a secret), which asks the
// panel about that purchase until the plan is live.
const returnUrl = ( subscriptionUuid ) => {
	const url = new URL(
		window.durabl?.adminUrls?.settings || window.location.href,
		window.location.href
	);
	url.searchParams.set( 'tm_checkout', subscriptionUuid || '1' );
	return url.toString();
};

// Stripe's own refusal (a declined card, a failed bank check) is said in its
// words; anything else is the panel's.
const payMessage = ( error ) => {
	if ( ! error ) {
		return null;
	}
	return error.type && error.message
		? error.message
		: errorMessage( error, PURCHASE_FAILED );
};

// How long the VAT ID and postal code rest before the order is priced again.
const TYPING_MS = 500;

// The payment step's heading in its card (Figma 12065:113207).
const TITLE = __( 'Payment details' );
// Under the total until the buyer signed up: Stripe taxes an account's order.
const UNTAXED_NOTE = __(
	'VAT, where it applies, is added once your email is verified.'
);
const SUBTITLE = __( 'Add a payment method to activate your plan' );
// translators: %s: the plan being bought, e.g. "Durabl Premium".
const UPGRADE_TO = __( 'Upgrade to %s' );
// Under Payment method while the change preview has not named the card.
const CHANGE_CARD_UNKNOWN = __( 'Your subscription’s payment method' );
// The primary button of a purchase and of a change.
const ACTION = {
	purchase: __( 'Complete purchase' ),
};

/**
 * The checkout (Plans design, "Checkout" boards) of a connected account — the
 * Plans page offers none without one — the add-ons, Stripe's payment form and
 * the billing country, beside
 * the order summary. "Complete purchase" starts the purchase in the panel, has
 * Stripe confirm it in the form (3-D Secure included), waits until the panel
 * switches the plan on and hands the receipt up. Card details stay in Stripe's
 * form.
 *
 * @param {Object}   props
 * @param {string}   props.stage        a checkout `PlansStage`
 * @param {string[]} props.cart         the order's products
 * @param {Function} props.onCartChange `( cart ) => void`
 * @param {boolean}  [props.replace]    a change replaces the site's plans with the cart ("Switch to …"), rather than adding to them
 * @param {string}   props.interval     an `Interval`, a purchase's; a change keeps the subscription's
 * @param {boolean}  [props.connected]  the site has a connected account; without one the order is priced from the catalog with no tax, and nothing is paid until the buyer signed up (`useCheckoutSignIn`)
 * @param {string}   props.accountEmail the connected account's email, or ''
 * @param {Function} props.onBack       back to the plan list
 * @param {Function} props.onDone       `( receipt ) => void`
 */
export const useCheckout = ( {
	stage,
	cart,
	onCartChange,
	replace = false,
	interval: chosenInterval,
	connected = true,
	accountEmail,
	onBack,
	onDone,
} ) => {
	// The buyer's choice; until then where the account was last taxed. On a
	// site with no account it also picks the catalog's currency.
	const [ chosenCountry, setCountry ] = useState( null );
	const { data } = usePlanCatalogQuery( chosenCountry ?? DEFAULT_COUNTRY );
	const catalog = catalogFrom( data );
	const country = chosenCountry ?? ( catalog?.country || DEFAULT_COUNTRY );
	const { data: license } = useLicenseQuery();
	const held = heldPlansFrom( license?.features );
	const create = useCreateCheckoutMutation();
	const finish = useCompleteCheckoutMutation();
	const sync = useSyncLicenseMutation();
	const change = useChangeSubscriptionMutation();

	// The plan the checkout began with: the add-ons are offered against it, so
	// the list stays put as they are added and removed.
	const [ base ] = useState( () => cart[ 0 ] );
	const [ removeHint, setRemoveHint ] = useState( null );

	// A site that holds a plan changes its subscription instead of buying a
	// second one; it must be one of the connected account's own.
	const changing = held.length > 0;
	const {
		data: account,
		isSuccess: accountRead,
		error: accountError,
	} = useSubscriptionsQuery( { enabled: changing } );
	const owned = account?.subscriptions?.find(
		( subscription ) => subscription.active_on_this_site
	);
	// A change adding to the site's plans keeps the subscription on its own
	// interval: a yearly plan is never moved to monthly by adding to it. A switch
	// ("Switch to …", "Switch to yearly") is on the tab's interval.
	const switchesInterval =
		changing &&
		( replace || held.includes( base ) ) &&
		Boolean( owned?.billing_interval ) &&
		chosenInterval !== owned.billing_interval;
	const interval = switchesInterval
		? chosenInterval
		: ( changing && owned?.billing_interval ) || chosenInterval;

	const email = accountEmail;
	const [ paying, setPaying ] = useState( false );
	const [ payError, setPayError ] = useState( null );
	const [ paid, setPaid ] = useState( null );
	const updateCard = useUpdateCard();
	// The card is replaced only on the account's own subscription, and not
	// while the change is being made.
	const canChangeCard =
		changing && Boolean( owned?.subscription_uuid ) && ! paying;
	// Change opens Stripe's card form in place of the saved card; "Change plan"
	// then saves the new card first and applies the change on it.
	const cardFormOpen = changing && updateCard.open && ! updateCard.saved;
	// The panel answered that the held change will not be applied.
	const [ notApplied, setNotApplied ] = useState( false );
	const [ postalCode, setPostalCode ] = useState( catalog?.postalCode ?? '' );
	// The buyer left the postal code field at least once.
	const [ postalTouched, setPostalTouched ] = useState( false );
	const [ vatId, setVatId ] = useState( catalog?.vatId ?? '' );
	const [ vatOpen, setVatOpen ] = useState( Boolean( catalog?.vatId ) );
	const [ typed, setTyped ] = useState( { vatId, postalCode } );
	// The VAT ID was edited since the purchase refused it.
	const [ vatEdited, setVatEdited ] = useState( false );
	const vatRef = useRef( null );
	// A purchase or a held change already started, by its order: a retry after a
	// refused card confirms it again instead of starting another one.
	const started = useRef( null );
	// A card saved in the review just before the change: the one it charged,
	// which the quote taken at the click does not name yet.
	const paidCard = useRef( '' );

	useEffect( () => {
		const timer = setTimeout(
			() =>
				setTyped( {
					vatId: vatId.trim(),
					postalCode: postalCode.trim(),
				} ),
			TYPING_MS
		);
		return () => clearTimeout( timer );
	}, [ vatId, postalCode ] );

	// "Add VAT ID" swaps the link for the field: focus follows, or it is lost.
	useEffect( () => {
		if ( vatOpen ) {
			vatRef.current?.focus();
		}
	}, [ vatOpen ] );

	// A change bills in the subscription's own currency, which its preview
	// names below; a purchase in the account's.
	let currency = catalog?.currency;
	// A whole amount drops its cents ("€199"), as the plan list's.
	const money = ( cents ) => formatMoney( cents, currency, { trim: true } );
	const onPayment = PlansStage.PAYMENT === stage;
	const plans =
		changing && ! replace
			? changedPlans( held, cart )
			: normalizeCart( cart );
	const featureIds = featureIdsFor( catalog, plans, interval );

	// Never a plan the site already holds or has through a held one, nor one
	// this interval does not sell.
	const offeredAddOns = addOnsFor( [ base ], replace ? [] : held ).filter(
		( key ) => sells( catalog, key, interval )
	);
	// Edge protection in place of the CDN the checkout began with.
	const edgeForCdn = Plan.CDN === base && cart.includes( Plan.EDGE );
	// The order's lines: the plan the checkout began with — or what replaced
	// it — first, then the add-ons in the list's order.
	const rank = ( key ) =>
		key === base || ( Plan.EDGE === key && edgeForCdn )
			? -1
			: offeredAddOns.indexOf( key );
	// The postal code is the buyer's only where the field is shown.
	const asksPostalCode = needsPostalCode( country );
	// So is the VAT ID: it is asked only where the panel accepts one.
	const asksVatId =
		! catalog?.vatIdCountries || catalog.vatIdCountries.includes( country );
	const sentVatId = asksVatId ? typed.vatId : '';
	const priceable =
		connected &&
		onPayment &&
		! changing &&
		featureIds.length > 0 &&
		Boolean( country ) &&
		( ! asksPostalCode || Boolean( typed.postalCode ) );
	const preview = useCheckoutPreviewQuery(
		{
			feature_ids: featureIds,
			billing_interval: interval,
			country,
			postal_code: asksPostalCode ? typed.postalCode : '',
			vat_id: sentVatId,
		},
		priceable
	);
	// The site holds a plan this page did not know of: the panel refuses the
	// preview as it would the purchase. The licence is read again, so the page
	// offers its change.
	const previewExists =
		! changing && 'subscription_exists' === preview.error?.code
			? preview.error
			: null;
	useEffect( () => {
		if ( previewExists ) {
			sync.mutate();
		}
		// Once per refusal; `sync` is stable for the component's life.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ previewExists ] );

	// A change is priced on the subscription's interval, which may not sell
	// every plan the tab showed.
	const offered = plans.every( ( key ) => sells( catalog, key, interval ) );
	const changePriceable =
		onPayment &&
		changing &&
		Boolean( owned ) &&
		offered &&
		featureIds.length > 0;
	const changePreview = useChangePreviewQuery(
		{
			subscription_uuid: owned?.subscription_uuid,
			feature_ids: featureIds,
			billing_interval: interval,
		},
		changePriceable
	);
	// A change refused because the plan already is the order: the licence this
	// page read is behind, so it is read again.
	const previewMatches =
		changing && NOTHING_TO_CHANGE === changePreview.error?.code;
	useEffect( () => {
		if ( previewMatches ) {
			sync.mutate();
		}
		// Once per refusal; `sync` is stable for the component's life.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ previewMatches ] );
	if ( changing && changePreview.data?.currency ) {
		currency = changePreview.data.currency;
	}
	const pricing = changing ? changePreview : preview;
	let quote = null;
	if ( ! connected ) {
		quote = catalogQuoteFrom( catalog, plans, interval );
	} else if ( priceable ) {
		quote = quoteFrom( preview.data, catalog, interval );
	} else if ( changePriceable ) {
		quote = changeQuoteFrom(
			changePreview.data,
			catalog,
			plans,
			interval,
			owned?.quantity ?? 1
		);
	}
	// The total is for what was typed half a second ago: until the fields rest,
	// it is not yet the order the buyer would pay.
	const settled =
		vatId.trim() === typed.vatId && postalCode.trim() === typed.postalCode;
	const priced =
		Boolean( quote ) &&
		! pricing.isError &&
		! pricing.isPlaceholderData &&
		( changing || settled );
	const priceOrDash = ( cents ) =>
		quote && null !== cents && undefined !== cents ? money( cents ) : '—';
	// A minus sign, not a hyphen, as the credit for unused time.
	const signed = ( cents ) =>
		0 > cents ? `−${ money( -cents ) }` : money( cents );
	// The order's plans in the summary's order: the box names them all.
	const orderKeys = asPremium(
		[ ...( quote?.lines ?? plans.map( ( key ) => ( { key } ) ) ) ]
			.sort( ( a, b ) => rank( a.key ) - rank( b.key ) )
			.map( ( line ) => line.key )
	);
	// A change sends no country: it names only the one the account is taxed
	// in, never the form's default.
	const taxedIn = changing ? catalog?.country || '' : country;
	const countryName =
		COUNTRY_OPTIONS.find( ( option ) => option.value === taxedIn )?.label ??
		null;
	// Under the order's lines: what the total does not say on its own.
	const trialDays = quote?.trialDays ?? 0;
	const seats = quote?.seats ?? 1;
	// A trial names its first payment before it is confirmed (ToS §7, the card
	// networks' rules): the panel's recurring amount, tax included, on the day
	// the trial ends. Stripe counts the days from the subscription's creation,
	// moments after this, so the date is today plus the trial's length.
	const trialEndsAt = new Date(
		Date.now() + trialDays * DAY_MS
	).toISOString();
	const trialNote = sprintf(
		/* translators: 1: the trial's length in days; 2: the first payment, tax included, e.g. "€18.16"; 3: its date, e.g. "Dec 17, 2026". */
		_n(
			'The first %1$d day is free: nothing is charged today. Your first payment of %2$s is on %3$s.',
			'The first %1$d days are free: nothing is charged today. Your first payment of %2$s is on %3$s.',
			trialDays
		),
		trialDays,
		priceOrDash( quote ? quote.net + ( quote.vat ?? 0 ) : null ),
		formatDate( trialEndsAt, {
			month: 'short',
			day: 'numeric',
			year: 'numeric',
		} )
	);
	const seatsNote = sprintf(
		/* translators: %d: the subscription's seats. */
		_n(
			'The change applies to the %d seat of your subscription.',
			'The change applies to all %d seats of your subscription.',
			seats
		),
		seats
	);
	// A change's review (Figma 13306:127580): what ends and what starts.
	const review = changing
		? changeReview( {
				held,
				plans: orderKeys,
				from: owned?.billing_interval || interval,
				to: interval,
				chargedNow: ( quote?.total ?? 0 ) > 0,
				credit: quote?.unused < 0 ? signed( quote.unused ) : null,
				days: unusedDays( owned?.paid_until, Date.now() ),
		  } )
		: null;
	let summaryNote = null;
	if ( ! connected ) {
		summaryNote = UNTAXED_NOTE;
	} else if ( quote?.scheduled && quote.nextPaymentAt ) {
		summaryNote = scheduledNote(
			formatDate( quote.nextPaymentAt, {
				month: 'short',
				day: 'numeric',
				year: 'numeric',
			} )
		);
	} else if ( trialDays > 0 ) {
		summaryNote = trialNote;
	} else if ( seats > 1 ) {
		summaryNote = seatsNote;
	}

	// The card number, expiry and security code as Stripe's separate fields
	// (Figma "Card Details"); not before the account's catalog, which carries
	// the key, is read.
	// The method row (Figma 13251:128649). A trial saves a card only (the
	// panel's setup takes no other), so it offers no row.
	const [ chosenMethod, setMethod ] = useState( PayMethod.CARD );
	const offersMethods = 0 === ( quote?.trialDays ?? 0 );
	const payMethod = offersMethods ? chosenMethod : PayMethod.CARD;
	const payment = useCardFields( {
		enabled:
			connected &&
			Boolean( catalog ) &&
			onPayment &&
			! changing &&
			PayMethod.CARD === payMethod,
		publishableKey: catalog?.publishableKey,
	} );

	// Once paid, the panel is asked until the plan is live, then for its receipt.
	const status = useCheckoutStatusQuery( paid?.uuid ?? null );
	const live = LIVE.includes( status.data?.status );
	const receipt = useCheckoutReceiptQuery( paid?.uuid ?? null, live );
	// Only once the panel has been asked its last time, not between two asks.
	const stillWaiting = Boolean( paid ) && ! live && status.spent;
	// A purchase the panel ended without making it live failed: the wait ends
	// and the buyer may try again.
	const purchaseEnded =
		Boolean( paid ) &&
		! paid.changed &&
		ENDED_PURCHASE_STATUSES.includes( status.data?.status );
	useEffect( () => {
		if ( ! purchaseEnded ) {
			return;
		}
		started.current = null;
		setPaid( null );
		setPaying( false );
		setPayError( { code: PaymentNotice.FAILED } );
	}, [ purchaseEnded ] );

	// A change held for its payment is asked until it is applied, or until the
	// panel says it never will be (its payment expired).
	const changeStatus = useChangeStatusQuery(
		paid?.heldUuid ?? null,
		paid?.plan
	);
	const changeFailed = Boolean( paid?.heldUuid ) && changeStatus.failed;
	const changeWaiting =
		Boolean( paid?.heldUuid ) &&
		'applied' !== changeStatus.data?.status &&
		! changeFailed &&
		changeStatus.spent;

	// A change that will not be applied ends the wait: the buyer may try again.
	useEffect( () => {
		if ( ! changeFailed ) {
			return;
		}
		started.current = null;
		setPaid( null );
		setNotApplied( true );
		setPaying( false );
	}, [ changeFailed ] );

	useEffect( () => {
		if ( ! paid?.changed ) {
			return;
		}
		if ( paid.heldUuid && 'applied' !== changeStatus.data?.status ) {
			return;
		}
		// A scheduled switch moves no entitlement until it starts.
		if ( ! paid.scheduled ) {
			sync.mutate();
		}
		onDone( {
			email,
			cart: plans,
			interval,
			currency,
			// The card a change charged today: one saved in the review just
			// before, or the one the review named.
			payment_method:
				paid.quote.total > 0
					? paidCard.current || paid.quote.card || ''
					: '',
			next_payment: paid.startsAt ?? paid.quote.nextPaymentAt,
			receipt_url: null,
			quote: paid.quote,
			// The credit row's label as the review said it when confirmed: by
			// now the subscription may read as changed.
			unusedLabel: paid.unusedLabel ?? null,
			changed: true,
			scheduled: Boolean( paid.scheduled ),
		} );
		// Once the change is applied; the order is the one that was confirmed.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ paid, changeStatus.data?.status ] );

	useEffect( () => {
		if ( ! receipt.data || ! paid ) {
			return;
		}
		sync.mutate();
		onDone(
			receiptFrom( receipt.data, {
				cart,
				interval,
				quote: paid.quote,
				email,
			} )
		);
		// Once per receipt; the order is the one that was paid.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ receipt.data ] );

	// The plan is live even when its receipt cannot be read: finish with the
	// order as it was paid, without the card and the receipt link.
	useEffect( () => {
		if ( ! receipt.isError || ! paid ) {
			return;
		}
		sync.mutate();
		onDone( {
			email,
			cart,
			interval,
			currency,
			payment_method: '',
			next_payment: null,
			receipt_url: null,
			quote: paid.quote,
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ receipt.isError ] );

	// A purchase due nothing today and with no trial (a credit or a full
	// discount) is bought without a card: Stripe builds no form for it.
	const free =
		connected &&
		! changing &&
		priced &&
		0 === quote.total &&
		0 === ( quote.trialDays ?? 0 );

	// Apple Pay / Google Pay: a paid order, priced, not a trial or a change.
	const canExpress =
		connected &&
		onPayment &&
		priced &&
		! changing &&
		! free &&
		offersMethods &&
		! paying;

	const canPurchase =
		connected &&
		onPayment &&
		priced &&
		( changing
			? ! cardFormOpen || updateCard.ready
			: free ||
			  ( PayMethod.CARD === payMethod
					? payment.ready && payment.complete
					: Boolean( catalog?.publishableKey ) ) ) &&
		! paying;

	const completeChange = async () => {
		const body = {
			subscription_uuid: owned.subscription_uuid,
			feature_ids: featureIds,
			billing_interval: interval,
		};
		const order = JSON.stringify( body );
		const begun = started.current?.order === order;
		const answer = begun
			? started.current.answer
			: await change.mutateAsync( body );
		started.current = { order, answer };
		if ( 'scheduled' === answer.status ) {
			setPaid( {
				changed: true,
				unusedLabel: review?.creditLabel ?? null,
				scheduled: true,
				startsAt: answer.starts_at ?? null,
				quote,
			} );
			return;
		}
		if ( 'payment_required' !== answer.status ) {
			setPaid( {
				changed: true,
				unusedLabel: review?.creditLabel ?? null,
				quote,
			} );
			return;
		}
		const Stripe = await loadStripe();
		const stripe = Stripe( catalog.publishableKey );
		const { paymentIntent, error: readError } =
			await stripe.retrievePaymentIntent( answer.client_secret );
		if ( readError ) {
			throw readError;
		}
		// A payment that can no longer be confirmed: one left after a failed
		// confirmation is asked of the panel again, a fresh one is a refused card.
		if ( 'requires_payment_method' === paymentIntent.status ) {
			started.current = null;
			if ( begun ) {
				return completeChange();
			}
			throw { type: 'card_error', message: CARD_REFUSED };
		}
		// What Stripe says of the payment decides what the wait says: one still
		// with the bank is not said to have gone through.
		let outcome = paidOutcome( paymentIntent );
		// The bank asks to confirm the charge (3-D Secure).
		if ( 'requires_action' === paymentIntent.status ) {
			const { error, paymentIntent: confirmed } =
				await stripe.handleNextAction( {
					clientSecret: answer.client_secret,
				} );
			if ( error ) {
				throw error;
			}
			outcome = paidOutcome( confirmed );
		}
		setPaid( {
			changed: true,
			unusedLabel: review?.creditLabel ?? null,
			heldUuid: owned.subscription_uuid,
			plan: { feature_ids: featureIds, billing_interval: interval },
			quote,
			outcome,
		} );
	};

	// PayPal or Klarna: the buyer approves the payment on their page and comes
	// back to Settings' purchase return. A payment Stripe does not take the
	// method for (the panel decides the subscription's methods) is refused
	// here, before the buyer is sent anywhere.
	const confirmAway = async ( kind, begun ) => {
		const Stripe = await loadStripe();
		const stripe = Stripe( catalog.publishableKey );
		const { paymentIntent } = await stripe.retrievePaymentIntent(
			begun.client_secret
		);
		if (
			paymentIntent &&
			! ( paymentIntent.payment_method_types ?? [] ).includes( kind )
		) {
			return { error: { code: PaymentNotice.METHOD_UNAVAILABLE } };
		}
		const returnTo = returnUrl( begun.subscription_uuid );
		if ( PayMethod.PAYPAL === kind ) {
			return stripe.confirmPayPalPayment( begun.client_secret, {
				return_url: returnTo,
			} );
		}
		// Klarna asks for the buyer's email and country.
		return stripe.confirmKlarnaPayment( begun.client_secret, {
			payment_method: {
				billing_details: { email, address: { country } },
			},
			return_url: returnTo,
		} );
	};

	// `wallet` is Apple Pay or Google Pay approved in Stripe's express buttons:
	// `{ stripe, elements, event }`. It pays the order the card would, with
	// the wallet's payment instead of the card fields.
	const complete = async ( wallet = null ) => {
		if ( wallet ? ! canExpress : ! canPurchase ) {
			wallet?.event?.paymentFailed?.();
			return;
		}
		if ( changing && ! wallet ) {
			setPayError( null );
			setNotApplied( false );
			setPaying( true );
			// A new card typed in place: saved first, its refusal said under
			// the form, and nothing changed without it.
			paidCard.current = '';
			if ( cardFormOpen ) {
				const saved = await updateCard.save();
				if ( ! saved ) {
					setPaying( false );
					return;
				}
				paidCard.current = saved.card;
			}
			try {
				await completeChange();
			} catch ( error ) {
				if ( NOTHING_TO_CHANGE === error?.code ) {
					sync.mutate();
				}
				setPayError( error );
				setPaying( false );
			}
			return;
		}
		setPayError( null );
		setVatEdited( false );
		setPaying( true );
		try {
			// The wallet's own check comes first, as Stripe requires.
			if ( wallet ) {
				const { error: walletError } = await wallet.elements.submit();
				if ( walletError ) {
					throw walletError;
				}
			}
			const body = {
				feature_ids: featureIds,
				billing_interval: interval,
				country,
				postal_code: asksPostalCode ? typed.postalCode : '',
				vat_id: sentVatId,
			};
			const order = JSON.stringify( body );
			const begun =
				started.current?.order === order
					? started.current.answer
					: await create.mutateAsync( body );
			if ( started.current?.answer !== begun ) {
				started.current = { order, answer: begun };
			}
			// Priced at nothing, yet Stripe asks for a payment: there is no form
			// to take it, so the order is priced again and the buyer told.
			if ( free && 'none' !== begun.intent_type ) {
				started.current = null;
				preview.refetch?.();
				throw { code: 'price_changed', message: PRICE_CHANGED };
			}
			// The card from the three fields, billed to the checkout's country;
			// 3-D Secure opens over the page (Stripe's own frame).
			const withCard = {
				payment_method: {
					card: payment.card,
					billing_details: { address: { country } },
				},
			};
			let outcome = PaidOutcome.PAID;
			if ( 'payment' === begun.intent_type && wallet ) {
				const { error, paymentIntent } =
					await wallet.stripe.confirmPayment( {
						elements: wallet.elements,
						clientSecret: begun.client_secret,
						confirmParams: {
							return_url: returnUrl( begun.subscription_uuid ),
						},
						redirect: 'if_required',
					} );
				if ( error ) {
					throw error;
				}
				outcome = paidOutcome( paymentIntent );
			} else if ( 'payment' === begun.intent_type ) {
				const { error, paymentIntent } =
					PayMethod.CARD === payMethod
						? await payment.stripe.confirmCardPayment(
								begun.client_secret,
								withCard
						  )
						: await confirmAway( payMethod, begun );
				if ( error ) {
					throw error;
				}
				outcome = paidOutcome( paymentIntent );
			} else if (
				'none' === begun.intent_type &&
				! begun.trial_ends_at
			) {
				// Nothing to pay (a credit or a full discount): it is paid already.
			} else {
				// A card already saved is not confirmed again on a retry: Stripe
				// refuses a second confirmation, only the completion is asked again.
				let setupIntentId = started.current.setupIntentId ?? '';
				if ( 'setup' === begun.intent_type && ! setupIntentId ) {
					const { error, setupIntent } =
						await payment.stripe.confirmCardSetup(
							begun.client_secret,
							withCard
						);
					if ( error ) {
						throw error;
					}
					setupIntentId = setupIntent.id;
					started.current.setupIntentId = setupIntentId;
				}
				await finish.mutateAsync( {
					subscription_uuid: begun.subscription_uuid,
					setup_intent_id: setupIntentId,
				} );
				// A trial saves a card (a setup, or nothing to set up on a
				// card already saved): nothing is paid.
				outcome =
					'setup' === begun.intent_type || begun.trial_ends_at
						? PaidOutcome.TRIAL
						: PaidOutcome.PAID;
			}
			setPaid( { uuid: begun.subscription_uuid, quote, outcome } );
		} catch ( error ) {
			// The wallet sheet closes on a refusal; the notice says why.
			wallet?.event?.paymentFailed?.();
			// The site holds a plan this page did not know of: read the licence
			// again, so the page offers its change.
			if ( 'subscription_exists' === error?.code ) {
				sync.mutate();
			}
			setPaying( false );
			// A refusal about one field (an incomplete number, a wrong code, an
			// expired card) is said at that field, not over the form.
			if (
				! wallet &&
				PayMethod.CARD === payMethod &&
				payment.showError( error )
			) {
				return;
			}
			setPayError( error );
		}
	};

	// Apple Pay and Google Pay (Stripe's express buttons): only for a paid
	// order, priced, where the browser and the site's domain allow them.
	// Mounted while the order settles (a VAT ID or postal code typed, a country
	// changed), so the buttons do not vanish and return; the amount follows,
	// and an approval is still checked against `canExpress`.
	const offersWallets =
		connected &&
		onPayment &&
		Boolean( quote ) &&
		! pricing.isError &&
		! changing &&
		! free &&
		offersMethods;
	const express = useExpressCheckout( {
		enabled: offersWallets || ( paying && ! changing ),
		publishableKey: catalog?.publishableKey,
		amount: quote?.total ?? 0,
		currency,
		onConfirm: complete,
	} );

	// Over the payment form: a refused purchase, or a preview refused because
	// the site already has a plan — said as the purchase would say it. A change
	// has no form; its refusal is said in the summary.
	const refusal = changing
		? null
		: purchaseRefusal( payError ?? previewExists );
	// The panel's refusal with no notice of its own (a payment already in
	// progress) is said in its words in the summary.
	const panelRefused =
		[ ErrorKind.REJECTED, ErrorKind.PRECONDITION ].includes(
			errorKind( refusal )
		) && PaymentNotice.FAILED === paymentNotice( refusal );
	const noticeKey = panelRefused ? null : paymentNotice( refusal );
	// A VAT ID the preview refused is said beside the field, not in the summary,
	// while it is still the VAT ID that was typed.
	const previewVatRefused =
		! changing &&
		settled &&
		refusedFields( preview.error ).includes( PaymentField.VAT_ID );
	const vatRefused =
		previewVatRefused ||
		( ! vatEdited &&
			refusedFields( refusal ).includes( PaymentField.VAT_ID ) );
	const postalMissing =
		asksPostalCode && postalTouched && ! postalCode.trim();
	// The renewal sentence: a change names the date of its next payment.
	const renewalFor = () => {
		if ( quote && null === quote.net ) {
			return RENEWAL_UNPRICED[ interval ];
		}
		if ( changing && quote?.nextPaymentAt ) {
			return RENEWAL_ON[ interval ](
				formatDate( quote.nextPaymentAt, {
					day: 'numeric',
					month: 'long',
					year: 'numeric',
				} ),
				priceOrDash( quote.net )
			);
		}
		return RENEWAL[ interval ]( priceOrDash( quote?.net ) );
	};
	const { siteHost, siteDomain } = window.durabl ?? {};
	const host = siteHost || siteDomain || window.location.hostname;

	return {
		stage,
		title: review?.title ?? TITLE,
		subtitle: review?.subtitle ?? SUBTITLE,
		// A change's "Plan change" rows and its billing details.
		review: review
			? {
					steps: review.steps,
					billing: countryName
						? billingLine( countryName, catalog?.vatId )
						: null,
			  }
			: null,
		// The page header over a purchase: the plan it began with and its
		// pitch (its card's description where it has none); a change has none.
		header: changing
			? null
			: {
					title: sprintf( UPGRADE_TO, PLAN_COPY[ base ]?.name ?? '' ),
					subtitle:
						PLAN_COPY[ base ]?.pitch ??
						PLAN_COPY[ base ]?.description,
			  },
		back: onBack,
		// The add-ons offered against the plan the checkout began with; one in
		// the order reads Added, and Remove while hinted. CDN under Edge
		// protection is in the order through it: Added, and inert.
		addOns: offeredAddOns.map( ( key ) => {
			const added = cart.includes( key );
			const included =
				! added && Plan.CDN === key && cart.includes( Plan.EDGE );
			const removing = added && removeHint === key;
			let action = ADD_ON_ACTION.add;
			if ( removing ) {
				action = ADD_ON_ACTION.remove;
			} else if ( added || included ) {
				action = ADD_ON_ACTION.added;
			}
			return {
				key,
				name: PLAN_COPY[ key ].name,
				price: ADDON_PRICE[ interval ](
					money( priceOf( catalog, key, interval ) )
				),
				added,
				included,
				removing,
				action,
				ariaLabel: added
					? sprintf(
							/* translators: %s: add-on name, e.g. "Edge protection". */
							__( 'Remove %s' ),
							PLAN_COPY[ key ].name
					  )
					: sprintf(
							/* translators: %s: add-on name, e.g. "Edge protection". */
							__( 'Add %s' ),
							PLAN_COPY[ key ].name
					  ),
			};
		} ),
		toggleAddOn: ( key ) => {
			setRemoveHint( null );
			onCartChange(
				normalizeCart(
					cart.includes( key )
						? [ base, ...cart.filter( ( item ) => item !== key ) ]
						: [ ...cart, key ]
				)
			);
		},
		// Under the pointer or focus an added add-on offers its removal.
		hintRemove: ( key ) => setRemoveHint( key ),
		clearRemoveHint: () => setRemoveHint( null ),
		changing,
		// The card a change is charged to, replaced in Settings' Update card
		// dialog opened right here; a saved card re-prices the change, which
		// names the new one.
		changeCard: ( changing && quote?.card ) || CHANGE_CARD_UNKNOWN,
		changeCardBrand: ( changing && quote?.cardBrand ) || '',
		canChangeCard,
		updateCard,
		// The card form in place of the saved card, and its way back.
		cardForm: cardFormOpen
			? {
					fields: updateCard.fields,
					loading: updateCard.loading,
					error: updateCard.error,
					saving: updateCard.saving,
			  }
			: null,
		keepCard: () => ! paying && updateCard.close(),
		openUpdateCard: () =>
			canChangeCard && updateCard.openDialog( owned.subscription_uuid ),
		cardFields: payment,
		// Stripe's Apple Pay / Google Pay buttons; hidden while none is offered.
		express: {
			refs: express.refs,
			shown: express.shown,
			count: express.count,
		},
		// The method row: a card, PayPal or Klarna; none for a trial.
		methods: offersMethods ? PAY_METHODS : [],
		method: payMethod,
		setMethod: ( kind ) => {
			setPayError( null );
			setMethod( kind );
		},
		// Nothing to pay today: no card form.
		free,
		// An order that could not be priced builds no form; its error says why.
		paymentLoading:
			connected &&
			onPayment &&
			! free &&
			PayMethod.CARD === payMethod &&
			! payment.ready &&
			! payment.failed &&
			! pricing.isError,
		paymentError: payment.failed ? STRIPE_FAILED : null,
		country,
		setCountry,
		countryOptions: COUNTRY_OPTIONS,
		showPostalCode: asksPostalCode,
		postalCode,
		setPostalCode,
		onPostalBlur: () => setPostalTouched( true ),
		postalError: postalMissing ? POSTAL_NEEDED : null,
		vatOpen,
		asksVatId,
		vatPlaceholder:
			'CH' === country ? 'CHE-123.456.789 MWST' : `${ country }123456789`,
		openVat: () => setVatOpen( true ),
		vatRef,
		vatId,
		setVatId: ( value ) => {
			setVatId( value );
			setVatEdited( true );
		},
		vatError: vatRefused ? VAT_REFUSED : null,
		summary: {
			// The plan box over the features (Figma 13258:129105): the order's
			// name, its recurring price before tax and the interval.
			plan: {
				name: orderKeys
					.map( ( key ) =>
						Plan.EDGE === key && edgeForCdn
							? EDGE_WITH_CDN
							: ORDER_NAME[ key ]
					)
					.join( ' + ' ),
				price:
					quote && null !== ( quote.net ?? null )
						? money( quote.net )
						: '—',
				per: ( changing ? PER_INTERVAL_TAXED : PER_INTERVAL )[
					interval
				],
			},
			features: orderFeatures( orderKeys ),
			// The order's plans, unpriced until the panel answered.
			lines: [
				...( quote?.lines ?? plans.map( ( key ) => ( { key } ) ) ),
			]
				.sort( ( a, b ) => rank( a.key ) - rank( b.key ) )
				.map( ( line ) => ( {
					key: line.key,
					name:
						Plan.EDGE === line.key && edgeForCdn
							? EDGE_WITH_CDN
							: ORDER_NAME[ line.key ],
					amount: priceOrDash( line.amount ),
				} ) ),
			// A change names its plan on its one row (Figma 13306:127745), not
			// "Subtotal".
			lineName: review?.lineName ?? null,
			// No rate before the order is priced: "VAT 0%" would promise none.
			// The design names the country with the rate; a change names the
			// one the account is taxed in.
			vatLabel: vatLabelFor( quote, countryName ),
			// A change names its tax only when it is charged at once, and an
			// order before the buyer signed up names none.
			vat:
				( ! connected || changing ) && null === ( quote?.vat ?? null )
					? null
					: priceOrDash( quote?.vat ),
			unused: quote?.unused ? signed( quote.unused ) : null,
			unusedLabel: review?.creditLabel ?? null,
			credit: quote?.credit ? `−${ money( quote.credit ) }` : null,
			creditNote: quote?.creditAdded
				? sprintf(
						/* translators: %s: an amount, e.g. "€213.51" */
						__(
							'%s stays as account credit for your next invoices.'
						),
						money( quote.creditAdded )
				  )
				: null,
			total: priceOrDash( quote?.total ),
			note: summaryNote,
			renewal: renewalFor(),
			termsUrl: TERMS_URL,
			privacyUrl: PRIVACY_URL,
			action: review?.action ?? ACTION.purchase,
			canPurchase,
			busy: paying && ! stillWaiting && ! changeWaiting,
			error:
				( changing && accountRead && ! owned ? NOT_OWNED : null ) ||
				( changing && catalog && ! offered ? NOT_OFFERED : null ) ||
				( changing
					? errorMessage( accountError, PREVIEW_FAILED )
					: null ) ||
				( changeWaiting
					? WAITING[ paid.outcome ] ?? STILL_WAITING
					: null ) ||
				( stillWaiting
					? WAITING[ paid.outcome ] ?? STILL_WAITING
					: null ) ||
				( changing && notApplied ? CHANGE_NOT_APPLIED : null ) ||
				( changing &&
				( previewMatches || NOTHING_TO_CHANGE === payError?.code )
					? PLAN_MATCHES
					: null ) ||
				( changing ? payMessage( payError ) : null ) ||
				// A free order has no card form to say its refusal over.
				( free && payError ? freeRefusal( payError ) : null ) ||
				( panelRefused
					? errorMessage( refusal, PURCHASE_FAILED )
					: null ) ||
				( previewExists || previewVatRefused
					? null
					: errorMessage( pricing.error, PREVIEW_FAILED ) ),
			// Never the click event: `complete`'s argument is a wallet's approval.
			onPurchase: () => complete(),
		},
		busy: paying,
		// Over the payment form: why the purchase was refused.
		notice: noticeKey
			? {
					key: noticeKey,
					...NOTICE[ noticeKey ],
					title:
						NOTICE[ noticeKey ].title ??
						sprintf(
							/* translators: %s: the site's host, e.g. "example.com". */
							__( 'This plan is already active on %s' ),
							host
						),
					// The panel says whose subscription it is and what to do.
					...( PaymentNotice.ALREADY_ACTIVE === noticeKey &&
					refusal.message
						? { description: refusal.message }
						: {} ),
			  }
			: null,
	};
};
