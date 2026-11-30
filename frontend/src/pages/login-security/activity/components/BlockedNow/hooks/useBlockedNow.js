import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatDayTimeStamp } from 'lib/dates';
import { loginLockoutReasonLabel } from 'lib/loginLockoutReasons';
import { IconButton } from 'components/IconButton';
import { LockOpenLucideIcon } from 'assets/icons';
import styles from '../styles.module.css';
import { ACTIVITY_TRACKS } from '../../../columnTracks';

// Figma's 1.3 stroke on the 20px glyph, in the icon's 24-unit space.
const UNLOCK_STROKE = 1.56;
import {
	useLoginLockoutsQuery,
	useUnlockLoginLockoutMutation,
} from '../../../hooks/useActivityApi';

/**
 * What a row's username cell says. Behind an undeclared proxy the lock is keyed by
 * the address *and* the username, so the row names the one account it concerns;
 * otherwise the address is locked out for every username.
 *
 * @param {Object} row a lockout as the backend lists it
 * @return {string} the cell text
 */
export const usernameLabel = ( row ) =>
	row.username ? row.username : __( 'Any username' );

/**
 * @param {Object} row a lockout as the backend lists it
 * @return {string} the cell text
 */
// A lock from a build that did not record a reason has none.
export const reasonLabel = ( row ) =>
	loginLockoutReasonLabel( row.reason ) ?? '—';

/**
 * Login Security → Activity → Blocked users: the clients locked out right now, each
 * with an Unlock action behind a confirmation.
 *
 * The dialog cannot be dismissed while the request is in flight, and closes either
 * way once it settles — a failure is reported by the shared mutation toast, and the
 * list is refetched in both cases (a lock that already ended answers 404 and its
 * row goes too).
 */
export const useBlockedNow = () => {
	const { data, isFetching, isError } = useLoginLockoutsQuery();
	const unlock = useUnlockLoginLockoutMutation();
	const [ pending, setPending ] = useState( null );

	const rows = data ?? [];

	const handleConfirm = useCallback( async () => {
		if ( ! pending || unlock.isPending ) {
			return;
		}

		try {
			await unlock.mutateAsync( pending.subject );
		} catch {
			// Reported by the shared mutation toast.
		} finally {
			setPending( null );
		}
	}, [ pending, unlock ] );

	const handleCancel = useCallback( () => {
		if ( ! unlock.isPending ) {
			setPending( null );
		}
	}, [ unlock.isPending ] );

	// The design's order (Pages Edits 5) on the Activity tab's shared grid
	// (`columnTracks.js`): each column starts where a column of Logged-in users
	// does — IP address at User, Username at Role, Reason at IP address, Blocked
	// until at Logged in (and Login activity's Date & time), Unlock at Log out.
	const columns = [
		{
			key: 'ip',
			header: __( 'IP address' ),
			track: ACTIVITY_TRACKS.user,
			truncate: true,
			// The address alone: a lock keeps no country to draw a flag for.
			render: ( row ) => row.ip || '—',
		},
		{
			key: 'username',
			header: __( 'Username' ),
			track: ACTIVITY_TRACKS.role,
			truncate: true,
			render: usernameLabel,
		},
		{
			key: 'reason',
			header: __( 'Reason' ),
			// The IP address and Device tracks of Logged-in users together.
			track: ACTIVITY_TRACKS.ipDevice,
			truncate: true,
			render: reasonLabel,
		},
		{
			key: 'until',
			header: __( 'Blocked until' ),
			// Logged in and Last active together, padded by the gap Reason spans.
			track: ACTIVITY_TRACKS.time,
			className: styles.afterOneGap,
			truncate: true,
			// "Today, 18:40", as the design prints it.
			render: ( row ) => formatDayTimeStamp( row.until ),
		},
		{
			key: 'actions',
			header: '',
			// The end track plus the two gaps the table has fewer than Logged-in
			// users, padded back so the button starts where Log out does.
			track: ACTIVITY_TRACKS.endAfterTwoGaps,
			className: styles.afterTwoGaps,
			render: ( row ) => (
				<IconButton
					label={ sprintf(
						/* translators: %s: the blocked IP address */
						__( 'Unlock %s' ),
						row.ip
					) }
					disabled={ unlock.isPending }
					onClick={ () => setPending( row ) }
				>
					<LockOpenLucideIcon
						strokeWidth={ UNLOCK_STROKE }
						className={ styles.unlockIcon }
					/>
				</IconButton>
			),
		},
	];

	return {
		rows,
		columns,
		isLoading: isFetching,
		unavailable: isError,
		confirm: pending
			? {
					message: pending.username
						? sprintf(
								/* translators: 1: the blocked IP address, 2: the username the lock is keyed by */
								__(
									'Let %1$s sign in again as %2$s? The failed attempts counted for it are cleared too'
								),
								pending.ip,
								pending.username
						  )
						: sprintf(
								/* translators: %s: the blocked IP address */
								__(
									'Let %s sign in again? The failed attempts counted for it are cleared too'
								),
								pending.ip
						  ),
					busy: unlock.isPending,
			  }
			: null,
		handleConfirm,
		handleCancel,
	};
};
