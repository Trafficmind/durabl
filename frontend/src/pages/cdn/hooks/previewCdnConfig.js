/**
 * Sample `getCdnConfig` envelope for a locked CDN → Settings tab: the cadence
 * selects, the file types and the folder scope as the design draws them.
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 * Built once at module load, so the `placeholderData` that serves it settles.
 */
const PREVIEW_CDN_CONFIG = {
	data: {
		auto_sync_enabled: true,
		auto_upload_interval: 3600,
		retransfer_cycle_interval: 900,
		retransfer_cycle_limit: 25,
		file_types: {
			css: true,
			js: true,
			fonts: false,
			images: false,
			documents: true,
		},
		folder_scope: {
			plugin: true,
			core: true,
			theme: true,
			uploads: true,
			content: true,
		},
	},
};

export const buildPreviewCdnConfig = () => PREVIEW_CDN_CONFIG;
