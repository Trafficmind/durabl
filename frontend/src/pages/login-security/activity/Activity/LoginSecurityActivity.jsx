import { __ } from 'lib/i18n';

import { DataTable } from 'components/DataTable';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { Select } from 'components/Select';
import { BlockedNow } from '../components/BlockedNow';
import { LoggedInUsers } from '../components/LoggedInUsers';
import { ACTIVITY_SCROLL_MIN_WIDTH } from '../columnTracks';
import {
	STATUS_TABS,
	useLoginSecurityActivity,
} from './hooks/useLoginSecurityActivity';
import styles from './styles.module.css';

/**
 * Login Security → Activity: who is signed in, who is locked out right now, then
 * every sign-in to the login form, newest first (Pages Edits 5: the rows in a bordered,
 * 16px-rounded box under the title, no line between the two).
 */
export const LoginSecurityActivity = () => {
	const {
		status,
		setStatus,
		pageSize,
		setPageSize,
		pageSizeOptions,
		rows,
		columns,
		emptyLabel,
		isLoading,
		unavailable,
		pagination,
	} = useLoginSecurityActivity();

	return (
		<>
			<LoggedInUsers />
			<BlockedNow />
			<DataTable
				basis="100%"
				boxed
				rounded
				variant="relaxed"
				rowsDivided
				rulesToEdges
				divided={ false }
				title={ __( 'Login activity' ) }
				subtitle={ __(
					'Review recent successful and failed sign-in attempts'
				) }
				persistentActions={
					<HeaderSwitcher
						tabs={ STATUS_TABS }
						activeKey={ status }
						onSelect={ setStatus }
						label={ __( 'Login attempt status' ) }
						tight
					/>
				}
				columns={ columns }
				rows={ rows }
				getRowKey={ ( row ) => row.id }
				isLoading={ isLoading }
				emptyLabel={ emptyLabel }
				unavailable={ unavailable }
				scrollMinWidth={ ACTIVITY_SCROLL_MIN_WIDTH }
				pagination={ {
					...pagination,
					leading: (
						<Select
							options={ pageSizeOptions }
							value={ pageSize }
							onChange={ setPageSize }
							className={ styles.pageSize }
							menuWidth="max-content"
							compact
							ariaLabel={ __( 'Rows per page' ) }
						/>
					),
				} }
			/>
		</>
	);
};
