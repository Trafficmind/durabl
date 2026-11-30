import { __ } from 'lib/i18n';

import { Trash2Icon, TriangleAlertIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { PageCard } from 'components/PageCard';
import { useCdnStorageDelete } from './hooks/useCdnStorageDelete';

import styles from './styles.module.css';

const COPY_TITLE = __( 'This site appears to be a copy of the connected site' );

const COPY_TEXT = __(
	'The CDN storage belongs to the original site. This copy can upload files but cannot delete the storage or remove its files.'
);

const RECOVERY_LINK = __( 'Review connection address' );

const CONFIRM_BODY = __(
	'CDN delivery is turned off and the storage is deleted with its files. Turning on Enable CDN within the retention period restores it; after that, a new storage is created and every file is uploaded again.'
);

/**
 * Delete the installation's CDN storage. Turning Enable CDN off only stops the
 * delivery; this card is what releases the storage.
 */
export const CdnStorageDelete = () => {
	const {
		visible,
		copyOfSite,
		recoveryUrl,
		confirmOpen,
		deleting,
		handleOpen,
		handleCancel,
		handleConfirm,
	} = useCdnStorageDelete();

	if ( ! visible ) {
		return null;
	}

	return (
		<>
			{ /* Figma 11862:119218: the button at the right of the header, the
			     copy note under it with no rule between. */ }
			<PageCard
				contentClassName={ styles.card }
				title={ __( 'Delete storage' ) }
				subtitle={ __(
					'Disabling the CDN retains its storage and files. Delete the storage separately if you no longer need them.'
				) }
				divided={ false }
				actions={
					<Button
						// Figma 11862:119274: the set's s, critical outline, with
						// lucide trash-2 at a 1.3px stroke at its 16px.
						tone="critical"
						look="outline"
						icon={ <Trash2Icon strokeWidth={ 1.95 } /> }
						onClick={ handleOpen }
						disabled={ copyOfSite || deleting }
					>
						{ __( 'Delete storage' ) }
					</Button>
				}
			>
				{ copyOfSite ? (
					<div className={ styles.copyNote }>
						<span className={ styles.copyMessage }>
							<TriangleAlertIcon
								size={ 20 }
								className={ styles.copyIcon }
								aria-hidden="true"
							/>
							<span className={ styles.copyText }>
								<span className={ styles.copyTitle }>
									{ COPY_TITLE }
								</span>
								<span>{ COPY_TEXT }</span>
							</span>
						</span>
						<a className={ styles.copyLink } href={ recoveryUrl }>
							{ RECOVERY_LINK }
						</a>
					</div>
				) : null }
			</PageCard>
			<ConfirmModal
				open={ confirmOpen }
				title={ __( 'Delete the CDN storage?' ) }
				confirmLabel={ __( 'Delete storage' ) }
				confirmVariant="danger"
				busy={ deleting }
				onConfirm={ handleConfirm }
				onCancel={ handleCancel }
			>
				{ CONFIRM_BODY }
			</ConfirmModal>
		</>
	);
};
