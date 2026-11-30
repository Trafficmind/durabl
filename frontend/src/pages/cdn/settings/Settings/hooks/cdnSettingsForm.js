/**
 * Pure wire ↔ form mapping for the CDN → Settings tab, kept out of the business
 * hook so the one thing worth getting right here is testable without rendering:
 * `PUT /cdn/config` replaces the whole blob, so what `formToWire` emits is the
 * configuration, not a patch of it.
 *
 * Wire keys are snake_case (see `CdnSettingsService`); the form shape is
 * camelCase.
 */

// Shape the form renders before the server config lands. Mirrors the backend
// defaults (CdnSettingsService::default_config) so the first paint matches. It is
// something to paint, never something to send — the hook's `ready` flag is what
// keeps it off the wire.
export const DEFAULT_FORM = {
	autoSyncEnabled: true,
	autoUploadInterval: 3600,
	retransferCycleInterval: 900,
	retransferCycleLimit: 25,
	fileTypes: {
		css: true,
		js: true,
		fonts: true,
		images: true,
		documents: true,
	},
	folderScope: {
		plugin: true,
		core: true,
		theme: true,
		uploads: true,
		content: false,
	},
};

export const wireToForm = ( config ) => {
	if ( ! config ) {
		return DEFAULT_FORM;
	}
	// A category the stored blob omits is off, never the default's "on": the
	// backend normalises what it holds, so an absent key is an answer.
	const fileTypes = config.file_types ?? {};
	const folderScope = config.folder_scope ?? {};
	return {
		autoSyncEnabled: !! config.auto_sync_enabled,
		autoUploadInterval: Number( config.auto_upload_interval ?? 0 ),
		retransferCycleInterval: Number(
			config.retransfer_cycle_interval ?? 0
		),
		retransferCycleLimit: Number( config.retransfer_cycle_limit ?? 0 ),
		fileTypes: {
			css: !! fileTypes.css,
			js: !! fileTypes.js,
			fonts: !! fileTypes.fonts,
			images: !! fileTypes.images,
			documents: !! fileTypes.documents,
		},
		folderScope: {
			plugin: !! folderScope.plugin,
			core: !! folderScope.core,
			theme: !! folderScope.theme,
			uploads: !! folderScope.uploads,
			content: !! folderScope.content,
		},
	};
};

export const formToWire = ( form ) => ( {
	auto_sync_enabled: form.autoSyncEnabled,
	auto_upload_interval: Number( form.autoUploadInterval ),
	retransfer_cycle_interval: Number( form.retransferCycleInterval ),
	retransfer_cycle_limit: Number( form.retransferCycleLimit ),
	file_types: {
		css: form.fileTypes.css,
		js: form.fileTypes.js,
		fonts: form.fileTypes.fonts,
		images: form.fileTypes.images,
		documents: form.fileTypes.documents,
	},
	folder_scope: {
		plugin: form.folderScope.plugin,
		core: form.folderScope.core,
		theme: form.folderScope.theme,
		uploads: form.folderScope.uploads,
		content: form.folderScope.content,
	},
} );

// A number field is valid once it holds a positive integer (the backend clamps
// the exact bounds; the form only blocks empty / non-positive entries).
const isPositive = ( value ) => '' !== value && Number( value ) > 0;

export const numbersValid = ( form ) =>
	isPositive( form.autoUploadInterval ) &&
	isPositive( form.retransferCycleInterval ) &&
	isPositive( form.retransferCycleLimit );
