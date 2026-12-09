import { __, getLocale, sprintf } from 'lib/i18n';
import {
	SubscriptionStatusKeys,
	canCancelNow,
	canToggleAutoRenew,
	subscriptionLifecycle,
} from 'lib/subscriptionStatus';

/**
 * The statuses with nothing for the user to act on, so availability may speak
 * instead. Both are `tone: 'on'`; every other key is a warning or worse.
 */
const HEALTHY_STATUS_KEYS = new Set( [
	SubscriptionStatusKeys.ACTIVE,
	SubscriptionStatusKeys.TRIALING,
] );

/**
 * Availability of a subscription **for this site** — a different fact from its
 * lifecycle status, and the one the selection table is actually about: can I put
 * this plan here? Keyed by whether the plan still has an unbound seat.
 *
 * Scoped to this table on purpose, and deliberately NOT in `lib/`: unlike the
 * lifecycle status (which several surfaces must agree on), availability only
 * exists in the context of picking a plan for the current site. Never merge it
 * into `subscriptionStatusView` — that would put two different questions behind
 * one answer, which is exactly what went wrong before.
 */
const AVAILABILITY_VIEW = {
	free: { label: __( 'Available' ), tone: 'off' },
	full: { label: __( 'No free seat' ), tone: 'off' },
};

/**
 * Decide what the row's Status cell shows: the plan's lifecycle status, or its
 * availability for this site.
 *
 * The lifecycle status **always wins unless there is nothing to report**, i.e.
 * unless the plan resolved to a healthy one. That single rule is what fixes the
 * reported defect: a `past_due` plan used to be hidden behind "Active" (its own
 * row) or "No free license" (a row with no spare seat), so one subscription read
 * three different ways across the screen. Now anything the user may need to act
 * on — `past_due`, `unpaid`, `expiring_soon`, `canceled`, an unknown status — is
 * shown verbatim from the canonical resolver, identically to every other surface.
 * Name statuses here from `SubscriptionStatusKeys` only: editorial words for
 * states the panel does not have ("Expired", "Payment failed") are what this whole
 * resolver exists to keep out.
 *
 * A healthy plan has nothing to warn about, so the cell falls back to the more
 * useful fact in a selection table: "Active" when it is already this site's
 * binding, otherwise whether a seat is free. `trialing` is healthy for the same
 * reason `active` is — an agency trial carries as many movable seats as it was
 * bought with, so its rows answer the picker's question exactly like a paid plan's.
 * A trial the buyer already canceled resolves to `expiring_soon`, not to this.
 *
 * Note this consumes the already-resolved fields off the row (`statusKey`,
 * `statusLabel`, `statusTone`, put there by `subscriptionLifecycle`) rather than
 * mapping `status` again — there is exactly one status→label map in the codebase.
 *
 * @param {Object}  subscription   Normalized subscription row (carries the resolved view).
 * @param {boolean} isCurrent      Whether this row is the current site's binding.
 * @param {boolean} hasFreeLicense Whether the plan still has an unbound seat.
 * @return {{statusLabel: string, statusTone: string}} What the Status cell renders.
 */
const rowStatusCell = ( subscription, isCurrent, hasFreeLicense ) => {
	if ( ! HEALTHY_STATUS_KEYS.has( subscription.statusKey ) || isCurrent ) {
		return {
			statusLabel: subscription.statusLabel,
			statusTone: subscription.statusTone,
		};
	}

	const view = AVAILABILITY_VIEW[ hasFreeLicense ? 'free' : 'full' ];

	return { statusLabel: view.label, statusTone: view.tone };
};

/**
 * Resolve the selection state of one owned subscription row — may it be
 * picked, may it be activated here — plus what its Status cell shows (see
 * {@link rowStatusCell} for the precedence rule).
 *
 * Functional liveness comes exclusively from the panel's `is_live`; it is never
 * re-derived from `status` here. `subscriptionLifecycle` has already reduced it
 * to a strict boolean, so this only re-asserts that rather than re-coercing with
 * a `Boolean()` that would read a truthy non-boolean as live.
 *
 * @param {Object}      subscription          Normalized subscription row.
 * @param {number|null} currentSubscriptionId Current site's bound subscription.
 * @return {Object} Selection state plus the row's status presentation.
 */
