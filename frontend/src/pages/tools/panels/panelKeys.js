// The header's floating tools (Tools design): several may be open at once.
export const PANELS = {
	WHOIS: 'whois',
	PASSWORD: 'password',
	MAINTENANCE: 'maintenance',
};

/**
 * A floating panel's element id, which the header button opening it names in
 * `aria-controls` (`ToolPanel` finds its button by it).
 *
 * @param {string} key a `PANELS` key
 * @return {string} the id
 */
export const panelId = ( key ) => `tm-${ key }-panel`;
