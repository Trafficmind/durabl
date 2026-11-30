import { useMemo } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import MiniChart from 'components/MiniChart';
import { formatNumberShort } from 'lib/utils';
import styles from './styles.module.css';

const HOUR_COUNT = 24;

// 24 hourly ISO timestamps ending at the current hour, so the sparkline always
// has a real point (and time) per hour even when a rule had zero hits.
const buildHourBuckets = () => {
	const now = new Date();
	now.setUTCMinutes( 0, 0, 0 );
	return Array.from( { length: HOUR_COUNT }, ( _, i ) => {
		const date = new Date( now );
		date.setUTCHours( now.getUTCHours() - ( HOUR_COUNT - 1 - i ) );
		return date.toISOString();
	} );
};

/**
 * 24h activity cell for the WAF rule tables — the shared MiniChart sparkline
 * (with our ChartTooltip) plus the total hit count. Pulls the rule's hourly
 * series out of the shared stats query keyed by rule id.
 *
 * @param {Object}  props
 * @param {Array}   props.stats          stats query result: [{ rule_id, stats: [{ period, value }] }]
 * @param {string}  props.ruleId
 * @param {string}  [props.tooltipLabel]
 * @param {boolean} [props.fill]         the sparkline 36px tall and as wide as
 *                                       the cell leaves (Custom Rules, Figma
 *                                       10595:219670); otherwise 146 × 17
 */
export const EventsCell = ( {
	stats,
	ruleId,
	tooltipLabel = __( 'Hits' ),
	fill = false,
} ) => {
	const { series, total } = useMemo( () => {
		const entry = Array.isArray( stats )
			? stats.find( ( s ) => String( s.rule_id ) === String( ruleId ) )
			: null;

		const byHour = {};
		( entry?.stats ?? [] ).forEach( ( s ) => {
			byHour[ new Date( s.period ).toISOString() ] = Number(
				s.value || 0
			);
		} );

		const points = buildHourBuckets().map( ( period ) => ( {
			period,
			value: byHour[ period ] || 0,
		} ) );

		return {
			series: points,
			total: points.reduce( ( acc, p ) => acc + p.value, 0 ),
		};
	}, [ stats, ruleId ] );

	return (
		<span className={ classNames( styles.cell, fill && styles.fill ) }>
			<MiniChart
				data={ series }
				period="24h"
				width={ fill ? '100%' : 146 }
				height={ fill ? 36 : 17 }
				tooltipLabel={ tooltipLabel }
			/>
			<span className={ styles.total }>
				{ formatNumberShort( total ) }
			</span>
		</span>
	);
};
