import classNames from 'classnames';
import { __ } from 'lib/i18n';

import MiniChart from 'components/MiniChart';
import { PlaceholderCurve } from 'components/ChartPlaceholder';
import { UserRoundIcon, ArrowDownUpIcon } from 'assets/icons';
import { formatBytes, formatNumberShort } from 'lib/utils';
import { COLORS } from '../../tokens';
import { useKeyMetrics } from './hooks/useKeyMetrics';
import { sparkIsEmpty } from './hooks/keyMetricsTrend';
import { TrendBadge } from 'components/TrendBadge';
import { TruncatedLabel } from 'components/TruncatedLabel';

import styles from './styles.module.css';

const KpiTile = ( {
	Icon,
	label,
	value,
	series,
	period,
	trend,
	active,
	onSelect,
	placeholderVariant,
} ) => {
	// No data → the decorative empty-state curve instead of the sparkline's
	// resting flat baseline (mirrors KpiCard's `emptyPlaceholder`).
	const isFlat = sparkIsEmpty( series );

	return (
		<div
			role="tab"
			aria-selected={ active }
			tabIndex={ 0 }
			onClick={ onSelect }
			onKeyDown={ ( event ) => {
				if ( event.key === 'Enter' || event.key === ' ' ) {
					event.preventDefault();
					onSelect();
				}
			} }
			className={ classNames( styles.tile, active && styles.tileActive ) }
		>
			<div className={ styles.labelRow }>
				<span className={ styles.iconBox }>
					<Icon size={ 18 } />
				</span>
				<TruncatedLabel
					bare
					className={ styles.label }
					text={ label }
				/>
				<TrendBadge trend={ trend } />
			</div>
			<span className={ styles.value }>{ value }</span>
			<div className={ styles.spark }>
				{ isFlat ? (
					<PlaceholderCurve variant={ placeholderVariant } />
				) : (
					<MiniChart
						data={ series }
						period={ period }
						width="100%"
						height={ 40 }
						tooltipLabel={ label }
						color={ COLORS.accent }
						showTooltip={ false }
					/>
				) }
			</div>
		</div>
	);
};

/**
 * The Requests and Data transfer KPI cards: the view-mode tabs that Cache
 * status, Activity overview and Cached requests breakdown follow. `className`
 * places the tab list in the KPI row.
 * @param {Object}   props
 * @param {string}   props.period
 * @param {string}   props.viewMode
 * @param {Function} props.onViewModeChange
 * @param {string}   [props.className]
 */
export const KeyMetrics = ( {
	period,
	viewMode,
	onViewModeChange,
	className,
} ) => {
	const {
		totalRequests,
		totalBytes,
		requestSeries,
		transferSeries,
		requestTrend,
		transferTrend,
	} = useKeyMetrics( period );

	// A box of its own rather than `display: contents`: some browsers drop a
	// `display: contents` tablist from the accessibility tree.
	return (
		<div
			className={ classNames( styles.tabs, className ) }
			role="tablist"
			aria-label={ __( 'Overview metric' ) }
		>
			<KpiTile
				Icon={ UserRoundIcon }
				label={ __( 'Requests' ) }
				value={ formatNumberShort( totalRequests ) }
				series={ requestSeries }
				period={ period }
				trend={ requestTrend }
				active={ viewMode === 'requests' }
				onSelect={ () => onViewModeChange( 'requests' ) }
				placeholderVariant="rise"
			/>
			<KpiTile
				Icon={ ArrowDownUpIcon }
				label={ __( 'Data transfer' ) }
				value={ formatBytes( totalBytes ) }
				series={ transferSeries }
				period={ period }
				trend={ transferTrend }
				active={ viewMode === 'transfer' }
				onSelect={ () => onViewModeChange( 'transfer' ) }
				placeholderVariant="hump"
			/>
		</div>
	);
};
