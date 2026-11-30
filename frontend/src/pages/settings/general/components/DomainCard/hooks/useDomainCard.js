import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { menuPageUrl } from 'lib/adminMenu';
import { FeatureKeys } from 'lib/featureKeys';
import { hasUsableConnection } from 'lib/subscriptionStatus';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';
import { DomainBinding } from 'lib/domainBinding';
import { syncAgeBucket } from 'lib/statusStrip';
import { ownsConnection } from 'lib/installationState';
import { useToast } from 'components/Toast';
import { useLicenseQuery } from 'hooks/useLicense';
import { useCurrentDomain } from 'hooks/useCurrentDomain';
import { useDomainBinding } from 'hooks/useDomainBinding';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useLinkDomain } from '../../../hooks/useLinkDomain';
import { formatSubscriptionDate } from '../../../subscriptionState';
import {
	useReconcileInstallationStatus,
	useRecheckDomainMutation,
	useUnlinkDomainMutation,
} from '../../../hooks/useDomainApi';

// The domain's badge: the edge serves the host, or the setup is still under
// way (nameservers or the proxy record), or a zone is held with no plan.
const STATUS = {
	active: { label: __( 'Active' ), tone: 'on' },
	pending: { label: __( 'Pending' ), tone: 'warn' },
	inactive: { label: __( 'Inactive' ), tone: 'off' },
};

// The linked card's subtitle follows the badge: only an "Active" domain is
// served through the edge today.
const SUBTITLE = {
	active: __( 'The plan protecting this site' ),
	pending: __( 'Route site traffic through the Trafficmind edge network' ),
	inactive: __( 'Route site traffic through the Trafficmind edge network' ),
};

const NAMESERVERS = {
	synced: __( 'Nameservers synced' ),
	pending: __( 'Nameservers not synced yet' ),
};

const RECHECK = {
	checked: __( 'Domain status checked' ),
	unchanged: __(
		'The status could not be checked right now. The last result is shown.'
	),
};

// The assignment statuses whose nameservers still have to be delegated to the
// zone at the registrar.
const NAMESERVERS_LEFT = new Set( [
	DomainAssignmentStatus.UNASSIGNED,
	DomainAssignmentStatus.NAMESERVERS_PENDING,
] );

// The assignment statuses that still lack a proxied DNS record for the host.
const PROXY_RECORD_LEFT = new Set( [
	DomainAssignmentStatus.UNASSIGNED,
	DomainAssignmentStatus.PROXY_RECORD_PENDING,
] );

/**
 * The names of the zone's nameservers from the zone read, which lists them as
 * objects with a `name` (plain names are taken as they are).
 *
 * @param {Array} list the zone read's `nameservers`
 * @return {string[]} the names, empty when the read named none
 */
export const nameserverNames = ( list ) =>
	( Array.isArray( list ) ? list : [] )
		.map( ( ns ) => ( 'string' === typeof ns ? ns : ns?.name ) )
		.filter( ( name ) => 'string' === typeof name && '' !== name );

const statusKey = ( assignment, edge ) => {
	if ( DomainAssignmentStatus.ASSIGNED === assignment ) {
		return 'active';
	}
	return edge ? 'pending' : 'inactive';
};

// The assignment statuses that name the nameserver half of the setup.
const NAMESERVERS_BY_STATUS = {
	[ DomainAssignmentStatus.ASSIGNED ]: 'synced',
	[ DomainAssignmentStatus.PROXY_RECORD_PENDING ]: 'synced',
	[ DomainAssignmentStatus.NAMESERVERS_PENDING ]: 'pending',
	[ DomainAssignmentStatus.UNASSIGNED ]: 'pending',
};

/**
 * Whether the zone's nameservers are synced, as far as anything says so: the
 * assignment status names it once computed (and the recheck rewrites it), else
 * the zone read's `sync_ns` — but only when that read carried one. A failed zone
 * read (`error`) and a closed domain gate answer without it, and neither is
 * evidence that the delegation is missing.
 *
 * @param {?string} assignment `domain_assignment_status`
 * @param {?Object} domain     `GET /domain-settings` body
 * @return {?string} `synced`, `pending`, or null when unknown
 */
