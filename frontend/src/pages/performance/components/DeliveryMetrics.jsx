import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { NoData } from 'components/NoData';
import { Button } from 'components/Button';
import { ProgressBar } from 'components/ProgressBar';
import { useDeliveryMetrics } from '../hooks/useDeliveryMetrics';
import { formatMetric } from '../comparison';
import styles from '../performance.module.css';

// The figures' own height (median row, bar, 75th-percentile line), so a card
// is as tall while its read is in flight or has nothing to show.
const FIGURES_HEIGHT = 73;

// Each bar takes its median's rating (`getResponseTimeVariant()`).
const FILL = {
	excellent: styles.deliveryFillExcellent,
	good: styles.deliveryFillGood,
	average: styles.deliveryFillAverage,
	poor: styles.deliveryFillPoor,
};

const wholeMs = ( value ) =>
	formatMetric( typeof value === 'number' ? Math.round( value ) : value );

// One response-time card. The two cards render in every state, so nothing
// below them moves when the read settles.
const Tile = ( { title, children } ) => (
	<PageCard rounded className={ styles.deliveryCard }>
		<div className={ styles.deliveryBody }>
			<span className={ styles.deliveryTitle }>{ title }</span>
			{ children }
		</div>
	</PageCard>
);

// The median over a bar, the 75th percentile under it. Both bars share one
// scale, the slower 75th percentile, so the edge and the origin read against
// each other.
const Figures = ( { quantiles, scale, fillClassName, note } ) => (
	<div className={ styles.deliveryFigures }>
		<div className={ styles.deliveryMedian }>
			<div className={ styles.deliveryValueRow }>
				{ createInterpolateElement(
					sprintf(
						/* translators: %s: median response time in milliseconds, e.g. "38". */
						__( '<value>%s</value> <unit>ms median</unit>' ),
						wholeMs( quantiles?.p50 )
					),
					{
						value: <span className={ styles.deliveryValue } />,
						unit: <span className={ styles.deliveryUnit } />,
					}
				) }
			</div>
			<ProgressBar
				value={ quantiles?.p50 ?? 0 }
				max={ scale }
				className={ styles.deliveryTrack }
				fillClassName={ fillClassName }
			/>
		</div>
		<p className={ styles.deliveryNote }>
			{ createInterpolateElement( note, {
				strong: <span className={ styles.deliveryStrong } />,
			} ) }
		</p>
	</div>
);

export default function DeliveryMetrics( { id } ) {
	const delivery = useDeliveryMetrics( id );
	if ( ! delivery.visible ) {
		return null;
	}
	const data = delivery.available ? delivery.data : null;
	const empty = (
		<NoData
			height={ FIGURES_HEIGHT }
			isLoading={ delivery.loading }
			unavailable={ delivery.error }
			label={ delivery.message }
		/>
	);
	const scale = Math.max(
		data?.edge_ms?.p75 ?? 0,
		data?.origin_ms?.p75 ?? 0,
		1
	);
	return (
		<div className={ styles.delivery }>
			<div className={ styles.deliveryRow }>
				<Tile title={ __( 'Edge response time' ) }>
					{ data ? (
						<Figures
							quantiles={ data.edge_ms }
							scale={ scale }
							fillClassName={ FILL[ delivery.edgeTone ] }
							note={ sprintf(
								/* translators: 1: 75th-percentile response time in milliseconds, 2: number of requests the edge answered. */
								_n(
									'75th percentile <strong>%1$s ms</strong> · %2$s request',
									'75th percentile <strong>%1$s ms</strong> · %2$s requests',
									data.requests
								),
								wholeMs( data.edge_ms?.p75 ),
								data.requests
							) }
						/>
					) : (
						empty
					) }
				</Tile>
				<Tile title={ __( 'Origin response time' ) }>
					{ data ? (
						<Figures
							quantiles={ data.origin_ms }
							scale={ scale }
							fillClassName={ FILL[ delivery.originTone ] }
							note={ sprintf(
								/* translators: 1: 75th-percentile response time in milliseconds, 2: number of requests the origin answered. */
								_n(
									'75th percentile <strong>%1$s ms</strong> · %2$s origin sample',
									'75th percentile <strong>%1$s ms</strong> · %2$s origin samples',
									data.origin_samples
								),
								wholeMs( data.origin_ms?.p75 ),
								data.origin_samples
							) }
						/>
					) : (
						empty
					) }
				</Tile>
			</div>
			{ delivery.error && (
				<div className={ styles.deliveryRetry }>
					<Button variant="link" size="sm" onClick={ delivery.retry }>
						{ __( 'Retry' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
