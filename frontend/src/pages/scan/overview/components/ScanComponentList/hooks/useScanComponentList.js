import { useState, useEffect } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import {
	useScanInventory,
	useScanIssueMutations,
} from '../../../../hooks/useScanApi';
import {
	ISSUE_STATUS,
	ISSUE_TYPE,
	SEVERITY_ORDER,
} from '../../../../constants';
import { SCAN_AREA_META } from '../../../../scanAreas';
import { useInstallUpdates } from '../../../hooks/useInstallUpdates';
import { canSnooze } from '../../IgnoreButton/hooks/useIgnoreButton';
import {
	componentStatus,
	severityCounts,
	splitCves,
	statusOf,
} from './componentRowSummary';

// The footer's page size, as on the findings table ("10 items").
const DEFAULT_PER_PAGE = 10;

const UPDATE_TYPES = new Set( [
	ISSUE_TYPE.PLUGIN_UPDATE,
	ISSUE_TYPE.THEME_UPDATE,
] );

const severityIndex = ( issue ) => {
	const index = SEVERITY_ORDER.indexOf( issue.severity );
	return -1 === index ? SEVERITY_ORDER.length : index;
};

const bySeverity = ( issues ) =>
	[ ...issues ].sort( ( a, b ) => severityIndex( a ) - severityIndex( b ) );

const openDetails = ( url ) => window.open( url, '_blank', 'noopener' );

const MODIFIED_STATUSES = new Set( [ 'modified', 'modifiedMany' ] );

/**
 * The plugin or theme area of Scan Results (Figma 10951:93372, Pages Edits 4
 * p. 8): every installed component, read live. Collapsed, a row shows "Name
 * version", its findings' severity counts and "slug · status". Expanded, it
 * shows the CVEs of its known-vulnerabilities findings first, as cards with no
 * finding row of their own, then every other open finding the shown run filed
 * under it as a regular finding row with all its actions (Repair, Diff,
 * Delete, Snooze / Don't show again). The component's
 * update sits on its update finding's row — the install button beside it, the
 * update's details in its menu — and only there: with that finding hidden or
 * closed, the row offers no update (the area strip's button still does).
 * A component with findings offers, in its own actions menu, a "Don't show
 * again" that hides every one of them for good, background-monitoring ones
 * included, and a "Snooze" while every one of them can be snoozed (bound to a
 * file: it comes back when the file changes). The list is paged like the
 * findings table.
 *
 * @param {Object}  root0
 * @param {?Object} root0.currentRun The run the page shows.
 * @param {string}  root0.area       SCAN_AREA.PLUGINS or SCAN_AREA.THEMES.
 * @param {boolean} root0.scanActive
 */
