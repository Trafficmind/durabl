import { __ } from 'lib/i18n';
import {
	CpuIcon,
	LayoutDashboardIcon,
	PhpLogoIcon,
	PlugIcon,
	UpdateRefreshIcon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { SCAN_AREA } from '../../../scanAreas';
import { ScanComponentList } from '../ScanComponentList';
import { useScanAreas } from './hooks/useScanAreas';
import styles from '../../../scan.module.css';

const AREA_VIEW = {
	[ SCAN_AREA.CORE ]: {
		label: __( 'Core' ),
		icon: <CpuIcon size={ 20 } strokeWidth={ 1.92 } />,
	},
	[ SCAN_AREA.PHP ]: {
		label: __( 'PHP' ),
		icon: <PhpLogoIcon width={ 26 } height={ 13 } />,
		tone: 'php',
	},
	[ SCAN_AREA.PLUGINS ]: {
		label: __( 'Plugins' ),
		icon: <PlugIcon size={ 20 } strokeWidth={ 1.92 } />,
	},
	[ SCAN_AREA.THEMES ]: {
		label: __( 'Themes' ),
		icon: <LayoutDashboardIcon size={ 20 } strokeWidth={ 1.92 } />,
	},
};

/**
 * Results by area (Figma 10595:71070 + 10595:71131): the four area tiles —
 * each counting its open findings, the selected one filtering Scan Results —
 * the summary strip under them with the selected area's update action, and,
 * for the plugin and theme areas, the list of every installed component.
 *
 * @param {Object}   root0
 * @param {?Object}  root0.currentRun     The run the page shows.
 * @param {boolean}  root0.noRun          Status loaded and no scan has run yet.
 * @param {string}   root0.area           The selected area.
 * @param {Function} root0.onSelect       Selects an area.
 * @param {boolean}  root0.scanActive
 * @param {boolean}  root0.showComponents Render the plugin / theme list.
 * @param {Function} root0.onAction       A finding row's action.
 * @param {Function} root0.onIgnore       Ignores one finding.
 * @param {Node}     [root0.children]     Drawn between the summary strip and
 *                                        the component list (the results tabs).
 */
export const ScanAreas = ( {
	currentRun,
	noRun,
	area,
	onSelect,
	scanActive,
	showComponents,
	onAction,
	onIgnore,
	children,
} ) => {
	const {
		tiles,
		hasRun,
		title,
		subtitle,
		legend,
		action,
		updateDisabled,
		updateHint,
		handleSelect,
	} = useScanAreas( {
		currentRun,
		noRun,
		area,
		onSelect,
		scanActive,
		showComponents,
	} );

	return (
		<>
			<div className={ styles.areaTiles }>
				{ tiles.map( ( tile ) => (
					<button
						type="button"
						key={ tile.key }
						className={ `${ styles.areaTile } ${
							tile.selected ? styles.areaTileSelected : ''
						}` }
						aria-pressed={ tile.selected }
						onClick={ () => handleSelect( tile.key ) }
					>
						<span
							className={ styles.areaIcon }
							data-tone={ AREA_VIEW[ tile.key ].tone }
						>
							{ AREA_VIEW[ tile.key ].icon }
						</span>
						<span className={ styles.areaLabel }>
							{ AREA_VIEW[ tile.key ].label }
							{ tile.count !== undefined && (
								<span
									className={ `${ styles.areaCount } ${
										styles[ tile.countTone ] ?? ''
									}` }
									data-wide={
										String( tile.count ).length > 1
									}
								>
									{ tile.count }
								</span>
							) }
						</span>
					</button>
				) ) }
			</div>

			<div className={ styles.areaSummary }>
				<div className={ styles.areaSummaryText }>
					<div className={ styles.areaSummaryHead }>
						<span className={ styles.areaSummaryTitle }>
							{ title }
						</span>
						{ subtitle && (
							<span className={ styles.areaSummarySub }>
								{ subtitle }
							</span>
						) }
					</div>
					{ hasRun && (
						<ul className={ styles.areaLegend }>
							{ legend.map( ( item ) => (
								<li key={ item.severity }>
									<span
										className={ styles.areaDot }
										data-severity={ item.severity }
									/>
									{ item.text }
								</li>
							) ) }
						</ul>
					) }
				</div>
				{ action && (
					<span
						className={ styles.updateHint }
						title={ updateHint ?? undefined }
					>
						<Button
							variant="primary"
							icon={ <UpdateRefreshIcon /> }
							onClick={ action.onClick }
							disabled={ updateDisabled }
							loading={ action.busy }
						>
							{ action.label }
						</Button>
					</span>
				) }
			</div>

			{ children }

			{ showComponents && (
				<ScanComponentList
					currentRun={ currentRun }
					area={ area }
					scanActive={ scanActive }
					onAction={ onAction }
					onIgnore={ onIgnore }
				/>
			) }
		</>
	);
};
