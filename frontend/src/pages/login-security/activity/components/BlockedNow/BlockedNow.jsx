import { __ } from 'lib/i18n';

import { ConfirmModal } from 'components/ConfirmModal';
import { DataTable } from 'components/DataTable';
import { ACTIVITY_SCROLL_MIN_WIDTH } from '../../columnTracks';
import { useBlockedNow } from './hooks/useBlockedNow';

/**
 * Login Security → Activity → Blocked users: who brute force protection is locking
 * out right now, with an Unlock icon button per row (Figma 11525:328173: the rows
 * in a bordered, 16px-rounded box under the title, no line between the two).
 */
export const BlockedNow = () => {
	const {
		rows,
		columns,
		isLoading,
		unavailable,
		confirm,
		handleConfirm,
		handleCancel,
	} = useBlockedNow();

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
				title={ __( 'Blocked users' ) }
				subtitle={ __(
					'IP addresses temporarily blocked from sign-in and password reset'
				) }
				columns={ columns }
				rows={ rows }
				getRowKey={ ( row ) => row.subject }
				isLoading={ isLoading }
				emptyLabel={ __( 'No IP addresses are currently blocked' ) }
				emptyHeight={ 120 }
				unavailable={ unavailable }
				scrollMinWidth={ ACTIVITY_SCROLL_MIN_WIDTH }
			/>
			{ confirm && (
				<ConfirmModal
					open
					title={ __( 'Unlock this IP address?' ) }
					confirmLabel={ __( 'Unlock' ) }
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
