import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { useFeatureGate } from 'hooks/useFeatureGate';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { FeatureKeys } from 'lib/featureKeys';
import { useScanSettings, useScanStatus } from '../../../hooks/useScanApi';
import {
	detectPreset,
	lockedIntentChanges,
	normalizeScanOptions,
	presetCheckOptions,
	unlockedChecks,
} from 'lib/scanScore';
import { SCAN_PRESETS } from '../../../constants';
import {
	useUploadValidationQuery,
	useUpdateUploadValidationMutation,
} from '../../hooks/useScanSettingsApi';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { UPLOAD_CHECK_ANCHOR, uploadCheckWarning } from '../../uploadCheck';

// What a Save that wrote only the upload check reports. Looked up rather than
// chosen by a ternary, which Terser folds into one `__()` the extractor drops.
const UPLOAD_ONLY_SAVED = {
	// Nothing else had changed: the check was the whole save.
	complete: __( 'Scan settings saved' ),
	// A scan holds the rest of the form, whose edits are still unsaved.
	partial: __(
		'Upload check saved. Other scan settings were not saved because a scan is in progress.'
	),
};

// The server's refusals of the Advanced section's two lists, by code, and the
// field each is about.
const ADVANCED_REFUSALS = {
	invalid_scan_exclusion: 'exclude_patterns',
	durabl_invalid_signature: 'signatures',
};

// A list field's value, comparable whether it is a string or an array.
const fieldKey = ( value ) => JSON.stringify( value ?? null );

const deepEqual = ( a, b ) => {
	if ( a === b ) {
		return true;
	}
	if (
		typeof a !== 'object' ||
		typeof b !== 'object' ||
		a === null ||
		b === null
	) {
		return false;
	}
	if ( Array.isArray( a ) !== Array.isArray( b ) ) {
		return false;
	}
	const keysA = Object.keys( a );
	const keysB = Object.keys( b );
	if ( keysA.length !== keysB.length ) {
		return false;
	}
	return keysA.every(
		( k ) =>
			Object.prototype.hasOwnProperty.call( b, k ) &&
			deepEqual( a[ k ], b[ k ] )
	);
};

const normalizeSettings = ( data ) => {
	const { preset, checks, intent, generalOptions } =
		normalizeScanOptions( data );
	return {
		preset,
		checks,
		intent,
		generalOptions,
		schedule: data.schedule,
		performance: data.performance,
		advanced: data.advanced ?? {},
		hasInstallationToken: !! data.has_installation_token,
	};
};

/**
 * Owns the Scan settings form: local edit state vs pristine server copy, the
 * active-scan lock (with status polling), and save/restore including the 409
 * "a scan started mid-edit" reconcile.
 *
 * The upload check is one more row of the form with a route of its own
 * (`/scanner/upload-validation`): its draft sits beside the settings draft and
 * Save writes each half only when it changed — the settings first, so a save
 * the active-scan lock refuses sends neither. The check itself is not under that
 * lock: the backend does not refuse it during a scan, and an administrator
 * answering an upload-borne compromise must not have to stop a scan to turn it
 * on. Restore defaults turns it off, its default, and the dialog says so.
 */
