import { ErrorKind, errorKind } from 'lib/apiError';

/**
 * Whether the file cannot be copied here: the finding says so up front (`no_backup`, an
 * oversized file) or the download was just refused for its size. The refusal is read by its
 * kind, never its code: the backup download answers `too_large` for nothing else.
 *
 * @param {Object}  context       The finding's context.
 * @param {?Object} downloadError The error the backup download failed with, if any.
 * @return {boolean} True when no backup can be taken.
 */
export const backupImpossible = ( context, downloadError ) =>
	!! context?.no_backup ||
	( !! downloadError && ErrorKind.TOO_LARGE === errorKind( downloadError ) );

/**
 * Whether "Repair File" stays disabled. A viewable file needs its backup first; one that
 * cannot be copied needs the operator's explicit go-ahead instead — a dead end would leave
 * the finding with no working action.
 *
 * @param {Object}  state
 * @param {Object}  state.context          The finding's context.
 * @param {boolean} state.impossible       See backupImpossible().
 * @param {boolean} state.backupDownloaded The backup was downloaded.
 * @param {boolean} state.skipConfirmed    The operator accepted repairing without one.
 * @return {boolean} True when the button is disabled.
 */
export const repairLocked = ( {
	context,
	impossible,
	backupDownloaded,
	skipConfirmed,
} ) => {
	if ( impossible ) {
		return ! skipConfirmed;
	}
	return !! context?.can_view && ! backupDownloaded;
};
