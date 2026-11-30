import { useState } from '@wordpress/element';
import { useToast } from 'components/Toast';

import {
	useConfirmPublicSuffixListMutation,
	useUpdatePublicSuffixListMutation,
} from '../../../hooks/useLoginSecuritySettingsApi';
import {
	heldHostLines,
	suffixListOutcome,
	suffixListStatus,
} from '../../../forms/publicSuffixList';

/**
 * The Public Suffix List row: an action, not part of the draft — it sends now and
 * neither saves nor discards the Settings form around it. A list that would move the
 * domain of a host with passkeys is held by the server until it is confirmed here.
 *
 * @param {Object|undefined} summary  `public_suffix_list` from the passkeys answer
 * @param {boolean}          disabled the card's own disabled state
 */
export const usePublicSuffixListUpdate = ( summary, disabled ) => {
	const update = useUpdatePublicSuffixListMutation();
	const confirm = useConfirmPublicSuffixListMutation();
	const toast = useToast();
	const [ held, setHeld ] = useState( null );

	const report = ( data ) => {
		const outcome = suffixListOutcome( data );

		setHeld( outcome.held );

		if ( outcome.message ) {
			toast[ outcome.tone ]( outcome.message );
		}
	};

	const busy = update.isPending || confirm.isPending;

	return {
		status: suffixListStatus( summary ),
		busy,
		disabled: disabled || busy,
		handleUpdate: () => update.mutate( undefined, { onSuccess: report } ),
		held,
		heldLines: heldHostLines( held ),
		confirmHeld: () =>
			held &&
			confirm.mutate( held.token, {
				onSuccess: report,
				// An expired or refused token cannot be retried; the error toast says why.
				onError: () => setHeld( null ),
			} ),
		cancelHeld: () => ! busy && setHeld( null ),
	};
};
