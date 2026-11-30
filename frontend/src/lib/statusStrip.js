import { DomainAssignmentStatus } from './domainAssignmentStatus';
import { FeatureKeys } from './featureKeys';
import { InstallationState, isCopy } from './installationState';
import {
	hasUsableConnection,
	isExpired,
	subscriptionLifecycle,
} from './subscriptionStatus';

/**
 * Decisions behind `components/StatusStrip`, kept pure so every installation state
 * can be pinned by a test. Each function takes the wire shapes the page was
 * bootstrapped with and returns a `key` the component maps to its copy; none of
 * them reads the clock for a verdict — the sync age is measured by the server.
 */

/** How long without a successful sync before the strip warns about it. */
export const SYNC_STALE_AFTER_SECONDS = 6 * 60 * 60;

export const ProtectionKeys = {
	/** The edge serves this host. */
	EDGE: 'edge',
	/** The edge serves every blog of the network. */
	EDGE_ALL: 'edge_all',
	/** The edge serves some blogs of the network; the rest are protected locally. */
	MIXED: 'mixed',
	LOCAL: 'local',
	/** The edge capability with no domain linked: the edge has nothing to serve yet. */
	LOCAL_UNLINKED: 'local_unlinked',
	/** Bound to a zone, verdict not computed yet. */
	LOCAL_CHECKING: 'local_checking',
	/** Bound to a zone, but a DNS step is still missing for this host. */
	LOCAL_SETUP: 'local_setup',
};

export const AccountKeys = {
	DISCONNECTED: 'disconnected',
	FREE: 'free',
	PREMIUM: 'premium',
	/** Not premium any more, with a subscription the panel still names (canceled). */
	LAPSED: 'lapsed',
};

export const SyncKeys = {
	FRESH: 'fresh',
	STALE: 'stale',
	/** Connected, the first sync not due yet. */
	PENDING: 'pending',
	/** Connected long ago and never synced since. */
	NEVER_STALE: 'never_stale',
};

export const WarningKeys = {
	RECONNECT_REQUIRED: 'reconnect_required',
	DOMAIN_CONFLICT: 'domain_conflict',
	// The same flag on a copy of the connected site (`isCopy()`).
	COPY_CONFLICT: 'copy_conflict',
	SUSPICIOUS: 'suspicious',
	SYNC_STALE: 'sync_stale',
};

/** How a value is coloured: the tones the rest of the admin uses for states. */
export const Tones = {
	ON: 'on',
	ACCENT: 'accent',
	NEUTRAL: 'neutral',
	WARN: 'warn',
	CRITICAL: 'critical',
};

/** What a link in the strip leads to; the component names it. */
export const ActionKeys = {
	CONNECT: 'connect',
	RECONNECT: 'reconnect',
	DISCONNECT: 'disconnect',
	CONNECTION_RECOVERY: 'connection_recovery',
	FINISH_SETUP: 'finish_setup',
	REVIEW_SITES: 'review_sites',
	LINK_DOMAIN: 'link_domain',
};

const SETUP_PENDING = new Set( [
	DomainAssignmentStatus.UNASSIGNED,
	DomainAssignmentStatus.NAMESERVERS_PENDING,
	DomainAssignmentStatus.PROXY_RECORD_PENDING,
] );

/**
 * Whether the license holds the two halves of the domain gate it carries: a token
 * and the `edge` capability (`AccessGate::domain_linked()`). With both, a
 * `not_registered` status says the third half is missing — no domain is linked.
 * Any other paid capability (`is_premium`) is not enough: a plan without `edge`
 * cannot link a domain, so there is no next step to offer.
 *
 * @param {Object} license `license` payload.
 * @return {boolean} True with the edge capability on a connected installation.
 */
export const hasLiveSubscription = ( license ) =>
	true === license?.has_installation_token &&
	Array.isArray( license?.features ) &&
	license.features.includes( FeatureKeys.EDGE );

/**
 * The host's assignment status as the domain gate stands now. The gate is
 * token + `edge` + zone (`AccessGate::domain_linked()`), and the first two are in
 * the license, which `initLicenseSync()` can refresh after the page loaded while
 * the status stays the page load's. A license that closes the gate therefore wins:
 * the status reads `not_registered`, the local firewall is what runs, and the strip
 * cannot claim an edge the expiry notice beside it says is off. A gate reopened
 * since the load keeps the loaded status until a reload — the safe direction.
 *
 * @param {Object} root0
 * @param {Object} root0.status  `installationStatus` payload.
 * @param {Object} root0.license `license` payload.
 * @return {string|undefined} The status to decide protection with.
 */
export const liveAssignment = ( { status, license } ) =>
	hasLiveSubscription( license )
		? status?.domain_assignment_status
		: DomainAssignmentStatus.NOT_REGISTERED;

