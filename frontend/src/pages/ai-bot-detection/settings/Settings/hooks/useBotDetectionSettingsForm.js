import {
	useEffect,
	useMemo,
	useRef,
	useState,
	useCallback,
} from '@wordpress/element';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { isDomainNotRegistered } from 'lib/queryErrors';
import { useBotDetectionSettingsApi } from '../../hooks/useBotDetectionSettingsApi';
import {
	buildInitialSettings,
	cloneState,
	draftValid,
	settingsReady,
	toSettingsPayload,
} from './botDetectionSettingsDraft';

const isDirty = ( formRef, savedRef ) =>
	JSON.stringify( formRef.current ) !== JSON.stringify( savedRef.current );

// How long an edit rests before it is saved: dragging the threshold or a weight
// slider sends one request, not one per step.
const AUTOSAVE_DELAY_MS = 600;

/**
 * Business hook for the Settings tab. Owns the editable draft, seeded from the
 * data layer, and saves it automatically once an edit has rested for
 * {@link AUTOSAVE_DELAY_MS} — the screen has no Save/Cancel. One save runs at a
 * time (the PUT is a full replace, so two in flight could land out of order);
 * an edit that rests meanwhile is sent once that save settles. A draft still
 * unsaved when the screen unmounts (a tab switch) or the page unloads is sent
 * then. A failed save puts the draft back on the last saved values unless a
 * newer edit is already waiting. Per-field editing lives in each panel's own
 * hook.
 */
export const useBotDetectionSettingsForm = () => {
	const { settings, isLoading, loadError, loadErrorDetail, save, isSaving } =
		useBotDetectionSettingsApi();

	const [ form, setForm ] = useState( buildInitialSettings );
	const [ savedForm, setSavedForm ] = useState( buildInitialSettings );
	// The Categories table stands under the Modules card; a module's
	// Configuration link scrolls to it.
	const categoriesRef = useRef( null );

	// The screen never edits what it has not read. A failed GET settles with
	// `isLoading` false and `data` undefined, so the reseed effect below never
	// fires and both drafts sit at `buildInitialSettings()` — while
	// PUT /ai-bot-detection/settings is a full replace, so one autosave would write
	// the literal defaults (threshold 60, challenge, 1800) and an empty module
	// set over the zone's real policy, under a "settings saved" toast. The
	// predicate itself is pure and tested next door.
	const ready = settingsReady( settings );

	// Read by the reseed effect and the save queue without making either re-run
	// on every edit — and by the unmount/unload flush, which outlives the render.
	const formRef = useRef( form );
	const savedRef = useRef( savedForm );
	const readyRef = useRef( ready );
	const saveRef = useRef( save );
	formRef.current = form;
	savedRef.current = savedForm;
	readyRef.current = ready;
	saveRef.current = save;
	// The save queue: one PUT in flight, and whether an edit rested meanwhile.
	const inFlightRef = useRef( false );
	const pendingRef = useRef( false );

	// Seed the draft whenever the server snapshot (re)loads — on first load and
	// after an autosave invalidates the key. An edit made while that refetch
	// was in flight is kept: only a draft with nothing unsaved is replaced.
	useEffect( () => {
		if ( ! settings ) {
			return;
		}
		const clean =
			JSON.stringify( formRef.current ) ===
			JSON.stringify( savedRef.current );
		savedRef.current = cloneState( settings );
		setSavedForm( cloneState( settings ) );
		if ( clean ) {
			setForm( cloneState( settings ) );
		}
	}, [ settings ] );

	// Every panel edits through this. The screen disables its controls until the
	// snapshot lands; this is the backstop behind that, so no draft can diverge
	// from a snapshot that was never read.
	const editForm = useCallback(
		( next ) => {
			if ( ready ) {
				setForm( next );
			}
		},
		[ ready ]
	);

	const hasChanges = useMemo(
		() => JSON.stringify( form ) !== JSON.stringify( savedForm ),
		[ form, savedForm ]
	);

	// Sends the latest draft if it differs from what the server holds. While a
	// save is in flight it only marks the draft pending; the settle sends it.
	// `ready` gates it — the PUT replaces the whole rule and module set, so a
	// draft the screen never read is nothing to save. So does `draftValid`: a
	// field the screen marks as invalid waits until the user corrects it.
	const flush = useCallback( () => {
		if (
			! readyRef.current ||
			! draftValid( formRef.current ) ||
			! isDirty( formRef, savedRef )
		) {
			return;
		}
		if ( inFlightRef.current ) {
			pendingRef.current = true;
			return;
		}
		inFlightRef.current = true;
		const submitted = cloneState( formRef.current );
		saveRef
			.current( toSettingsPayload( submitted ) )
			.then( () => {
				savedRef.current = submitted;
				setSavedForm( submitted );
			} )
			// The shared MutationCache toasts the failure. The screen goes back
			// to what the server still holds — unless a newer edit is waiting,
			// which is sent next and must not be wiped.
			.catch( () => {
				if ( ! pendingRef.current ) {
					const restored = cloneState( savedRef.current );
					formRef.current = restored;
					setForm( restored );
				}
			} )
			.finally( () => {
				inFlightRef.current = false;
				if ( pendingRef.current ) {
					pendingRef.current = false;
					flush();
				}
			} );
	}, [] );

	// Autosave: every change restarts the timer, so only the resting draft is
	// sent. An invalid draft starts no timer.
	useEffect( () => {
		if ( ! ready || ! hasChanges || ! draftValid( form ) ) {
			return undefined;
		}
		const timer = setTimeout( flush, AUTOSAVE_DELAY_MS );
		return () => clearTimeout( timer );
	}, [ form, ready, hasChanges, flush ] );

	// An edit still resting when the screen goes away is sent rather than
	// dropped: switching tabs unmounts this screen, and leaving the page skips
	// the timer altogether — there the browser is also asked to confirm, since
	// the request may not finish before the page does.
	useEffect( () => {
		const onUnload = ( event ) => {
			if ( ! isDirty( formRef, savedRef ) && ! inFlightRef.current ) {
				return;
			}
			flush();
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onUnload );
		return () => {
			window.removeEventListener( 'beforeunload', onUnload );
			flush();
		};
	}, [ flush ] );

	// No linked domain is a setup stage, not a broken read.
	const noDomain = !! loadError && isDomainNotRegistered( loadErrorDetail );

	return {
		// The settings read is what the panels draw from.
		unavailable: !! loadError,
		// The Modules card keeps its column headers under the page's notice.
		keepControls: noDomain,
		form,
		setForm: editForm,
		categoriesRef,
		openCategories: () =>
			categoriesRef.current?.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} ),
		// False while the settings are being read *and* after a read that failed —
		// the screen gates its controls and the autosave on this, not on `isLoading`.
		ready,
		// Stands in for a select's value while there is none to show: the draft
		// holds `buildInitialSettings()` either way, and a rendered "60" or
		// "Challenge" is indistinguishable from the zone's real answer.
		// With no linked domain the value is unknown, not failed: a dash.
		placeholder:
			loadPlaceholder( loadError && ! noDomain, isLoading ) ??
			( noDomain ? '—' : undefined ),
		isLoading,
		isSaving,
	};
};
