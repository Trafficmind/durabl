import { __ } from './i18n';

// The text a config control shows in place of its real value while a read
// hasn't settled — error outranks still-loading, and a settled read gets no
// placeholder at all (the caller renders the actual value instead). A control
// whose failed read has copy of its own passes it as `errorText`.
export const loadPlaceholder = ( isError, isLoading, errorText ) => {
	if ( isError ) {
		return errorText ?? __( 'Failed to load' );
	}
	return isLoading ? __( 'Loading…' ) : undefined;
};