export const resolveSubscriptionRow = (
	subscription,
	currentSubscriptionId
) => {
	const isCurrent = subscription.id === currentSubscriptionId;
	const isLive = true === subscription.isLive;
	const hasFreeLicense = ( subscription.keysFree ?? 0 ) > 0;
	const canActivateHere = ! isCurrent && isLive && hasFreeLicense;

	return {
		isLive,
		canActivateHere,
		canSelect: ( isCurrent && isLive ) || canActivateHere,
		...rowStatusCell( subscription, isCurrent, hasFreeLicense ),
	};
};

/**
 * Join entitlement feature display names into a plan label ("Edge Protection
 * + Trafficmind CDN"). Pure — returns `''` for an empty/missing list so each caller picks
 * its own empty fallback (an account row is named "Subscription"; the outage
 * fallback leaves `plan` null, and the card then shows "Subscription" too).
 *
 * @param {string[]|undefined} names Feature display names.
 * @return {string} The joined label, or '' when there are none.
 */
export const joinPlanLabel = ( names ) =>
	( Array.isArray( names ) ? names : [] ).filter( Boolean ).join( ' + ' );

// The panel's Premium add-on, and the two add-ons Premium holds.
const PREMIUM_ADDON_KEY = 'premium';
const PREMIUM_ADDON_KEYS = [ 'edge_protection', 'deep_file_inspection' ];

/**
 * A subscription's name from its add-ons: the Premium add-on, or Edge protection
 * with File security, is "Durabl Premium", followed by any other add-on;
 * otherwise the add-ons' names joined ("CDN", "File security + CDN").
 *
 * @param {Array|undefined} addons The panel's `addons`, `{ key, name }[]`.
 * @return {string} The name, or '' when there are none.
 */
export const planLabelFromAddons = ( addons ) => {
	const list = Array.isArray( addons ) ? addons.filter( Boolean ) : [];
	const keys = list.map( ( addon ) => addon.key );
	const premium =
		keys.includes( PREMIUM_ADDON_KEY ) ||
		PREMIUM_ADDON_KEYS.every( ( key ) => keys.includes( key ) );
	if ( ! premium ) {
		return joinPlanLabel( list.map( ( addon ) => addon.name ) );
	}
	return joinPlanLabel( [
		__( 'Durabl Premium' ),
		...list
			.filter(
				( addon ) =>
					PREMIUM_ADDON_KEY !== addon.key &&
					! PREMIUM_ADDON_KEYS.includes( addon.key )
			)
			.map( ( addon ) => addon.name ),
	] );
};

/**
 * Format a subscription lifecycle date in the site's locale. Trial and paid
 * dates use the same formatter but remain separate fields so the UI never labels
 * a free period as paid.
 *
 * @param {string|number|null|undefined} value Wire timestamp.
 * @return {string|null} Localized date, or null when missing/unreadable.
 */
export const formatSubscriptionDate = ( value ) => {
	if ( ! value ) {
		return null;
	}

	const date = new Date( value );
	if ( Number.isNaN( date.getTime() ) ) {
		return null;
	}

	return date.toLocaleDateString( getLocale(), {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
	} );
};

// A recurring price per billing interval, keyed by the panel's interval value
// (Stripe's vocabulary). An interval not listed here has no wording, so its
// price is not shown rather than shown without a period.
const PRICE_PER_INTERVAL = {
	day: ( amount ) =>
		sprintf(
			/* translators: %s: a price with its currency, e.g. "€19.95" */
			__( '%s / day' ),
			amount
		),
	week: ( amount ) =>
		sprintf(
			/* translators: %s: a price with its currency, e.g. "€19.95" */
			__( '%s / week' ),
			amount
		),
	month: ( amount ) =>
		sprintf(
			/* translators: %s: a price with its currency, e.g. "€19.95" */
			__( '%s / month' ),
			amount
		),
	year: ( amount ) =>
		sprintf(
			/* translators: %s: a price with its currency, e.g. "€19.95" */
			__( '%s / year' ),
			amount
		),
};

