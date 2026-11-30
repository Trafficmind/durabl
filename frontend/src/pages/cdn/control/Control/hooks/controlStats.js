export const StatKeys = {
	TRACKED: 'tracked',
	PENDING: 'pending',
	SYNCED: 'synced',
	MODIFIED: 'modified',
	FAILED: 'failed',
	DELETED: 'deleted',
	ORIGIN: 'origin',
	STORAGE: 'storage',
};

/**
 * The raw figures behind the Control tiles, in display order.
 *
 * Tracked comes from the plugin's own inventory and excludes deleted files
 * (they have their own tile). Kept on site counts the scripts the push serves
 * from the site on purpose (`origin`), because they load files relative to
 * their own address; they are tracked files, so Tracked includes them. The
 * storage size is the panel's single size figure for the storage
 * (`bytes_total`), `null` while it is unknown so the tile shows a dash instead
 * of a misleading 0 B.
 *
 * @param {?Object} syncStatus `GET cdn/sync-status` payload
 * @param {?Object} storage    `GET cdn/storage` payload
 * @return {Array<{key: string, value: ?number}>} one entry per tile
 */
export const controlStats = ( syncStatus, storage ) => {
	const bytes = storage?.bytes_total;

	return [
		[ StatKeys.TRACKED, syncStatus?.total_files || 0 ],
		[ StatKeys.PENDING, syncStatus?.pending || 0 ],
		[ StatKeys.SYNCED, syncStatus?.synced || 0 ],
		[ StatKeys.MODIFIED, syncStatus?.modified || 0 ],
		[ StatKeys.FAILED, syncStatus?.failed || 0 ],
		[ StatKeys.DELETED, syncStatus?.deleted || 0 ],
		[ StatKeys.ORIGIN, syncStatus?.origin || 0 ],
		[ StatKeys.STORAGE, Number.isFinite( bytes ) ? bytes : null ],
	].map( ( [ key, value ] ) => ( { key, value } ) );
};
