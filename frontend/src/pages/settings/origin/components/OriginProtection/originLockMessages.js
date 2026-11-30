import { __, sprintf } from 'lib/i18n';

// One sentence per refusal, each translated on its own (frontend CLAUDE.md →
// i18n). Verdicts that share a cause share a sentence.
const NOT_THROUGH_EDGE = __(
	"This request reached WordPress without passing through Trafficmind. Open the admin at the site's public address, served through Trafficmind — not by the server's IP or a hosts file entry pointing at it — and make sure no proxy in front of WordPress removes request headers."
);
const CLOCK_WRONG = __(
	'The server clock is incorrect. Synchronize it using NTP and try again.'
);
const KEY_PENDING = __(
	'The signing key has not reached this site yet. Try again in a few minutes.'
);

const REFUSAL_TEXT = {
	missing: NOT_THROUGH_EDGE,
	malformed: NOT_THROUGH_EDGE,
	future: CLOCK_WRONG,
	expired: CLOCK_WRONG,
	no_keys: KEY_PENDING,
	unknown_kid: KEY_PENDING,
	keys_issued: __(
		'The signing key has just been issued. Try again in a minute.'
	),
	host_mismatch: __(
		'This request came through Trafficmind for a domain that is neither the connected domain nor the address saved in Settings → General (WP_HOME and WP_SITEURL in wp-config.php do not count). Add it with the durabl_origin_auth_hosts filter.'
	),
	not_proxied: __( 'The domain is not served through Trafficmind yet' ),
	disabled_in_config: __(
		'DURABL_ORIGIN_LOCK_DISABLED is set in wp-config.php. Remove it first.'
	),
};

const REFUSAL_UNKNOWN = __(
	'The request through Trafficmind could not be verified. Try again later.'
);

/**
 * What to tell the operator when switching the origin lock on was refused.
 * `reason` is the backend's `refused`: a TM-Origin-Auth verdict of the request
 * that asked, or one of the preconditions.
 *
 * @param {string|null} reason
 * @return {string} the message, '' when nothing was refused
 */
export const refusalMessage = ( reason ) => {
	if ( ! reason ) {
		return '';
	}
	return Object.prototype.hasOwnProperty.call( REFUSAL_TEXT, reason )
		? REFUSAL_TEXT[ reason ]
		: REFUSAL_UNKNOWN;
};

/**
 * Why a switched-on lock is not blocking anything right now, or '' when it is
 * (or is switched off). The card must never claim protection that is not there.
 *
 * @param {{enabled?: boolean, active?: boolean, inactive_reason?: string|null}} [data] the GET /detect-proxy/origin-lock answer
 * @return {string} the message
 */
export const pausedMessage = ( data ) =>
	data?.enabled && data?.active === false
		? refusalMessage( data?.inactive_reason || 'unknown' )
		: '';

/**
 * The reason printed after "Switched on, but not blocking anything right now.",
 * or '' when the card already gives it: a lock paused because the domain is not
 * served through Trafficmind sits directly above the card's own warning saying
 * exactly that (`saysNotServed()`), and two consecutive warnings with one cause
 * read as two problems.
 *
 * @param {{enabled?: boolean, active?: boolean, inactive_reason?: string|null}} [data]           the GET /detect-proxy/origin-lock answer
 * @param {boolean}                                                              [notServedShown] the card already warns that the domain is not served through Trafficmind
 * @return {string} the reason, '' when there is none to add
 */
export const pausedReason = ( data, notServedShown = false ) =>
	notServedShown && 'not_proxied' === data?.inactive_reason
		? ''
		: pausedMessage( data );

// The addresses that pass, by whether each site of a network checks its own.
const HOSTS_TEXT = {
	network: ( hosts ) =>
		sprintf(
			/* translators: %s: comma-separated host names */
			__(
				'Each site passes only on its own saved address: %s for the main site. Any other domain a site answers on will be refused.'
			),
			hosts
		),
	site: ( hosts ) =>
		sprintf(
			/* translators: %s: host names joined with "and". */
			__(
				'Only requests for %s are permitted. Other hostnames served by this installation will be blocked.'
			),
			hosts
		),
};

/**
 * Which addresses a switched-on lock lets through, as the card lists them under
 * the switch: the connected host, then the saved addresses of the site
 * answering. On a network that is the main site's, and every site is checked
 * against its own.
 *
 * @param {string[]} hosts     the lock's `hosts`
 * @param {boolean}  multisite the installation is a network
 * @return {string} the sentence, '' when there is no host to name
 */
export const hostsMessage = ( hosts, multisite ) => {
	if ( ! Array.isArray( hosts ) || 0 === hosts.length ) {
		return '';
	}
	const listedHosts =
		multisite || 1 === hosts.length
			? hosts.join( ', ' )
			: `${ hosts.slice( 0, -1 ).join( ', ' ) } and ${
					hosts[ hosts.length - 1 ]
			  }`;
	return HOSTS_TEXT[ multisite ? 'network' : 'site' ]( listedHosts );
};
