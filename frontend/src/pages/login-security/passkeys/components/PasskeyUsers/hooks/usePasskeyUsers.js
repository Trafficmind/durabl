import { __, _n, sprintf } from 'lib/i18n';

import { useUsersTable } from '../../../../components/UsersTable';
import {
	useEnableUserPasswordAuthMutation,
	useRemoveUserPasskeysMutation,
} from '../../../../hooks/useLoginSecurityUsersApi';
import { passkeyUserColumns } from '../passkeyUserColumns';

const STOP_TEXT = {
	one: ( user ) =>
		sprintf(
			/* translators: %s: the user's display name */
			__(
				'%s’s passkey will stop working on this site. It may stay saved on their devices, but can’t be used to sign in here.'
			),
			user.name
		),
	many: ( user ) =>
		sprintf(
			/* translators: 1: how many passkeys, 2: the user's display name */
			_n(
				'All %1$d of %2$s’s passkeys will stop working on this site. They may remain saved on devices but cannot be used to sign in here.',
				'All %1$d of %2$s’s passkeys will stop working on this site. They may remain saved on devices but cannot be used to sign in here.',
				user.passkeys.count
			),
			user.passkeys.count,
			user.name
		),
};

// Figma "Remove …’s passkeys?": what stops working, that — for a passkeys-only
// user — the password comes back, and what happens to their sessions.
const removeBody = ( user ) => {
	// One passkey, or how many: looked up, never a ternary between two `__()`.
	const stop = ( 1 === user.passkeys.count ? STOP_TEXT.one : STOP_TEXT.many )(
		user
	);
	const password = sprintf(
		/* translators: %s: the user's display name */
		__(
			'%s uses passkeys only, so password sign-in will be turned back on for their account'
		),
		user.name
	);

	const signedOut = sprintf(
		/* translators: %s: the user's display name */
		__( '%s will be signed out everywhere and notified by email' ),
		user.name
	);

	return user.passkeys.password_backup
		? [ stop, signedOut ]
		: [ stop, password, signedOut ];
};

/**
 * The Passkeys tab's users table: the shared table state, its columns and the
 * confirmation of "Remove passkeys".
 * "Re-enable password sign-in" needs none, so it is sent at most once at a
 * time: while either action is in flight the row menus are inert.
 */
export const usePasskeyUsers = () => {
	const table = useUsersTable();
	const remove = useRemoveUserPasskeysMutation();
	const enablePassword = useEnableUserPasswordAuthMutation();
	const user = table.pending?.user;
	const busy = remove.isPending || enablePassword.isPending;

	return {
		table,
		columns: passkeyUserColumns( {
			onEnablePassword: ( target ) => {
				if ( ! busy ) {
					enablePassword.mutate( target.id, {
						onSuccess: table.warnIfNotNotified,
					} );
				}
			},
			onRemove: ( target ) => table.ask( 'remove', target ),
			busy,
		} ),
		confirm: user
			? {
					title: sprintf(
						/* translators: %s: the user's display name */
						__( 'Remove %s’s passkeys?' ),
						user.name
					),
					body: removeBody( user ),
					confirmLabel: __( 'Remove passkeys' ),
					busy: remove.isPending,
					onConfirm: () =>
						remove.mutate( user.id, {
							onSuccess: table.warnIfNotNotified,
							onSettled: table.cancel,
						} ),
					onCancel: table.cancel,
			  }
			: null,
	};
};