/**
 * The recurring price of a subscription lifecycle entry ("€19.95 / month"),
 * formatted in the UI language: `price` is the total per billing interval in
 * major units, `currency` its ISO 4217 code, `billing_interval` the period.
 * The panel may omit the price or the currency, and then there is nothing to
 * show.
 *
 * @param {Object|null|undefined} entry Wire lifecycle entry.
 * @return {string|null} The price with its period, or null.
 */
export const formatRecurringPrice = ( entry ) => {
	const price = entry?.price;
	const currency = entry?.currency;
	const perInterval = PRICE_PER_INTERVAL[ entry?.billing_interval ];
	if (
		typeof price !== 'number' ||
		! Number.isFinite( price ) ||
		price < 0 ||
		typeof currency !== 'string' ||
		! /^[A-Z]{3}$/.test( currency ) ||
		! perInterval
	) {
		return null;
	}

	try {
		return perInterval(
			new Intl.NumberFormat( getLocale(), {
				style: 'currency',
				currency,
			} ).format( price )
		);
	} catch {
		// A code the runtime does not know.
		return null;
	}
};

/**
 * Return the display date only while the lifecycle is currently trialing.
 * `trial_ends_at` remains useful historical data in the panel database, but a
 * stale/older wire producer must not make an active or canceled plan look like
 * an ongoing trial.
 *
 * @param {Object|null|undefined} entry Wire lifecycle entry.
 * @return {string|null} Formatted current trial deadline, or null.
 */
export const formatCurrentTrialEnd = ( entry ) =>
	SubscriptionStatusKeys.TRIALING === entry?.status
		? formatSubscriptionDate( entry?.trial_ends_at )
		: null;

/**
 * Synthesize this site's current binding from the locally-cached license state
 * when the account API is unavailable. `is_premium`, `features` and their
 * display names (`feature_names`) survive an outage of the subscriptions
 * endpoint — they're bootstrap-seeded and kept fresh by the heartbeat — so a
 * transient upstream failure shouldn't collapse a genuinely-licensed site to the
 * unlicensed view. Only used as a fallback: a successful (even empty) account
 * payload always wins.
 *
 * The card is still degraded — paid expiry, seats and the subscription UUID
 * aren't knowable from the license state, so management actions that need the id
 * stay unavailable until the account data comes back. A trial end is the one date
 * available because it lives in the local lifecycle snapshot. The plan name is
 * carried by `feature_names`; `plan` is null when even those are unknown.
 *
 * The lifecycle comes from the local `subscription` snapshot
 * (`LicenseService::state().subscription`, written by the heartbeat next to the
 * features), through the same `subscriptionLifecycle` projection every table row
 * gets. This used to be a hardcoded "Active": before that snapshot existed there was
 * nothing else to show, but it meant the degraded card asserted a lifecycle it
 * had no data for. With no snapshot the status is now simply **unknown** — the
 * card omits the cell rather than inventing a state, exactly as it already does
 * for an unknown expiry.
 *
 * `isLive` follows the snapshot when there is one. Without a snapshot it stays
 * `true`, which is not an assumption: this function already returned `null`
 * unless `is_premium`, and `is_premium` is the local functional truth the access
 * gates themselves read — so the card and the gates agree by construction.
 *
 * @param {Object|null} license Resolved license state (`{ is_premium, feature_names, subscription, ... }`).
 * @return {Object|null} A current-site binding, or null when not premium.
 */
export const fallbackBindingFromLicense = ( license ) => {
	if ( ! license?.is_premium ) {
		return null;
	}

	const snapshot = license.subscription ?? null;
	// With a snapshot this is the same projection every table row gets. Without one
	// the lifecycle is genuinely unknown and must NOT go through it: an absent entry
	// resolves to `UNKNOWN` with `isLive: false`, which dims the card's plan tile and
	// prints an "Unknown" pill — asserting a lapse nobody confirmed, on a site the
	// access gates consider premium. A null label is what makes the card omit the
	// pill; `isLive` rides on `is_premium` per the note above.
	const lifecycle = snapshot
		? subscriptionLifecycle( snapshot )
		: {
				status: null,
				isLive: true,
				statusKey: null,
				statusLabel: null,
				statusTone: null,
		  };

	return {
		subscriptionId: null,
		plan: joinPlanLabel( license.feature_names ) || null,
		...lifecycle,
		paidUntil: null,
		price: null,
		trialEndsAt: formatCurrentTrialEnd( snapshot ),
	};
};