/**
 * Where protection runs: locally, at the edge, or mixed across the network's
 * hosts. On a network, `coverage` (the bootstrap's `edgeCoverage`) answers for
 * every blog; on single-site — and when the network has no answer yet — this host's
 * own status does. An unknown status reads as local,
 * the direction the backend takes too.
 *
 * `coverage` is the page load's while the host status can move under it (Settings
 * rechecks and polls it), so the host status wins where it proves the coverage
 * wrong: `not_registered` means the domain gate is closed for the whole network —
 * never bound, unlinked, or bound with no active subscription (the zone, token and
 * plan are the network's) — and nothing is at the edge.
 *
 * The edge capability with no domain linked is the one `not_registered` that has
 * a next step (`subscribed`), so it gets a key of its own rather than plain local.
 *
 * @param {Object}                          root0
 * @param {string}                          root0.assignment   This blog's `domain_assignment_status`.
 * @param {{edge:number,total:number}|null} root0.coverage     Network summary, or null.
 * @param {boolean}                         [root0.subscribed] {@link hasLiveSubscription}.
 * @return {{key: string}} Protection view.
 */
export const protectionView = ( {
	assignment,
	coverage,
	subscribed = false,
} ) => {
	const unbound = DomainAssignmentStatus.NOT_REGISTERED === assignment;
	const total = unbound ? 0 : Number( coverage?.total ) || 0;
	const edge = Number( coverage?.edge ) || 0;

	if ( total > 1 && edge >= total ) {
		return { key: ProtectionKeys.EDGE_ALL };
	}
	if ( total > 1 && edge > 0 ) {
		return { key: ProtectionKeys.MIXED };
	}

	if ( DomainAssignmentStatus.ASSIGNED === assignment ) {
		return { key: ProtectionKeys.EDGE };
	}
	if ( DomainAssignmentStatus.CHECKING === assignment ) {
		return { key: ProtectionKeys.LOCAL_CHECKING };
	}
	if ( SETUP_PENDING.has( assignment ) ) {
		return { key: ProtectionKeys.LOCAL_SETUP };
	}
	if ( unbound && subscribed ) {
		return { key: ProtectionKeys.LOCAL_UNLINKED };
	}

	return { key: ProtectionKeys.LOCAL };
};

/** Whose protection a host-level {@link protectionView} answer describes. */
export const ProtectionSubjects = {
	/** The only site there is, or every blog of the network. */
	INSTALLATION: 'installation',
	/** The main site alone, on a network screen that has no answer for the rest. */
	MAIN_SITE: 'main_site',
};

/**
 * Who a protection answer speaks for. Only the two network-wide states speak for
 * the network. On a network of more than one site every host-level answer
 * is the main site's own status — whether the coverage is missing (before the index
 * is filled, past `wp_is_large_network()`), says no site is at the edge, or has
 * gone stale under a live recheck — so it is labelled as the main site's, never as
 * the network's. The exception is a host that is `not_registered`: the domain gate
 * is closed for the whole network, so "local" is every site's answer, not the main
 * site's.
 *
 * @param {Object}                          root0
 * @param {{key: string}}                   root0.protection {@link protectionView} result.
 * @param {string}                          root0.assignment This blog's `domain_assignment_status`.
 * @param {boolean}                         root0.multisite  `isMultisite()`.
 * @param {{edge:number,total:number}|null} root0.coverage   Network summary, or null.
 * @return {string} One of {@link ProtectionSubjects}.
 */
export const protectionSubject = ( {
	protection,
	assignment,
	multisite,
	coverage,
} ) => {
	if (
		ProtectionKeys.EDGE_ALL === protection?.key ||
		ProtectionKeys.MIXED === protection?.key
	) {
		return ProtectionSubjects.INSTALLATION;
	}

	if ( DomainAssignmentStatus.NOT_REGISTERED === assignment ) {
		return ProtectionSubjects.INSTALLATION;
	}

	const oneSite = coverage && 1 === Number( coverage.total );

	return multisite && ! oneSite
		? ProtectionSubjects.MAIN_SITE
		: ProtectionSubjects.INSTALLATION;
};

/**
 * The account segment: whether the installation is connected, and whether its plan
 * is premium or free. The plan is named by its tier alone — the feature list is
 * Settings' detail. A rejected token is not an account state here — the warning
 * slot reports it, and saying it twice is what this avoids.
 *
 * @param {Object} root0
 * @param {Object} root0.status  `installationStatus` payload.
 * @param {Object} root0.license `license` payload.
 * @param {number} [root0.now]   Epoch ms, for the lifecycle label only.
 * @return {{key: string, statusLabel?: string|null}} Account view.
 */
