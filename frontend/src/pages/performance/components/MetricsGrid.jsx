import classNames from 'classnames';
import { __ } from 'lib/i18n';

import {
	SparklesIcon,
	ImageIcon,
	CircleGaugeIcon,
	SquareMousePointerIcon,
	TimerOffIcon,
	MoveDiagonal2Icon,
} from 'assets/icons';
import { AUDIT_ID, METRICS, getAuditSeverity } from '../constants';
import { PageCard } from 'components/PageCard';

import styles from '../performance.module.css';

const METRIC_ICON = {
	[ AUDIT_ID.FIRST_PAINT ]: SparklesIcon,
	[ AUDIT_ID.LARGEST_PAINT ]: ImageIcon,
	[ AUDIT_ID.SPEED_INDEX ]: CircleGaugeIcon,
	[ AUDIT_ID.INTERACTIVE ]: SquareMousePointerIcon,
	[ AUDIT_ID.TOTAL_BLOCKING_TIME ]: TimerOffIcon,
	[ AUDIT_ID.LAYOUT_SHIFT ]: MoveDiagonal2Icon,
};

const VALUE_CLASS = {
	good: styles.metricValueGood,
	average: styles.scoreValueAverage,
	poor: styles.scoreValuePoor,
};

function MetricCard( { id, title, value, score } ) {
	const Icon = METRIC_ICON[ id ];

	return (
		<PageCard
			padding="compact"
			rounded
			className={ styles.outlinedTile }
			contentClassName={ styles.metricCard }
		>
			<div className={ styles.metricMain }>
				<div className={ styles.metricHeader }>
					<span className={ styles.metricIcon }>
						{ Icon ? (
							<Icon size={ 20 } strokeWidth={ 1.3 } />
						) : null }
					</span>
					<span className={ styles.metricName }>{ title }</span>
				</div>
				<div
					className={ classNames(
						styles.metricValue,
						VALUE_CLASS[ getAuditSeverity( score ) ]
					) }
				>
					{ value }
				</div>
			</div>
		</PageCard>
	);
}

function MetricsGrid( { audits } ) {
	return (
		<div className={ styles.metricsGrid }>
			{ METRICS.map( ( metric ) => (
				<MetricCard
					key={ metric.id }
					id={ metric.id }
					title={ metric.title }
					value={ audits?.[ metric.id ]?.displayValue ?? __( 'N/A' ) }
					score={ audits?.[ metric.id ]?.score }
				/>
			) ) }
		</div>
	);
}

export default MetricsGrid;
