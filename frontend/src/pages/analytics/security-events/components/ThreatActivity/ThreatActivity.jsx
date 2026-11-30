import { Fragment } from '@wordpress/element';
import classNames from 'classnames';
import { _n, __, sprintf } from 'lib/i18n';
import { AreaChartCard } from 'components/AreaChartCard';
import { ChartTooltip } from 'components/ChartTooltip';
import { Dropdown } from 'components/Dropdown';
import { CheckboxCheckIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useThreatActivity } from './hooks/useThreatActivity';
import styles from './styles.module.css';

// Figma 8807:101660: the 241px plot, 12px gap and 15px axis row (the
// placeholder takes the same height, so the card does not jump when data
// arrives).
const CHART_HEIGHT = 268;

/**
 * One series toggle: an accent box with a white check while it is on, an
 * outlined one while it is off (Figma 8807:101841), then the series name.
 * @param {Object}   root0
 * @param {Object}   root0.item     `{ key, label, color }`
 * @param {boolean}  root0.checked  series shown on the chart
 * @param {Function} root0.onToggle called with the series key
 */
const SeriesCheckbox = ( { item, checked, onToggle } ) => (
	<button
		type="button"
		className={ styles.legendItem }
		aria-pressed={ checked }
		onClick={ () => onToggle( item.key ) }
	>
		<span
			className={ classNames(
				styles.checkbox,
				checked && styles.checkboxActive
			) }
		>
			{ checked && <CheckboxCheckIcon /> }
		</span>
		<TruncatedLabel
			bare
			className={ styles.legendLabel }
			text={ item.label }
		/>
	</button>
);

/**
 * Threat Activity (Figma): threats detected over time as an area chart. The
 * header's checkboxes toggle each series — the first few in the header,
 * the rest behind "+N More"; the stacked legend under the
 * divider names the visible ones with their totals.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const ThreatActivity = ( { period } ) => {
	const {
		unavailable,
		legend,
		data,
		visibleKeys,
		colorByLabel,
		nameByKey,
		hidden,
		toggle,
		hasData,
		series,
		headerSeries,
		moreSeries,
		headerRowRef,
		headerCopyRef,
		measuringHeader,
	} = useThreatActivity( { period } );

	const renderTooltip = ( { active, payload, label } ) => {
		if ( ! active || ! payload?.length ) {
			return null;
		}
		return (
			<ChartTooltip
				title={ label }
				mutedTitle
				rows={ payload.map( ( entry ) => ( {
					color: colorByLabel[ entry.dataKey ] ?? entry.color,
					text: `${ nameByKey[ entry.dataKey ] ?? entry.dataKey } ${
						entry.value
					}`,
				} ) ) }
			/>
		);
	};

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ __( 'Threat activity' ) }
			subtitle={ __( 'Track detected threats over time' ) }
			headClassName={ styles.head }
			actionsClassName={ styles.headerActions }
			persistentActions={
				<div ref={ headerRowRef } className={ styles.legend }>
					{ headerSeries.map( ( item, i ) => (
						<Fragment key={ item.key }>
							{ i > 0 && (
								<span
									className={ styles.divider }
									aria-hidden="true"
								/>
							) }
							<SeriesCheckbox
								item={ item }
								checked={ ! hidden.has( item.key ) }
								onToggle={ toggle }
							/>
						</Fragment>
					) ) }
					{ moreSeries.length > 0 && (
						<>
							<span
								className={ styles.divider }
								aria-hidden="true"
							/>
							{ /* fixedMenu: `align` only applies to a fixed
							     menu, and right-aligned the list stays inside
							     the card. */ }
							<Dropdown
								fixedMenu
								align="right"
								menuClassName={ styles.moreMenu }
								trigger={
									<button
										type="button"
										className={ styles.more }
									>
										{ sprintf(
											/* translators: %d: number of legend items not shown */
											_n(
												'+%d More',
												'+%d More',
												moreSeries.length
											),
											moreSeries.length
										) }
									</button>
								}
							>
								{ () => (
									<ul className={ styles.moreList }>
										{ moreSeries.map( ( item ) => (
											<li
												key={ item.key }
												className={ styles.moreRow }
											>
												<SeriesCheckbox
													item={ item }
													checked={
														! hidden.has( item.key )
													}
													onToggle={ toggle }
												/>
											</li>
										) ) }
									</ul>
								) }
							</Dropdown>
						</>
					) }
					{ /* Every toggle at its natural width, one hairline and
					     "+N More" at its widest count, for `useRowFit` to
					     measure: drawn but never seen (nor focusable). */ }
					{ measuringHeader && (
						<span className={ styles.fitCopy } aria-hidden="true">
							<span
								ref={ headerCopyRef }
								className={ styles.fitRow }
							>
								{ series.map( ( item ) => (
									<span
										key={ item.key }
										className={ styles.fitEntry }
										data-fit-entry=""
									>
										<SeriesCheckbox
											item={ item }
											checked={ ! hidden.has( item.key ) }
											onToggle={ () => {} }
										/>
									</span>
								) ) }
								<span
									className={ styles.divider }
									data-fit-divider=""
								/>
								<span
									className={ styles.fitEntry }
									data-fit-more=""
								>
									<button
										type="button"
										className={ styles.more }
										tabIndex={ -1 }
									>
										{ sprintf(
											/* translators: %d: number of legend items not shown */
											_n(
												'+%d More',
												'+%d More',
												series.length
											),
											series.length
										) }
									</button>
								</span>
							</span>
						</span>
					) }
				</div>
			}
			legend={ legend }
			isEmpty={ ! hasData }
			emptyTitle={ __( 'No threats detected during this period' ) }
			emptyDescription={ __(
				'Detected threats will appear here when data is available'
			) }
			height={ CHART_HEIGHT }
			data={ data }
			seriesKeys={ visibleKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				formatterType: 'number',
				tooltipContent: renderTooltip,
			} }
		/>
	);
};
