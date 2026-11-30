import { ChartColumnIcon } from 'assets/icons';
import { PlaceholderMessage } from './PlaceholderMessage';
import styles from './styles.module.css';

// Decorative skeleton columns (percent heights) — a pure placeholder for an
// empty vertical-bar chart, matching Figma 173:10075.
const BAR_HEIGHTS = [ 40, 40, 54, 36, 19, 68, 54, 60 ];

// Default axes; decorative placeholder values matching the Figma.
const DEFAULT_Y_AXIS = [ '5', '4', '3', '2', '1', '0' ];
const DEFAULT_X_AXIS = [
	'00:00',
	'04:00',
	'08:00',
	'12:00',
	'16:00',
	'20:00',
	'00:00',
	'04:00',
];

/**
 * Empty-state placeholder for a vertical-bar (column) chart: faint skeleton
 * columns behind a centered message, framed by static value/time axes.
 *
 * @param {Object}        root0
 * @param {string}        root0.title             headline (e.g. "No HTTP requests yet").
 * @param {string}        [root0.description]     supporting line under the headline.
 * @param {boolean}       [root0.unavailable]     this card's own read failed; left
 *                                                undefined it follows the page
 * @param {string}        [root0.unavailableText] the card's own sentence for the
 *                                                unavailable state; the shared one when absent.
 * @param {Function}      [root0.icon]            icon component (defaults to a column chart).
 * @param {boolean}       [root0.compact]         tighter layout for short chart areas.
 * @param {string[]}      [root0.yAxisLabels]     static y-axis tick labels (top→bottom).
 * @param {string[]}      [root0.xAxisLabels]     static x-axis tick labels.
 * @param {number|string} [root0.height]          explicit height; fills the parent otherwise.
 */
export const ColumnChartPlaceholder = ( {
	title,
	description,
	unavailable,
	unavailableText,
	icon = ChartColumnIcon,
	compact = false,
	yAxisLabels = DEFAULT_Y_AXIS,
	xAxisLabels = DEFAULT_X_AXIS,
	height,
} ) => (
	<div
		className={ `${ styles.placeholder } ${ styles.axes } ${
			compact ? styles.compact : ''
		}` }
		style={ height ? { height } : undefined }
	>
		{ yAxisLabels.length > 0 && (
			<div className={ styles.yAxis }>
				{ yAxisLabels.map( ( label ) => (
					<span key={ label } className={ styles.yLabel }>
						{ label }
					</span>
				) ) }
			</div>
		) }
		<div className={ styles.plot }>
			<div className={ styles.columns }>
				{ BAR_HEIGHTS.map( ( barHeight, index ) => (
					<div
						key={ `${ barHeight }-${ index }` }
						className={ styles.column }
						style={ { height: `${ barHeight }%` } }
					/>
				) ) }
			</div>
		</div>
		<PlaceholderMessage
			icon={ icon }
			title={ title }
			description={ description }
			unavailable={ unavailable }
			unavailableText={ unavailableText }
		/>
		{ xAxisLabels.length > 0 && (
			<div className={ styles.xAxis }>
				{ xAxisLabels.map( ( label, index ) => (
					<span key={ `${ label }-${ index }` }>{ label }</span>
				) ) }
			</div>
		) }
	</div>
);
