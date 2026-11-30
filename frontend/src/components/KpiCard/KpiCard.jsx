import classNames from 'classnames';

import MiniChart from 'components/MiniChart';
import { PlaceholderCurve } from 'components/ChartPlaceholder';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from '../TruncatedLabel';
import { token } from 'lib/colors';
import { ArrowDownRightIcon, ArrowUpRightIcon } from 'assets/icons';

import styles from './styles.module.css';

export const KpiTones = {
	DEFAULT: 'default',
	ACCENT: 'accent',
};

// The icon tile's tone, which the sparkline takes as well: accent (blue, the
// default), caution (amber), critical (red) or pink. AI Bot Detection's tiles
// draw the first three (Figma 10914:85008) and pink for Rate limited, the
// colour of its series on that page's Request activity chart.
export const KpiIconTones = {
	ACCENT: 'accent',
	CAUTION: 'caution',
	CRITICAL: 'critical',
	PINK: 'pink',
};

const ICON_BOX_CLASS = {
	[ KpiIconTones.CAUTION ]: styles.iconBoxCaution,
	[ KpiIconTones.CRITICAL ]: styles.iconBoxCritical,
	[ KpiIconTones.PINK ]: styles.iconBoxPink,
};

const SPARKLINE_ROLE = {
	[ KpiIconTones.CAUTION ]: 'bg-caution',
	[ KpiIconTones.CRITICAL ]: 'bg-critical',
	[ KpiIconTones.PINK ]: 'bg-pink',
};

// The accent card's sparkline is drawn in the white chart role, like the
// Dashboard's "Online Now" bars; a toned tile's in its tone, and an accent
// tile's in the chart's own default.
const sparklineColor = ( { iconTone, accent } ) => {
	if ( accent ) {
		return token( 'bg-chart-white' );
	}
	const role = SPARKLINE_ROLE[ iconTone ];
	return role ? token( role ) : undefined;
};

// `side`: the change under the value in the left column and the sparkline
// down the card's whole height beside it (Real-time HTTP's earlier design,
// Figma 2345:2078; no page draws it since the HTTP Traffic tabs moved to
// `stacked`). `stacked`: the change at the end of the label row and the
// sparkline under the value across the card's width (Dashboard, Figma
// 10356:97251; DNS; the HTTP Traffic tabs, Figma 2399:4840).
export const KpiLayouts = {
	DEFAULT: 'default',
	SIDE: 'side',
	STACKED: 'stacked',
};

// Figma 2345:2078: the 26px label row, the 29px value and the 20px change,
// 8px apart — the height the side sparkline fills.
const SIDE_CHART_HEIGHT = 91;

// Figma 10356:97251: the sparkline under the value.
const STACKED_CHART_HEIGHT = 47;

const chartHeight = ( side, stacked ) => {
	if ( side ) {
		return SIDE_CHART_HEIGHT;
	}
	return stacked ? STACKED_CHART_HEIGHT : 58;
};

/**
 * White KPI stat card (icon + label, big value, background sparkline, and a
 * descriptor line with an optional coloured delta). Matches the Figma KPI
 * block used on the dashboard and the Real-time HTTP tab.
 *
 * With `onClick` the card is a keyboard-operable button that selects a metric:
 * hover previews a faint accent ring, the `active` card carries a solid 1px
 * accent ring, and keyboard focus a 2px accent outline outside the card.
 * `tone="accent"` is the Dashboard's "Online Now" card: the accent gradient
 * with white text, a white icon tile and a 36px value. `chart` replaces the
 * sparkline (e.g. that card's request bars), and `children` replace the whole
 * body while keeping the card's shell and its clickable/active behaviour (e.g.
 * the Core Web Vitals card).
 *
 * @param {Object}                props
 * @param {Function}              [props.Icon]               icon component (from assets/icons)
 * @param {Node}                  [props.iconNode]           custom icon element; overrides Icon
 *                                                           (e.g. a country Flag or brand logo)
 * @param {string}                [props.iconTone]           the icon tile's tone, which the
 *                                                           sparkline takes too (`KpiIconTones`:
 *                                                           accent, the default | caution |
 *                                                           critical | pink)
 * @param {boolean}               [props.critical]           red icon box instead of the blue one,
 *                                                           short for `iconTone="critical"`
 * @param {string}                [props.tone]               'default' (white card) | 'accent'
 *                                                           (accent gradient, white text)
 * @param {string}                props.label                card title
 * @param {string}                props.value                formatted headline value
 * @param {Array<{period,value}>} props.series               sparkline points
 * @param {string}                props.period               selected range key, for the
 *                                                           sparkline's date-formatted tooltip
 * @param {Function}              [props.seriesFormat]       formats a sparkline value for its
 *                                                           tooltip, in the unit of `value`
 *                                                           (e.g. `formatBytes`); a short
 *                                                           number by default
 * @param {Node}                  [props.chart]              custom chart in place of the sparkline,
 *                                                           bottom-aligned beside the value
 * @param {string}                [props.positive]           leading delta text (e.g. "18.7K", "9.1%");
 *                                                           in the `stacked` layout, at the end of
 *                                                           the label row when no `delta` is given
 * @param {boolean|null}          [props.positiveGain]       true → green, false → red, null → neutral
 * @param {string}                [props.descriptor]         trailing descriptor text; the line is
 *                                                           left out when neither it nor `positive`
 *                                                           is given, and in the `stacked` layout
 * @param {boolean}               [props.trendArrow]         lead the delta with an up-right or
 *                                                           down-right arrow by `positiveGain`
 *                                                           (the HTTP Traffic tiles)
 * @param {boolean}               [props.rising]             arrow direction where it differs from
 *                                                           `positiveGain` (a load time: a fall is the gain)
 * @param {string}                [props.layout]             'default' | 'side' (the change in the
 *                                                           left column, the sparkline at full
 *                                                           card height) | 'stacked' (the change
 *                                                           in the label row, the sparkline
 *                                                           under the value)
 * @param {Node}                  [props.delta]              change against the previous period
 *                                                           (a `TrendBadge`): under the value, or in
 *                                                           the `stacked` layout at the end of the
 *                                                           label row, in place of `positive`
 * @param {string}                [props.className]          extra class on the card
 * @param {Function}              [props.onClick]            makes the card an interactive button
 * @param {boolean}               [props.active]             highlight as the selected card
 * @param {string}                [props.basis]              flex-basis override (default 180px)
 * @param {boolean}               [props.emptyPlaceholder]   when there's no data, show
 *                                                           a faint decorative curve instead of
 *                                                           the flat zero sparkline.
 * @param {string}                [props.placeholderVariant] curve shape for the empty
 *                                                           placeholder (see PlaceholderCurve).
 * @param {Node}                  [props.children]           custom body in place of the label,
 *                                                           value, chart and descriptor
 */
