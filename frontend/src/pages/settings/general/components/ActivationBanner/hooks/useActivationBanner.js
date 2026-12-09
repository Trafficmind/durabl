import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { FeatureKeys } from 'lib/featureKeys';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';
import {
	InstallationState,
	connectionRecoveryUrl,
	isConnected,
	hasDomainConflict,
	isCopy,
	needsReconnect,
} from 'lib/installationState';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useCurrentDomain } from 'hooks/useCurrentDomain';
import { useDomainBinding } from 'hooks/useDomainBinding';
import { useHeldByAnotherAccount, useLicenseQuery } from 'hooks/useLicense';
import { useAddonFor } from 'hooks/useAddonCatalog';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useLinkDomain } from '../../../hooks/useLinkDomain';
import {
	ActivationSteps,
	StepStates,
	activationProgress,
	stepTextKey,
} from '../../../activationSteps';
import { CONNECTION_SECTION_ID } from '../../../../sections';

// One label per step and state, looked up rather than chosen by a ternary.
const STEP_TEXT = {
	[ ActivationSteps.CONNECT ]: {
		[ StepStates.DONE ]: __( 'Connected' ),
		[ StepStates.CURRENT ]: __( 'Connect account' ),
		[ StepStates.PENDING ]: __( 'Connect account' ),
		// The connection exists but is no longer usable.
		reconnect: __( 'Reconnect account' ),
		// Flagged by the panel: reconnecting changes nothing, so the step
		// leads out of the connection instead.
		disconnect: __( 'Disconnect account' ),
		// The same flag on a copy of the connected site: its disconnect would
		// disconnect the original, so the step leads to where a copy is told
		// from a site that moved.
		recovery: __( 'Review connection address' ),
	},
	[ ActivationSteps.ACTIVATE ]: {
		[ StepStates.DONE ]: __( 'Protection active' ),
		[ StepStates.CURRENT ]: __( 'Activate protection' ),
		[ StepStates.PENDING ]: __( 'Activate protection' ),
	},
	[ ActivationSteps.DOMAIN ]: {
		[ StepStates.DONE ]: __( 'Domain added' ),
		[ StepStates.CURRENT ]: __( 'Add your domain' ),
		[ StepStates.PENDING ]: __( 'Add your domain' ),
	},
	[ ActivationSteps.ROUTE ]: {
		[ StepStates.DONE ]: __( 'Traffic routed' ),
		[ StepStates.CURRENT ]: __( 'Finish domain setup' ),
		[ StepStates.PENDING ]: __( 'Finish domain setup' ),
	},
};

// Why a connected installation cannot use its connection, by
// `InstallationState`: what the platform flagged, the way out (Disconnect under
// a domain conflict, Reconnect otherwise) and who can help when it does not
// clear the flag.
const ATTENTION_TEXT = {
	[ InstallationState.RECONNECT_REQUIRED ]: __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	),
	[ InstallationState.DOMAIN_CONFLICT ]: __(
		'Trafficmind detected this installation on a different domain. Disconnect the account or contact support.'
	),
	[ InstallationState.SUSPICIOUS ]: __(
		'Trafficmind detected suspicious installation activity. Reconnect the account or contact support.'
	),
};

// What may be a copy of the connected site (`isCopy()`), with or without a
// domain conflict flagged by the panel.
const COPY_TEXT = __(
	'This site may be a copy of the connected site, such as a staging site. Disconnecting the account, unlinking the domain or changing the subscription here would act on the original site, so these actions are unavailable. Deactivate Durabl on a copy, or review the connection address in Settings to confirm that this is the connected site.'
);

// The dialogs the banner opens, one at a time.
export const ActivationDialogs = {
	DOMAIN: 'domain',
};

/**
 * General's activation banner (Settings design): where the four steps stand
 * (connect the account → activate protection → add the domain → finish its
 * setup, until the edge serves it), each step's label and what the current one
 * does. Adding the domain opens a dialog here; finishing its setup brings the
 * Domain card into view (`onFinishDomain`);
 * activating protection is the Subscription card's, right below, so that step
 * moves focus to it (`onActivate`). A paid plan without the `edge` capability
 * (CDN only, file inspection only) has nothing to activate there, so on such a
 * plan the step offers the add-on granting `edge`, named from the catalog
 * ("Get {name}", the generic "Upgrade" without it), and either form leads to
 * the Plans page like every paywall. Connecting opens the page's own
 * Connect dialog (`onConnect`), which the header's account block opens too;
 * in a domain conflict the step disconnects instead (`onDisconnect`), since
 * reconnecting under the same token changes nothing there. A
 * link to `#connection` (the Dashboard checklist's connect step) scrolls the
 * banner into view once it is drawn.
 *
 * @param {Object}   props
 * @param {Function} props.onActivate     brings the Subscription card into view
 * @param {Function} props.onConnect      opens the Connect account dialog
 * @param {Function} props.onDisconnect   opens the Disconnect confirmation
 * @param {Function} props.onFinishDomain brings the Domain card, which names
 *                                        what the linked domain still lacks,
 *                                        into view
 */
