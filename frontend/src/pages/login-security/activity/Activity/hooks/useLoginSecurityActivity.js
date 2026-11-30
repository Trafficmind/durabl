import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { isMultisite } from 'lib/networkScope';
import { loginLockoutReasonLabel } from 'lib/loginLockoutReasons';
import { Badge } from 'components/Badge';
import { IpCell } from '../../components/IpCell';
import { UserCell } from '../../components/UserCell';
import { ACTIVITY_TRACKS } from '../../columnTracks';
import { deviceLabel } from '../../deviceLabel';
import { useLoginAttemptsQuery } from '../../hooks/useActivityApi';
import styles from '../styles.module.css';

export const STATUS = {
	ALL: 'all',
	SUCCESS: 'success',
	FAILED: 'failed',
};

export const STATUS_TABS = [
	{ key: STATUS.ALL, label: __( 'All' ) },
	{ key: STATUS.SUCCESS, label: __( 'Successful' ) },
	{ key: STATUS.FAILED, label: __( 'Failed' ) },
];

const PAGE_SIZES = [ 20, 30, 50 ];

const PAGE_SIZE_OPTIONS = PAGE_SIZES.map( ( size ) => ( {
	value: size,
	label: sprintf(
		/* translators: %d: rows shown per table page */
		_n( '%d item', '%d items', size ),
		size
	),
} ) );

const EMPTY_LABELS = {
	[ STATUS.ALL ]: __( 'No sign-ins yet' ),
	[ STATUS.SUCCESS ]: __( 'No successful sign-ins yet' ),
	[ STATUS.FAILED ]: __( 'No failed sign-ins yet' ),
};

// A row's own status, as the badge shows it.
const BADGES = {
	[ STATUS.SUCCESS ]: {
		label: __( 'Successful' ),
		className: styles.badgeSuccess,
	},
	[ STATUS.FAILED ]: { label: __( 'Failed' ), className: styles.badgeFailed },
};

export const useLoginSecurityActivity = () => {
	const [ status, setStatusState ] = useState( STATUS.ALL );
	const [ pageSize, setPageSizeState ] = useState( PAGE_SIZES[ 0 ] );
	const [ page, setPage ] = useState( 0 );

	// Another status or page size is another set of pages: start from the first.
	const setStatus = ( next ) => {
		// `SegmentedTabs` reports a click on the active tab too; that is not a
		// new set of pages.
		if ( next === status ) {
			return;
		}
		setStatusState( next );
		setPage( 0 );
	};
	const setPageSize = ( next ) => {
		// `Select` reports a repeat pick too; that is not a new set of pages.
		if ( next === pageSize ) {
			return;
		}
		setPageSizeState( next );
		setPage( 0 );
	};

	const { data, isFetching, isError } = useLoginAttemptsQuery( {
		// No `status` is every attempt.
		status: STATUS.ALL === status ? undefined : status,
		page: page + 1,
		per_page: pageSize,
	} );

	const rows = data?.data ?? [];
	const totalItems = data?.total ?? 0;

	const totalPages = Math.max( 1, Math.ceil( totalItems / pageSize ) );
	const safePage = Math.min( page, totalPages - 1 );

	// The hourly purge can shrink the set under an open page, which then reads
	// as a false "No data". Clamp `page` down so the query key updates and
	// refetches the corrected page. Once clamped the condition is false, so this
	// cannot loop.
	// Only on an answer: a page that failed to load has no total, and reading
	// that as 0 would swap the error for page 1's cached rows.
	useEffect( () => {
		if ( data && page > totalPages - 1 ) {
			setPage( totalPages - 1 );
		}
	}, [ data, page, totalPages ] );
	const rangeStart = totalItems === 0 ? 0 : safePage * pageSize + 1;
	const rangeEnd = Math.min( safePage * pageSize + rows.length, totalItems );

	// The design's order (Pages Edits 5) on the Activity tab's shared grid.
	// A network adds Site, so the table has Logged-in users' column count and
	// takes its tracks one for one: Site and Date & time those of Logged in and
	// Last active, Status that of Log out.
	const onNetwork = isMultisite();
	const columns = [
		{
			key: 'user',
			header: __( 'User' ),
			track: ACTIVITY_TRACKS.user,
			// The account the typed name belongs to; a name no account has is
			// shown as typed, with no email.
			render: ( row ) => (
				<UserCell
					name={ row.user?.name || row.username || '—' }
					email={ row.user?.email }
				/>
			),
		},
		{
			key: 'role',
			header: __( 'Role' ),
			track: ACTIVITY_TRACKS.role,
			truncate: true,
			render: ( row ) => row.role || '—',
		},
		{
			key: 'ip',
			header: __( 'IP address' ),
			track: ACTIVITY_TRACKS.ip,
			render: ( row ) => <IpCell ip={ row.ip } country={ row.country } />,
		},
		{
			key: 'device',
			header: __( 'Device' ),
			track: ACTIVITY_TRACKS.device,
			truncate: true,
			render: ( row ) => deviceLabel( row.device ),
		},
		// One site has one address; the column only tells a network's blogs apart.
		...( onNetwork
			? [
					{
						key: 'site',
						header: __( 'Site' ),
						track: ACTIVITY_TRACKS.loggedIn,
						truncate: true,
						render: ( row ) => row.site || '—',
					},
			  ]
			: [] ),
		{
			key: 'date',
			header: __( 'Date & time' ),
			track: onNetwork
				? ACTIVITY_TRACKS.lastActive
				: ACTIVITY_TRACKS.time,
			// "Sep 29, 2026, 10:42", as the design prints it.
			render: ( row ) =>
				formatDateTimeStamp( row.created_at, { seconds: false } ),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			// On a single site, the end track plus the gap Logged-in users spends
			// between its two time columns, padded back so the badge starts where
			// Log out does.
			track: onNetwork
				? ACTIVITY_TRACKS.end
				: ACTIVITY_TRACKS.endAfterGap,
			className: onNetwork ? undefined : styles.endCell,
			render: ( row ) => {
				const badge = BADGES[ row.status ];
				if ( ! badge ) {
					return '—';
				}
				// The lockout this failure caused, when it recorded one.
				const reason = loginLockoutReasonLabel( row.reason );
				return (
					<>
						<Badge className={ badge.className }>
							{ badge.label }
						</Badge>
						{ reason && (
							<span className={ styles.reason }>{ reason }</span>
						) }
					</>
				);
			},
		},
	];

	return {
		status,
		setStatus,
		pageSize,
		setPageSize,
		pageSizeOptions: PAGE_SIZE_OPTIONS,
		rows,
		columns,
		emptyLabel: EMPTY_LABELS[ status ],
		// `isLoading` is always a subset of `isFetching` (isPending &&
		// isFetching), so this is just `isFetching` under DataTable's prop name.
		isLoading: isFetching,
		unavailable: isError,
		pagination: {
			rangeStart,
			rangeEnd,
			total: totalItems,
			canGoPrev: safePage > 0,
			canGoNext: safePage < totalPages - 1,
			onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
			onNext: () => setPage( ( p ) => Math.min( totalPages - 1, p + 1 ) ),
			// Past the smallest page only: below it there is nothing to page,
			// and keeping the footer for a larger choice would strand the
			// select out of reach once the set fits on one page.
			show: totalItems > PAGE_SIZES[ 0 ],
		},
	};
};
