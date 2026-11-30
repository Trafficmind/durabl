/**
 * Why the "Replace links" toggle cannot be switched on. Mirrors the refusals of
 * `PUT /cdn/settings/link-replacement` with `{ enabled: true }`, in the same
 * order: `cdn_storage_missing` (delivery off, or no storage host yet) before
 * `cdn_no_synced_files` (the first push has not finished or not reached every
 * data center yet).
 */
export const LinkReplacementBlocks = {
	DELIVERY_OFF: 'delivery_off',
	FIRST_SYNC: 'first_sync',
};

/**
 * Whether the first complete push has reached the edge, mirroring
 * `CdnSettingsService::links_ready()`: the server's sticky answer, or — before
 * the settings are read again — the polled counts showing nothing `pending`,
 * `modified` or `uploaded` and at least one file `synced`. A `failed` file does
 * not hold it back: it stays on the origin.
 *
 * @param {?Object} settings   `GET /cdn/settings` payload
 * @param {?Object} syncStatus `GET /cdn/files/summary` payload
 * @return {boolean} true when link replacement may be switched on
 */
export const linksReady = ( settings, syncStatus ) => {
	if ( settings?.links_ready ) {
		return true;
	}
	const open =
		( syncStatus?.pending || 0 ) +
		( syncStatus?.modified || 0 ) +
		( syncStatus?.uploaded || 0 );
	return 0 === open && ( syncStatus?.synced || 0 ) > 0;
};

/**
 * The delivery host of the installation's CDN storage. The settings read
 * carries the host stored locally; the storage descriptor's own `host` covers a
 * settings payload without one. No connected domain is involved: the storage is
 * served from its own system host.
 *
 * @param {?Object} settings `GET /cdn/settings` payload
 * @param {?Object} storage  `GET /cdn/storage` payload (`null` without a storage)
 * @return {string} the host, or '' while no storage is provisioned
 */
export const storageHost = ( settings, storage ) =>
	settings?.host || storage?.host || '';

/**
 * @param {Object}  root0
 * @param {boolean} root0.cdnEnabled CDN delivery is on
 * @param {string}  root0.host       the storage host ({@link storageHost})
 * @param {boolean} root0.ready      the first push reached the edge ({@link linksReady})
 * @return {?string} one of {@link LinkReplacementBlocks}, or null when allowed
 */
export const linkReplacementBlock = ( { cdnEnabled, host, ready } ) => {
	if ( ! cdnEnabled || ! host ) {
		return LinkReplacementBlocks.DELIVERY_OFF;
	}
	if ( ! ready ) {
		return LinkReplacementBlocks.FIRST_SYNC;
	}
	return null;
};

/**
 * The block applies to switching link replacement **on** only: switching it
 * off is always accepted by the backend, so a toggle left on is never stranded
 * when delivery is turned off or the storage goes away.
 *
 * @param {Object}  root0
 * @param {boolean} root0.replaceLinks link replacement is on
 * @param {?string} root0.block        {@link linkReplacementBlock}'s answer
 * @return {boolean} true when the toggle must refuse the click
 */
export const linkReplacementLocked = ( { replaceLinks, block } ) =>
	! replaceLinks && null !== block;
