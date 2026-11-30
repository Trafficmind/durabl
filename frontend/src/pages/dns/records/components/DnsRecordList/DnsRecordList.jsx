import { __ } from 'lib/i18n';

import { DataTable } from 'components/DataTable';
import { ConfirmModal } from 'components/ConfirmModal';
import DnsRecordsToolbar from './DnsRecordsToolbar';
import { SaveDnsRecord } from '../SaveDnsRecord';
import { useDnsRecordList } from './hooks/useDnsRecordList';
import { ZoneReadOnlyNotice } from '../ZoneReadOnlyNotice';
import styles from './styles.module.css';

const DnsRecordList = ( {
	domainName = '',
	readOnly: readOnlyMode = false,
} ) => {
	const {
		readOnly,
		exportAvailable,
		unavailable,
		keepControls,
		columns,
		rows,
		isLoading,
		getRowKey,
		emptyLabel,
		sort,
		onSort,
		selection,
		onRowClick,
		pagination,
		search,
		handleSearch,
		typeFilter,
		handleType,
		typeOptions,
		statusFilter,
		handleStatus,
		statusOptions,
		selectedCount,
		bulkDeleteLabel,
		isBulkDeleteOpen,
		openBulkDelete,
		cancelBulkDelete,
		confirmBulkDelete,
		isBulkDeleting,
		formState,
		openAddForm,
		closeForm,
		deleteTarget,
		cancelDelete,
		confirmDelete,
		isDeleting,
	} = useDnsRecordList( { readOnly: readOnlyMode } );

	const isEdit = formState?.mode === 'edit';

	return (
		<>
			{ readOnly && <ZoneReadOnlyNotice domainName={ domainName } /> }
			<DataTable
				// Head and rows in a 16px-cornered box of their own, 16px around
				// every cell, a rule under the head and each row but the last,
				// run to the box's sides (Figma).
				boxed
				rulesToEdges
				className={ styles.boxedContent }
				variant="relaxed"
				rowsDivided
				// Below this the box scrolls sideways rather than squeezing the
				// columns until a badge runs into the TTL beside it, or a head's
				// label ("Proxy status", 18% of the flex space) is cut before its
				// sort chevron.
				scrollMinWidth={ 740 }
				unavailable={ unavailable }
				keepControls={ keepControls }
				columns={ columns }
				rows={ rows }
				getRowKey={ getRowKey }
				isLoading={ isLoading }
				emptyLabel={ emptyLabel }
				sort={ sort }
				onSort={ onSort }
				selection={ selection }
				onRowClick={ onRowClick }
				pagination={ pagination }
				toolbar={
					<DnsRecordsToolbar
						readOnly={ readOnly }
						exportAvailable={ exportAvailable }
						writesDisabled={ keepControls }
						onAdd={ openAddForm }
						search={ search }
						handleSearch={ handleSearch }
						typeFilter={ typeFilter }
						handleType={ handleType }
						typeOptions={ typeOptions }
						statusFilter={ statusFilter }
						handleStatus={ handleStatus }
						statusOptions={ statusOptions }
						selectedCount={ selectedCount }
						bulkDeleteLabel={ bulkDeleteLabel }
						isBulkDeleteOpen={ isBulkDeleteOpen }
						openBulkDelete={ openBulkDelete }
						cancelBulkDelete={ cancelBulkDelete }
						confirmBulkDelete={ confirmBulkDelete }
						isBulkDeleting={ isBulkDeleting }
					/>
				}
			/>

			{ /* Mounted only while open, so the draft resets between opens. */ }
			{ formState && (
				<SaveDnsRecord
					domainName={ domainName }
					dnsRecord={ isEdit ? formState.record : null }
					isAddRecord={ ! isEdit }
					onClose={ closeForm }
				/>
			) }

			<ConfirmModal
				open={ !! deleteTarget }
				title={ __( 'Delete DNS record' ) }
				destructive
				confirmLabel={ __( 'Delete record' ) }
				onConfirm={ confirmDelete }
				onCancel={ cancelDelete }
				busy={ isDeleting }
			>
				{ __( 'You are about to delete this DNS record' ) }
			</ConfirmModal>
		</>
	);
};

export default DnsRecordList;