export const nameserverState = ( assignment, domain ) => {
	if ( NAMESERVERS_BY_STATUS[ assignment ] ) {
		return NAMESERVERS_BY_STATUS[ assignment ];
	}
	if ( true === domain?.error || 'boolean' !== typeof domain?.sync_ns ) {
		return null;
	}
	return domain.sync_ns ? 'synced' : 'pending';
};

/**
 * How long ago the assignment verdict was computed, as a `{ unit, count }`
 * bucket, or null when it never was. The server's age plus the time since that
 * answer arrived, so a skewed client clock cannot fake a fresh check.
 *
 * @param {?Object} domain     `GET /domain-settings` body
 * @param {number}  receivedAt when it was stored (ms, `dataUpdatedAt`)
 * @param {number}  now        the current time (ms)
 * @return {?{unit: string, count: number}} the bucket
 */
export const checkAge = ( domain, receivedAt, now ) => {
	const age = domain?.assignment_check_age;
	if ( null === age || undefined === age || ! Number.isFinite( +age ) ) {
		return null;
	}
	const elapsed =
		receivedAt > 0 ? Math.max( 0, ( now - receivedAt ) / 1000 ) : 0;

	return syncAgeBucket( Number( age ) + elapsed );
};

/**
 * Whether a recheck left the verdict where it was: its stamp did not move, so
 * the panel could not be asked. An answer that closed the gate is a result.
 *
 * @param {?string} before `assignment_checked_at` before the recheck
 * @param {?Object} fresh  the recheck's answer
 * @return {boolean} the check did not run
 */
export const recheckUnchanged = ( before, fresh ) => {
	if (
		DomainAssignmentStatus.NOT_REGISTERED ===
		fresh?.domain_assignment_status
	) {
		return false;
	}
	const after = fresh?.assignment_checked_at ?? null;
	return null === after || after === ( before ?? null );
};

/**
 * General's Domain card (Settings design): with no domain, the host to link;
 * with a linked zone, the domain, whether the edge serves it, its nameservers,
 * links to DNS records and SSL/TLS, and its menu — recheck, unlink (behind a
 * dialog). A zone still bound after the plan lapsed keeps the linked view,
 * since unlinking needs no subscription.
 *
 * The card shows at every setup stage. Before the account is connected (or
 * while the connection needs a reconnect) the link form is inert under the
 * activation banner; on a plan without the edge capability it is inert too,
 * and the banner names the add-on to get.
 */
