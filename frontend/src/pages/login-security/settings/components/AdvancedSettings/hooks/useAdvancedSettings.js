import { useState } from '@wordpress/element';

// Open until the user folds it away, as the design shows it.
export const useAdvancedSettings = () => {
	const [ open, setOpen ] = useState( true );

	return { open, toggleOpen: () => setOpen( ( was ) => ! was ) };
};
