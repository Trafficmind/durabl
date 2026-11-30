import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';

// Every combined status maps to the two underlying signals it represents —
// the single source both tones derive from (no separate live nameserver-sync
// check). `not_registered` / `checking` are intentionally absent — their
// absence IS the "still checking" signal used below.
const STATUS_FLAGS = {
	[ DomainAssignmentStatus.UNASSIGNED ]: {
		nsSynced: false,
		hasProxyRecord: false,
	},
	[ DomainAssignmentStatus.NAMESERVERS_PENDING ]: {
		nsSynced: false,
		hasProxyRecord: true,
	},
	[ DomainAssignmentStatus.PROXY_RECORD_PENDING ]: {
		nsSynced: true,
		hasProxyRecord: false,
	},
	[ DomainAssignmentStatus.ASSIGNED ]: {
		nsSynced: true,
		hasProxyRecord: true,
	},
};

const NOT_DONE = { nsSynced: false, hasProxyRecord: false };

const tone = ( unknown, done ) => {
	if ( unknown ) {
		return 'unknown';
	}

	return done ? 'on' : 'off';
};

/**
 * The two setup signals behind one cached `domain_assignment_status`, as the
 * Origin protection tab reads its proxy state off them (`proxyStateFrom()`).
 *
 * "Checking" covers the very first load, before anything has ever been
 * computed — otherwise the tab would claim a state it does not know yet — and a
 * failed status read is `unknown` too: neither may be read as a step left
 * undone.
 *
 * @param {Object}  args
 * @param {boolean} args.registered A domain is linked (`GET /domain-settings`).
 * @param {Object}  args.assignment `useDomainAssignment()`'s answer.
 * @return {{syncStatusTone: string, proxyStatusTone: string}} each signal's
 *   tone: `on`, `off` or `unknown`.
 */
export const domainSetupFlags = ( { registered, assignment } ) => {
	const rawFlags = STATUS_FLAGS[ assignment?.status ];
	const flags = rawFlags ?? NOT_DONE;
	const statusChecking =
		!! registered && ( !! assignment?.isLoading || ! rawFlags );
	const unknown = !! assignment?.isError || statusChecking;

	return {
		syncStatusTone: tone( unknown, flags.nsSynced ),
		proxyStatusTone: tone( unknown, flags.hasProxyRecord ),
	};
};
