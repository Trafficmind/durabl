import { useEffect, useRef, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { isPendingEdge, pendingEdgeNote } from 'lib/pendingEdge';
import { useToast } from 'components/Toast';
import { useWafEnforcementQuery } from 'hooks/useWafEnforcement';
import {
	useScanStatusQuery,
	useStartScanMutation,
} from 'hooks/useScanStatusApi';
import { useApplySetupStepMutation } from '../../../pages/settings/general/hooks/useSetupApi';
import { useUpdateUploadValidationMutation } from '../../../pages/scan/settings/hooks/useScanSettingsApi';
import {
	FirewallOutcomes,
	firewallOutcome,
	scanRunning,
} from '../../../pages/settings/general/setupChecklist';
import {
	applicableSteps,
	followsInPlace,
	hashOnThisPage,
	groupSteps,
	SetupDrawerSteps,
	StepActions,
} from '../onboardingSteps';
import {
	ADDITIONAL_COPY,
	APPLIED,
	BUTTON_LABEL,
	GROUP_TITLES,
	STEP_COPY,
	countedLine,
} from '../drawerCopy';
import { useSetupSources } from './useSetupSources';

// The `POST /settings/setup/{step}` action behind a step.
const SETUP_ACTION = {
	[ SetupDrawerSteps.FIREWALL ]: 'firewall',
	[ SetupDrawerSteps.ADMIN_TWO_FACTOR ]: 'admin_two_factor',
	[ SetupDrawerSteps.BRUTE_FORCE ]: 'brute_force',
	[ SetupDrawerSteps.HARDENING ]: 'site_hardening',
	[ SetupDrawerSteps.SECURITY_HEADERS ]: 'security_headers',
};

// Where the Block mode runs decides how the firewall's Apply reports, as on
// Getting started (`firewallOutcome()`).
const FIREWALL_TOAST = {
	[ FirewallOutcomes.APPLIED ]: 'success',
	[ FirewallOutcomes.PENDING_EDGE ]: 'info',
	[ FirewallOutcomes.SAVED ]: 'info',
};
const FIREWALL_SAVED = __( 'Firewall mode saved' );

const ALL_APPLIED = __( 'Recommended settings applied' );
const SCAN_STARTED = __( 'Scan started' );
const RUN_ALL = 'all';

/**
 * The setup drawer (design "Set up Durabl"): the nine steps in their groups,
 * each a link to where it is done with, while pending, the one-click write the
 * design gives it (Apply, Scan now), "Apply all" over every pending Apply, and
 * the additional protection — connecting the account, then the plans the
 * licence does not grant, each landing on its card on the Plans page.
 *
 * A link to a section of the page already open lands there too: the drawer
 * closes, then sets the hash (or, when it is already set, says it changed).
 *
 * Writes run one at a time, every button inert meanwhile. A write's failure is
 * the shared error toast's; a confirmed one says what changed (Apply all once,
 * for all of them). The scan step is left out of Apply all: a scan runs for
 * minutes and has its own button. A scan settling re-reads the onboarding
 * status, since nothing else says the first scan finished.
 *
 * @param {Object}   [props]
 * @param {Function} [props.onClose] Closes the drawer once a link is followed
 *                                   in this tab.
 */
export const useOnboardingDrawer = ( { onClose } = {} ) => {
	const queryClient = useQueryClient();
	const toast = useToast();
	const startScan = useStartScanMutation();
	const { data: scanStatus } = useScanStatusQuery( {
		scanActive: startScan.isPending,
	} );
	const scanning = startScan.isPending || scanRunning( scanStatus );
	const { onboarding, steps, progress, additional } = useSetupSources( {
		scanRunning: scanning,
	} );
	const { data: enforcement } = useWafEnforcementQuery();

	const setupStep = useApplySetupStepMutation();
	const saveUploadCheck = useUpdateUploadValidationMutation();
	const [ running, setRunning ] = useState( null );

	const lastScanState = useRef( scanStatus?.status );
	useEffect( () => {
		const next = scanStatus?.status;
		if ( lastScanState.current && next !== lastScanState.current ) {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.onboarding(),
			} );
		}
		lastScanState.current = next;
	}, [ scanStatus?.status, queryClient ] );

	// One step's write; rejects when it failed.
	const write = async ( key ) => {
		if ( SETUP_ACTION[ key ] ) {
			await setupStep.mutateAsync( SETUP_ACTION[ key ] );
			return;
		}
		if ( SetupDrawerSteps.UPLOAD_CHECK === key ) {
			await saveUploadCheck.mutateAsync( true );
		}
	};

	const reportApplied = ( key ) => {
		if ( SetupDrawerSteps.FIREWALL !== key ) {
			toast.success( APPLIED[ key ] );
			return;
		}
		const outcome = firewallOutcome(
			enforcement,
			isPendingEdge( enforcement )
		);
		const description = pendingEdgeNote( enforcement );
		toast[ FIREWALL_TOAST[ outcome ] ](
			FirewallOutcomes.SAVED === outcome
				? FIREWALL_SAVED
				: APPLIED[ key ],
			description ? { description } : undefined
		);
	};

	const apply = async ( key ) => {
		if ( running ) {
			return;
		}
		setRunning( key );
		try {
			await write( key );
			reportApplied( key );
		} catch {
			// The shared error toast has said why.
		} finally {
			setRunning( null );
		}
	};

	const pending = applicableSteps( steps );
	const applyAll = async () => {
		if ( running || ! pending.length ) {
			return;
		}
		setRunning( RUN_ALL );
		let failed = false;
		for ( const step of pending ) {
			try {
				await write( step.key );
			} catch {
				failed = true;
			}
		}
		if ( ! failed ) {
			toast.success( ALL_APPLIED );
		}
		setRunning( null );
	};

	const runScan = () => {
		if ( running || scanning ) {
			return;
		}
		startScan.mutate( undefined, {
			onSuccess: () => toast.success( SCAN_STARTED ),
		} );
	};

	const rowOf = ( step ) => {
		const copy = STEP_COPY[ step.key ];
		const busy =
			StepActions.SCAN === step.action
				? scanning
				: running === step.key ||
				  ( RUN_ALL === running &&
						pending.some( ( item ) => item.key === step.key ) );
		const isScan = StepActions.SCAN === step.action;
		const labelKey = `${ isScan ? 'scan' : 'apply' }${
			busy ? 'Busy' : ''
		}`;
		return {
			key: step.key,
			title: copy.title,
			description: step.done
				? copy.done
				: countedLine( step ) ?? copy.pending,
			done: step.done,
			href: step.href,
			action: step.action,
			busy,
			disabled: Boolean( running ) || ( isScan && scanning ),
			buttonLabel: {
				apply: BUTTON_LABEL.apply,
				applyBusy: BUTTON_LABEL.applying,
				scan: BUTTON_LABEL.scan,
				scanBusy: BUTTON_LABEL.scanning,
			}[ labelKey ],
			onAction: isScan ? runScan : () => apply( step.key ),
		};
	};

	return {
		isLoading: onboarding.isLoading,
		isError: onboarding.isError,
		progress,
		groups: groupSteps( steps ).map( ( group ) => ( {
			key: group.key,
			title: GROUP_TITLES[ group.key ],
			rows: group.steps.map( rowOf ),
		} ) ),
		canApplyAll: pending.length > 0,
		applyingAll: RUN_ALL === running,
		applyAllDisabled: Boolean( running ),
		handleApplyAll: applyAll,
		additional: additional.map( ( row ) => ( {
			...row,
			...ADDITIONAL_COPY[ row.key ],
		} ) ),
		closeOnFollow: ( event ) => {
			if ( ! followsInPlace( event ) ) {
				return;
			}
			onClose?.();
			// A section of the page already open: the browser would only move
			// the hash, and not even that when it is already there, so nothing
			// would land. The drawer sets it once it is closed and says it
			// changed, which the section's `useScrollToHash` hears.
			const hash = hashOnThisPage(
				event.currentTarget.href,
				window.location.href
			);
			if ( ! hash ) {
				return;
			}
			event.preventDefault();
			window.setTimeout( () => {
				if ( window.location.hash === hash ) {
					window.dispatchEvent(
						new window.HashChangeEvent( 'hashchange' )
					);
					return;
				}
				window.location.hash = hash;
			} );
		},
	};
};
