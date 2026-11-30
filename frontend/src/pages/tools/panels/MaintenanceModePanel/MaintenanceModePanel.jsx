import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	AddressLockIcon,
	ExternalLinkIcon,
	PencilLucideIcon,
} from 'assets/icons';
import { ConfirmModal } from 'components/ConfirmModal';
import { IconButton } from 'components/IconButton';
import { Toggle } from 'components/Toggle';
import { LockoutPreviewDialog } from '../../components/LockoutPreviewDialog';
import { ToolPanel } from '../../components/ToolPanel';
import { boardStroke } from '../../lib/iconStroke';
import { useMaintenanceModePanel } from './hooks/useMaintenanceModePanel';
import styles from './styles.module.css';
import { PANELS, panelId } from '../panelKeys';

const ICON = { size: 16, strokeWidth: boardStroke( 16 ) };

/**
 * Maintenance Mode (Tools design): a floating panel opened from the page
 * header — lock the site, and see the page visitors get while it is locked.
 *
 * @param {Object}   props
 * @param {Function} props.onEditPage opens the card that edits the page
 * @param {Object}   props.panel      `ToolPanel` placement props
 */
export const MaintenanceModePanel = ( { onEditPage, panel } ) => {
	const {
		ready,
		locked,
		lockBusy,
		lockDisabled,
		handleLockClick,
		switchRowProps,
		confirmingLock,
		cancelLock,
		confirmLock,
		editedText,
		pageHtml,
		host,
		previewing,
		openPreview,
		closePreview,
		previewDocument,
	} = useMaintenanceModePanel( { onEditPage } );

	return (
		<ToolPanel
			id={ panelId( PANELS.MAINTENANCE ) }
			title={ __( 'Maintenance Mode' ) }
			{ ...panel }
		>
			<div className={ styles.switchRow } { ...switchRowProps }>
				<div className={ styles.text }>
					<span className={ styles.title }>
						{ __( 'Enable maintenance mode' ) }
					</span>
					<span
						className={ classNames(
							styles.description,
							locked && ready && styles.descriptionActive
						) }
					>
						{ __(
							'While maintenance mode is active, the site returns HTTP 503 to indicate temporary unavailability to visitors and search engines.'
						) }
					</span>
				</div>
				<Toggle
					active={ Boolean( locked ) }
					unknown={ ! ready }
					disabled={ lockDisabled }
					onClick={ handleLockClick }
					label={ __( 'Enable maintenance mode' ) }
				/>
			</div>

			<div className={ styles.pageRow }>
				<div className={ styles.text }>
					<span className={ styles.title }>
						{ __( 'Maintenance page' ) }
					</span>
					{ editedText && (
						<span className={ styles.description }>
							{ editedText }
						</span>
					) }
				</div>
				<div className={ styles.pageActions }>
					<IconButton
						outlined
						label={ __( 'Edit maintenance page' ) }
						onClick={ onEditPage }
					>
						<PencilLucideIcon { ...ICON } />
					</IconButton>
					<IconButton
						outlined
						label={ __( 'Preview page' ) }
						onClick={ openPreview }
						disabled={ ! ready }
					>
						<ExternalLinkIcon { ...ICON } />
					</IconButton>
				</div>
			</div>

			<div className={ styles.window }>
				<div className={ styles.windowBar } aria-hidden="true">
					<span className={ styles.dots }>
						<span className={ styles.dotClose } />
						<span className={ styles.dotMinimize } />
						<span className={ styles.dotZoom } />
					</span>
					<span className={ styles.address }>
						<AddressLockIcon />
						{ host }
					</span>
				</div>
				{ /* Sanitised by `sanitizeMessage()`: the editor's own tags,
				     http(s) and mailto URLs, text alignment — nothing that runs. */ }
				<div
					className={ styles.page }
					// eslint-disable-next-line react/no-danger
					dangerouslySetInnerHTML={ { __html: pageHtml } }
				/>
			</div>

			<ConfirmModal
				open={ confirmingLock }
				title={ __( 'Lock the website?' ) }
				confirmLabel={ __( 'Lock website' ) }
				confirmVariant="danger"
				busy={ lockBusy }
				onConfirm={ confirmLock }
				onCancel={ cancelLock }
			>
				{ __(
					'Visitors will see your message instead of the site until you unlock it. Signed-in administrators can still use the site.'
				) }
			</ConfirmModal>

			<LockoutPreviewDialog
				open={ previewing }
				onClose={ closePreview }
				document={ previewDocument }
			/>
		</ToolPanel>
	);
};
