import { useState } from '@wordpress/element';
import { token } from 'lib/colors';
import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { ChartTooltip } from 'components/ChartTooltip';
import { NoData } from 'components/NoData';
import { useCoreWebVitalsSummary } from './hooks/useCoreWebVitalsSummary';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

const TONE_COLORS = {
	good: token( 'bg-success' ),
	needs: token( 'bg-caution' ),
	poor: token( 'bg-critical' ),
};

/**
 * Core Web Vitals Summary card (Figma 135:9739) — Good / Needs Improvement /
 * Poor percentages, a segmented distribution bar, and a count axis. Pure render.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const CoreWebVitalsSummary = ( { period, isInitialized } ) => {
	const {
		items,
		setItems,
		itemsOptions,
		buckets,
		axis,
		total,
		isLoading,
		unavailable,
	} = useCoreWebVitalsSummary( { period, isInitialized } );
	const [ cursor, setCursor ] = useState( null );

	const isEmpty = ! isLoading && total === 0;

	const tooltipRows = buckets.map( ( b ) => ( {
		color: TONE_COLORS[ b.tone ],
		text: `${ b.label }: ${ b.count }`,
	} ) );

	return (
		<PageCard
			unavailable={ unavailable }
			contentClassName={ classNames( isEmpty && styles.cardEmpty ) }
			title={ __( 'Core Web Vitals' ) }
			subtitle={ __( 'Group URLs by their weakest metric' ) }
			// The items count is part of this card's query, so it can change the
			// card's verdict — it stays when the read fails (see persistentActions).
			persistentActions={
				<HeaderSelect
					options={ itemsOptions }
					value={ items }
					onChange={ setItems }
				/>
			}
		>
			{ isEmpty && (
				<div className={ styles.empty }>
					<NoData unavailable={ unavailable } />
				</div>
			) }

			{ ! isEmpty && (
				<div className={ styles.stats }>
					<div className={ styles.percentRow }>
						{ buckets.map( ( b ) => (
							<div key={ b.key } className={ styles.metric }>
								<span className={ styles.legend }>
									<span
										className={ `${ styles.dot } ${
											styles[ b.tone ]
										}` }
									/>
									<span className={ styles.legendLabel }>
										{ b.label }
									</span>
								</span>
								<span className={ styles.percent }>
									{ b.percent }%
								</span>
							</div>
						) ) }
					</div>

					<div className={ styles.barBlock }>
						<div
							className={ styles.bar }
							onMouseMove={ ( e ) =>
								setCursor( { x: e.clientX, y: e.clientY } )
							}
							onMouseLeave={ () => setCursor( null ) }
						>
							{ buckets.map( ( b ) => (
								<span
									key={ b.key }
									className={ `${ styles.segment } ${
										styles[ b.tone ]
									}` }
									style={ { flexGrow: b.percent } }
								/>
							) ) }
						</div>
						{ cursor && (
							<div
								className={ styles.tip }
								style={ {
									left: cursor.x + 12,
									top: cursor.y + 16,
								} }
							>
								<ChartTooltip rows={ tooltipRows } />
							</div>
						) }
						<div
							className={ classNames(
								styles.axis,
								total > 0 && styles.axisData
							) }
						>
							{ axis.map( ( tick, i ) => (
								<span key={ i } className={ styles.tick }>
									{ tick }
								</span>
							) ) }
						</div>
					</div>
				</div>
			) }
		</PageCard>
	);
};
