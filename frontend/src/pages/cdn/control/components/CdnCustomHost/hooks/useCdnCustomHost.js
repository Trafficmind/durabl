import { useState } from '@wordpress/element';
import { formatDate } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import { connectionRecoveryUrl, ownsConnection } from 'lib/installationState';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	useCdnStorageQuery,
	useSetCdnCustomHostMutation,
	useVerifyCdnCustomHostMutation,
	useDeleteCdnCustomHostMutation,
} from '../../../hooks/useCdnControlApi';
import {
	CustomHostStatuses,
	DEFAULT_CUSTOM_HOST_LABEL,
	customHostFromParts,
	customHostRecord,
	isZoneCustomHost,
} from './customHost';

// "Jan 15, 2027", the date part of the shared timestamp. The certificate ends at
// a UTC moment, so the date is the UTC one: in local time a reader west of UTC
// would see the day before.
const EXPIRES_DATE = {
	month: 'short',
	day: 'numeric',
	year: 'numeric',
	timeZone: 'UTC',
};

// Business logic for the Custom CDN domain card. The registered host comes from
// the storage descriptor (`custom_host`), as does the site domain a new host
// sits under (`custom_host_domain`, chosen by the panel): the operator only
// types the subdomain label in front of it. The toggle is on while a host is
// registered or the operator is entering one. Change reopens the form for a
// registered host: Save replaces it in one call, the panel removing the old
// host as it registers the new one. Removing the registered host acts on the
// storage the token resolves to, so a site that cannot prove it owns the
// connection (a copy) cannot turn the toggle off: the server refuses the delete.
export const useCdnCustomHost = () => {
	const { preview } = usePageGate( 'cdn' );
	const storageQuery = useCdnStorageQuery();
	const installation = useInstallationStatusQuery();
	const storage = storageQuery.data?.data ?? null;
	const customHost = storage?.custom_host ?? null;
	const domain = storage?.custom_host_domain ?? '';

	const setHost = useSetCdnCustomHostMutation();
	const verify = useVerifyCdnCustomHostMutation();
	const remove = useDeleteCdnCustomHostMutation();

	// The form is local: nothing is registered until Save answers.
	const [ formOpen, setFormOpen ] = useState( false );
	const [ labelDraft, setLabelDraft ] = useState( DEFAULT_CUSTOM_HOST_LABEL );
	const [ confirmOpen, setConfirmOpen ] = useState( false );
	const [ editingOpen, setEditingOpen ] = useState( false );

	const registered = !! customHost?.host;
	// A host removed meanwhile (another tab, a refetch) ends the change.
	const editing = registered && editingOpen;
	const busy = setHost.isPending || verify.isPending || remove.isPending;

	const removeLocked =
		registered && ! ownsConnection( { status: installation.data } );

	const handleToggle = () => {
		if ( busy || removeLocked ) {
			return;
		}
		if ( registered ) {
			setConfirmOpen( true );
			return;
		}
		setFormOpen( ( open ) => ! open );
	};

	const label = preview ? '' : labelDraft;
	const host = customHostFromParts( label, domain );
	// Saving the registered host again would change nothing.
	const unchanged = editing && host === customHost?.host;

	const handleEdit = () => {
		if ( busy || ! registered ) {
			return;
		}
		setLabelDraft( customHost.label ?? '' );
		setEditingOpen( true );
	};

	// The form's submit: Save, or Enter in the subdomain field.
	const handleSave = ( event ) => {
		event?.preventDefault();
		if ( busy || ! host || unchanged ) {
			return;
		}
		setHost.mutate(
			{ label: label.trim().toLowerCase() },
			{
				onSuccess: () => {
					setFormOpen( false );
					setEditingOpen( false );
				},
			}
		);
	};

	const handleVerify = () => {
		if ( ! busy ) {
			verify.mutate();
		}
	};

	const handleConfirmRemove = () =>
		remove.mutate( undefined, {
			onSuccess: () => {
				setConfirmOpen( false );
				setFormOpen( false );
				setEditingOpen( false );
				setLabelDraft( DEFAULT_CUSTOM_HOST_LABEL );
			},
		} );

	const hostStatus = customHost?.status ?? '';
	// In zone mode the zone's certificate covers the host, so there is no
	// record to add, nothing to check and no expiry of the host's own.
	const zoneManaged = isZoneCustomHost( customHost );
	const expiresAt =
		! zoneManaged &&
		CustomHostStatuses.ACTIVE === hostStatus &&
		customHost?.expires_at
			? formatDate( customHost.expires_at, EXPIRES_DATE )
			: '';

	return {
		// The card is the storage's: without one there is nothing to serve.
		visible: !! storage,
		enabled: registered || formOpen || preview,
		registered,
		labelDraft: label,
		setLabelDraft,
		domain,
		host,
		// Only flag the field once something was typed.
		labelInvalid: '' !== label.trim() && '' !== domain && ! host,
		saveDisabled: ! preview && ( busy || ! host || unchanged ),
		editing,
		// The host being replaced, for the warning beside the form.
		currentHost: customHost?.host ?? '',
		record: customHostRecord( customHost ),
		zoneManaged,
		status: hostStatus,
		removeLocked,
		recoveryUrl: removeLocked ? connectionRecoveryUrl() : null,
		errorCode: customHost?.error_code ?? '',
		errorDetail: customHost?.error ?? '',
		expiresAt,
		busy,
		verifying: verify.isPending,
		removing: remove.isPending,
		confirmOpen,
		handleToggle,
		handleTileClick: removeLocked ? undefined : handleToggle,
		handleSave,
		handleEdit,
		handleCancelEdit: () => setEditingOpen( false ),
		handleVerify,
		handleConfirmRemove,
		handleCancelRemove: () => setConfirmOpen( false ),
	};
};
