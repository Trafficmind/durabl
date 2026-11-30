/**
 * Scan Results areas — the tiles above the table. `component` is the
 * ScanIssue::COMPONENT_* value the backend files a finding under; `inventory`
 * names the list in GET /scanner/inventory a plugin or theme area renders.
 * No area selected is "all".
 */
export const SCAN_AREA = {
	ALL: 'all',
	CORE: 'core',
	PHP: 'php',
	PLUGINS: 'plugins',
	THEMES: 'themes',
};

export const SCAN_AREA_META = {
	[ SCAN_AREA.CORE ]: { component: 'core', inventory: null },
	[ SCAN_AREA.PHP ]: { component: 'php', inventory: null },
	[ SCAN_AREA.PLUGINS ]: { component: 'plugin', inventory: 'plugins' },
	[ SCAN_AREA.THEMES ]: { component: 'theme', inventory: 'themes' },
};

/**
 * The open findings across every area, optionally of one severity — the figure the
 * Scan Results list totals, read from the per-area counts instead of a second request.
 *
 * @param {?Object} counts   `counts_by_component`: area → `{ total, critical, high, medium, low }`.
 * @param {string}  severity A severity, or empty for all of them.
 * @return {number} The count.
 */
export const countFindings = ( counts, severity = '' ) =>
	Object.values( counts ?? {} ).reduce(
		( sum, area ) => sum + ( area?.[ severity || 'total' ] ?? 0 ),
		0
	);