export const KpiCard = ( {
	Icon,
	iconNode,
	iconTone = KpiIconTones.ACCENT,
	critical = false,
	tone = KpiTones.DEFAULT,
	label,
	value,
	series = [],
	period,
	seriesFormat,
	chart,
	positive,
	positiveGain = false,
	descriptor,
	trendArrow = false,
	rising,
	layout = KpiLayouts.DEFAULT,
	delta,
	className,
	onClick,
	active = false,
	basis,
	emptyPlaceholder = false,
	placeholderVariant,
	children,
} ) => {
	const accent = tone === KpiTones.ACCENT;
	const tileTone = critical ? KpiIconTones.CRITICAL : iconTone;
	const side = layout === KpiLayouts.SIDE;
	const stacked = layout === KpiLayouts.STACKED;
	const showPlaceholder =
		emptyPlaceholder && ! hasNonZeroValue( series, [ 'value' ] );
	const deltaClass =
		positiveGain === true
			? styles.descriptorPositive
			: positiveGain === false
			? styles.descriptorNegative
			: '';

	const TrendIcon =
		trendArrow && null != positiveGain
			? ( ( rising ?? positiveGain ) && ArrowUpRightIcon ) ||
			  ArrowDownRightIcon
			: null;

	const clickable = typeof onClick === 'function';
	const clickProps = clickable
		? {
				role: 'button',
				tabIndex: 0,
				onClick,
				onKeyDown: ( event ) => {
					if ( event.key === 'Enter' || event.key === ' ' ) {
						event.preventDefault();
						onClick();
					}
				},
		  }
		: {};

	const sparkline = showPlaceholder ? (
		<PlaceholderCurve variant={ placeholderVariant } />
	) : (
		<MiniChart
			data={ series }
			period={ period }
			width="100%"
			height={ chartHeight( side, stacked ) }
			tooltipLabel={ label }
			formatValue={ seriesFormat }
			color={ sparklineColor( { iconTone: tileTone, accent } ) }
		/>
	);

	const figure = positive && (
		<span className={ classNames( deltaClass, TrendIcon && styles.trend ) }>
			{ TrendIcon && <TrendIcon size={ 20 } strokeWidth={ 4 / 3 } /> }
			{ positive }{ ' ' }
		</span>
	);

	const change = ( positive || descriptor ) && (
		<div className={ styles.descriptor }>
			{ figure }
			{ descriptor }
		</div>
	);

	// The stacked layout's label row ends with the change: a caller's `delta`
	// (Dashboard, DNS), or the card's own figure (the HTTP Traffic tiles, whose
	// colour can part from the arrow — fewer threats is the gain).
	const labelChange = stacked && ( delta || figure );

	return (
		<PageCard
			padding="compact"
			className={ classNames(
				styles.card,
				accent && styles.toneAccent,
				clickable && styles.clickable,
				active && styles.cardActive,
				side && styles.layoutSide,
				stacked && styles.layoutStacked,
				className
			) }
			basis={ basis }
			{ ...clickProps }
			contentClassName={ styles.content }
		>
			{ children ?? (
				<>
					<div className={ styles.cardBody }>
						<div className={ styles.cardLeft }>
							<div className={ styles.labelRow }>
								<span
									className={ classNames(
										styles.iconBox,
										ICON_BOX_CLASS[ tileTone ]
									) }
								>
									{ iconNode ?? ( Icon && <Icon /> ) }
								</span>
								{ /* Only the stacked layout cuts its label (the
								     others let it set the card's width), so only
								     there does it need the hover text. */ }
								{ stacked ? (
									<TruncatedLabel
										bare
										className={ styles.label }
										text={ label }
									/>
								) : (
									<span className={ styles.label }>
										{ label }
									</span>
								) }
								{ labelChange && (
									<span
										className={ classNames(
											styles.labelDelta,
											! delta && styles.descriptor
										) }
									>
										{ labelChange }
									</span>
								) }
							</div>
							<div className={ styles.value }>{ value }</div>
							{ side && change }
							{ ! stacked && delta }
						</div>
						{ chart ? (
							<div className={ styles.chartSlot }>{ chart }</div>
						) : (
							<div className={ styles.sparklineWrap }>
								{ sparkline }
							</div>
						) }
					</div>

					{ ! side && ! stacked && change }
				</>
			) }
		</PageCard>
	);
};
