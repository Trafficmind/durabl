import { __, sprintf } from 'lib/i18n';

import { useUsersTable } from '../../../../components/UsersTable';
import { useResetUserTwoFactorMutation } from '../../../../hooks/useLoginSecurityUsersApi';
import { twoFactorUserColumns } from '../twoFactorUserColumns';

// What a reset ends, by the method the user has, and that its holder is emailed
// (Figma 11495:321021: "Reset 2FA for …?", the message with no full stop at its
// end). An account's pronouns are never known, so the copy says "their" and "they".
// The reset still ends every session of the account; the message leaves it out.
// Functions, so each string is translated when a dialog opens.
const RESET_BODY = {
	totp: () =>
		__(
			'Their current authenticator app and backup codes will stop working, and they will have to set up 2FA again at the next sign-in. A reset notification will be sent by email'
		),
	email: () =>
		__(
			'Codes sent to their email and their backup codes will stop working, and they will have to set up 2FA again at the next sign-in. A reset notification will be sent by email'
		),
};

/**
 * The 2FA tab's users table: the shared table state, its columns and the
 * confirmation of "Reset 2FA". While a reset is in flight the row menus are inert.
 */
export const useTwoFactorUsers = () => {
	const table = useUsersTable();
	const reset = useResetUserTwoFactorMutation();
	const user = table.pending?.user;

	return {
		table,
		columns: twoFactorUserColumns(
			( target ) => table.ask( 'reset', target ),
			reset.isPending
		),
		confirm: user
			? {
					title: sprintf(
						/* translators: %s: the user's display name */
						__( 'Reset 2FA for %s?' ),
						user.name
					),
					body: (
						RESET_BODY[ user.two_factor?.method ] ?? RESET_BODY.totp
					)(),
					confirmLabel: __( 'Reset 2FA' ),
					busy: reset.isPending,
					onConfirm: () =>
						reset.mutate( user.id, {
							onSuccess: table.warnIfNotNotified,
							onSettled: table.cancel,
						} ),
					onCancel: table.cancel,
			  }
			: null,
	};
};
