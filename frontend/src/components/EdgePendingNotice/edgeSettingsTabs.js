/**
 * The tabs that write the edge zone, per page — where `EdgePendingNotice` is
 * mounted (TM-2909). Named rather than derived (`!== 'overview'`), so a report
 * tab added later, or a tab key the page does not know, never carries a notice
 * about settings it does not hold. `null` means every tab: the whole SSL/TLS page
 * is the zone's settings. Crawl Control has no entry: its Settings tab holds the
 * blocked crawler response, which the local firewall applies before proxy too
 * (TM-2942).
 */
export const EDGE_SETTINGS_TABS = {
	sslTls: null,
	caching: [ 'configuration', 'rules' ],
	aiBotDetection: [ 'settings' ],
};

/**
 * Whether a page mounts the edge-settings notice: only while it is unlocked (a
 * locked page writes nothing) and only on a tab that writes the zone. Whether
 * the notice then says anything is `edgeSettingsNotice()`'s answer.
 *
 * @param {string}  page              A key of `EDGE_SETTINGS_TABS`.
 * @param {Object}  state
 * @param {boolean} state.unlocked    The page gate is open.
 * @param {string}  [state.activeTab] The tab on screen.
 * @return {boolean} Mount the notice.
 */
export const showsEdgePendingNotice = ( page, { unlocked, activeTab } ) => {
	if ( ! unlocked || ! ( page in EDGE_SETTINGS_TABS ) ) {
		return false;
	}

	const tabs = EDGE_SETTINGS_TABS[ page ];

	return null === tabs || tabs.includes( activeTab );
};
