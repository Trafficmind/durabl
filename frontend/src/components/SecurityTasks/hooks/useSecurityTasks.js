import {
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { menuPageUrl } from 'lib/adminMenu';
import { errorMessage } from 'lib/apiError';
import { useToast } from 'components/Toast';
import {
	TASK_CHANGED,
	useDismissSecurityTaskMutation,
	useSecurityTasksQuery,
} from 'hooks/useSecurityTasksApi';
import {
	Badges,
	ChevronTypes,
	DismissWarnings,
	TaskStates,
	chevronOf,
	dismissWarning,
	heldByScan,
	securityTasks,
} from '../securityTasksModel';
import { dismissCopy, fixLabel, taskTitle } from '../taskCopy';

// The fewest rows listed before "View all", and a row's height: `.list` is sized from both.
const TASKS_SHOWN = 9;
const ROW_HEIGHT = 41;

/** Where the block is shown: the Dashboard (10406:63257) or the scanner (10406:63259 + 10406:63296). */
export const SecurityTasksVariants = {
	DASHBOARD: 'dashboard',
	SCANNER: 'scanner',
};

// The rows on show: the Dashboard lists at most `TASKS_SHOWN`, its "View all"
// leading to the scanner; the scanner fits as many as its card holds.
const rowsShown = ( rows, { scanner, fit } ) =>
	rows.slice( 0, scanner ? fit : TASKS_SHOWN );

/**
 * The Security Tasks block: every task as one row — open findings first, then
 * the settings still to do and what has not been checked, then what is done —
 * the progress and the three tiles (Figma 10406:63257 on the Dashboard,
 * 10406:63259 + 10406:63296 on the scanner).
 *
 * Each open row leads to its fix (`chevronOf()`): its title, a click on the row
 * and "View details" in its menu. A dialog's success re-reads the block, so the
 * next finding follows.
 *
 * An open finding task the server marks dismissible also offers Dismiss
 * ("Ignored" in the row menu), which ignores its findings and hides the task
 * until a new one is found. It
 * asks for confirmation first, and the request carries the run and the count
 * the confirmation was shown for, so a task that changed meanwhile is refused.
 * While a scan runs, a finding task's dialog and Dismiss are held: its title is
 * disabled and described by the scan note, its menu leaves both out.
 *
 * On the scanner the list shows as many rows as fit the card (at least
 * `TASKS_SHOWN`), its "View all" bringing the scan results into view; the
 * Dashboard shows at most `TASKS_SHOWN`, its "View all" leading to the scanner
 * page.
 *
 * @param {Object}    props
 * @param {string}    [props.variant]           one of `SecurityTasksVariants`
 * @param {boolean}   [props.scanActive]        a scan is running on this page
 * @param {?Function} [props.onOpenScanResults] brings the scan results into view
 * @param {Object}    [props.actionDialogs]     dialog component by `action.type`
 */
export const useSecurityTasks = ( {
	variant = SecurityTasksVariants.DASHBOARD,
	scanActive = false,
	onOpenScanResults = null,
	actionDialogs = {},
} = {} ) => {
	const query = useSecurityTasksQuery();
	const toast = useToast();
	const scanNoteId = `tm-security-tasks-scan-${ useId() }`;
	const fixNoteId = `tm-security-tasks-fix-${ useId() }`;
	const [ list, listRef ] = useState( null );
	const [ fit, setFit ] = useState( TASKS_SHOWN );
	useEffect( () => {
		if ( ! list || 'undefined' === typeof ResizeObserver ) {
			return undefined;
		}
		const observer = new ResizeObserver( () =>
			setFit(
				Math.max(
					TASKS_SHOWN,
					// + 1: the last row draws no rule under it.
					Math.floor( ( list.clientHeight + 1 ) / ROW_HEIGHT )
				)
			)
		);
		observer.observe( list );
		return () => observer.disconnect();
	}, [ list ] );
	const [ active, setActive ] = useState( null );
	const block = securityTasks( query.data );

	// A finished scan changes most tasks at once, so the block re-reads then.
	const wasActive = useRef( scanActive );
	const { refetch } = query;
	useEffect( () => {
		if ( wasActive.current && ! scanActive ) {
			refetch();
		}
		wasActive.current = scanActive;
	}, [ scanActive, refetch ] );

	// Read once: the admin menu does not change while the page is open.
	const pageUrl = useMemo( () => {
		const cache = new Map();
		return ( slug, args ) => {
			const key = `${ slug }?${ new URLSearchParams( args ) }`;
			if ( ! cache.has( key ) ) {
				cache.set( key, menuPageUrl( document, slug, args ) );
			}
			return cache.get( key );
		};
	}, [] );

	const scanning = scanActive || true === block?.scanActive;

	// A row's chevron as the row renders it: a link, or a button opening its target.
	const chevronTarget = ( task ) => {
		const target = chevronOf( task, {
			actionDialogs,
			canOpenResults: Boolean( onOpenScanResults ),
			pageUrl,
			scanning,
		} );
		if ( ! target ) {
			return null;
		}
		const label = fixLabel( task, ChevronTypes.DIALOG === target.type );
		if ( target.disabled ) {
			return { label, disabled: true };
		}
		if ( ChevronTypes.DIALOG === target.type ) {
			return {
				label,
				onClick: () =>
					setActive( { type: task.action.type, issue: target.item } ),
			};
		}
		if ( ChevronTypes.RESULTS === target.type ) {
			return { label, onClick: onOpenScanResults };
		}
		return { label, href: target.href };
	};

	const scanner = SecurityTasksVariants.SCANNER === variant;
	const allRows = ( block?.rows ?? [] ).map( ( task ) => {
		const title = taskTitle( task );
		const chevron = chevronTarget( task );
		const dismissible =
			TaskStates.OPEN === task.state && true === task.dismissible;
		const dismissHeld = heldByScan( task, scanning );
		// The row menu: "View details" opens the row's fix, "Ignored" dismisses
		// it. An action a running scan holds is left out of the menu.
		let viewDetails = null;
		if ( chevron && ! chevron.disabled ) {
			viewDetails =
				chevron.onClick ??
				( () => window.location.assign( chevron.href ) );
		}
		// An open task's title names its fix: in its hover card, and as its
		// description to assistive technology.
		const fix =
			TaskStates.OPEN === task.state && viewDetails
				? chevron.label
				: null;
		return {
			key: task.key,
			group: task.group,
			badge: task.badge,
			title,
			muted: Badges.DONE === task.badge,
			chevron,
			fix,
			fixId: fix ? `${ fixNoteId }-${ task.key }` : null,
			viewDetails,
			ignore:
				dismissible && ! dismissHeld
					? () => requestDismiss( task.key )
					: null,
			menuLabel: sprintf(
				/* translators: %s: the security task's line */
				__( 'Actions: %s' ),
				title
			),
		};
	} );

	// A header tile filters the list to its group; the same click again clears it.
	const [ group, setGroup ] = useState( null );
	const rows = group
		? allRows.filter( ( row ) => row.group === group )
		: allRows;
	const toggleGroup = ( value ) => {
		setGroup( ( current ) => ( current === value ? null : value ) );
	};

	const dismissMutation = useDismissSecurityTaskMutation();

	// The task a Dismiss waits to be confirmed for, as it was shown when clicked.
	const [ confirming, setConfirming ] = useState( null );
	const requestDismiss = ( key ) => {
		const task = ( block?.rows ?? [] ).find( ( item ) => item.key === key );
		if ( ! task ) {
			return;
		}
		setConfirming( {
			key,
			expect: {
				run_id: query.data?.scan_run_id ?? null,
				count: task.count ?? null,
			},
			copy: dismissCopy( task, taskTitle( task ) ),
		} );
	};

	// Findings left after the request's round limit, or whose files could not be
	// fingerprinted, keep the task open. Both sentences are built before one is picked.
	// A task that changed since it was shown, or during the dismissal, is refused and re-read.
	const changedWarning = __(
		'This task changed since it was shown. Review it and dismiss it again.'
	);
	const dismiss = ( { key, expect } ) =>
		dismissMutation.mutate(
			{ key, expect },
			{
				onError: ( error ) => {
					if ( TASK_CHANGED === error?.code ) {
						toast.warning( errorMessage( error, changedWarning ) );
					}
				},
				onSuccess: ( data ) => {
					const skipped = data?.dismiss?.skipped ?? 0;
					const warnings = {
						[ DismissWarnings.PARTIAL ]: __(
							'Some findings of this task are not dismissed yet. Dismiss it again to continue.'
						),
						[ DismissWarnings.SKIPPED ]: sprintf(
							/* translators: %d: number of findings that could not be dismissed */
							_n(
								'%d finding stays listed until a new scan reads its file again',
								'%d findings stay listed until a new scan reads their files again',
								skipped
							),
							skipped
						),
					};
					const warning = dismissWarning( data );
					if ( warning ) {
						toast.warning( warnings[ warning ] );
					}
				},
			}
		);

	return {
		loading: query.isLoading,
		// A failed re-read keeps the list it already has.
		unavailable: query.isError && ! query.data,
		ready: null !== block,
		percent: block?.percent ?? null,
		openCount: block?.openCount,
		figures: block?.figures ?? {},
		scanner,
		done: block?.done ?? 0,
		counted: block?.counted ?? 0,
		// The Dashboard's "View all": the scanner page, where every task is listed.
		scanPageUrl: pageUrl( 'durabl-scan' ),
		confirmDismiss: confirming
			? {
					...confirming.copy,
					onConfirm: () => {
						setConfirming( null );
						dismiss( confirming );
					},
					onCancel: () => setConfirming( null ),
			  }
			: null,
		group,
		toggleGroup,
		scanning,
		scanNote: __( 'Available when the scan finishes' ),
		scanNoteId,
		// The Dashboard lists at most nine, its "View all" leading to the scanner;
		// the scanner fits as many as its card holds, its "View all" the results.
		rows: rowsShown( rows, { scanner, fit } ),
		openScanResults: scanner ? onOpenScanResults : null,
		listRef,
		dialog: active
			? {
					Component: actionDialogs[ active.type ],
					issue: active.issue,
					onClose: () => setActive( null ),
			  }
			: null,
	};
};
