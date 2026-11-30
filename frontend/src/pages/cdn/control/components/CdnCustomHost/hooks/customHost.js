/**
 * The statuses of the storage's custom host, as `GET /cdn/storage` reports
 * them under `custom_host.status`. Only `ACTIVE` serves asset links
 * (`CdnSettingsService::storage_host()`).
 */
export const CustomHostStatuses = {
	PENDING_DNS: 'pending_dns',
	ISSUING: 'issuing',
	ACTIVE: 'active',
	FAILED: 'failed',
};

/**
 * How the custom host is served, as `GET /cdn/storage` reports it under
 * `custom_host.mode`. `CNAME`: the customer adds a CNAME record and the host
 * gets its own certificate. `ZONE`: the site's connected domain is delegated to
 * Trafficmind, so the record lives in that zone and the zone's certificate
 * covers the host; the panel answers it `active` at once.
 */
export const CustomHostModes = {
	CNAME: 'cname',
	ZONE: 'zone',
};

/**
 * Whether the custom host is managed in the site's connected Trafficmind zone,
 * with no DNS record for the customer to add.
 *
 * @param {?Object} customHost `custom_host` resource
 * @return {boolean} true in zone mode
 */
export const isZoneCustomHost = ( customHost ) =>
	CustomHostModes.ZONE === customHost?.mode;

const LABEL = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
const IPV4 = /^\d{1,3}(?:\.\d{1,3}){3}$/;

/**
 * A host as typed, the way the backend normalises it before sending it to the
 * panel: trimmed, lowercase, without a trailing dot.
 *
 * @param {string} host
 * @return {string} the normalised host
 */
export const normalizeCustomHost = ( host ) =>
	String( host ?? '' )
		.trim()
		.toLowerCase()
		.replace( /\.$/, '' );

/**
 * Whether `host` has the shape of a host name: two or more DNS labels of at
 * most 63 characters, 253 in all, and not an IPv4 address. The panel applies
 * the full rule; this only keeps Save off for input that cannot be a host name
 * at all.
 *
 * @param {string} host
 * @return {boolean} true when the host may be sent
 */
export const isValidCustomHost = ( host ) => {
	const normalized = normalizeCustomHost( host );
	if (
		! normalized ||
		normalized.length > 253 ||
		! normalized.includes( '.' ) ||
		IPV4.test( normalized )
	) {
		return false;
	}

	return normalized.split( '.' ).every( ( label ) => LABEL.test( label ) );
};

/**
 * The label the card puts in front of a site domain by default.
 */
export const DEFAULT_CUSTOM_HOST_LABEL = 'cdn';

/**
 * The custom host built from the label the operator typed and the site domain
 * the panel offers (`custom_host_domain`): one DNS label, trimmed and lowercase,
 * in front of the domain. '' when the label is not a single valid DNS label or
 * the result is not a valid host.
 *
 * @param {string} label  the typed label, e.g. `cdn`
 * @param {string} domain `custom_host_domain`, e.g. `example.com`
 * @return {string} the host, e.g. `cdn.example.com`, or ''
 */
export const customHostFromParts = ( label, domain ) => {
	const normalized = String( label ?? '' )
		.trim()
		.toLowerCase();
	if ( ! LABEL.test( normalized ) || ! domain ) {
		return '';
	}
	const host = `${ normalized }.${ domain }`;

	return isValidCustomHost( host ) ? host : '';
};

// The certificate is issued within a minute, so `issuing` is followed closely.
// `pending_dns` lasts until the customer adds the record, and the panel itself
// re-checks it only every few minutes, so it is followed at that pace.
const ISSUING_POLL_MS = 15000;
const PENDING_DNS_POLL_MS = 120000;

/**
 * How often the storage read is polled for a custom host in `status`.
 *
 * @param {?string} status `custom_host.status`
 * @return {number|false} the interval in milliseconds, or false to stop
 */
export const customHostPollInterval = ( status ) => {
	if ( CustomHostStatuses.ISSUING === status ) {
		return ISSUING_POLL_MS;
	}

	return CustomHostStatuses.PENDING_DNS === status
		? PENDING_DNS_POLL_MS
		: false;
};

/**
 * The DNS record the customer adds: a CNAME from their host to the storage's
 * system host. Null while no host is registered.
 *
 * @param {?Object} customHost `custom_host` resource
 * @return {?{type: string, name: string, target: string}} the record
 */
export const customHostRecord = ( customHost ) =>
	customHost?.host
		? {
				type: 'CNAME',
				name: customHost.host,
				target: customHost.cname_target || '',
		  }
		: null;
