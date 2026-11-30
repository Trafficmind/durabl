import { useState, useEffect, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { wireToForm, formToWire, numbersValid } from './cdnSettingsForm';
import {
	useCdnConfigQuery,
	useSaveCdnConfigMutation,
} from '../../../hooks/useCdnConfigApi';

/**
 * Business hook for the CDN → Settings sub-tab.
 *
 * Wires the tab to the backend config blob (`CdnSettingsService`, option
 * `durabl_cdn_config`): reads it via `useCdnConfigQuery`, holds a local
 * draft the form edits, and persists the whole blob through the tab's
 * "Unsaved changes" bar (`components/UnsavedChanges`). The wire ↔ form mapping
 * is `cdnSettingsForm`. Every field changes runtime behaviour: `fileTypes` /
 * `folderScope` scope the scan + link replacement, the auto-sync cadence drives
 * `CdnAutoSync`'s interval push, and the re-transfer cadence drives its bounded
 * retry of files stuck in `failed`.
 */

// File categories offered under "File types". `key` is the stable identifier the
// backend stores; `label` is display-only.
export const FILE_TYPE_OPTIONS = [
	{ key: 'css', label: __( 'CSS' ) },
	{ key: 'js', label: __( 'JavaScript' ) },
	{ key: 'fonts', label: __( 'Fonts' ) },
	{ key: 'images', label: __( 'Images' ) },
	{ key: 'documents', label: __( 'Documents' ) },
];

// Cadence presets for the auto-sync selects. Values are seconds (intervals) and
// file counts (limit) inside the backend clamp ranges — CdnSettingsService clamps
// the auto-upload interval to [900, 86400]s, the re-transfer interval to
// [60, 86400]s and the limit to [1, 1000], and every value here sits within those
// bounds so the form can never offer an out-of-range choice.
export const INTERVAL_OPTIONS = [
	{ value: 900, label: __( '15 minutes' ) },
	{ value: 1800, label: __( '30 minutes' ) },
	{ value: 3600, label: __( '1 hour' ) },
	{ value: 21600, label: __( '6 hours' ) },
	{ value: 43200, label: __( '12 hours' ) },
	{ value: 86400, label: __( '24 hours' ) },
];

// Each auto-sync tick walks the whole site tree, so the auto-upload interval
// starts at 15 minutes; the re-transfer cycle only retries failed files.
export const RETRANSFER_INTERVAL_OPTIONS = [
	{ value: 60, label: __( '1 minute' ) },
	{ value: 300, label: __( '5 minutes' ) },
	...INTERVAL_OPTIONS,
];

export const LIMIT_OPTIONS = [
	{ value: 10, label: __( '10 files' ) },
	{ value: 25, label: __( '25 files' ) },
	{ value: 50, label: __( '50 files' ) },
	{ value: 100, label: __( '100 files' ) },
	{ value: 250, label: __( '250 files' ) },
	{ value: 500, label: __( '500 files' ) },
	{ value: 1000, label: __( '1000 files' ) },
];

// Folders the sync is allowed to walk. Keyed by the same source categories the
// Control-tab "Tracked Files" chips break down by (CdnFile SOURCE_* — the labels
// mirror those chips), so the two screens name the same things.
export const FOLDER_SCOPE_OPTIONS = [
	{
		key: 'plugin',
		title: __( 'Plugins' ),
		description: __( 'Front-end assets provided by installed plugins' ),
	},
	{
		key: 'core',
		title: __( 'WordPress core' ),
		description: __(
			'WordPress core scripts, stylesheets and fonts (wp-includes)'
		),
	},
	{
		key: 'theme',
		title: __( 'Themes' ),
		description: __(
			'Assets from all installed themes, including inactive themes'
		),
	},
	{
		key: 'uploads',
		title: __( 'Uploads' ),
		description: __( 'Media library files in wp-content/uploads' ),
	},
	{
		key: 'content',
		title: __( 'Other wp-content files' ),
		description: __(
			'Other files in wp-content, including must-use plugins. Cache folders and private downloads are excluded.'
		),
	},
];

export const useCdnSettings = () => {
	const { data, isLoading, isError } = useCdnConfigQuery();
	const saveMutation = useSaveCdnConfigMutation();

	// The form never edits what it has not read. A failed read leaves `isLoading`
	// false with `data` undefined, so `wireToForm` hands back DEFAULT_FORM — and
	// `PUT /cdn/config` replaces the whole blob, so saving those defaults would
	// overwrite the real `file_types` / `folder_scope` with everything switched on
	// and re-scope the single install-wide walk they bound. Hence a third state:
	// not loaded is neither "loading" nor a confirmed configuration.
	const ready = undefined !== data?.data;

	const serverForm = useMemo( () => wireToForm( data?.data ), [ data ] );

	const [ form, setForm ] = useState( serverForm );

	// Reseed the draft whenever a fresh server config arrives (initial load, or a
	// save echoing back the normalised blob). Keyed on the serialised snapshot so
	// an unchanged refetch doesn't clobber in-flight edits.
	const serverKey = JSON.stringify( serverForm );
	useEffect( () => {
		setForm( serverForm );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ serverKey ] );

	// Every edit goes through this. The screen disables its controls until the
	// config lands; this is the backstop behind that, so no draft can diverge from
	// a snapshot that was never read.
	const edit = ( next ) => {
		if ( ready ) {
			setForm( next );
		}
	};

	const toggleAutoSync = () =>
		edit( ( prev ) => ( {
			...prev,
			autoSyncEnabled: ! prev.autoSyncEnabled,
		} ) );

	// Cadence selects — the Select component hands back the chosen value directly
	// (already one of the in-range presets), so just store it as a number.
	const setChoice = ( key ) => ( value ) =>
		edit( ( prev ) => ( { ...prev, [ key ]: Number( value ) } ) );

	const toggleFileType = ( key ) =>
		edit( ( prev ) => ( {
			...prev,
			fileTypes: { ...prev.fileTypes, [ key ]: ! prev.fileTypes[ key ] },
		} ) );

	const toggleFolder = ( key ) =>
		edit( ( prev ) => ( {
			...prev,
			folderScope: {
				...prev.folderScope,
				[ key ]: ! prev.folderScope[ key ],
			},
		} ) );

	const canSave = ready && numbersValid( form );

	// The bar awaits the save, and calls it on a draft it cannot send too; this
	// form has no field errors to show, so the guard just keeps it off the wire.
	const handleSave = () =>
		canSave
			? saveMutation.mutateAsync( formToWire( form ) )
			: Promise.resolve();

	useUnsavedForm( 'cdn-settings', {
		dirty: JSON.stringify( form ) !== serverKey,
		saving: saveMutation.isPending,
		canSave,
		onSave: handleSave,
		onDiscard: () => setForm( serverForm ),
	} );

	return {
		form,
		setChoice,
		toggleAutoSync,
		toggleFileType,
		toggleFolder,
		// False while the config is being read *and* after a read that failed — the
		// screen gates its controls on this, not on `isLoading` alone.
		ready,
		isError,
		// Stands in for a select's value while there is none to show.
		placeholder: loadPlaceholder( isError, isLoading ),
	};
};
