import { errorMessage as vettedMessage } from './apiError';

/**
 * Turning failed reads into the one sentence a page can print.
 *
 * `lib/queryClient` deliberately leaves queries out of the toast pipeline — a
 * failed GET degrades to a `NoData` empty-state, never a toast. That rule is
 * about *cards*, and on its own it leaves a page full of "Data unavailable"
 * boxes with nothing anywhere saying why: an unreachable panel and an empty
 * account look identical. `components/PageErrorBanner` is the missing half, and
 * these are its pure decisions, kept out of the cache subscription so they can
 * be tested without a query client.
 */

/**
 * The human sentence behind a rejected read, or `null` when there isn't one.
 *
 * Delegates to `lib/apiError` so the banner is held to the same rule as every
 * other surface: a message is printed only when the error came through the
 * backend's taxonomy, and anything else — a PHP fatal serialized as a 500, an
 * HTML error page a proxy returned, a `TypeError` out of a `select()` — reads
 * as one fixed sentence. The page banner is the widest of those surfaces, so
 * reading `error.message` raw here is exactly how
 * `cURL error 7: Failed to connect to host.docker.internal port 8890`
 * would reach an operator.
 *
 * @param {unknown} error rejection value off a query's state
 * @return {string|null} the message, or null when there is no error
 */
export const errorMessage = ( error ) =>
	error ? vettedMessage( error ) : null;

/**
 * The code `RemoteZoneService::zone_or_error()` answers with while no domain is
 * linked. Not a failure: the request was fine, the installation has one step left,
 * so the page names that step (`components/DomainLinkNotice`) instead of printing
 * the backend's sentence as an error.
 */
export const DOMAIN_NOT_REGISTERED = 'domain_not_registered';

/**
 * Whether a read was refused because no domain is linked yet — a setup stage,
 * not a failure of the read: the block keeps its controls under the notice.
 *
 * @param {Object|null|undefined} error The query's error.
 * @return {boolean} Refused for want of a linked domain.
 */
export const isDomainNotRegistered = ( error ) =>
	DOMAIN_NOT_REGISTERED === error?.code;

/**
 * Whether a failed query is this screen's to report: one with no observers — or
 * none still enabled — is a read the screen is not making, and one carrying
 * `meta.skipErrorBanner` (or a predicate answering true for its error) opted out.
 *
 * @param {Object} query a `QueryCache#getAll()` entry
 * @return {boolean} true for a failure on screen
 */
const isReportable = ( query ) => {
	if ( 'error' !== query?.state?.status ) {
		return false;
	}
	const skip = query.meta?.skipErrorBanner;
	if ( 'function' === typeof skip ? skip( query.state.error ) : skip ) {
		return false;
	}
	const observers = Array.isArray( query.observers ) ? query.observers : null;

	if ( observers ) {
		return ! (
			0 === observers.length ||
			observers.every(
				( observer ) => false === observer?.options?.enabled
			)
		);
	}
	if ( 'function' === typeof query.getObserversCount ) {
		return 0 !== query.getObserversCount();
	}

	return true;
};

/**
 * The distinct messages a page should print, newest cache entry last.
 *
 * Deduplicated because the case this exists for is one upstream being down: the
 * panel refusing every call makes a dozen queries fail with the *same*
 * sentence, and a dozen identical lines is noise, not information.
 *
 * Two queries are skipped. One with **no observers — or none that are still
 * enabled** — is a cached failure from a read this screen is not making: an
 * unmounted card, or one whose `enabled` went false (a tab switched away from, a
 * gate that closed). Reporting it would blame the visible page for something it
 * never asked for, and nothing would ever clear it — a disabled query does not
 * refetch, so its stale error would outlive the condition that caused it.
 * One carrying `meta.skipErrorBanner` opted out, which is for a read whose
 * failure the screen already handles with a surface of its own (the account
 * outage's fallback card), mirroring `meta.skipErrorToast` on the mutation side —
 * including its predicate form: a function receives the error and opts out of
 * *that* failure only (the DNS records read of a lapsed installation skips the
 * panel's refusal, which its read-only notice explains, and still reports an
 * outage).
 *
 * A refusal for want of a linked domain is not among them: it is a next step,
 * not a failure, and {@link domainNotLinkedFrom} reports it.
 *
 * @param {Array} queries every query in the cache (`QueryCache#getAll()`)
 * @return {string[]} distinct messages, in cache order
 */
export const errorMessagesFrom = ( queries = [] ) => {
	const seen = new Set();

	queries.forEach( ( query ) => {
		if (
			! isReportable( query ) ||
			isDomainNotRegistered( query.state.error )
		) {
			return;
		}

		const message = errorMessage( query.state.error );

		if ( message ) {
			seen.add( message );
		}
	} );

	return [ ...seen ];
};

/**
 * Whether a read on screen was refused because no domain is linked
 * ({@link DOMAIN_NOT_REGISTERED}). Held to the same rules as
 * {@link errorMessagesFrom} — an unobserved read or one that opted out of the
 * banner says nothing — and the same refusal is never also one of its messages.
 *
 * @param {Array} queries every query in the cache (`QueryCache#getAll()`)
 * @return {boolean} true when the page should ask for a domain
 */
export const domainNotLinkedFrom = ( queries = [] ) =>
	queries.some(
		( query ) =>
			isReportable( query ) && isDomainNotRegistered( query.state.error )
	);
