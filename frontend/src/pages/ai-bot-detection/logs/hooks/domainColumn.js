/**
 * Whether the log carries a Domain column: only where the zone answers for more
 * than one host, since on a single host every row would read the same. The
 * network's own hosts stand for the zone's (one zone per network). Hidden until
 * the answer arrives and when it could not be read, so the column never shows
 * on a guess.
 *
 * @param {Object|undefined} settings `/network-sites/settings` payload
 */
export const showsDomainColumn = ( settings ) =>
	true === settings?.multiple_hosts;
