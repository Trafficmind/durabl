import { __ } from 'lib/i18n';
import { humanizeKey, ownLabel } from '../../../lib/humanizeKey';

// The CDN activity log's `ActionType` values, named exactly as the panel's
// Events page names them (frontend_client `constants/cdnLogActions.js`), in the
// order its filter lists them: an event in Title Case, in the past tense.
export const ACTION_TYPE_LABELS = {
	storage_create: __( 'Storage Created' ),
	storage_update: __( 'Storage Updated' ),
	storage_refresh: __( 'Storage Refreshed' ),
	storage_soft_delete: __( 'Storage Soft Deleted' ),
	storage_purge_delete: __( 'Storage Permanently Deleted' ),
	restore_storage: __( 'Storage Restored' ),
	credentials_create: __( 'Credentials Created' ),
	credentials_update: __( 'Credentials Updated' ),
	credentials_delete: __( 'Credentials Deleted' ),
	files_create: __( 'File Created' ),
	files_upload: __( 'File Uploaded' ),
	files_update: __( 'File Updated' ),
	files_delete: __( 'File Deleted' ),
	files_purge: __( 'Files Purged' ),
	files_purge_failed: __( 'Files Purge Failed' ),
	domain_attach: __( 'Domain Attached' ),
	domain_detach: __( 'Domain Detached' ),
	path_create: __( 'Path Created' ),
	path_update: __( 'Path Updated' ),
	path_delete: __( 'Path Deleted' ),
	sftp_connection: __( 'SFTP Connection' ),
	custom_host_create: __( 'Custom Domain Added' ),
	custom_host_delete: __( 'Custom Domain Removed' ),
	custom_host_dns_verified: __( 'Custom Domain DNS Verified' ),
	custom_host_dns_failed: __( 'Custom Domain DNS Check Failed' ),
	custom_host_cert_issued: __( 'Custom Domain Certificate Issued' ),
	custom_host_cert_renewed: __( 'Custom Domain Certificate Renewed' ),
	custom_host_cert_failed: __( 'Custom Domain Certificate Failed' ),
	custom_host_cert_expired: __( 'Custom Domain Certificate Expired' ),
};

/**
 * What a log row's action is called: its label, or the action in its readable
 * form when the list does not name it yet; "—" for a row with no action.
 *
 * @param {string} actionType the row's `ActionType`
 * @return {string} the label
 */
export const actionTypeLabel = ( actionType ) =>
	ownLabel( ACTION_TYPE_LABELS, String( actionType ?? '' ) ) ??
	( humanizeKey( actionType ) || '—' );

// Custom domain events carry no file: the panel puts the domain in `DomainName`,
// and the File Path column shows it instead.
export const isCustomHostAction = ( actionType ) =>
	typeof actionType === 'string' && actionType.startsWith( 'custom_host_' );

// The action types the Action filter offers, in the panel's filter order. The
// label map above only names an action; an action it names is not offered for
// that reason alone.
export const ACTION_TYPES = [
	'storage_create',
	'storage_update',
	'storage_refresh',
	'storage_soft_delete',
	'storage_purge_delete',
	'restore_storage',
	'credentials_create',
	'credentials_update',
	'credentials_delete',
	'files_create',
	'files_upload',
	'files_update',
	'files_delete',
	'files_purge',
	'files_purge_failed',
	'domain_attach',
	'domain_detach',
	'path_create',
	'path_update',
	'path_delete',
	'sftp_connection',
	'custom_host_create',
	'custom_host_delete',
	'custom_host_dns_verified',
	'custom_host_dns_failed',
	'custom_host_cert_issued',
	'custom_host_cert_renewed',
	'custom_host_cert_failed',
	'custom_host_cert_expired',
];

// Options for the Action filter — an "All actions" entry followed by every
// action type the filter offers.
export const ACTION_TYPE_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...ACTION_TYPES.map( ( value ) => ( {
		value,
		label: actionTypeLabel( value ),
	} ) ),
];