export const useScanComponentList = ( { currentRun, area, scanActive } ) => {
	const runId = currentRun?.id ?? null;
	const meta = SCAN_AREA_META[ area ];
	const type = meta.component;
	// The run files findings under its components as it goes, so the open
	// list is re-read while it runs — by the area strip's observer of the same
	// key (`useScanAreas`), which this list is always mounted inside. A timer
	// here as well re-read the route twice per interval (TM-3376).
	const inventoryQuery = useScanInventory( { runId, poll: false } );
	const { ignoreManyMutation } = useScanIssueMutations();
	const { install, pendingKey } = useInstallUpdates();

	const [ expanded, setExpanded ] = useState( () => new Set() );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );

	useEffect( () => {
		setExpanded( new Set() );
		setPage( 1 );
	}, [ area, runId, perPage ] );

	// One mutation per click: its re-reads run once, whatever the number of
	// findings (TM-3376).
	const ignoreAll = ( ids ) => ignoreManyMutation.mutate( ids );
	const snoozeAll = ( ids ) =>
		ignoreManyMutation.mutate( {
			ids,
			status: ISSUE_STATUS.IGNORED_UNTIL,
		} );

	const items = inventoryQuery.data?.[ meta.inventory ] ?? [];
	const canUpdate = !! inventoryQuery.data?.can_update?.[ type ];
	const rows = items.map( ( item ) => {
		const issues = item.issues ?? [];
		const updateIssue =
			issues.find( ( issue ) => UPDATE_TYPES.has( issue.type ) ) ?? null;
		const key = item.file ?? item.slug;

		const installable = canUpdate && item.updatable !== false;
		const updateVersion = installable ? item.update_version : null;
		const detailsUrl = item.details_url ?? null;

		// Only findings open a row.
		const expandable = issues.length > 0;

		const status = statusOf( item, issues );
		const { cves, rest } = splitCves( issues );
		// A modified-file status names the file(s), so it stands alone.
		const slug = MODIFIED_STATUSES.has( status?.key )
			? null
			: item.slug ?? null;
		const issueIds = issues.map( ( issue ) => issue.id );

		return {
			key,
			// Collapsed-row summary (Pages Edits 4, p. 8): "Name version"
			// with the findings' counts beside it, "slug · status" below.
			title: item.version
				? sprintf(
						/* translators: 1: plugin or theme name, 2: its installed version */
						__( '%1$s %2$s' ),
						item.name,
						item.version
				  )
				: item.name,
			severityCounts: severityCounts( issues ),
			meta: [ slug, componentStatus( item, issues ) ]
				.filter( Boolean )
				.join( ' · ' ),
			installed: item.installed,
			updateVersion,
			updateLabel: sprintf(
				/* translators: %s: version the update installs */
				__( 'Update to %s' ),
				item.update_version ?? ''
			),
			// Expanded: the CVEs first, then every other finding as a row.
			cves,
			cveTitle: sprintf(
				/* translators: %d: number of CVEs affecting the installed version */
				_n(
					'CVE affecting this version (%d)',
					'CVEs affecting this version (%d)',
					cves.length
				),
				cves.length
			),
			issues: bySeverity( rest ),
			updateIssueId: updateIssue?.id ?? null,
			updateMenu:
				updateIssue && detailsUrl
					? [
							{
								key: 'details',
								label: __( 'View details' ),
								action: () => openDetails( detailsUrl ),
							},
					  ]
					: undefined,
			// Snooze first, as the design lists it; only while it can cover
			// every finding, so the row is not left half snoozed.
			groupMenu:
				issues.length > 0
					? [
							issues.every( canSnooze ) && {
								key: 'snooze',
								label: __( 'Snooze' ),
								action: () => snoozeAll( issueIds ),
							},
							{
								key: 'ignore',
								label: __( "Don't show again" ),
								action: () => ignoreAll( issueIds ),
							},
					  ].filter( Boolean )
					: undefined,
			issueIds,
			expandable,
			// Until the effect below forgets it, a row that lost its last
			// finding is still in the opened set: it must not draw an empty
			// panel meanwhile.
			expanded: expandable && expanded.has( key ),
			updating: pendingKey === `${ type }:${ key }`,
		};
	} );

	// A row that lost its last finding is closed for good: a finding filed
	// under it later (the next scan chunk) must not reopen it by itself.
	const closedKeys = rows
		.filter( ( row ) => ! row.expandable && expanded.has( row.key ) )
		.map( ( row ) => row.key )
		.join( '\n' );
	useEffect( () => {
		if ( ! closedKeys ) {
			return;
		}
		setExpanded( ( current ) => {
			const next = new Set( current );
			closedKeys.split( '\n' ).forEach( ( key ) => next.delete( key ) );
			return next;
		} );
	}, [ closedKeys ] );

	const toggle = ( key ) =>
		setExpanded( ( current ) => {
			const next = new Set( current );
			if ( next.has( key ) ) {
				next.delete( key );
			} else {
				next.add( key );
			}
			return next;
		} );

	const total = rows.length;
	// A page emptied by a "Don't show again" falls back to the last one left.
	const lastPage = Math.max( 1, Math.ceil( total / perPage ) );
	const currentPage = Math.min( page, lastPage );
	// Kept, not only drawn: a later re-read that grows the list again must not
	// move the reader back to the page that had emptied.
	useEffect( () => {
		if ( page > lastPage ) {
			setPage( lastPage );
		}
	}, [ page, lastPage ] );
	const start = ( currentPage - 1 ) * perPage;
	const columnLabels = {
		plugin: __( 'Plugin' ),
		theme: __( 'Theme' ),
	};

	return {
		loading: inventoryQuery.isLoading,
		unavailable: inventoryQuery.isError,
		rows: rows.slice( start, start + perPage ),
		// As on the findings table: no footer while one page of the smallest
		// size holds every row.
		pagination:
			total > DEFAULT_PER_PAGE
				? {
						rangeStart: start + 1,
						rangeEnd: Math.min( start + perPage, total ),
						total,
						canGoPrev: currentPage > 1,
						canGoNext: currentPage < lastPage,
						onPrev: () => setPage( currentPage - 1 ),
						onNext: () => setPage( currentPage + 1 ),
						perPage,
						onPerPageChange: setPerPage,
				  }
				: null,
		columnLabel: columnLabels[ type ],
		// An install during a scan replaces files the run is hashing.
		updateDisabled: pendingKey !== null || scanActive,
		updateHint: scanActive
			? __( 'Available when the scan finishes' )
			: null,
		toggle,
		handleUpdate: ( key ) => install( type, [ key ], key ),
		handleIgnoreAll: ignoreAll,
	};
};
