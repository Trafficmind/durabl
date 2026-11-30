import { useState } from '@wordpress/element';
import { connectionRecoveryUrl, ownsConnection } from 'lib/installationState';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	useCdnStorageQuery,
	useDeleteCdnStorageMutation,
} from '../../../hooks/useCdnControlApi';

// Business logic for the Delete storage card. Switching CDN off keeps the
// storage, so deleting it is this card's own action, behind a confirmation. A
// site that cannot prove it owns the connection (a copy of the connected site)
// would delete the original's storage: the server refuses the delete, and the
// card says why and points at the connection address form instead.
export const useCdnStorageDelete = () => {
	const status = useInstallationStatusQuery();
	const storageQuery = useCdnStorageQuery();
	const remove = useDeleteCdnStorageMutation();

	const [ confirmOpen, setConfirmOpen ] = useState( false );

	const copyOfSite = ! ownsConnection( { status: status.data } );
	const deleting = remove.isPending;

	const handleOpen = () => {
		if ( ! copyOfSite && ! deleting ) {
			setConfirmOpen( true );
		}
	};

	const handleCancel = () => {
		if ( ! deleting ) {
			setConfirmOpen( false );
		}
	};

	const handleConfirm = () => {
		if ( deleting ) {
			return;
		}
		remove.mutate( undefined, {
			onSuccess: () => setConfirmOpen( false ),
		} );
	};

	return {
		// The card is the storage's: without one there is nothing to delete.
		visible: !! storageQuery.data?.data,
		copyOfSite,
		recoveryUrl: copyOfSite ? connectionRecoveryUrl() : null,
		confirmOpen,
		deleting,
		handleOpen,
		handleCancel,
		handleConfirm,
	};
};