export const accountView = ( { status, license, now = Date.now() } ) => {
	if ( ! status?.connected ) {
		return { key: AccountKeys.DISCONNECTED };
	}

	const lifecycle = subscriptionLifecycle( license?.subscription, now );

	if ( true !== license?.is_premium ) {
		return isExpired( lifecycle )
			? { key: AccountKeys.LAPSED, statusLabel: lifecycle.statusLabel }
			: { key: AccountKeys.FREE };
	}

	return {
		key: AccountKeys.PREMIUM,
		// The healthy states say nothing the tier does not; anything else is worth
		// the words.
		statusLabel:
			license?.subscription && 'on' !== lifecycle.statusTone
				? lifecycle.statusLabel
				: null,
	};
};

/**
 * Tone of the protection value: the edge is `on`, a state that needs the
 * operator (a mix, an unfinished setup) is `warn`, plain local protection is
 * neither good nor bad news.
 *
 * @param {{key: string}} protection {@link protectionView} result.
 * @return {string} One of {@link Tones}.
 */
export const protectionTone = ( { key } ) => {
	switch ( key ) {
		case ProtectionKeys.EDGE:
		case ProtectionKeys.EDGE_ALL:
			return Tones.ON;
		case ProtectionKeys.MIXED:
		case ProtectionKeys.LOCAL_SETUP:
		case ProtectionKeys.LOCAL_UNLINKED:
			return Tones.WARN;
		default:
			return Tones.NEUTRAL;
	}
};

/**
 * Tone of the plan: premium is the accent, a lapsed subscription is critical,
 * free and disconnected are neutral.
 *
 * @param {{key: string}} account {@link accountView} result.
 * @return {string} One of {@link Tones}.
 */
export const accountTone = ( { key } ) => {
	switch ( key ) {
		case AccountKeys.PREMIUM:
			return Tones.ACCENT;
		case AccountKeys.LAPSED:
			return Tones.CRITICAL;
		default:
			return Tones.NEUTRAL;
	}
};

/**
 * Tone of the sync age: anything past the stale threshold is `warn`.
 *
 * @param {{key: string}} sync {@link syncView} result.
 * @return {string} One of {@link Tones}.
 */
export const syncTone = ( { key } ) =>
	SyncKeys.STALE === key || SyncKeys.NEVER_STALE === key
		? Tones.WARN
		: Tones.NEUTRAL;

/**
 * How fresh the last sync is. `sync_age` counts from the last successful sync,
 * or from the current connection while none has succeeded since it
 * (`awaiting_first_sync`), so a connection whose first heartbeat never ran
 * (WP-Cron not firing) still ages into a warning, and a reconnect is not judged by
 * the previous connection's last sync.
 *
 * A connected installation with **no** age is the same finding, not an unknown:
 * the backend has neither a successful heartbeat nor a connect to date from
 * (`InstallationState::sync_age()`), which is what an installation connected
 * before `connected_at` existed reports once its cron has never fired. Reporting
 * nothing there would leave the one case this segment exists for silent, and it
 * cannot heal itself — only a reconnect stamps that timestamp. A malformed age is
 * not that evidence and still dates nothing.
 *
 * @param {Object} root0
 * @param {Object} root0.status `installationStatus` payload.
 * @return {{key: string, ageSeconds: number}|null} Sync view, or null when there is nothing to date.
 */
export const syncView = ( { status } ) => {
	const age = status?.sync_age;

	if ( ! status?.connected ) {
		return null;
	}

	if ( null === age || undefined === age ) {
		return { key: SyncKeys.NEVER_STALE, ageSeconds: 0 };
	}

	if ( 'number' !== typeof age || age < 0 ) {
		return null;
	}

	const stale = age >= SYNC_STALE_AFTER_SECONDS;

	if ( true === status.awaiting_first_sync ) {
		return {
			key: stale ? SyncKeys.NEVER_STALE : SyncKeys.PENDING,
			ageSeconds: age,
		};
	}

	return {
		key: stale ? SyncKeys.STALE : SyncKeys.FRESH,
		ageSeconds: age,
	};
};

/**
 * The one warning the strip shows, or null. Precedence is the backend's
 * (`TrafficmindService::resolve_state()`), read off `state`, with one rule of the
 * strip's own: an expired subscription is reported by the expired-subscription
 * notice (or Settings' expired card), so below the rejected token the slot stays
 * empty rather than put a second warning on the screen.
 *
 * @param {Object} root0
 * @param {Object} root0.status  `installationStatus` payload.
 * @param {Object} root0.license `license` payload.
 * @param {number} [root0.now]   Epoch ms, for the lifecycle only.
 * @return {string|null} One of {@link WarningKeys}, or null.
 */
