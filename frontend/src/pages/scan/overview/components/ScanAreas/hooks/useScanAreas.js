import { __, _n, sprintf } from 'lib/i18n';
import {
	useScanAreaCounts,
	useScanInventory,
} from '../../../../hooks/useScanApi';
import { SEVERITY_META, SEVERITY_ORDER } from '../../../../constants';
import { SCAN_AREA, SCAN_AREA_META } from '../../../../scanAreas';
import { useInstallUpdates } from '../../../hooks/useInstallUpdates';

const EMPTY_COUNTS = { total: 0, critical: 0, high: 0, medium: 0, low: 0 };

// The open findings of every area summed: what "all" shows.
const sumCounts = ( counts ) =>
	Object.values( counts ?? {} ).reduce(
		( sum, area ) => {
			Object.keys( sum ).forEach( ( key ) => {
				sum[ key ] += area?.[ key ] ?? 0;
			} );
			return sum;
		},
		{ ...EMPTY_COUNTS }
	);

// The count pill's colour (Figma): its most serious open finding's, the
// severity badges' own, or green for an area with none.
const countTone = ( area ) =>
	area?.total
		? SEVERITY_META[
				SEVERITY_ORDER.find( ( severity ) => area[ severity ] > 0 )
		  ]?.tone ?? null
		: 'clean';

const pendingItems = ( items ) =>
	( items ?? [] ).filter( ( item ) => item.installed && item.update_version );

// Durabl needs its update counted but is not installable from here
// (`updatable: false`, refused by the route).
const installableKeys = ( pending, key ) =>
	pending
		.filter( ( item ) => item.updatable !== false )
		.map( ( item ) => item[ key ] );

/**
 * Results by area: the four tiles (each with its open-finding count, the one
 * selected filtering Scan Results) and the strip under them, which names the
 * selected area — WordPress or PHP with its version, the plugin or theme
 * count with how many need updates — its findings by severity, and the
 * update it can install.
 *
 * A running scan writes its findings chunk by chunk, so the counts are re-read
 * at the scan's cadence while it runs, and an area with none found so far has
 * no clean tone yet. The counts take in the background-monitoring findings too,
 * so they are read without a run as well.
 *
 * @param {Object}   root0
 * @param {?Object}  root0.currentRun     The run the page shows.
 * @param {boolean}  root0.noRun          Status loaded and no scan has run yet.
 * @param {string}   root0.area           The selected SCAN_AREA.
 * @param {Function} root0.onSelect       Selects an area.
 * @param {boolean}  root0.scanActive
 * @param {boolean}  root0.showComponents The plugin / theme list is shown.
 */
