import { __ } from 'lib/i18n';
import { ShieldBanIcon } from 'assets/icons';

import { usersColumns } from '../../../components/UsersTable/usersColumns';
import { twoFactorText } from '../../../components/UsersTable/usersView';

/**
 * The 2FA tab's users table: the shared columns plus the user's method, and
 * "Reset 2FA" for a user who has one.
 *
 * @param {Function} onReset `( user ) => void`
 * @param {boolean}  busy    a reset is in flight, see `usersColumns()`
 * @return {Array<Object>} DataTable columns
 */
export const twoFactorUserColumns = ( onReset, busy ) =>
	usersColumns( {
		busy,
		methodColumns: [
			{
				key: 'twoFactor',
				header: __( '2FA' ),
				track: 'minmax( 0, 1fr )',
				truncate: true,
				render: ( user ) => twoFactorText( user.two_factor?.method ),
			},
		],
		menuItemsFor: ( user ) =>
			user.two_factor?.method
				? [
						{
							key: 'reset',
							label: __( 'Reset 2FA' ),
							icon: (
								<ShieldBanIcon
									size={ 20 }
									strokeWidth={ 1.56 }
								/>
							),
							danger: true,
							onClick: () => onReset( user ),
						},
				  ]
				: [],
	} );
