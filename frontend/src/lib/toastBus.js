// Imperative bridge so non-React code — notably the queryClient's MutationCache
// callbacks — can raise toasts. ToastProvider registers its API on mount; calls
// made before a provider mounts (or after it unmounts) are silently dropped.
// Only one plugin page (hence one ToastProvider) is live at a time, so a single
// module-level handle is enough.

let handlers = null;

/**
 * Point the bus at a live toast API. Returns an unregister fn for cleanup.
 * @param {Object} api the { success, error, info, warning, dismiss } surface
 * @return {Function} unregister
 */
export const registerToastHandlers = ( api ) => {
	handlers = api;
	return () => {
		if ( handlers === api ) {
			handlers = null;
		}
	};
};

export const toastBus = {
	success: ( message, opts ) => handlers?.success( message, opts ),
	error: ( message, opts ) => handlers?.error( message, opts ),
	info: ( message, opts ) => handlers?.info( message, opts ),
	warning: ( message, opts ) => handlers?.warning( message, opts ),
};
