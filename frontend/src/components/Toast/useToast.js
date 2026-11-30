import { useContext } from '@wordpress/element';
import { ToastContext } from './ToastProvider';

/**
 * Fire toast notifications from any component under the app root:
 *
 *   const toast = useToast();
 *   toast.success( 'Saved' );
 *   toast.error( 'Save failed', {
 *       description: 'The server rejected the request.',
 *       action: { label: 'Retry', onClick: retry },
 *   } );
 *
 * Each method returns the toast id; `toast.dismiss( id )` closes it early.
 * @return {{success:Function,error:Function,info:Function,warning:Function,dismiss:Function}} toast API
 */
export const useToast = () => {
	const ctx = useContext( ToastContext );
	if ( ! ctx ) {
		throw new Error( 'useToast must be used within a ToastProvider' );
	}
	return ctx;
};