export const useActivationBanner = ( {
	onActivate,
	onConnect,
	onDisconnect,
	onFinishDomain,
} ) => {
	const status = useInstallationStatusQuery();
	const license = useLicenseQuery();
	const { zoneBound } = useDomainBinding();
	const [ dialog, setDialog ] = useState( null );
	const close = () => setDialog( null );
	const linking = useLinkDomain( { onLinked: close } );
	const isLoading = status.isLoading || license.isLoading;
	const landing = useScrollToHash( CONNECTION_SECTION_ID, ! isLoading );

	const account = { status: status.data, license: license.data };
	const connected = isConnected( account );
	// Connected but not usable — the token was rejected, or the panel flagged a
	// domain conflict or suspicious activity. Connecting again is the fix, and
	// the connect step offers it, except in a domain conflict (`conflict`
	// below), where the step offers Disconnect.
	const reconnect = needsReconnect( account );
	const features = license.data?.features ?? [];
	const edge = features.includes( FeatureKeys.EDGE );
	const progress = activationProgress( {
		connected,
		reconnect,
		edge,
		zoneBound,
		assigned:
			DomainAssignmentStatus.ASSIGNED ===
			status.data?.domain_assignment_status,
	} );
	// A paid plan that lacks `edge`: the Subscription card cannot activate
	// protection on it, so the step offers the add-on that grants it — unless
	// the plan is another account's, which changes it (the step then brings the
	// Subscription card into view, as with no add-on to buy).
	const elsewhere = useHeldByAnotherAccount();
	const needsEdgeAddon = ! edge && features.length > 0 && ! elsewhere;
	const edgeAddon = useAddonFor( needsEdgeAddon ? FeatureKeys.EDGE : null );
	const domainQuery = useCurrentDomain( { enabled: connected } );
	const email = status.data?.account_email ?? '';
	const conflict = hasDomainConflict( { status: status.data } );
	const copy = isCopy( { status: status.data } );
	const copyConflict =
		copy && InstallationState.DOMAIN_CONFLICT === status.data?.state;

	const stepLabel = ( step ) => {
		if (
			email &&
			ActivationSteps.CONNECT === step.key &&
			StepStates.DONE === step.state
		) {
			return sprintf(
				/* translators: %s: the email of the connected Trafficmind account */
				__( 'Connected as %s' ),
				email
			);
		}
		if (
			needsEdgeAddon &&
			ActivationSteps.ACTIVATE === step.key &&
			StepStates.CURRENT === step.state
		) {
			// Both labels are translated unconditionally and only the result
			// is chosen, so the minifier cannot fold the two calls into one.
			const named = sprintf(
				/* translators: %s: add-on name, e.g. "Edge Protection". */
				__( 'Get %s' ),
				edgeAddon?.name ?? ''
			);
			const generic = __( 'Upgrade' );
			return edgeAddon ? named : generic;
		}
		const key = stepTextKey( step, progress.reconnect );
		if ( 'reconnect' === key && copyConflict ) {
			return STEP_TEXT[ step.key ].recovery;
		}
		return STEP_TEXT[ step.key ][
			conflict && 'reconnect' === key ? 'disconnect' : key
		];
	};

	const openStep = ( key ) => {
		if ( ActivationSteps.ACTIVATE === key ) {
			// Nothing to activate without `edge`: in both its forms ("Get <add-on>"
			// and the generic "Upgrade") the step is a paywall, and every paywall
			// leads to Plans, catalog or not.
			if ( needsEdgeAddon ) {
				window.location.assign(
					window.durabl?.adminUrls?.plans ??
						'admin.php?page=durabl-plans'
				);
				return;
			}
			// No add-on to buy: the Subscription card activates a plan or a key,
			// so bringing it into view is enough.
			onActivate();
			return;
		}
		if ( ActivationSteps.ROUTE === key ) {
			onFinishDomain();
			return;
		}
		if ( ActivationSteps.DOMAIN === key ) {
			linking.setDomain(
				domainQuery.connectedHost ||
					domainQuery.domain ||
					window.durabl?.siteHost ||
					''
			);
			setDialog( ActivationDialogs.DOMAIN );
			return;
		}
		if ( copyConflict ) {
			window.location.assign( connectionRecoveryUrl() );
			return;
		}
		( conflict ? onDisconnect : onConnect )();
	};

	return {
		...progress,
		steps: progress.steps.map( ( step ) => ( {
			...step,
			label: stepLabel( step ),
		} ) ),
		// Why the connection needs a reconnect, for the banner to say; null
		// while it does not. Before the status loads only the licence's
		// rejected-token flag can have said so.
		attention: copy
			? COPY_TEXT
			: reconnect
			? ATTENTION_TEXT[
					status.data?.state ?? InstallationState.RECONNECT_REQUIRED
			  ] ?? null
			: null,
		// The confirmation form a possible copy is led to; null otherwise.
		recoveryUrl: copy ? connectionRecoveryUrl() : null,
		isLoading,
		landingRef: landing.ref,
		dialog,
		linking,
		openStep,
		close,
	};
};
