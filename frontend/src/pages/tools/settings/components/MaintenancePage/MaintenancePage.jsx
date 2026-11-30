import { __ } from 'lib/i18n';
import { EyeLucideIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { PageCard } from 'components/PageCard';
import { LockoutPreviewDialog } from '../../../components/LockoutPreviewDialog';
import { MessageEditor } from '../MessageEditor';
import { useMaintenancePage } from './hooks/useMaintenancePage';
import styles from './styles.module.css';

/**
 * Tools → Settings, Maintenance mode page (Tools design, Tools-Settings
 * board): what visitors see while maintenance mode is on.
 */
export const MaintenancePage = () => {
	const {
		ready,
		draft,
		setDraft,
		previewing,
		openPreview,
		closePreview,
		previewDocument,
	} = useMaintenancePage();

	return (
		<PageCard
			id="maintenance-page"
			title={ __( 'Maintenance mode page' ) }
			subtitle={ __( 'Preview the page shown during maintenance' ) }
			contentClassName={ styles.content }
		>
			{ /* The card title names the editor; a `div` surface cannot be the
			     target of a `<label htmlFor>`. */ }
			<span id="tm-maintenance-label" className={ styles.srOnly }>
				{ __( 'Message for visitors' ) }
			</span>
			<MessageEditor
				id="tm-maintenance-message"
				labelId="tm-maintenance-label"
				value={ draft }
				onChange={ setDraft }
				disabled={ ! ready }
			/>
			<div className={ styles.footer }>
				<Button
					variant="subtle"
					icon={ <EyeLucideIcon size={ 16 } strokeWidth={ 1.33 } /> }
					disabled={ ! ready }
					onClick={ openPreview }
				>
					{ __( 'Preview page' ) }
				</Button>
			</div>
			<LockoutPreviewDialog
				open={ previewing }
				onClose={ closePreview }
				document={ previewDocument }
			/>
		</PageCard>
	);
};
