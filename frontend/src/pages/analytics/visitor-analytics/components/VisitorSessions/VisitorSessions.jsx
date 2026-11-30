import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { HeaderSelect } from 'components/HeaderSelect';
import { canManageNetwork } from 'lib/networkScope';
import { DataCollectionToggle } from '../DataCollectionToggle';
import { useVisitorSessions } from './hooks/useVisitorSessions';

import styles from './styles.module.css';

// Figma 8807:103700: the 241px plot, 12px gap and 15px axis row (the
// placeholder takes the same height, so the card does not jump when data
// arrives).
const CHART_HEIGHT = 268;

/**
 * Visitor Sessions (Figma): session trends over time, grouped by a selectable
 * traffic dimension — the visitor-analytics twin of Traffic Distribution.
 *
 * The "Data Collection" consent keeps its place in this header, but only on a screen that
 * manages the network: the flag is one answer for the installation and both verbs of its
 * route demand `manage_network_options`, while Analytics is a page a blog administrator has
 * too. {@see DataCollectionToggle} owns the query, so gating its mount here is also what
 * keeps that request off a subsite screen.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  root0.title            section title (reflects the selected KPI)
 * @param {string}  root0.subtitle         section subtitle (reflects the selected KPI)
 * @param {string}  root0.emptyTitle       empty-state headline (reflects the selected KPI)
 * @param {string}  root0.emptyDescription empty-state supporting line
 * @param {string}  root0.metric           'visits' | 'page_views' | 'page_load_time'
 * @param {boolean} root0.isInitialized
 */
export const VisitorSessions = ( {
	period,
	title = __( 'Visitor sessions' ),
	subtitle = __( 'Track visitor sessions by the selected category' ),
	emptyTitle = __( 'No visitor data yet' ),
	emptyDescription = __(
		'Visitor activity will appear here once your site receives traffic'
	),
	metric = 'visits',
	isInitialized = true,
} ) => {
	const {
		unavailable,
		dimension,
		setDimension,
		dimensionOptions,
		areaData,
		seriesKeys,
		colorByLabel,
		getSeriesName,
		formatterType,
		legend,
		isEmpty,
	} = useVisitorSessions( { period, metric, isInitialized } );

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ title }
			subtitle={ subtitle }
			headClassName={ styles.head }
			actionsClassName={ styles.headerActions }
			persistentActions={
				<div className={ styles.actions }>
					{ canManageNetwork() && <DataCollectionToggle /> }
					{ canManageNetwork() && dimensionOptions.length > 0 && (
						<span className={ styles.divider } aria-hidden="true" />
					) }
					{ dimensionOptions.length > 0 && (
						<HeaderSelect
							options={ dimensionOptions }
							value={ dimension }
							onChange={ setDimension }
						/>
					) }
				</div>
			}
			// The hook's `label` is the stacked legend's `text`.
			legend={ legend.map( ( item ) => ( {
				key: item.key,
				color: item.color,
				text: item.label ?? item.text,
				value: item.value,
				count: item.count,
			} ) ) }
			isEmpty={ isEmpty }
			emptyTitle={ emptyTitle }
			emptyDescription={ emptyDescription }
			height={ CHART_HEIGHT }
			data={ areaData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				getTooltipName: getSeriesName,
				formatterType,
			} }
		/>
	);
};
