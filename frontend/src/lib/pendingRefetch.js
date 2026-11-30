/**
 * The refetch interval of a read that can answer "the site's restricted key is
 * not registered yet": the VPN promo codes (`pages/vpn-security/promoCodeAccess.js`)
 * and the Performance reads (`pages/performance/credential.js`).
 *
 * The model:
 *
 * - the pending answer is the query's **data**, never its error: TanStack clears
 *   the error of a query that holds no data each time it fetches again, so a
 *   pending state held as an error disappears during every re-read and the
 *   screen flickers between it and the loading state;
 * - while the last answer is the pending one, the read is repeated: `first`
 *   milliseconds after each of the query's first `firstCount` answers, every
 *   `interval` milliseconds after that (`firstCount` 0 is a fixed `interval`);
 * - any other answer stops it: the key registered (real data), the key refused,
 *   or a failed re-read (an error);
 * - a failed re-read is the current answer: TanStack keeps the last data beside
 *   the error, so what the screen shows must not read that data as the current
 *   state while the query is in error (`credentialStateOf()` in
 *   `pages/performance/credential.js`, `offerView()` in
 *   `pages/vpn-security/promoCodeAccess.js`).
 *
 * Re-reading is cheap and does not repeat the registration: while it is pending
 * the plugin answers from its own state and sends the registration request at
 * most once a minute, whatever the screen's cadence
 * (`RestrictedKeyRegistration::ensure()`).
 *
 * @param {Object}                 options
 * @param {function(any): boolean} options.isPending    whether the query's data is the pending answer
 * @param {number}                 options.interval     milliseconds between later re-reads
 * @param {number}                 [options.first]      milliseconds before each early re-read
 * @param {number}                 [options.firstCount] how many of the query's answers get the early cadence
 * @return {function(Object): (number|false)} the interval for a query's state
 *         (`{ error, data, dataUpdateCount }`), or false for none
 */
export const pendingRefetchInterval =
	( { isPending, interval, first = interval, firstCount = 0 } ) =>
	( { error, data, dataUpdateCount = 0 } ) => {
		if ( error || ! isPending( data ) ) {
			return false;
		}

		return dataUpdateCount <= firstCount ? first : interval;
	};