export const useScanSettingsPage = () => {
	// A save the server refuses for an advanced field focuses that field.
	const { ref: pageRef, focusInvalid } = useFocusFirstInvalid();
	const { settingsQuery, saveMutation, restoreMutation } = useScanSettings();
	// Background monitoring follows Deep File Inspection
	// (`MalwareFileScanPolicy::full_analysis_entitled()`).
	const { unlocked: fileInspection } = useFeatureGate(
		FeatureKeys.FILE_INSPECTION
	);
	const [ settings, setSettings ] = useState( null );
	const [ pristine, setPristine ] = useState( null );
	const [ restoreOpen, setRestoreOpen ] = useState( false );
	// The Advanced list the server refused on the last save and what it held:
	// red while it still holds that, the shared error toast saying why.
	const [ advancedRefusal, setAdvancedRefusal ] = useState( null );
	const toast = useToast();
	const uploadQuery = useUploadValidationQuery();
	const uploadLanding = useScrollToHash(
		UPLOAD_CHECK_ANCHOR,
		undefined !== uploadQuery.data
	);
	const uploadMutation = useUpdateUploadValidationMutation();
	// `null` until the switch has been read: a read that never landed must not
	// render as a confirmed "off", nor be written back as one.
	const [ uploadCheck, setUploadCheck ] = useState( null );
	const [ uploadPristine, setUploadPristine ] = useState( null );

	// Writes are refused by the backend while a scan is active (changing the
	// enabled-check set / budget would desync the running scan). Mirror that
	// lock here. is_locked is the backend's source of truth (see ScannerService
	// — it covers a stale heartbeat with a lingering run row too). Poll while
	// locked so the form re-enables once the scan ends.
	const [ locked, setLocked ] = useState( false );
	// Poll while locked so the form re-enables once the scan ends; polling
	// stops automatically when the backend reports the scan settled.
	const statusQuery = useScanStatus( { scanActive: locked } );

	useEffect( () => {
		if ( statusQuery.data ) {
			setLocked( !! statusQuery.data.is_locked );
		}
	}, [ statusQuery.data ] );

	// Initialize local form state once server data arrives
	useEffect( () => {
		if ( settingsQuery.data && settings === null ) {
			const normalized = normalizeSettings( settingsQuery.data );
			setSettings( normalized );
			setPristine( normalized );
		}
	}, [ settingsQuery.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( uploadQuery.data && uploadPristine === null ) {
			const enabled = !! uploadQuery.data.enabled;
			setUploadCheck( enabled );
			setUploadPristine( enabled );
		}
	}, [ uploadQuery.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const loading = settingsQuery.isLoading;
	const saving =
		saveMutation.isPending ||
		restoreMutation.isPending ||
		uploadMutation.isPending;

	const uploadDirty =
		uploadPristine !== null && uploadCheck !== uploadPristine;
	const settingsDirty = useMemo(
		() =>
			settings !== null &&
			pristine !== null &&
			! deepEqual( settings, pristine ),
		[ settings, pristine ]
	);
	const dirty = settingsDirty || uploadDirty;
	// While a scan runs only the upload check can be saved.
	const canSave =
		! saving && ( locked ? uploadDirty : settingsDirty || uploadDirty );

	// Locked checks and checks waiting for their consent, per the payload this
	// form was seeded from. Deliberately not
	// derived from the live subscription flag: that is read separately, so a page
	// left open across a subscription change would send the mask back as intent.
	// For these ids `checks` holds the gate's mask and `intent` the stored value.
	const generalOptions = settings?.generalOptions;
	const lockedIds = useMemo(
		() =>
			new Set(
				( generalOptions ?? [] )
					.filter( ( opt ) => opt.locked || opt.needsConsent )
					.map( ( opt ) => opt.id )
			),
		[ generalOptions ]
	);

	// Only an unlocked row is toggled (a locked one is read-only), and for it
	// the effective value and the stored intent are the same.
	const handleCheckChange = useCallback( ( id, enabled ) => {
		setSettings( ( prev ) => {
			if ( ! prev ) {
				return prev;
			}
			const intent = { ...prev.intent, [ id ]: enabled };
			return {
				...prev,
				preset: detectPreset( intent ),
				checks: { ...prev.checks, [ id ]: enabled },
				intent,
			};
		} );
	}, [] );

	const handlePresetChange = useCallback(
		( preset ) => {
			setSettings( ( prev ) => {
				if ( ! prev ) {
					return prev;
				}
				const config = SCAN_PRESETS[ preset ];
				if ( ! config ) {
					return { ...prev, preset };
				}
				const options = presetCheckOptions( preset, lockedIds );
				// A preset sets the stored intent of every option; the
				// effective value moves only where no gate masks it.
				return {
					...prev,
					preset,
					checks: { ...prev.checks, ...options.checks },
					intent: { ...prev.intent, ...options.intent },
					performance: {
						...prev.performance,
						...config.performance,
					},
				};
			} );
		},
		[ lockedIds ]
	);

	const handlePerformanceChange = useCallback( ( performance ) => {
		setSettings( ( prev ) => ( prev ? { ...prev, performance } : prev ) );
	}, [] );

	const handleAdvancedChange = useCallback( ( advanced ) => {
		setSettings( ( prev ) => ( prev ? { ...prev, advanced } : prev ) );
	}, [] );

	const handleScheduleChange = useCallback( ( schedule ) => {
		setSettings( ( prev ) => ( prev ? { ...prev, schedule } : prev ) );
	}, [] );

	const handleUploadCheckChange = useCallback( ( enabled ) => {
		setUploadCheck( ( prev ) => ( prev === null ? prev : enabled ) );
	}, [] );

	// A failure toasts through the shared mutation cache and leaves the row
	// unsaved, so Save stays available for it.
	const saveUploadCheck = useCallback(
		( enabled, onSaved ) =>
			uploadMutation.mutate( enabled, {
				onSuccess: ( data ) => {
					const saved = !! data?.enabled;
					setUploadCheck( saved );
					setUploadPristine( saved );
					onSaved?.();
				},
			} ),
		[ uploadMutation ]
	);

	// A write can still lose the race and be refused with 409 (a scan started
	// between our last status poll and the save). Lock the form immediately and
	// resync status so the warning Alert appears instead of leaving the user on
	// stale, unsaveable edits. That warning is the whole report for this one
	// case, which is why both writes skip the shared error toast for it
	// (`hooks/useScanSettings.js`); any other refusal still toasts.
	const handleWriteError = useCallback(
		( err ) => {
			if ( err?.data?.status === 409 ) {
				setLocked( true );
				setRestoreOpen( false );
				statusQuery.refetch();
			}
			const field = ADVANCED_REFUSALS[ err?.code ];
			if ( field ) {
				setAdvancedRefusal( {
					field,
					value: fieldKey( settings?.advanced?.[ field ] ),
					// `durabl_invalid_signature` names each line it refused.
					lines: Array.isArray( err?.data?.errors )
						? err.data.errors.filter(
								( line ) => 'string' === typeof line
						  )
						: [],
				} );
				focusInvalid();
			}
		},
		[ statusQuery, settings, focusInvalid ]
	);
	const refusal =
		advancedRefusal &&
		advancedRefusal.value ===
			fieldKey( settings?.advanced?.[ advancedRefusal.field ] )
			? advancedRefusal
			: null;

	// `general` never carries a locked check (its value is the mask), and
	// `intent` carries a locked check only when a preset changed it, so a save
	// without a preset leaves every locked option's stored value as it is.
	const handleSave = useCallback( () => {
		if ( ! settings ) {
			return;
		}
		// The settings are not written — unchanged, or refused during a scan —
		// so the check is the whole save and reports it as the settings save does.
		if ( locked || ! settingsDirty ) {
			if ( uploadDirty ) {
				saveUploadCheck( uploadCheck, () =>
					toast.success(
						UPLOAD_ONLY_SAVED[
							settingsDirty ? 'partial' : 'complete'
						]
					)
				);
			}
			return;
		}
		saveMutation.mutate(
			{
				general: unlockedChecks( settings.checks, lockedIds ),
				intent: lockedIntentChanges(
					settings.intent,
					pristine?.intent,
					lockedIds
				),
				schedule: settings.schedule,
				performance: settings.performance,
				advanced: settings.advanced,
			},
			{
				onSuccess: ( updated ) => {
					const normalized = normalizeSettings( updated );
					setSettings( normalized );
					setPristine( normalized );
					if ( uploadDirty ) {
						saveUploadCheck( uploadCheck );
					}
				},
				onError: handleWriteError,
			}
		);
	}, [
		settings,
		pristine,
		locked,
		lockedIds,
		saveMutation,
		handleWriteError,
		settingsDirty,
		uploadDirty,
		uploadCheck,
		saveUploadCheck,
		toast,
	] );

	const handleRestoreDefaults = useCallback(
		() => setRestoreOpen( true ),
		[]
	);

	const confirmRestoreDefaults = useCallback( () => {
		if ( locked ) {
			setRestoreOpen( false );
			return;
		}
		restoreMutation.mutate( undefined, {
			onSuccess: ( updated ) => {
				const normalized = normalizeSettings( updated );
				setSettings( normalized );
				setPristine( normalized );
				// The dialog promises every option on this page back at its
				// default, and the upload check's is off.
				if ( uploadPristine ) {
					saveUploadCheck( false, () => setRestoreOpen( false ) );
					return;
				}
				if ( uploadPristine === false ) {
					setUploadCheck( false );
				}
				setRestoreOpen( false );
			},
			onError: handleWriteError,
		} );
	}, [
		locked,
		restoreMutation,
		handleWriteError,
		uploadPristine,
		saveUploadCheck,
	] );

	const closeRestore = useCallback(
		() => ! saving && setRestoreOpen( false ),
		[ saving ]
	);

	const handleDiscard = useCallback( () => {
		setSettings( pristine );
		setUploadCheck( uploadPristine );
	}, [ pristine, uploadPristine ] );

	useUnsavedForm( 'scan-settings', {
		dirty,
		saving,
		canSave: ! locked || uploadDirty,
		onSave: handleSave,
		onDiscard: handleDiscard,
	} );

	return {
		pageRef,
		settings,
		loading,
		saving,
		locked,
		dirty,
		canSave,
		restoreOpen,
		// The dialog names the upload check only when restoring turns it off.
		restoreTurnsOffUploadCheck: true === uploadPristine,
		// Background monitoring sends files only with Deep File Inspection
		// (`file_inspection`); the preview runs in a full scan.
		remoteMonitoringAvailable:
			fileInspection && !! settings?.checks?.remote_malware_analysis,
		handleCheckChange,
		handlePresetChange,
		handlePerformanceChange,
		handleAdvancedChange,
		// `{ field, lines }`: the Advanced list the server refused, while it
		// still holds what was refused.
		advancedRefusal: refusal
			? { field: refusal.field, lines: refusal.lines }
			: null,
		handleScheduleChange,
		uploadCheck: {
			checked: !! uploadCheck,
			unknown: uploadCheck === null,
			warning: uploadCheckWarning( !! uploadCheck, uploadQuery.data ),
			// Outside the active-scan lock, but held through the whole Save: the
			// value written is the one Save captured, so a tick during the settings
			// write before it would be overwritten by the older answer.
			disabled: saving,
			onChange: handleUploadCheckChange,
			landingRef: uploadLanding.ref,
			landed: uploadLanding.landed,
		},
		handleSave,
		handleDiscard,
		handleRestoreDefaults,
		confirmRestoreDefaults,
		closeRestore,
	};
};