/**
 * The ⋮ menu actions one row of the account's plans offers: cancelling or
 * resuming its renewal — whichever its scheduled cancellation leaves — when the
 * panel accepts either for its status, and activating it here when it can take
 * this site and is not already its plan. Its plan and its card are managed
 * only once it is this site's: the panel changes those for the calling site's
 * subscription alone.
 *
 * @param {Object}      row       a normalized subscription row
 * @param {string|null} currentId this site's bound subscription
 * @return {{canCancel: boolean, canResume: boolean, canActivate: boolean}} the actions
 */
export const rowActions = ( row, currentId ) => {
	const canToggle = canToggleAutoRenew( row );

	return {
		// An overdue subscription is cancelled at once (`canCancelNow()`);
		// Resume is for a scheduled end only.
		canCancel:
			( canToggle && ! row.cancelAtPeriodEnd ) || canCancelNow( row ),
		canResume: canToggle && Boolean( row.cancelAtPeriodEnd ),
		canActivate: Boolean( row.canActivateHere ) && row.id !== currentId,
	};
};

/**
 * The row a subscription list starts on (and falls back to when the selected
 * row can no longer be picked): this site's live binding when it can still be
 * selected, else the first row that can be activated here, else none.
 *
 * @param {Array}       subscriptions         normalized rows
 * @param {string|null} currentSubscriptionId this site's bound subscription
 * @return {string|null} the subscription to select
 */
export const defaultSelection = ( subscriptions, currentSubscriptionId ) =>
	subscriptions.find(
		( sub ) => sub.id === currentSubscriptionId && sub.canSelect
	)?.id ??
	subscriptions.find( ( sub ) => sub.canActivateHere )?.id ??
	null;

// The active plan's date, by what it is.
const DATE_TEXT = {
	trial: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__( 'Trial ends %s' ),
			date
		),
	ends: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__( 'Ends %s' ),
			date
		),
	ended: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__( 'Ended %s' ),
			date
		),
	renews: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__( 'Renews %s' ),
			date
		),
	switches: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__( 'Switches to monthly billing on %s' ),
			date
		),
};

/**
 * The line under the active plan (Settings design: "2/3 seats used · €19.95 /
 * month · Renews 12 Oct 2027"): the seats when the account's own plan is known
 * — a seat held through a key has none to show — the recurring price when the
 * panel sent one (`formatRecurringPrice()`), and the date the period ends or
 * renews.
 * "Renews" only for a plan nothing says will stop: a scheduled cancellation
 * (on the binding or the owned plan) or an "Expiring soon" status ends it, and
 * a canceled plan has ended.
 *
 * @param {Object}      binding this site's plan
 * @param {Object|null} owned   the same plan in the account's list
 * @return {string} the line, possibly empty
 */
export const activePlanMeta = ( binding, owned ) => {
	const parts = [];
	if ( owned ) {
		parts.push(
			sprintf(
				/* translators: 1: seats in use, 2: seats in the plan */
				__( '%1$d/%2$d seats used' ),
				owned.keysUsed,
				owned.quantity
			)
		);
	}
	const price = binding?.price ?? owned?.price;
	if ( price ) {
		parts.push( price );
	}
	const date = binding?.trialEndsAt ?? binding?.paidUntil;
	if ( date ) {
		const kind =
			( SubscriptionStatusKeys.CANCELED === binding.statusKey &&
				'ended' ) ||
			// A trial set to end says it ends, not only that its trial does.
			( ( binding.cancelAtPeriodEnd || owned?.cancelAtPeriodEnd ) &&
				'ends' ) ||
			( binding.trialEndsAt && 'trial' ) ||
			( SubscriptionStatusKeys.EXPIRING_SOON === binding.statusKey &&
				'ends' ) ||
			( owned?.switchesToMonthly && 'switches' ) ||
			'renews';
		parts.push( DATE_TEXT[ kind ]( date ) );
	}
	return parts.join( ' · ' );
};
