import { useState } from '@wordpress/element';
import {
	ALL_CATEGORIES,
	DEFAULT_RANGE,
	historyRanges,
	rangeWindow,
	recordKey,
} from 'lib/auditLog';
import { getPeriodOptions } from 'constants/periods';
import { downloadTextFile } from 'lib/downloadFile';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import {
	useAuditEventsQuery,
	useAuditSettingsQuery,
	useExportAuditLogMutation,
} from '../../../hooks/useAuditLogApi';
import { HISTORY_RANGE_LABEL } from '../../../display';

// The smallest page the picker offers, and the one the table opens with.
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

/**
 * Business hook for the Recent events table: the search, time range and
 * category the list is cut by, the page and its size, the one record that is
 * open, and the export of everything the filters match.
 *
 * A preset range is measured from the moment it was chosen, not from every
 * render — a window that moved each render would be a new query each time.
 * The ranges past 30 days are offered only as far back as the settings
 * route's `history_days` reaches, and a chosen one the history no longer
 * reaches (the subscription ended) falls back to the default.
 */
export const useRecentEvents = () => {
	const [ search, setSearch ] = useState( '' );
	const [ chosenRange, setRange ] = useState( DEFAULT_RANGE );
	const [ rangeFrom, setRangeFrom ] = useState( () => Date.now() );
	const [ category, setCategory ] = useState( ALL_CATEGORIES );
	// The cursors of the pages read so far: the last one is the page shown, the
	// first (`null`) the newest page. The platform counts no total, so Previous
	// goes back along this list rather than by number.
	const [ cursors, setCursors ] = useState( [ null ] );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ openId, setOpenId ] = useState( null );

	const longer = historyRanges( useAuditSettingsQuery().data?.history_days );
	const rangeOptions = [
		...getPeriodOptions(),
		...longer.map( ( value ) => ( {
			value,
			label: HISTORY_RANGE_LABEL[ value ],
		} ) ),
	];
	const range = rangeOptions.some(
		( option ) => option.value === chosenRange
	)
		? chosenRange
		: DEFAULT_RANGE;

	// A range the history no longer reaches falls back for good, measured from
	// now like a chosen one, and its pages go with it: their cursors were read
	// for the other window.
	if ( range !== chosenRange ) {
		setRange( range );
		setRangeFrom( Date.now() );
		setCursors( [ null ] );
		setOpenId( null );
	}

	const filters = {
		search,
		category,
		...rangeWindow( range, rangeFrom ),
	};
	const pageIndex = cursors.length - 1;
	const query = useAuditEventsQuery( {
		...filters,
		cursor: cursors[ pageIndex ] ?? '',
		per_page: perPage,
	} );
	const exporter = useExportAuditLogMutation();
	const toast = useToast();

	const rows = query.data?.items ?? [];
	const nextCursor = query.data?.next_cursor ?? null;
	// While another page loads, `keepPreviousData` still exposes the page
	// before's cursor: following it would skip a page or repeat one.
	const canGoNext = nextCursor !== null && ! query.isPlaceholderData;
	const rangeStart = rows.length ? pageIndex * perPage + 1 : 0;

	// Another page shows other records, so none of them is open.
	const turnPage = ( apply ) => {
		apply();
		setOpenId( null );
	};

	// Any change to the filters starts again on the first page.
	const refilter = ( apply ) => ( value ) =>
		turnPage( () => {
			apply( value );
			setCursors( [ null ] );
		} );

	const toggleRecord = ( key ) =>
		setOpenId( ( current ) => ( current === key ? null : key ) );

	const isRowOpen = ( record ) => recordKey( record ) === openId;

	return {
		search,
		setSearch: refilter( setSearch ),
		range,
		rangeOptions,
		setRange: refilter( ( value ) => {
			setRange( value );
			setRangeFrom( Date.now() );
		} ),
		category,
		setCategory: refilter( setCategory ),

		rows,
		isLoading: query.isLoading,
		unavailable: query.isError,
		openId,
		toggleRecord,
		// The open row: DataTable renders its record under it and tints it.
		isRowOpen,

		pagination: {
			// Shown once there is more than one smallest page, so the picker
			// stays reachable after a larger size swallowed every row.
			show:
				pageIndex > 0 ||
				nextCursor !== null ||
				rows.length > DEFAULT_PER_PAGE,
			rangeStart,
			rangeEnd: rangeStart ? rangeStart + rows.length - 1 : 0,
			canGoPrev: pageIndex > 0,
			canGoNext,
			onPrev: () =>
				turnPage( () =>
					setCursors( ( current ) =>
						current.length > 1 ? current.slice( 0, -1 ) : current
					)
				),
			onNext: () =>
				turnPage( () =>
					setCursors( ( current ) =>
						// While the next page loads, `keepPreviousData` still
						// exposes the stale page's cursor, so a second click
						// would append it twice and shift every range label.
						canGoNext &&
						current[ current.length - 1 ] !== nextCursor
							? [ ...current, nextCursor ]
							: current
					)
				),
			perPageOptions: PER_PAGE_OPTIONS,
			perPage,
			onPerPageChange: refilter( ( value ) =>
				setPerPage( Number( value ) || DEFAULT_PER_PAGE )
			),
		},

		canExport: ( rows.length > 0 || pageIndex > 0 ) && ! exporter.isPending,
		exporting: exporter.isPending,
		handleExport: () =>
			exporter.mutate( filters, {
				onSuccess: ( { csv, truncated } ) => {
					downloadTextFile(
						`audit-log-${ new Date()
							.toISOString()
							.slice( 0, 10 ) }.csv`,
						csv,
						'text/csv'
					);
					if ( truncated ) {
						toast.warning(
							__(
								'Only the newest 10,000 records were exported. Narrow the time range or the category to export the rest.'
							)
						);
					}
				},
			} ),
	};
};
