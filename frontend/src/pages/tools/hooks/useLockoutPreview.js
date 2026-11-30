import { useState } from '@wordpress/element';
import { lockoutPreviewDocument } from '../lib/lockoutMessage';

/**
 * Business hook for the full-page preview of the lockout message, shared by
 * the Maintenance Mode panel (the stored message) and Settings' Maintenance
 * mode page card (the draft): whether it is open, and the page it shows.
 *
 * @param {string} message the message HTML to preview
 */
export const useLockoutPreview = ( message ) => {
	const [ previewing, setPreviewing ] = useState( false );

	return {
		previewing,
		openPreview: () => setPreviewing( true ),
		closePreview: () => setPreviewing( false ),
		previewDocument: lockoutPreviewDocument( message ),
	};
};
