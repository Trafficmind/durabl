/**
 * The installation's connection state, as `TrafficmindService::status()` resolves
 * it (`TrafficmindService::STATE_*`). The backend has already applied the
 * precedence between the signals, so a screen reads `state` and never re-derives
 * it from the raw flags.
 */
export const InstallationState = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	RECONNECT_REQUIRED: 'reconnect_required',
	DOMAIN_CONFLICT: 'domain_conflict',
	SUSPICIOUS: 'suspicious',
};

/**
 * Whether the installation holds a connection, read off the status once it has
 * loaded and off the licence bootstrap before that.
 *
 * @param {Object} root0
 * @param {Object} [root0.status]  `installationStatus` payload.
 * @param {Object} [root0.license] `license` payload.
 * @return {boolean} Connected.
 */
export const isConnected = ( { status, license } ) =>
	Boolean( status?.connected ?? license?.has_installation_token );

/**
 * Whether a connected installation can no longer use its connection — the token
 * was rejected, or the panel flagged a domain conflict or suspicious activity.
 * Connecting again is the fix, so every account control offers Connect then.
 * Under a domain conflict ({@link hasDomainConflict}) it is Disconnect instead.
 *
 * @param {Object} root0
 * @param {Object} [root0.status]  `installationStatus` payload.
 * @param {Object} [root0.license] `license` payload.
 * @return {boolean} Reconnect needed.
 */
export const needsReconnect = ( { status, license } ) => {
	if ( ! isConnected( { status, license } ) ) {
		return false;
	}

	return status?.state
		? InstallationState.CONNECTED !== status.state
		: Boolean( license?.reconnect_required );
};

/**
 * Whether a connected site may be a copy of the connected site, such as a
 * staging clone of its database, as the server decides it (`may_be_copy`,
 * `InstallationTokenState::ownership_unproven()`): it runs under another
 * address than the one its token was issued to, or no address is recorded
 * at all to tell a copy apart. A disconnect, an
 * unlink or a subscription change from a copy would act on the original, so
 * the server refuses them and the connection recovery form
 * ({@link connectionRecoveryUrl}) is the way on.
 *
 * @param {Object} root0
 * @param {Object} [root0.status] `installationStatus` payload.
 * @return {boolean} Possibly a copy.
 */
export const isCopy = ( { status } ) =>
	Boolean( status?.connected ) && true === status?.may_be_copy;

/**
 * Whether the panel flagged a connected installation with a domain conflict on
 * the site its token was issued to. Reconnecting under the same account changes
 * nothing there and another account is refused while the token is live, so
 * Disconnect is the way out. Not on a copy ({@link isCopy}), whose disconnect
 * would disconnect the original. Suspicious activity is not either: only the
 * panel's support clears it, and a disconnect would drop the subscription seat
 * and the zone link and leave the flag in place.
 *
 * @param {Object} root0
 * @param {Object} [root0.status] `installationStatus` payload.
 * @return {boolean} Domain conflict, Disconnect offered.
 */
export const hasDomainConflict = ( { status } ) =>
	Boolean( status?.connected ) &&
	InstallationState.DOMAIN_CONFLICT === status?.state &&
	! isCopy( { status } );

/**
 * Whether the account, domain and subscription teardown controls may be
 * offered: the connection is known to belong to this site. While the status
 * has not loaded the answer is no, since it may yet name a copy
 * ({@link isCopy}); the server refuses those routes on a copy either way.
 *
 * @param {Object} root0
 * @param {Object} [root0.status] `installationStatus` payload.
 * @return {boolean} Destructive account actions allowed.
 */
export const ownsConnection = ( { status } ) =>
	Boolean( status?.connected ) && true !== status?.may_be_copy;

/**
 * Where a possible copy goes instead of a destructive action: the native
 * confirmation form in Settings, which works without Site Health and without
 * Heartbeat (`adminUrls.connectionRecovery`).
 *
 * @return {string} Server-built recovery URL.
 */
export const connectionRecoveryUrl = () => {
	const urls = window.durabl?.adminUrls ?? {};
	return (
		urls.connectionRecovery ??
		urls.settings ??
		'admin.php?page=durabl-settings'
	);
};

/**
 * Where a rejected token is fixed: Settings' account connection
 * (`#connection`), which opens General and lands on the activation banner's
 * Connect step. Every purchase offer leads here instead of to Plans while the
 * panel rejects the token ({@link needsReconnect}).
 *
 * @return {string} Server-built Settings URL with the connection anchor.
 */
export const reconnectUrl = () =>
	`${
		window.durabl?.adminUrls?.settings ?? 'admin.php?page=durabl-settings'
	}#connection`;

/**
 * A disconnect the panel did not confirm, as the server reports it
 * (`pending_revoke`, `PendingRevoke::summary()`): the site is disconnected here
 * while the panel may still hold the installation token. `canRetry` while the
 * site still holds the token to repeat the call with; `gaveUp` once it stopped
 * trying and dropped it.
 *
 * @param {Object} root0
 * @param {Object} [root0.status] `installationStatus` payload.
 * @return {{canRetry: boolean, gaveUp: boolean}|null} null when nothing waits.
 */
export const pendingDisconnect = ( { status } ) => {
	const pending = status?.pending_revoke;
	if ( ! pending?.pending ) {
		return null;
	}

	return {
		canRetry: Boolean( pending.can_retry ),
		gaveUp: Boolean( pending.gave_up ),
	};
};
