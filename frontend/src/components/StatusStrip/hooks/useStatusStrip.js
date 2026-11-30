import { useLicenseQuery } from 'hooks/useLicense';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { canManageNetwork, isMultisite } from 'lib/networkScope';
import {
	accountAction,
	accountView,
	hasLiveSubscription,
	liveAssignment,
	protectionAction,
	protectionSubject,
	protectionView,
	statusWarning,
	syncView,
	warningAction,
} from 'lib/statusStrip';

const { adminUrls = {}, edgeCoverage = null } = window.durabl ?? {};

// Passive observers: the strip renders from the bootstrap seed and from whatever
// a Settings screen fetches into the same keys, and never sends a request itself —
// a disabled observer neither fetches on mount, polls, nor refetches on invalidate.
const PASSIVE = { enabled: false };

/**
 * State of the global status strip, derived from bootstrap data only. The
 * decisions live in `lib/statusStrip`; this hook wires them to the two cached
 * reads.
 *
 * Shown only on a screen that manages the network (`canManageNetwork()`, always
 * true on single-site). Every fact in it is the installation's — the connection,
 * the plan, the sync, the network's edge coverage — and every control it offers
 * leads to Settings, which a subsite screen does not register, except a domain
 * conflict on what may be a copy of the site, which leads to Site Health.
 */
export const useStatusStrip = () => {
	const { data: status } = useInstallationStatusQuery( PASSIVE );
	const { data: license } = useLicenseQuery( PASSIVE );

	if ( ! status || ! license || ! canManageNetwork() ) {
		return { visible: false };
	}

	const reach = { adminUrls };

	const assignment = liveAssignment( { status, license } );
	const protection = protectionView( {
		assignment,
		coverage: edgeCoverage,
		subscribed: hasLiveSubscription( license ),
	} );
	const account = accountView( { status, license } );
	const warning = statusWarning( { status, license } );

	return {
		visible: true,
		protection,
		protectionSubject: protectionSubject( {
			protection,
			assignment,
			multisite: isMultisite(),
			coverage: edgeCoverage,
		} ),
		// The strip's one action, in the header's right-hand slot. The two are
		// mutually exclusive by construction — a disconnected installation holds no
		// token, so `liveAssignment()` reads `not_registered` and protection is plain
		// `local`, which offers nothing (`local_unlinked` needs a token) — so the
		// slot never has to choose.
		action:
			protectionAction( protection, reach ) ??
			accountAction( account, reach ),
		account,
		sync: syncView( { status } ),
		warning,
		warningLink: warningAction( warning, reach ),
	};
};
