import { __, _n, sprintf } from 'lib/i18n';
import { DownloadIcon, RefreshCwLucideIcon, Trash2Icon } from 'assets/icons';
import { Button } from 'components/Button';
import { DataTable } from 'components/DataTable';
import { IconButton } from 'components/IconButton';
import { boardStroke } from '../../../lib/iconStroke';
import { LogDialog } from '../LogDialog';
import { OperationConfirm } from '../OperationConfirm';
import { backupColumns } from './columns';
import { useStoredBackups } from './hooks/useStoredBackups';
import s from './styles.module.css';

// The board draws the header icons at 16px with a 1.3px line.
const ICON = 16;
const STROKE = boardStroke( ICON );

/**
 * Tools → Database's Available backups (Figma 10479:121591): the backups on
 * this server with a checkbox each, Delete and Download for the selected ones
 * and Rescan folder in the header (10479:122344: the button set's s size —
 * critical minor, neutral outline, a rule, an icon-only neutral outline), a row menu per backup, in DataTable's
 * `framed` box under the header, and the shared pager.
 */
export const StoredBackups = () => {
	const {
		rows,
		askRestore,
		handleDownload,
		openLog,
		askDelete,
		total,
		isLoading,
		unavailable,
		rescanning,
		handleRescan,
		selection,
		hasSelection,
		askDeleteSelected,
		handleDownloadSelected,
		confirm,
		pagination,
		log,
	} = useStoredBackups();

	return (
		<>
			<DataTable
				title={ __( 'Available backups' ) }
				subtitle={
					<span className={ s.subtitle }>
						{ sprintf(
							/* translators: %d: number of backups. */
							_n(
								'%d backup on this server',
								'%d backups on this server',
								total
							),
							total
						) }
					</span>
				}
				ariaLabel={ __( 'Available backups' ) }
				variant="framed"
				divided={ false }
				// Kept while the read fails: Rescan folder re-reads the folder,
				// and Delete and Download stay inert with nothing selected.
				persistentActions={
					<div className={ s.actions }>
						<Button
							variant="critical"
							icon={
								<Trash2Icon
									size={ ICON }
									strokeWidth={ STROKE }
								/>
							}
							disabled={ ! hasSelection }
							onClick={ askDeleteSelected }
						>
							{ __( 'Delete' ) }
						</Button>
						<Button
							variant="secondary"
							icon={
								<DownloadIcon
									width={ ICON }
									height={ ICON }
									strokeWidth={ STROKE }
								/>
							}
							disabled={ ! hasSelection }
							onClick={ handleDownloadSelected }
						>
							{ __( 'Download' ) }
						</Button>
						<span className={ s.divider } aria-hidden="true" />
						<IconButton
							outlined
							label={ __( 'Rescan folder' ) }
							disabled={ rescanning }
							onClick={ handleRescan }
						>
							<RefreshCwLucideIcon
								size={ ICON }
								strokeWidth={ STROKE }
							/>
						</IconButton>
					</div>
				}
				columns={ backupColumns( {
					onRestore: askRestore,
					onDownload: handleDownload,
					onOpenLog: openLog,
					onDelete: askDelete,
				} ) }
				rows={ rows }
				getRowKey={ ( backup ) => backup.id }
				selection={ selection }
				isLoading={ isLoading }
				unavailable={ unavailable }
				emptyLabel={ __( 'No backups on this server yet' ) }
				emptyHeight={ 120 }
				scrollMinWidth={ 860 }
				pagination={ pagination }
			/>

			<OperationConfirm confirm={ confirm } />
			<LogDialog { ...log } />
		</>
	);
};
