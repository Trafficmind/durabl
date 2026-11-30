import { __ } from 'lib/i18n';

import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { DataTable } from 'components/DataTable';
import { Note } from 'components/Note';
import { LogOutIcon } from 'assets/icons';
import { ACTIVITY_SCROLL_MIN_WIDTH } from '../../columnTracks';
import { useLoggedInUsers } from './hooks/useLoggedInUsers';

/**
 * Login Security → Activity → Logged-in users (Pages Edits 5): every open
 * session, one row per session, with "Log out all users" at the header's right
 * and a Log out per row — in the same card and box as the two tables below it,
 * on the tab's shared column grid.
 */
export const LoggedInUsers = () => {
	const {
		subtitle,
		rows,
		columns,
		notice,
		emptyLabel,
		isLoading,
		unavailable,
		logOutAll,
		pagination,
		confirm,
		handleConfirm,
		handleCancel,
	} = useLoggedInUsers();

	return (
		<>
			<DataTable
				basis="100%"
				boxed
				rounded
				variant="relaxed"
				rowsDivided
				rulesToEdges
				divided={ false }
				title={ __( 'Logged-in users' ) }
				subtitle={ subtitle }
				headContent={
					notice && (
						<Note tone="info" fill>
							{ notice }
						</Note>
					)
				}
				headerActions={
					<Button
						tone="critical"
						look="outline"
						icon={ <LogOutIcon size={ 16 } /> }
						disabled={ logOutAll.disabled }
						onClick={ logOutAll.onClick }
					>
						{ __( 'Log out all users' ) }
					</Button>
				}
				columns={ columns }
				rows={ rows }
				getRowKey={ ( row ) => `${ row.user_id }:${ row.verifier }` }
				isLoading={ isLoading }
				emptyLabel={ emptyLabel }
				emptyHeight={ 120 }
				unavailable={ unavailable }
				scrollMinWidth={ ACTIVITY_SCROLL_MIN_WIDTH }
				pagination={ pagination }
			/>
			{ confirm && (
				<ConfirmModal
					open
					title={ confirm.title }
					confirmLabel={ confirm.confirmLabel }
					confirmVariant="danger"
					busy={ confirm.busy }
					onConfirm={ handleConfirm }
					onCancel={ handleCancel }
				>
					{ confirm.message }
				</ConfirmModal>
			) }
		</>
	);
};
