/**
 * Whether Site hardening's "Disable XML-RPC" supersedes this tab's XML-RPC
 * switches, and where it is turned off. The General and two-factor answers
 * carry `xmlrpc_disabled` (`XmlrpcPolicy` state `off`); the switches stay
 * editable and are enforced on their own, for any XML-RPC sign-in another
 * plugin keeps available.
 *
 * @param {Object}  [answer]      the General or two-factor answer
 * @param {?string} [settingsUrl] `window.durabl.adminUrls.settings`
 * @return {{superseded: boolean, href: ?string}} the override, and the link to
 *   Settings → Site hardening (null without a Settings page URL)
 */
export const xmlrpcOverride = ( answer, settingsUrl ) => {
	const superseded = true === answer?.xmlrpc_disabled;
	if ( ! superseded || ! settingsUrl ) {
		return { superseded, href: null };
	}
	const url = new URL( settingsUrl, window.location.href );
	url.searchParams.set( 'subpage', 'hardening' );

	return { superseded, href: url.toString() };
};
