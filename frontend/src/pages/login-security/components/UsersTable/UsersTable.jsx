import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { DataTable } from 'components/DataTable';

import styles from './styles.module.css';

// The users tables' confirmations (Figma 11495:321021: 532px, the 18px title with
// its ✕ 24px above the message, the buttons at the right).
const DIALOG_MAX_WIDTH = 532;

// Wide enough for every column of either table to read in full, with 32px between
// them: below it the rows scroll sideways inside the box.
const SCROLL_MIN_WIDTH = 800;

// Figma 11525:322822: every cell padded 16px with no gap between cells — 32px
// between two columns' text, the row's own 16px at the box's sides.
const COLUMN_GAP = 32;

/**
 * A users table of the 2FA or Passkeys tab (Figma 11314:252795): "Users", then
 * the rows in a bordered, 16px-rounded box of their own — 16px round every cell,
 * faint rules running to the box's sides — the shared pager under it, and the
 * confirm dialog of the action the admin chose.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.columns from `usersColumns()`
 * @param {Object}        props.table   from `useUsersTable()`
 * @param {?Object}       props.confirm `{ title, body, confirmLabel, busy, onConfirm,
 *                                      onCancel }` while an action waits, else null
 */
export const UsersTable = ( { columns, table, confirm } ) => (
	<section className={ styles.card } aria-labelledby="tm-ls-users-title">
		<h2 id="tm-ls-users-title" className={ styles.title }>
			{ __( 'Users' ) }
		</h2>
		<DataTable
			bare
			frameless
			boxed
			rounded
			variant="relaxed"
			rowsDivided
			rulesToEdges
			columnGap={ COLUMN_GAP }
			columns={ columns }
			rows={ table.rows }
			getRowKey={ ( user ) => user.id }
			isLoading={ table.isLoading }
			unavailable={ table.unavailable }
			emptyLabel={ __( 'No users' ) }
			emptyHeight={ 120 }
			pagination={ table.pagination }
			// Six columns do not fit a phone: below this width the rows scroll
			// sideways inside the card (the shared wide-table behaviour); wider,
			// nothing scrolls. The row menu opens fixed, so it is never clipped.
			scrollMinWidth={ SCROLL_MIN_WIDTH }
		/>
		{ confirm && (
			<ConfirmModal
				open
				spaced
				maxWidth={ DIALOG_MAX_WIDTH }
				confirmVariant="danger"
				title={ confirm.title }
				confirmLabel={ confirm.confirmLabel }
				busy={ confirm.busy }
				onConfirm={ confirm.onConfirm }
				onCancel={ confirm.onCancel }
			>
				{ confirm.body }
			</ConfirmModal>
		) }
	</section>
);
