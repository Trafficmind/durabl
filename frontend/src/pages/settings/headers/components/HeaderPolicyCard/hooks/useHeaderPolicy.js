import { useState } from '@wordpress/element';
import { _n, sprintf } from 'lib/i18n';
import {
	useSecurityHeaderDefaultsQuery,
	useSecurityHeadersQuery,
	useUpdateSecurityHeadersMutation,
} from '../../../hooks/useSecurityHeadersApi';
import {
	durationOf,
	headerFormId,
	policyChanged,
	policyErrors,
	refusedErrors,
	toggleChoice,
	toggledSend,
} from '../../../securityHeaders';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { SettingsTabs } from '../../../../tabs';

// The preflight cache time's hint, in the largest whole unit (`durationOf()`),
// or none for a value that is not a whole number of minutes: the row's
// description already says the value is in seconds (Figma 11205:87037).
const DURATION_TEXT = {
	day: ( count ) =>
		sprintf(
			/* translators: %d: number of days */
			_n( '%d day', '%d days', count ),
			count
		),
	hour: ( count ) =>
		sprintf(
			/* translators: %d: number of hours */
			_n( '%d hour', '%d hours', count ),
			count
		),
	minute: ( count ) =>
		sprintf(
			/* translators: %d: number of minutes */
			_n( '%d minute', '%d minutes', count ),
			count
		),
	none: () => null,
};

/**
 * One security header policy's form: the draft, seeded from the saved policy and
 * reseeded when a different one arrives or a save answers, the rows' errors and
 * Reset to defaults. Saving and discarding are the page's "Unsaved changes"
 * bar's, which the form registers with while its draft differs from what is
 * saved. The draft lives here and not in the query cache — an edit written there
 * would read as saved.
 *
 * Nothing is editable until the policy has been read: Save replaces the whole
 * policy, so a draft built on the defaults would overwrite what is stored.
 *
 * @param {string} policy one of `HeaderPolicies`
 */
export const useHeaderPolicy = ( policy ) => {
	// The bar's Save on an invalid card focuses its first invalid field.
	const { ref: rowsRef, focusInvalid } = useFocusFirstInvalid();
	const query = useSecurityHeadersQuery();
	const defaultsQuery = useSecurityHeaderDefaultsQuery();
	const mutation = useUpdateSecurityHeadersMutation();
	const saved = query.data?.[ policy ];
	const ready = undefined !== saved;
	const [ draft, setDraft ] = useState( saved );

	// Keyed on the serialised policy, so an identical refetch leaves an edit in
	// progress alone. Reseeded while rendering rather than in an effect: a draft
	// one render behind a policy written elsewhere (learning mode's Allow) would
	// read as an edit for that render and flash the "Unsaved changes" bar.
	const savedKey = JSON.stringify( saved ?? null );
	const [ seededKey, setSeededKey ] = useState( savedKey );
	if ( ready && seededKey !== savedKey ) {
		setSeededKey( savedKey );
		setDraft( saved );
	}

	const edit = ( change ) => {
		if ( ready ) {
			setDraft( ( current ) => change( current ?? saved ) );
		}
	};
	const editField = ( key, change ) =>
		edit( ( current ) => ( {
			...current,
			fields: {
				...current.fields,
				[ key ]: { ...current.fields[ key ], ...change },
			},
		} ) );

	// A server refusal (`data.fields[key]`) is shown on the rows it names until
	// they change; the local rules are checked on top.
	const errors = ready
		? {
				...refusedErrors(
					mutation.error,
					mutation.variables?.data,
					draft
				),
				...policyErrors( policy, draft ),
		  }
		: {};
	const changed = ready && policyChanged( draft, saved );
	const defaults = defaultsQuery.data?.[ policy ];
	const valid = ! Object.keys( errors ).length;
	const current = draft ?? saved;

	// The draft is reseeded from what the save answers: a refusal that rolls a
	// value back answers with the snapshot unchanged, which the effect above
	// would leave alone and the bar would go on offering as unsaved.
	const save = () =>
		mutation
			.mutateAsync( { policy, data: draft } )
			.then( ( response ) => {
				if ( undefined !== response?.[ policy ] ) {
					setDraft( response[ policy ] );
				}
			} )
			.catch( ( error ) => {
				// A refusal naming rows (`data.fields`) marks them: the first
				// takes the focus. The bar still hears the failure.
				if ( error?.data?.fields ) {
					focusInvalid();
				}
				throw error;
			} );

	useUnsavedForm( headerFormId( policy ), {
		dirty: changed,
		saving: mutation.isPending,
		canSave: valid,
		tab: SettingsTabs.HEADERS,
		// Blocked while invalid: the bar opens this tab and calls this, so the
		// first field the card marks takes the focus. With several cards
		// blocked the first keeps it: a later one finds the focus on a refused
		// field, a select's trigger included (`lib/focusFirstInvalid`).
		onSave: () => {
			if ( changed && ! valid ) {
				focusInvalid();
			}
			return changed && valid ? save() : undefined;
		},
		onDiscard: () => setDraft( saved ),
	} );

	return {
		// The card's rows, holding its fields.
		rowsRef,
		ready,
		draft: current,
		errors,
		canReset:
			ready && undefined !== defaults && policyChanged( draft, defaults ),
		// The hint beside a row's value — the preflight cache time's duration,
		// or null.
		hint: ( key ) => {
			const duration = durationOf( current?.fields?.[ key ]?.value );
			return DURATION_TEXT[ duration?.unit ?? 'none' ]( duration?.count );
		},
		onToggleEnabled: () =>
			edit( ( value ) => ( {
				...value,
				enabled: ! value.enabled,
			} ) ),
		// A row that always sends one value also takes it, which repairs a
		// stored value the server refuses.
		onToggleSend: ( key ) =>
			editField(
				key,
				toggledSend( policy, key, draft?.fields?.[ key ] )
			),
		onChange: ( key, value ) => editField( key, { value } ),
		// A choice row's chip ticked or unticked.
		onToggleChoice: ( key, value ) =>
			editField( key, {
				value: toggleChoice( current?.fields?.[ key ]?.value, value ),
			} ),
		onReset: () => {
			if ( defaults ) {
				edit( () => defaults );
			}
		},
	};
};