export const useScanAreas = ( {
	currentRun,
	noRun,
	area,
	onSelect,
	scanActive,
	showComponents = false,
} ) => {
	const runId = currentRun?.id ?? null;
	const countsQuery = useScanAreaCounts( {
		runId,
		enabled: runId !== null || noRun,
		scanActive,
	} );
	// Waits for the run like the counts: read before it, the inventory was read
	// once without `run_id` and again with it on every page load (TM-3376). This
	// observer holds the inventory's one timer, at the scan's cadence only while
	// the plugin / theme list that shows the scan's progress is on screen.
	const inventoryQuery = useScanInventory( {
		runId,
		enabled: runId !== null || noRun,
		scanActive: scanActive && showComponents,
	} );
	const { install, pendingKey } = useInstallUpdates();

	const counts = countsQuery.data ?? null;
	const inventory = inventoryQuery.data ?? null;
	const meta = SCAN_AREA_META[ area ] ?? null;
	const shown = meta
		? counts?.[ meta.component ] ?? EMPTY_COUNTS
		: sumCounts( counts );

	const tiles = Object.keys( SCAN_AREA_META ).map( ( key ) => {
		const areaCounts = counts?.[ SCAN_AREA_META[ key ].component ];

		return {
			key,
			count: areaCounts?.total,
			countTone:
				scanActive && ! areaCounts?.total
					? null
					: countTone( areaCounts ),
			selected: key === area,
		};
	} );

	const legend = SEVERITY_ORDER.map( ( severity ) => ( {
		severity,
		text: sprintf(
			/* translators: 1: number of findings, 2: severity label */
			__( '%1$d %2$s' ),
			shown[ severity ] ?? 0,
			SEVERITY_META[ severity ].label
		),
	} ) );

	// What this account may install: the buttons follow it, the counts do not.
	const canUpdate = inventory?.can_update ?? {};
	const coreVersion = inventory?.core?.version ?? '';
	const coreUpdate = inventory?.core?.update_version ?? null;
	const plugins = inventory?.plugins ?? [];
	const themes = inventory?.themes ?? [];
	const pluginsPending = pendingItems( plugins );
	const themesPending = pendingItems( themes );
	const pluginUpdates = installableKeys( pluginsPending, 'file' );
	const themeUpdates = installableKeys( themesPending, 'slug' );
	const installedPlugins = plugins.filter( ( p ) => p.installed ).length;
	const installedThemes = themes.filter( ( t ) => t.installed ).length;

	const titles = {
		[ SCAN_AREA.ALL ]: sprintf(
			/* translators: %d: number of open findings */
			_n( '%d finding', '%d findings', shown.total ),
			shown.total
		),
		[ SCAN_AREA.CORE ]: sprintf(
			/* translators: %s: installed WordPress version */
			__( 'WordPress %s' ),
			coreVersion
		),
		[ SCAN_AREA.PHP ]: sprintf(
			/* translators: %s: running PHP version */
			__( 'PHP %s' ),
			inventory?.php?.version ?? ''
		),
		[ SCAN_AREA.PLUGINS ]: sprintf(
			/* translators: %d: number of installed plugins */
			_n( '%d plugin', '%d plugins', installedPlugins ),
			installedPlugins
		),
		[ SCAN_AREA.THEMES ]: sprintf(
			/* translators: %d: number of installed themes */
			_n( '%d theme', '%d themes', installedThemes ),
			installedThemes
		),
	};

	const coreAvailable = sprintf(
		/* translators: %s: WordPress version on offer */
		__( '%s available' ),
		coreUpdate ?? ''
	);
	const pluginsNeed = sprintf(
		/* translators: %d: number of plugins with an update on offer */
		_n( '%d needs an update', '%d need updates', pluginsPending.length ),
		pluginsPending.length
	);
	const themesNeed = sprintf(
		/* translators: %d: number of themes with an update on offer */
		_n( '%d needs an update', '%d need updates', themesPending.length ),
		themesPending.length
	);
	const subtitles = {
		[ SCAN_AREA.CORE ]: coreUpdate ? coreAvailable : null,
		[ SCAN_AREA.PLUGINS ]: pluginsPending.length ? pluginsNeed : null,
		[ SCAN_AREA.THEMES ]: themesPending.length ? themesNeed : null,
	};

	const updateWordPress = __( 'Update WordPress' );
	const updatePlugins = sprintf(
		/* translators: %d: number of plugins to update */
		_n( 'Update %d plugin', 'Update %d plugins', pluginUpdates.length ),
		pluginUpdates.length
	);
	const updateThemes = sprintf(
		/* translators: %d: number of themes to update */
		_n( 'Update %d theme', 'Update %d themes', themeUpdates.length ),
		themeUpdates.length
	);
	const actions = {
		[ SCAN_AREA.CORE ]: canUpdate.core &&
			coreUpdate && {
				label: updateWordPress,
				busy: pendingKey === 'core:*',
				onClick: () => install( 'core' ),
			},
		[ SCAN_AREA.PLUGINS ]: canUpdate.plugin &&
			pluginUpdates.length > 0 && {
				label: updatePlugins,
				busy: pendingKey === 'plugin:*',
				onClick: () => install( 'plugin', pluginUpdates ),
			},
		[ SCAN_AREA.THEMES ]: canUpdate.theme &&
			themeUpdates.length > 0 && {
				label: updateThemes,
				busy: pendingKey === 'theme:*',
				onClick: () => install( 'theme', themeUpdates ),
			},
	};

	return {
		tiles,
		// The legend speaks once there are counts to give: a run's, or the
		// background findings' alone before the first scan.
		hasRun: currentRun !== null || counts !== null,
		title: titles[ area ] ?? titles[ SCAN_AREA.ALL ],
		subtitle: subtitles[ area ] ?? null,
		legend,
		action: actions[ area ] || null,
		// An install during a scan replaces files the run is hashing.
		updateDisabled: pendingKey !== null || scanActive,
		updateHint: scanActive
			? __( 'Available when the scan finishes' )
			: null,
		handleSelect: ( key ) => onSelect( key === area ? SCAN_AREA.ALL : key ),
	};
};