export const statusWarning = ( { status, license, now = Date.now() } ) => {
	if ( ! status?.connected ) {
		return null;
	}

	if ( InstallationState.RECONNECT_REQUIRED === status.state ) {
		return WarningKeys.RECONNECT_REQUIRED;
	}

	if (
		hasUsableConnection( license ) &&
		isExpired( subscriptionLifecycle( license?.subscription, now ) )
	) {
		return null;
	}

	switch ( status.state ) {
		case InstallationState.DOMAIN_CONFLICT:
			return isCopy( { status } )
				? WarningKeys.COPY_CONFLICT
				: WarningKeys.DOMAIN_CONFLICT;
		case InstallationState.SUSPICIOUS:
			return WarningKeys.SUSPICIOUS;
		case InstallationState.CONNECTED: {
			const sync = syncView( { status } )?.key;
			return SyncKeys.STALE === sync || SyncKeys.NEVER_STALE === sync
				? WarningKeys.SYNC_STALE
				: null;
		}
		default:
			return null;
	}
};

const link = ( key, href ) => ( href ? { key, href } : null );

/**
 * The control that clears a warning, when there is one. A domain conflict is
 * left by disconnecting, since reconnecting under the same token changes
 * nothing there; every other flag the platform sets is cleared by reconnecting.
 * Both live in Settings' activation banner. On a copy of the connected site the
 * conflict leads to the connection recovery form, where a copy is told from a
 * site that moved: a disconnect there would disconnect the original. A stale sync has no control —
 * only a successful heartbeat clears it.
 *
 * @param {string|null} warning         One of {@link WarningKeys}.
 * @param {Object}      root0
 * @param {Object}      root0.adminUrls Server-built admin links.
 * @return {{key: string, href: string}|null} Link, or null.
 */
export const warningAction = ( warning, { adminUrls } ) => {
	switch ( warning ) {
		case WarningKeys.DOMAIN_CONFLICT:
			return link( ActionKeys.DISCONNECT, adminUrls?.settings );
		case WarningKeys.COPY_CONFLICT:
			return link(
				ActionKeys.CONNECTION_RECOVERY,
				adminUrls?.connectionRecovery
			);
		case WarningKeys.RECONNECT_REQUIRED:
		case WarningKeys.SUSPICIOUS:
			return link( ActionKeys.RECONNECT, adminUrls?.settings );
		default:
			return null;
	}
};

/**
 * The control that moves the protection segment on, when there is one.
 *
 * @param {{key: string}} protection      {@link protectionView} result.
 * @param {Object}        root0
 * @param {Object}        root0.adminUrls Server-built admin links.
 * @return {{key: string, href: string}|null} Link, or null.
 */
export const protectionAction = ( protection, { adminUrls } ) => {
	switch ( protection?.key ) {
		case ProtectionKeys.LOCAL_SETUP:
			return link( ActionKeys.FINISH_SETUP, adminUrls?.settingsDomain );
		case ProtectionKeys.MIXED:
			return link( ActionKeys.REVIEW_SITES, adminUrls?.settingsDomain );
		case ProtectionKeys.LOCAL_UNLINKED:
			return link( ActionKeys.LINK_DOMAIN, adminUrls?.settingsDomain );
		default:
			return null;
	}
};

/**
 * The control that connects a disconnected installation.
 *
 * @param {{key: string}} account         {@link accountView} result.
 * @param {Object}        root0
 * @param {Object}        root0.adminUrls Server-built admin links.
 * @return {{key: string, href: string}|null} Link, or null.
 */
export const accountAction = ( account, { adminUrls } ) =>
	AccountKeys.DISCONNECTED === account?.key
		? link( ActionKeys.CONNECT, adminUrls?.settings )
		: null;

/**
 * The unit a sync age is spoken in, so the component can pick a whole sentence
 * per unit instead of gluing translated fragments together.
 *
 * @param {number} seconds Age in seconds.
 * @return {{unit: 'now'|'minute'|'hour'|'yesterday'|'day', count: number}} Bucket.
 */
export const syncAgeBucket = ( seconds ) => {
	const age = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );

	if ( age < 60 ) {
		return { unit: 'now', count: 0 };
	}
	if ( age < 60 * 60 ) {
		return { unit: 'minute', count: Math.floor( age / 60 ) };
	}
	if ( age < 24 * 60 * 60 ) {
		return { unit: 'hour', count: Math.floor( age / ( 60 * 60 ) ) };
	}
	if ( age < 48 * 60 * 60 ) {
		return { unit: 'yesterday', count: 1 };
	}

	return { unit: 'day', count: Math.floor( age / ( 24 * 60 * 60 ) ) };
};
