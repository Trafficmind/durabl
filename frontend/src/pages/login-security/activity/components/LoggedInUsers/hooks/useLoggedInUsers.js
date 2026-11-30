import { useCallback, useEffect, useState } from '@wordpress/element';
import {
	__,
	_n,
	sprintf,
	formatRelativeTime,
	getLocale,
	toUtcDate,
} from 'lib/i18n';
import { EM_DASH, formatRecentDayTime } from 'lib/dates';
import { isMultisite } from 'lib/networkScope';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { useToast } from 'components/Toast';
import { LogOutIcon } from 'assets/icons';
import { IpCell } from '../../IpCell';
import { UserCell } from '../../UserCell';
import { ACTIVITY_TRACKS } from '../../../columnTracks';
import { deviceLabel } from '../../../deviceLabel';
import {
	useEndLoginSessionMutation,
	useLoginSessionsQuery,
	useLogOutAllUsersMutation,
} from '../../../hooks/useActivityApi';
import styles from '../styles.module.css';

// Login activity's smallest page: the card shows no pager below it.
export const PAGE_SIZE = 20;

const CONFIRM = { ONE: 'one', ALL: 'all' };

// Each string translated on its own and the value picked after, so the
// minifier cannot fold two `__()` calls into one the extractor cannot read.
const SUBTITLES = {
	site: __( 'Users who are currently logged in to this site' ),
	network: __( 'Users who are currently logged in to this network' ),
};

const EMPTY_LABELS = {
	supported: __( 'Nobody is logged in' ),
	unsupported: __(
		'Sessions on this site are managed by another plugin, so they cannot be listed here'
	),
};

const CONFIRM_TEXT = {
	[ CONFIRM.ONE ]: {
		title: __( 'Log out this session?' ),
		confirmLabel: __( 'Log out' ),
	},
	[ CONFIRM.ALL ]: {
		title: __( 'Log out all users?' ),
		confirmLabel: __( 'Log out all users' ),
		message: __(
			'Every signed-in user will be signed out on every device and has to sign in again, except users you may not manage. The session you are using now stays open.'
		),
	},
};

const JUST_NOW = __( 'Just now' );

const TRUNCATED_NOTICE = __(
	'This list stopped before reading every session, so some signed-in users may be missing.'
);

/**
 * A row's Last active: "Just now" within the minute, then "12 minutes ago",
 * "2 hours ago", "Yesterday" — the words of `Intl.RelativeTimeFormat`, the first
 * letter raised to start the cell — and the dash without a time. The server
 * records activity at most every five minutes, so a session in use reads a few
 * minutes old; the viewer's own is reported as active now.
 *
 * @param {?string} at  ISO time of the session's last activity
 * @param {Date}    now the reader's now (a test's fixed one)
 * @return {string} the cell text
 */
export const lastActiveText = ( at, now = new Date() ) => {
	const date = at ? toUtcDate( at ) : null;
	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return EM_DASH;
	}
	if ( now.getTime() - date.getTime() < 60000 ) {
		return JUST_NOW;
	}

	const text = formatRelativeTime( at, now );

	return text
		? text.charAt( 0 ).toLocaleUpperCase( getLocale() ) + text.slice( 1 )
		: EM_DASH;
};

/**
 * The name a row's account is shown by.
 *
 * @param {Object} row a session as the backend lists it
 * @return {string} the display name, or the dash for an account that is gone
 */
export const accountName = ( row ) => row.user?.name || EM_DASH;

/**
 * Login Security → Activity → Logged-in users: every open session of the
 * current network's accounts (every account of an installation with one
 * network), one row per session, with a Log out per row and "Log out all
 * users" in the header — each behind a confirmation.
 *
 * Log out all users ends every session but the one in use, batch after batch
 * until the server has reached every account, except the sessions of accounts
 * the administrator may not manage, which the server counts and the toast
 * reports; a run that fails part-way says how many sessions it ended. A row's Log out is offered only where its
 * `can_manage` is true; the session in use never is. The dialog cannot be dismissed while its request is in flight and closes
 * either way once it settles — a failure is reported by the shared mutation
 * toast, and the list is read again in both cases.
 */
