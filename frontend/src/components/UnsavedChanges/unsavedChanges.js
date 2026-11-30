import {
	createContext,
	createElement,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';

/**
 * The forms of a page that save explicitly (Settings: Security headers and
 * Email notifications; Tools → Settings: every card on the tab; CDN →
 * Settings: the tab's one form; the scanner's Scan Options and Scheduling:
 * its one form) and the one
 * "Unsaved changes" bar that saves them (Figma 11314:247218): each form keeps its own draft and reports whether it differs from
 * what is saved, and the bar saves or discards every form that does. A form
 * only registers; it shows no Save button of its own.
 */
const UnsavedChangesContext = createContext( null );

/**
 * What Save changes does with the forms as they stand, pure so it is tested
 * without a render: save every dirty form — or, when one cannot be saved
 * (unread or invalid), save nothing and open the tab of the first such form,
 * where its errors show.
 *
 * @param {Object} forms `{ [id]: { dirty, canSave, tab } }`
 * @return {{save: string[], blocked: string[], tab: (string|null)}} the plan
 */
export const planSave = ( forms ) => {
	const dirty = Object.keys( forms ).filter( ( id ) => forms[ id ].dirty );
	const blocked = dirty.filter( ( id ) => ! forms[ id ].canSave );

	return {
		save: blocked.length ? [] : dirty,
		blocked,
		tab: blocked.length ? forms[ blocked[ 0 ] ].tab ?? null : null,
	};
};

/**
 * Asks the browser to confirm leaving the page.
 *
 * @param {BeforeUnloadEvent} event the unload
 */
export const warnBeforeUnload = ( event ) => {
	event.preventDefault();
	// Chromium before 119 asks only when `returnValue` is set.
	event.returnValue = '';
};

/**
 * @param {Object}   props
 * @param {Function} [props.onReveal] opens a tab, for a form that cannot be saved
 * @param {Node}     props.children
 */
export const UnsavedChangesProvider = ( { onReveal, children } ) => {
	// What the bar needs to draw, per form: `{ dirty, saving, canSave, tab }`.
	const [ forms, setForms ] = useState( {} );
	// The forms' latest handlers, kept out of state so a new closure on every
	// render does not re-render the bar.
	const handlers = useRef( {} );

	const report = useCallback( ( id, entry ) => {
		setForms( ( prev ) => {
			const current = prev[ id ];
			if (
				current &&
				current.dirty === entry.dirty &&
				current.saving === entry.saving &&
				current.canSave === entry.canSave &&
				current.tab === entry.tab
			) {
				return prev;
			}
			return { ...prev, [ id ]: entry };
		} );
	}, [] );

	const unregister = useCallback( ( id ) => {
		delete handlers.current[ id ];
		setForms( ( prev ) => {
			if ( ! prev[ id ] ) {
				return prev;
			}
			const next = { ...prev };
			delete next[ id ];
			return next;
		} );
	}, [] );

	// Select a plan and Manage navigate the page away where pop-ups are
	// blocked; the browser's own "leave site?" question is the only thing that
	// can keep a draft from being lost with it.
	const anyDirty = Object.values( forms ).some( ( form ) => form.dirty );
	useEffect( () => {
		if ( ! anyDirty ) {
			return undefined;
		}
		window.addEventListener( 'beforeunload', warnBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', warnBeforeUnload );
	}, [ anyDirty ] );

	const value = useMemo(
		() => ( { forms, handlers, report, unregister, onReveal } ),
		[ forms, report, unregister, onReveal ]
	);

	return createElement( UnsavedChangesContext.Provider, { value }, children );
};

/**
 * Register a form with the page's "Unsaved changes" bar.
 *
 * @param {string}   id             unique per form, e.g. `headers-cors`
 * @param {Object}   form
 * @param {boolean}  form.dirty     the draft differs from what is saved
 * @param {boolean}  [form.saving]  a save is in flight
 * @param {boolean}  [form.canSave] the draft may be sent (read landed, valid)
 * @param {string}   [form.tab]     the Settings tab the form is on
 * @param {Function} form.onSave    sends the draft; may return a promise
 * @param {Function} form.onDiscard puts the saved values back
 */
export const useUnsavedForm = (
	id,
	{ dirty, saving = false, canSave = true, tab, onSave, onDiscard }
) => {
	const context = useContext( UnsavedChangesContext );

	if ( context ) {
		context.handlers.current[ id ] = { onSave, onDiscard };
	}

	const report = context?.report;
	const unregister = context?.unregister;

	useEffect( () => {
		report?.( id, {
			dirty: Boolean( dirty ),
			saving: Boolean( saving ),
			canSave: Boolean( canSave ),
			tab,
		} );
	}, [ report, id, dirty, saving, canSave, tab ] );

	useEffect( () => () => unregister?.( id ), [ unregister, id ] );
};

/**
 * Whether one registered form holds an edit that is not saved. Another screen
 * asks before it writes the same resource, since the form's draft would then be
 * reseeded from the new answer and the edit lost. `false` outside the provider
 * or while the form is not registered.
 *
 * @param {string} id the form's id, as given to `useUnsavedForm`
 * @return {boolean} the form is dirty
 */
export const useFormDirty = ( id ) =>
	Boolean( useContext( UnsavedChangesContext )?.forms?.[ id ]?.dirty );

/**
 * The bar's state and its two actions, over every registered form.
 *
 * Saving runs the forms one after another: each answers with the whole
 * resource it belongs to, so two in flight could each carry the other's
 * pre-save state into the cache.
 *
 * @return {{visible: boolean, saving: boolean, save: Function, discard: Function}}
 *   what the bar shows and does
 */
export const useUnsavedChanges = () => {
	const context = useContext( UnsavedChangesContext );
	const forms = context?.forms ?? {};
	const dirtyIds = Object.keys( forms ).filter( ( id ) => forms[ id ].dirty );

	const call = ( id, name ) => context.handlers.current[ id ]?.[ name ]?.();

	const save = async () => {
		const plan = planSave( forms );
		if ( plan.blocked.length ) {
			// Show why: open the form's tab and let its own save report the
			// errors there. Nothing is sent.
			if ( plan.tab ) {
				context.onReveal?.( plan.tab );
			}
			plan.blocked.forEach( ( id ) => call( id, 'onSave' ) );
			return;
		}
		for ( const id of plan.save ) {
			try {
				await call( id, 'onSave' );
			} catch {
				// The form reports its own failure; its draft stays for a retry.
			}
		}
	};

	return {
		visible: dirtyIds.length > 0,
		saving: dirtyIds.some( ( id ) => forms[ id ].saving ),
		save,
		discard: () => dirtyIds.forEach( ( id ) => call( id, 'onDiscard' ) ),
	};
};