export const useDomainCard = () => {
	const toast = useToast();
	const license = useLicenseQuery();
	const status = useInstallationStatusQuery();
	const { binding, zoneBound, lapsed } = useDomainBinding();
	const connected = hasUsableConnection( license.data );
	// Linking a domain needs the edge capability, not just any add-on: a plan
	// without it would be offered a link the backend refuses.
	const edge = ( license.data?.features ?? [] ).includes( FeatureKeys.EDGE );
	const domainQuery = useCurrentDomain( {
		enabled: connected && ( edge || zoneBound ),
	} );
	// A bound zone keeps the linked layout even while the connection needs a
	// reconnect: offering the link form there would say no domain is linked.
	// Its details cannot be read then, and its menu cannot act.
	const linked = zoneBound;
	const detailsWithheld = zoneBound && ! connected;
	const unlinkMutation = useUnlinkDomainMutation();
	const recheckMutation = useRecheckDomainMutation();
	const linking = useLinkDomain();
	const [ unlinkOpen, setUnlinkOpen ] = useState( false );
	// Unlinking acts on the zone the connection holds: a possible copy, or a
	// status not read yet, is not offered it; the route refuses a copy anyway.
	const canUnlink = ownsConnection( { status: status.data } );

	// Only what the domain read said: no guessed host or nameserver state while it
	// is loading or after it failed.
	const read = undefined !== domainQuery.data;
	// The domain read found the gate closed while the status still says the
	// binding is active: re-read the status now rather than on the next poll.
	// Until it lands, a zone the read no longer holds at all shows the link form
	// rather than a linked card with no host.
	const statusStale =
		read &&
		false === domainQuery.data?.registered &&
		DomainBinding.ACTIVE === binding;
	useReconcileInstallationStatus( statusStale );
	const bindingLost = statusStale && false === domainQuery.data?.zone_bound;
	// The link form takes no input until a link would be accepted — judged on
	// the binding the card shows, so a zone the read no longer holds does not
	// open the form to a plan without the edge capability.
	const locked = ! ( linked && ! bindingLost ) && ! ( connected && edge );
	const host = read
		? domainQuery.connectedHost || domainQuery.data?.domain || ''
		: '';
	const defaultHost = window.durabl?.siteHost || '';
	const { setDomain } = linking;

	// The field starts on the WordPress host, the one most installs link.
	useEffect( () => {
		setDomain( ( current ) => current || defaultHost );
	}, [ setDomain, defaultHost ] );

	const assignment = status.data?.domain_assignment_status;
	const key = statusKey( assignment, edge );
	const state = STATUS[ key ];
	const nameservers = read
		? nameserverState( assignment, domainQuery.data )
		: null;

	const recheck = () => {
		const before = domainQuery.data?.assignment_checked_at ?? null;
		recheckMutation.mutate( undefined, {
			onSuccess: ( fresh ) => {
				if ( recheckUnchanged( before, fresh ) ) {
					toast.info( RECHECK.unchanged );
					return;
				}
				toast.success( RECHECK.checked );
			},
		} );
	};

	// The date is stamped locally on link.
	const linkedAt = status.data?.domain_linked_at;
	const linkedDate = formatSubscriptionDate(
		linkedAt ? linkedAt * 1000 : null
	);

	return {
		linked: linked && ! bindingLost,
		locked,
		// A zone held with no plan: unlinking it ends access to its DNS records.
		lapsed,
		read,
		loading: domainQuery.isLoading,
		unavailable: domainQuery.isError || detailsWithheld,
		// The menu waits for a recheck or unlink in flight, and cannot act on a
		// zone whose connection needs a reconnect.
		menuDisabled:
			detailsWithheld ||
			recheckMutation.isPending ||
			unlinkMutation.isPending,
		// Link takes a host, and only once a link would be accepted.
		linkDisabled: locked || ! linking.domain.trim(),
		host,
		subtitle: SUBTITLE[ key ],
		statusLabel: state.label,
		statusTone: state.tone,
		linkedOn: linkedDate
			? sprintf(
					/* translators: %s: the date the domain was linked, e.g. "Oct 12, 2026" */
					__( 'Linked %s' ),
					linkedDate
			  )
			: '',
		nameservers: nameservers ? NAMESERVERS[ nameservers ] : '',
		// The nameservers to set at the registrar while the edge waits for
		// them; empty otherwise, and on a plan without the edge capability.
		// A status not computed yet (`checking`) falls back to the zone read's
		// own `sync_ns`.
		delegateTo:
			read &&
			edge &&
			( NAMESERVERS_LEFT.has( assignment ) ||
				( DomainAssignmentStatus.CHECKING === assignment &&
					'pending' === nameservers ) )
				? nameserverNames( domainQuery.nameservers )
				: [],
		// The status was never computed: the card asks for a recheck.
		unchecked:
			read && edge && DomainAssignmentStatus.CHECKING === assignment,
		// The zone the nameservers are set for: the registrable domain, which
		// differs from `host` on a subdomain install.
		zone: read ? domainQuery.data?.domain || host : '',
		// The host still needs a DNS record with the proxy on before the edge
		// serves it.
		proxyRecordLeft:
			read && edge && PROXY_RECORD_LEFT.has( assignment ) && '' !== host,
		checkedAge: read
			? checkAge(
					domainQuery.data,
					domainQuery.dataUpdatedAt,
					Date.now()
			  )
			: null,
		dnsUrl: window.durabl?.adminUrls?.dns,
		sslUrl: menuPageUrl( document, 'durabl-ssl-tls' ),
		linking,
		// The link form's submit: the request, not a page load.
		submitLink: ( event ) => {
			event.preventDefault();
			if ( ! locked ) {
				linking.link();
			}
		},
		rechecking: recheckMutation.isPending,
		unlinking: unlinkMutation.isPending,
		unlinkOpen,
		recheck,
		canUnlink,
		openUnlink: () => setUnlinkOpen( canUnlink ),
		closeUnlink: () => setUnlinkOpen( false ),
		unlink: () => {
			if ( ! canUnlink ) {
				setUnlinkOpen( false );
				return;
			}
			unlinkMutation.mutate( undefined, {
				onSettled: () => setUnlinkOpen( false ),
			} );
		},
	};
};
