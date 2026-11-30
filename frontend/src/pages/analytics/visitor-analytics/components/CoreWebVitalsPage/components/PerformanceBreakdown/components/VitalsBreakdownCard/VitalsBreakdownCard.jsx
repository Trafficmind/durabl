import { useState } from '@wordpress/element';
import { token } from 'lib/colors';
import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { ChartTooltip } from 'components/ChartTooltip';
import { PageCard } from 'components/PageCard';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { TruncatedLabel } from 'components/TruncatedLabel';

import s from './styles.module.css';

const BarRow = ( { row, axisMax } ) => {
	const pct = ( value ) => ( axisMax > 0 ? ( value / axisMax ) * 100 : 0 );
	const [ cursor, setCursor ] = useState( null );

	const tooltipRows = [
		{
			color: token( 'bg-success' ),
			text: `${ __( 'Good' ) }: ${ row.good }`,
		},
		{
			color: token( 'bg-caution' ),
			text: `${ __( 'Needs improvement' ) }: ${ row.needsImprovement }`,
		},
		{
			color: token( 'bg-critical' ),
			text: `${ __( 'Poor' ) }: ${ row.poor }`,
		},
	];

	return (
		<div className={ s.barRow }>
			<TruncatedLabel bare className={ s.barLabel } text={ row.label } />
			<div className={ s.barWrap }>
				<div
					className={ s.barTrack }
					onMouseMove={ ( e ) =>
						setCursor( { x: e.clientX, y: e.clientY } )
					}
					onMouseLeave={ () => setCursor( null ) }
				>
					{ /* Only non-empty segments render, so the 1px white
					     separator never stands alone (Figma). */ }
					{ [
						[ s.segGood, row.good ],
						[ s.segNeeds, row.needsImprovement ],
						[ s.segPoor, row.poor ],
					]
						.filter( ( [ , value ] ) => value > 0 )
						.map( ( [ className, value ] ) => (
							<span
								key={ className }
								className={ classNames( s.seg, className ) }
								style={ { width: `${ pct( value ) }%` } }
							/>
						) ) }
				</div>
			</div>
			{ cursor && (
				<div
					className={ s.tip }
					style={ { left: cursor.x + 12, top: cursor.y + 16 } }
				>
					<ChartTooltip rows={ tooltipRows } />
				</div>
			) }
		</div>
	);
};

/**
 * One metric card (INP or CLS) inside the Performance Breakdown section: a
 * Good/Needs Improvement/Poor percentage strip, dimension tabs, the stacked
 * count rows and a shared count axis. Pure render — state lives in
 * `usePerformanceBreakdown`.
 * @param {Object}   props
 * @param {Object}   props.percentages `{ good, needsImprovement, poor }`
 * @param {Array}    props.tabs        `[{ key, label }]`
 * @param {string}   props.activeKey
 * @param {Function} props.onTabChange `(key) => void`
 * @param {Array}    props.rows        `[{ label, good, needsImprovement, poor }]`
 * @param {number}   props.axisMax
 * @param {number[]} props.axisTicks
 * @param            props.unavailable
 */
export const VitalsBreakdownCard = ( {
	percentages,
	tabs,
	activeKey,
	onTabChange,
	rows,
	axisMax,
	axisTicks,
	unavailable,
} ) => {
	const isEmpty = rows.length === 0;

	return (
		<PageCard
			nested
			padding="compact"
			className={ classNames( isEmpty && s.cardEmpty ) }
			// PageCard wraps its children in one div, so the card's own column
			// stops there. This makes that wrapper the column, which is what
			// lets the table area below grow into an empty card.
			contentClassName={ s.cardContent }
		>
			<div className={ s.status }>
				<div className={ s.stat }>
					<span className={ s.statLegend }>
						<span className={ `${ s.dot } ${ s.dotGood }` } />
						{ __( 'Good' ) }
					</span>
					<span className={ s.statValue }>{ percentages.good }%</span>
				</div>
				<div className={ s.stat }>
					<span className={ s.statLegend }>
						<span className={ `${ s.dot } ${ s.dotNeeds }` } />
						{ __( 'Needs improvement' ) }
					</span>
					<span className={ s.statValue }>
						{ percentages.needsImprovement }%
					</span>
				</div>
				<div className={ s.stat }>
					<span className={ s.statLegend }>
						<span className={ `${ s.dot } ${ s.dotPoor }` } />
						{ __( 'Poor' ) }
					</span>
					<span className={ s.statValue }>{ percentages.poor }%</span>
				</div>
			</div>

			<div className={ s.tabsRow }>
				<HeaderSwitcher
					stretch
					tabs={ tabs }
					activeKey={ activeKey }
					onSelect={ onTabChange }
					label={ __( 'Breakdown dimension' ) }
				/>
			</div>

			<div className={ s.infoTable }>
				{ isEmpty ? (
					<NoData unavailable={ unavailable } />
				) : (
					rows.map( ( row, i ) => (
						<BarRow key={ i } row={ row } axisMax={ axisMax } />
					) )
				) }
			</div>

			{ /* The axis measures the bars. With no bars it is a 0–6 scale
			     against nothing, which reads as a chart that failed to draw
			     rather than a dimension with no data yet. */ }
			{ ! isEmpty && (
				<div className={ s.axis }>
					{ axisTicks.map( ( tick, i ) => (
						<span key={ i } className={ s.tick }>
							{ tick }
						</span>
					) ) }
				</div>
			) }
		</PageCard>
	);
};
