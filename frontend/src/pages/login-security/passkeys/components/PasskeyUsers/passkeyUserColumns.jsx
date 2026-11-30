import { __ } from 'lib/i18n';
import { LockLucideIcon, Trash2Icon } from 'assets/icons';

import { usersColumns } from '../../../components/UsersTable/usersColumns';
import {
	passkeyCountText,
	passwordBackupText,
} from '../../../components/UsersTable/usersView';

/**
 * The Passkeys tab's users table: the shared columns plus the passkey count and
 * the password backup, with "Re-enable password sign-in" for a passkeys-only user
 * and "Remove passkeys" for anyone holding one (Figma 11525:326597: lucide `lock`
 * and `trash-2` at 20px, both labels in Text/Primary).
 *
 * @param {Object}   handlers
 * @param {Function} handlers.onEnablePassword `( user ) => void`
 * @param {Function} handlers.onRemove         `( user ) => void`
 * @param {boolean}  handlers.busy             an action is in flight, see `usersColumns()`
 * @return {Array<Object>} DataTable columns
 */
export const passkeyUserColumns = ( { onEnablePassword, onRemove, busy } ) =>
	usersColumns( {
		busy,
		methodColumns: [
			{
				key: 'passkeys',
				header: __( 'Passkeys' ),
				track: 'minmax( 0, 1.2fr )',
				render: ( user ) => passkeyCountText( user.passkeys ),
			},
			{
				key: 'passwordBackup',
				header: __( 'Password backup' ),
				track: 'minmax( 0, 1fr )',
				truncate: true,
				render: ( user ) => passwordBackupText( user.passkeys ),
			},
		],
		menuItemsFor: ( user ) => [
			...( user.passkeys.count > 0 && ! user.passkeys.password_backup
				? [
						{
							key: 'password',
							label: __( 'Re-enable password sign-in' ),
							icon: (
								<LockLucideIcon
									size={ 20 }
									strokeWidth={ 1.56 }
								/>
							),
							onClick: () => onEnablePassword( user ),
						},
				  ]
				: [] ),
			...( user.passkeys.count > 0
				? [
						{
							key: 'remove',
							label: __( 'Remove passkeys' ),
							icon: (
								<Trash2Icon size={ 20 } strokeWidth={ 1.56 } />
							),
							onClick: () => onRemove( user ),
						},
				  ]
				: [] ),
		],
	} );
