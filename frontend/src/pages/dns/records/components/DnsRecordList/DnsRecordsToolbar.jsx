import { __, _n, sprintf } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { PlusLucideIcon } from 'assets/icons';
import { ConfirmModal } from 'components/ConfirmModal';
import { DnsRecordsImportExport } from '../DnsRecordsImportExport';
import styles from './styles.module.css';

const DnsRecordsToolbar = ( {
	readOnly = false,
	exportAvailable = true,
	writesDisabled = false,
	onAdd,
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
} ) => {
	return (
		<div className={ styles.toolbar }>
			<div className={ styles.filters }>
				<SearchInput
					className={ styles.search }
					iconPosition="leading"
					value={ search }
					onChange={ handleSearch }
					placeholder={ __( 'Search…' ) }
				/>
				<Select
					className={ styles.filter }
					options={ typeOptions }
					value={ typeFilter }
					onChange={ handleType }
					menuWidth="max-content"
					compact
				/>
				<Select
					className={ styles.filter }
					options={ statusOptions }
					value={ statusFilter }
					onChange={ handleStatus }
					menuWidth="max-content"
					compact
				/>
			</div>
			<div className={ styles.actions }>
				{ ! readOnly && (
					<Button
						// Figma's 1.3px stroke at the 16px the button draws.
						icon={ <PlusLucideIcon strokeWidth={ 1.95 } /> }
						onClick={ onAdd }
						disabled={ writesDisabled }
					>
						{ __( 'Add record' ) }
					</Button>
				) }
				{ /* Read-only (a lapsed zone): import is a write; export stays
				     unless the read failed — a refused read is the empty state's.
				     With no linked domain both stay in view, inert: the zone they
				     would read or write does not exist yet. */ }
				<DnsRecordsImportExport
					importEnabled={ ! readOnly }
					exportEnabled={ exportAvailable }
					disabled={ writesDisabled }
				/>
				{ selectedCount > 0 && (
					<>
						<span className={ styles.divider } aria-hidden="true" />
						<Button
							variant="dangerSubtle"
							onClick={ openBulkDelete }
						>
							{ bulkDeleteLabel }
						</Button>
					</>
				) }
			</div>

			<ConfirmModal
				open={ isBulkDeleteOpen }
				title={ _n(
					'Delete DNS record',
					'Delete DNS records',
					selectedCount
				) }
				destructive
				confirmLabel={ bulkDeleteLabel }
				onConfirm={ confirmBulkDelete }
				onCancel={ cancelBulkDelete }
				busy={ isBulkDeleting }
			>
				{ sprintf(
					/* translators: %d: number of selected records */
					_n(
						'You are about to delete %d DNS record',
						'You are about to delete %d DNS records',
						selectedCount
					),
					selectedCount
				) }
			</ConfirmModal>
		</div>
	);
};

export default DnsRecordsToolbar;
