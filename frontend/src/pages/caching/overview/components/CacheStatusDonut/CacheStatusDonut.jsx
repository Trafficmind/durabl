import { useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';

import { ChartTooltip } from 'components/ChartTooltip';
import { NoData } from 'components/NoData';
import { StatusRing } from '../StatusRing';
import { LegendItem } from 'components/ChartLegend';
import { useCacheStatus } from './hooks/useCacheStatus';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

export const CacheStatusDonut = ( { period, viewMode } ) => {
	const { items, top, unavailable } = useCacheStatus( period, viewMode );

	// Segment hover tooltip. Anchored inside the chart wrapper (not portaled)
	// so it stays within the Shadow DOM — same pattern as RankedBarList.
	const chartRef = useRef( null );
	const [ hover, setHover ] = useState( null );
	const handleSegmentMove = ( item, event ) => {
		const rect = chartRef.current?.getBoundingClientRect();
		if ( ! rect ) {
			return;
		}
		setHover( {
			item,
			x: event.clientX - rect.left,
			y: event.clientY - rect.top,
		} );
	};
	const handleSegmentLeave = () => setHover( null );

	// Figma legend: first three statuses in the left column, the rest on the
	// right (Dynamic / Hit / Miss  |  None / Expired).
	const leftCol = items.slice( 0, 3 );
	const rightCol = items.slice( 3 );

	return (
		// Untitled in the design (Figma 10696:258334): the card is the KPI row's
		// third tile, so its name goes to assistive technology only.
		<PageCard
			aria-label={ __( 'Cache status' ) }
			padding="compact"
			contentClassName={ styles.content }
		>
			{ items.length === 0 ? (
				<div className={ styles.empty }>
					<NoData unavailable={ unavailable } />
				</div>
			) : (
				<div className={ styles.body }>
					<div className={ styles.chart } ref={ chartRef }>
						<StatusRing
							items={ items }
							onSegmentMove={ handleSegmentMove }
							onSegmentLeave={ handleSegmentLeave }
						/>
						<span className={ styles.centerLabel }>
							<span className={ styles.centerValue }>
								{ top?.valueText }
							</span>
							<span className={ styles.centerName }>
								{ top?.name }
							</span>
						</span>
						{ hover && (
							<span
								className={ styles.tooltip }
								style={ { left: hover.x, top: hover.y } }
							>
								<ChartTooltip
									rows={ [
										{
											color: hover.item.color,
											text: `${ hover.item.name }: ${ hover.item.valueText } (${ hover.item.percentText })`,
										},
									] }
								/>
							</span>
						) }
					</div>

					<div className={ styles.legend }>
						<div className={ styles.legendCol }>
							{ leftCol.map( ( item ) => (
								<LegendItem
									key={ item.key }
									color={ item.color }
									label={ item.name }
									value={ item.valueText }
								/>
							) ) }
						</div>
						{ rightCol.length > 0 && (
							<div className={ styles.legendCol }>
								{ rightCol.map( ( item ) => (
									<LegendItem
										key={ item.key }
										color={ item.color }
										label={ item.name }
										value={ item.valueText }
									/>
								) ) }
							</div>
						) }
					</div>
				</div>
			) }
		</PageCard>
	);
};
