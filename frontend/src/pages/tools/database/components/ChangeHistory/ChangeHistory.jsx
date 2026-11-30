import { __ } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { LogDialog } from '../LogDialog';
import { OperationConfirm } from '../OperationConfirm';
import { historyColumns } from './columns';
import { useChangeHistory } from './hooks/useChangeHistory';
import s from './styles.module.css';

/**
 * Tools → Database's Change history card (Figma 10479:123740): the
 * replacements run so far, each with its status and a ⋮ menu (Undo, Restore
 * backup, View log), in DataTable's `framed` box under the header, and the
 * shared pager with its page-size picker.
 */
export const ChangeHistory = () => {
	const {
		items,
		isLoading,
		unavailable,
		askUndo,
		askRestore,
		confirm,
		pagination,
		log,
		openLog,
	} = useChangeHistory();

	return (
		<>
			<DataTable
				title={ __( 'Change history' ) }
				subtitle={
					<span className={ s.subtitle }>
						{ __(
							'Undo a replacement or restore its database backup'
						) }
					</span>
				}
				ariaLabel={ __( 'Replacement history' ) }
				variant="framed"
				divided={ false }
				columns={ historyColumns( {
					onUndo: askUndo,
					onRestore: askRestore,
					onLog: openLog,
				} ) }
				rows={ items }
				getRowKey={ ( change ) => change.id }
				isLoading={ isLoading }
				unavailable={ unavailable }
				emptyLabel={ __( 'No replacements yet' ) }
				emptyHeight={ 120 }
				pagination={ pagination }
			/>
			<OperationConfirm confirm={ confirm } />
			<LogDialog { ...log } />
		</>
	);
};
