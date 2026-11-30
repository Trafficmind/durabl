import { http } from './http';

const R = '/license';

export const getLicense = () => http.get( R );

/**
 * Activate a subscription from a license key the admin entered on the
 * Settings page. The backend forwards the key to the platform's
 * `activate-license` route and, on success, refreshes entitlements.
 * Response shape: the refreshed license state (`{ is_premium, features, … }`).
 *
 * @param {Object} args     Arguments.
 * @param {string} args.key The license key to activate.
 */
export const activateLicense = ( { key } = {} ) =>
	http.post( `${ R }/activate`, { key } );

/**
 * The panel's add-on catalog, cached by the backend: `{ addons: [{ key, name,
 * description, capabilities, includes, price, currency, billing_interval }] }`,
 * empty when the site is not connected or the panel could not be read.
 */
export const getAddons = () => http.get( `${ R }/addons` );

/**
 * List the account's subscriptions for the Settings management screen — those
 * the connected user owns and those held via an agency key. The backend proxies
 * the platform's `subscriptions` route; global notices must use the local
 * per-installation license snapshot instead. Response shape:
 * `{ subscriptions: [...], active_licenses: [...] }` — empty lists when the site
 * isn't connected.
 * - `subscriptions[]` (owned): `{ subscription_uuid, status, is_live, quantity,
 *   keys_used, keys_free, paid_until, trial_ends_at, cancel_at_period_end,
 *   active_on_this_site, addons: [{ key, name }] }`.
 * - `active_licenses[]` (caller's activations): `{ subscription_uuid,
 *   source: 'subscription'|'key', status, is_live, paid_until, trial_ends_at,
 *   cancel_at_period_end, site_url, domain, is_current_site,
 *   addons: [{ key, name }] }`.
 *
 * `is_live` is the platform-owned functional state. Consumers must not rebuild
 * it from raw subscription statuses.
 */
export const getSubscriptions = () => http.get( `${ R }/subscriptions` );

/**
 * Activate one of the connected user's own subscriptions on this site (keyless
 * self-service) — binds a free seat of it to this installation. The backend
 * proxies the platform's `activate-subscription` route and, on success,
 * promotes the local tier. Response shape: the refreshed license state.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription to activate here.
 */
export const activateSubscription = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/activate`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Atomically replace this site's current license with a free seat from another
 * owned subscription. The backend preserves the current license on every
 * failure. Response shape: the refreshed license state.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The target subscription.
 */
export const switchSubscription = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/switch`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Schedule one of the connected user's own subscriptions to end at the current
 * billing period or trial end (Stripe cancel_at_period_end). Licenses stay active
 * until then; there's no refund. Reversible with `resumeSubscription`. The backend
 * proxies the platform's `cancel-subscription` route. Response shape:
 * `{ cancel_at_period_end: true }`.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription to cancel.
 */
export const cancelSubscription = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/cancel`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Drop a switch to monthly billing that waits for the end of the paid year; the
 * subscription keeps renewing yearly. The backend proxies the platform's
 * `subscription-change/cancel-scheduled` route.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription the switch is scheduled on.
 */
export const cancelScheduledChange = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/change/cancel-scheduled`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Clear a pending end-of-period cancellation so the subscription renews again.
 * The backend proxies the platform's `resume-subscription` route. Response
 * shape: `{ cancel_at_period_end: false }`.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription to resume.
 */
export const resumeSubscription = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/resume`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Open a card change of one of the connected user's own subscriptions: the
 * SetupIntent Stripe's card form confirms, the panel's Stripe key and the card
 * it is paid with now. Response shape: `{ setup_intent_id, client_secret,
 * publishable_key, card_brand, card_last4 }`.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription.
 */
export const startCardChange = ( {
	subscription_uuid: subscriptionUuid,
} = {} ) =>
	http.post( `${ R }/subscriptions/card`, {
		subscription_uuid: subscriptionUuid,
	} );

/**
 * Make the card the form confirmed the subscription's. `overdue` is `paid` or
 * `failed` when it had an unpaid invoice, `requires_action` when the bank asks
 * to confirm that payment in the page (with `overdue_client_secret`, used once
 * and never kept), else ''. Response shape:
 * `{ card_brand, card_last4, overdue, overdue_client_secret? }`.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The subscription.
 * @param {string} args.setup_intent_id   The confirmed SetupIntent.
 */
export const completeCardChange = ( {
	subscription_uuid: subscriptionUuid,
	setup_intent_id: setupIntentId,
} = {} ) =>
	http.post( `${ R }/subscriptions/card/complete`, {
		subscription_uuid: subscriptionUuid,
		setup_intent_id: setupIntentId,
	} );

/**
 * Release this site's seat — frees the seat this installation activated so its
 * key can be reused on another site. The backend proxies the platform's
 * `deactivate-license` route and demotes the local tier. Response shape: the
 * refreshed license state.
 */
export const deactivateLicense = () => http.post( `${ R }/deactivate` );

/**
 * Re-read this installation's license from the platform and return the
 * refreshed state — the only read that goes upstream (`GET /license` is a local
 * cache read). It exists for state this site never mutated itself: after a
 * checkout the panel binds the seat from a Stripe webhook, so no local action
 * knows to refresh. Throttled server-side, and never errors — an unreachable
 * panel returns the last-known state. Response shape: the license state.
 */
export const syncLicense = () => http.post( `${ R }/sync` );