export const useLoggedInUsers = () => {
	const [ page, setPage ] = useState( 0 );
	const [ pending, setPending ] = useState( null );
	const toast = useToast();

	const { data, isFetching, isError } = useLoginSessionsQuery( {
		page: page + 1,
		per_page: PAGE_SIZE,
	} );
	const endSession = useEndLoginSessionMutation();
	const logOutAll = useLogOutAllUsersMutation();
	const busy = endSession.isPending || logOutAll.isPending;

	const rows = data?.data ?? [];
	const totalItems = data?.total ?? 0;
	const totalPages = Math.max( 1, Math.ceil( totalItems / PAGE_SIZE ) );
	const safePage = Math.min( page, totalPages - 1 );
	// Log out all users is held back only where an answer shows nothing to end:
	// another plugin manages sessions, or the whole list holds no session but
	// the viewer's own current one, which always stays. The run does not read
	// the list, so it stays offered while the list is loading or failed.
	const nothingToEnd =
		false === data?.supported ||
		( !! data &&
			true !== data.truncated &&
			( 0 === totalItems ||
				( 1 === totalItems && rows.some( ( row ) => row.current ) ) ) );

	// Sessions end on their own, so the set can shrink under an open page.
	// Only on an answer: a page that failed to load has no total.
	useEffect( () => {
		if ( data && page > totalPages - 1 ) {
			setPage( totalPages - 1 );
		}
	}, [ data, page, totalPages ] );

	const handleConfirm = useCallback( async () => {
		if ( ! pending || busy ) {
			return;
		}

		try {
			if ( CONFIRM.ALL === pending.kind ) {
				const result = await logOutAll.mutateAsync();
				const ended = result?.ended_sessions ?? 0;
				const skipped = result?.skipped ?? 0;
				toast.success(
					sprintf(
						/* translators: %d: number of sessions. */
						_n( '%d session ended', '%d sessions ended', ended ),
						ended
					)
				);
				if ( skipped > 0 ) {
					toast.warning(
						sprintf(
							/* translators: %d: number of users. */
							_n(
								'%d user you may not manage stays signed in',
								'%d users you may not manage stay signed in',
								skipped
							),
							skipped
						)
					);
				}
			} else {
				await endSession.mutateAsync( {
					userId: pending.row.user_id,
					verifier: pending.row.verifier,
				} );
			}
		} catch ( error ) {
			// The failure itself is reported by the shared mutation toast. A run
			// of Log out all users that stopped part-way has ended sessions
			// already, which that toast does not say.
			const ended = error?.partial?.ended_sessions ?? 0;
			if ( ended > 0 ) {
				toast.warning(
					sprintf(
						/* translators: %d: number of sessions. */
						_n(
							'Log out all users stopped after %d session ended. Some users are still signed in; run it again to sign them out.',
							'Log out all users stopped after %d sessions ended. Some users are still signed in; run it again to sign them out.',
							ended
						),
						ended
					)
				);
			}
		} finally {
			setPending( null );
		}
	}, [ pending, busy, logOutAll, endSession, toast ] );

	const handleCancel = useCallback( () => {
		if ( ! busy ) {
			setPending( null );
		}
	}, [ busy ] );

	// The design's order (Pages Edits 5) on the Activity tab's shared grid: the
	// two time columns together span Login activity's Date & time.
	const columns = [
		{
			key: 'user',
			header: __( 'User' ),
			track: ACTIVITY_TRACKS.user,
			render: ( row ) => (
				<UserCell
					name={ accountName( row ) }
					email={ row.user?.email }
					badge={
						row.current ? (
							<Badge
								tone={ BadgeTones.SILVER }
								size="sm"
								className={ styles.currentBadge }
							>
								{ __( 'Current session' ) }
							</Badge>
						) : null
					}
				/>
			),
		},
		{
			key: 'role',
			header: __( 'Role' ),
			track: ACTIVITY_TRACKS.role,
			truncate: true,
			render: ( row ) => row.role || EM_DASH,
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
		{
			key: 'loggedIn',
			header: __( 'Logged in' ),
			track: ACTIVITY_TRACKS.loggedIn,
			truncate: true,
			// "Today, 09:42", "Yesterday, 17:03", "Nov 19, 11:20".
			render: ( row ) => formatRecentDayTime( row.logged_in_at ),
		},
		{
			key: 'lastActive',
			header: __( 'Last active' ),
			track: ACTIVITY_TRACKS.lastActive,
			truncate: true,
			render: ( row ) => lastActiveText( row.last_active_at ),
		},
		{
			key: 'actions',
			header: '',
			track: ACTIVITY_TRACKS.end,
			render: ( row ) => (
				<Button
					tone="neutral"
					look="outline"
					size="sm"
					icon={ <LogOutIcon size={ 16 } /> }
					disabled={ ! row.can_manage || busy }
					ariaLabel={ sprintf(
						/* translators: %s: the name of the account the session belongs to. */
						__( 'Log out the session of %s' ),
						accountName( row )
					) }
					onClick={ () => setPending( { kind: CONFIRM.ONE, row } ) }
				>
					{ __( 'Log out' ) }
				</Button>
			),
		},
	];

	const confirmText = pending ? CONFIRM_TEXT[ pending.kind ] : null;

	return {
		subtitle: isMultisite() ? SUBTITLES.network : SUBTITLES.site,
		rows,
		columns,
		// The server's read is bounded; past it, some sessions may be missing.
		notice: true === data?.truncated ? TRUNCATED_NOTICE : null,
		emptyLabel:
			false === data?.supported
				? EMPTY_LABELS.unsupported
				: EMPTY_LABELS.supported,
		// `isLoading` is always a subset of `isFetching`, so this is just
		// `isFetching` under DataTable's prop name.
		isLoading: isFetching,
		unavailable: isError,
		logOutAll: {
			disabled: busy || nothingToEnd,
			onClick: () => setPending( { kind: CONFIRM.ALL } ),
		},
		pagination: {
			rangeStart: totalItems === 0 ? 0 : safePage * PAGE_SIZE + 1,
			rangeEnd: Math.min(
				safePage * PAGE_SIZE + rows.length,
				totalItems
			),
			total: totalItems,
			canGoPrev: safePage > 0,
			canGoNext: safePage < totalPages - 1,
			onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
			onNext: () => setPage( ( p ) => Math.min( totalPages - 1, p + 1 ) ),
			show: totalItems > PAGE_SIZE,
		},
		confirm: confirmText
			? {
					title: confirmText.title,
					confirmLabel: confirmText.confirmLabel,
					message:
						confirmText.message ??
						sprintf(
							/* translators: %s: the name of the account the session belongs to. */
							__(
								'%s will be signed out on that device and has to sign in again there. Their other sessions stay open.'
							),
							accountName( pending.row )
						),
					busy,
			  }
			: null,
		handleConfirm,
		handleCancel,
	};
};
