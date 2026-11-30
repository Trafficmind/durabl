/**
 * Plans and the in-plugin purchase flow (Plans page): the plan catalog and the
 * purchase of a connected account. The licence key is activated through
 * `license.js`, as on Settings. The sign-in that connects the account, by
 * emailed code (`POST /durabl/connect/email-code[/verify]`, served by
 * TrafficmindController), is the Connect dialog's.
 *
 * The catalog, the order summary and the purchase are the panel's
 * (`/license/checkout`). Card details are never an argument here — Stripe's own
 * payment form collects them.
 */
import { http } from './http';

// TrafficmindController's connect routes; http prefixes its own /durabl/v1 base.
const CONNECT = '/durabl/connect';

/**
 * What the checkout sells on each interval, as the panel sends it: the add-ons
 * with their prices in the buyer's currency, the bundle discounts, the trial,
 * the Stripe publishable key and where the buyer was last taxed. A site with
 * no account gets the public catalog, in the currency of `country`.
 *
 * @param {string} [country] The buyer's country (ISO code) on a site with no account.
 * @return {Promise<{ month: Object, year: Object }>} Both intervals' catalogs.
 */
export const getPlanCatalog = async ( country ) => {
	const [ month, year ] = await Promise.all( [
		http.get( '/license/checkout', { billing_interval: 'month', country } ),
		http.get( '/license/checkout', { billing_interval: 'year', country } ),
	] );
	return { month, year };
};

/**
 * The order summary of a purchase, as Stripe will bill it: a line per add-on,
 * the discount, the tax, the renewal and what is due today (major units).
 *
 * @param {Object}   args                  Arguments.
 * @param {number[]} args.feature_ids      Add-ons to buy.
 * @param {string}   args.billing_interval 'month' | 'year'.
 * @param {string}   args.country          Billing country (ISO code).
 * @param {string}   [args.postal_code]    Needed in the US and Canada.
 * @param {string}   [args.vat_id]         Buyer's VAT ID.
 * @return {Promise<Object>} The panel's preview.
 */
export const previewCheckout = ( args ) =>
	http.post( '/license/checkout/preview', args );

/**
 * Start a purchase for this site. The answer carries the client secret the
 * payment form confirms: a payment, or during a trial a card setup
 * (`intent_type` `payment`, `setup` or `none`).
 *
 * @param {Object}   args                  Arguments.
 * @param {number[]} args.feature_ids      Add-ons to buy.
 * @param {string}   args.billing_interval 'month' | 'year'.
 * @param {string}   args.country          Billing country (ISO code).
 * @param {string}   [args.postal_code]    Needed in the US and Canada.
 * @param {string}   [args.vat_id]         Buyer's VAT ID.
 * @return {Promise<{ subscription_uuid: string, intent_type: string, client_secret: string }>} The started purchase.
 */
export const createCheckout = ( args ) =>
	http.post( '/license/checkout', args );

/**
 * Finish a trial purchase once its card is saved.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.subscription_uuid The purchase.
 * @param {string} args.setup_intent_id   The card setup, '' when none was needed.
 * @return {Promise<Object>} The purchase's state.
 */
export const completeCheckout = ( args ) =>
	http.post( '/license/checkout/complete', args );

/**
 * The state of a purchase after its payment.
 *
 * @param {string} uuid The purchase.
 * @return {Promise<{ status: string }>} Its subscription status.
 */
export const getCheckoutStatus = ( uuid ) =>
	http.get( '/license/checkout/status', { subscription_uuid: uuid } );

/**
 * What a purchase was paid with: the amount and tax, the card, the next payment
 * and Stripe's receipt (major units).
 *
 * @param {string} uuid The purchase.
 * @return {Promise<Object>} The panel's receipt.
 */
export const getCheckoutReceipt = ( uuid ) =>
	http.get( '/license/checkout/receipt', { subscription_uuid: uuid } );

