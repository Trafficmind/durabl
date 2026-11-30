import { __, sprintf } from 'lib/i18n';
import { UserAvatarIcon } from 'assets/icons';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { TruncatedLabel } from 'components/TruncatedLabel';

import { NO_VALUE, lastSignInText } from './usersView';
import styles from './styles.module.css';

const UserCell = ( { user } ) => (
	<span className={ styles.user }>
		<UserAvatarIcon className={ styles.avatar } />
		<span className={ styles.identity }>
			<TruncatedLabel bare className={ styles.name } text={ user.name } />
			<TruncatedLabel
				bare
				className={ styles.email }
				text={ user.email }
			/>
		</span>
	</span>
);

/**
 * The columns both users tables share — the user, the role, the tab's own
 * method columns, the last sign-in and the row menu — in the design's tracks
 * (Figma 11525:322822: a 400px user column, the role and method columns sharing
 * the rest, the last sign-in as wide as its longest value and the ⋮ last; each
 * width there includes the cell's 16px either side, here the table's 32px gap).
 *
 * @param {Object}        options
 * @param {Array<Object>} options.methodColumns the tab's columns, between role and last sign-in
 * @param {Function}      options.menuItemsFor  `( user ) => items` for `RowActionsMenu`;
 *                                              no items, no menu; never asked for a
 *                                              row the viewer may not act on
 *                                              (`can_manage`: one's own account,
 *                                              or one the routes would refuse)
 * @param {boolean}       [options.busy]        an action of the table is in flight, so
 *                                              every row menu is inert until it settles
 * @return {Array<Object>} DataTable columns
 */
export const usersColumns = ( { methodColumns, menuItemsFor, busy = false } ) =>
	[
		{
			key: 'user',
			header: __( 'User' ),
			// Figma's 400px less the cell's 16px either side; never more than a third
			// of the table, so a narrower one still leaves the role and method room.
			track: 'min( 368px, 33% )',
			render: ( user ) => <UserCell user={ user } />,
		},
		{
			key: 'role',
			header: __( 'Role' ),
			track: 'minmax( 0, 1fr )',
			truncate: true,
			// An account holding no role on this blog has none to show.
			render: ( user ) => user.role ?? NO_VALUE,
		},
		...methodColumns,
		{
			key: 'lastSignIn',
			header: __( 'Last sign-in' ),
			track: 'max-content',
			render: ( user ) => lastSignInText( user.last_sign_in ),
		},
		{
			key: 'actions',
			header: '',
			// The 28px ⋮ (Figma's 60px cell less its 16px either side).
			track: '28px',
			cellClassName: styles.actions,
			render: ( user ) => {
				const items = user.can_manage ? menuItemsFor( user ) : [];

				return items.length > 0 ? (
					<RowActionsMenu
						label={ sprintf(
							/* translators: %s: the user's display name */
							__( 'Actions for %s' ),
							user.name
						) }
						items={ items }
						disabled={ busy }
						menuClassName={ styles.rowMenu }
					/>
				) : null;
			},
		},
		// Figma B 14/med 14/base: the head on 16px lines, a 48px row.
	].map( ( column ) => ( { headClassName: styles.headCell, ...column } ) );
