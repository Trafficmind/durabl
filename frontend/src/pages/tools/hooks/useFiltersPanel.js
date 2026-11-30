import { useState } from '@wordpress/element';
import { FILTER_ORDER } from '../constants';

const EMPTY = Object.fromEntries( FILTER_ORDER.map( ( k ) => [ k, '' ] ) );

/**
 * Business hook for the Live Traffic filter panel: the draft the fields edit,
 * applied only on Apply.
 *
 * @param {Object}   root0
 * @param {Object}   root0.applied last-applied filters (prefills the fields)
 * @param {Function} root0.onApply `( filters ) => void`
 * @param {Function} root0.onClose closes the panel
 */
export const useFiltersPanel = ( { applied, onApply, onClose } ) => {
	const [ draft, setDraft ] = useState( { ...EMPTY, ...applied } );

	return {
		draft,
		patch: ( key, value ) =>
			setDraft( ( prev ) => ( { ...prev, [ key ]: value } ) ),
		handleReset: () => setDraft( { ...EMPTY } ),
		// The panel's form submit: Apply, or Enter in a field.
		handleApply: ( event ) => {
			event?.preventDefault();
			onApply( draft );
			onClose();
		},
	};
};