/**
 * What changing this site's subscription to an add-on set costs: charged now
 * (`charged_now`) or on the next invoice (major units).
 *
 * @param {Object}   args                   Arguments.
 * @param {string}   args.subscription_uuid The site's subscription.
 * @param {number[]} args.feature_ids       The full add-on set it should have.
 * @param {string}   args.billing_interval  'month' | 'year'.
 * @return {Promise<{ upcoming_invoice_total: number, next_payment_at: number, currency: string, charged_now: boolean, card_brand: string, card_last4: string }>} The panel's preview; the card fields name the subscription's card the change is charged to, empty when unknown.
 */
export const previewChange = ( args ) =>
	http.post( '/license/subscriptions/change/preview', args );

/**
 * Change this site's subscription. `status` is `applied`, or `payment_required`
 * with the `client_secret` of the payment the change waits for.
 *
 * @param {Object}   args                   Arguments.
 * @param {string}   args.subscription_uuid The site's subscription.
 * @param {number[]} args.feature_ids       The full add-on set it should have.
 * @param {string}   args.billing_interval  'month' | 'year'.
 * @return {Promise<{ status: string, client_secret?: string }>} The change.
 */
export const changeSubscription = ( args ) =>
	http.post( '/license/subscriptions/change', args );

/**
 * Whether a change that waited for its payment is applied yet. The plan it
 * asked for lets the panel tell a change it no longer holds from one applied.
 *
 * @param {string}   uuid                  The subscription.
 * @param {Object}   [plan]                The plan the change asked for.
 * @param {number[]} plan.feature_ids      Its full add-on set.
 * @param {string}   plan.billing_interval 'month' | 'year'.
 * @return {Promise<{ status: string }>} `applied`, `payment_required`, or `expired` for a change that will not be applied.
 */
export const getChangeStatus = ( uuid, plan = {} ) =>
	http.get( '/license/subscriptions/change/status', {
		subscription_uuid: uuid,
		...( plan.feature_ids?.length
			? {
					feature_ids: plan.feature_ids.join( ',' ),
					billing_interval: plan.billing_interval,
			  }
			: {} ),
	} );

/**
 * Email a 6-digit sign-in code to the buyer. Signs an existing Trafficmind
 * account in, or starts registering a new one — the site is connected when
 * the code verifies.
 *
 * @param {Object}  args                Arguments.
 * @param {string}  args.email          Address to send the code to.
 * @param {boolean} args.terms_accepted Whether the user accepted the Terms of Service shown beside the email field; anything but `true` rejects with `error.code = 'terms_required'`.
 * @param {string}  [args.country]      The buyer's country (ISO code) from the Plans checkout: a new account is billed in its currency.
 * @return {Promise<{ email_timer: number }>} The panel's resend cooldown. The response deliberately does not reveal whether the account exists. A refused email address rejects with `error.code = 'invalid_email'`.
 */
export const sendSignInCode = ( { email, terms_accepted, country } = {} ) =>
	http.post( `${ CONNECT }/email-code`, { email, terms_accepted, country } );

/**
 * Check the emailed code; on success the buyer's Trafficmind account exists and
 * is signed in. An account with TOTP 2FA answers `{ two_factor_required: true }`
 * (200) first — retry with `two_factor_code` beside the still-valid email code.
 *
 * @param {Object} args                   Arguments.
 * @param {string} args.email             Address the code was sent to.
 * @param {string} args.code              The six digits.
 * @param {string} [args.two_factor_code] The account's 6-digit authenticator code, after a `two_factor_required` answer.
 * @return {Promise<{ account_email: string }|{ two_factor_required: boolean }>} The signed-in account. A wrong or expired code rejects with `error.code = 'invalid_code'`.
 */
export const verifySignInCode = ( { email, code, two_factor_code } = {} ) =>
	http.post( `${ CONNECT }/email-code/verify`, {
		email,
		code,
		two_factor_code,
	} );
