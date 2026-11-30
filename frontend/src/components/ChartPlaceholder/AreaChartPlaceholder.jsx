import { LineChartIcon } from 'assets/icons';
import { PlaceholderMessage } from './PlaceholderMessage';
import { PlaceholderCurve } from './PlaceholderCurve';
import styles from './styles.module.css';

// Default axes; decorative placeholder values matching Figma 173:9971.
const DEFAULT_Y_AXIS = [ '150', '120', '90', '60', '30', '0' ];
const DEFAULT_X_AXIS = [ '00:00', '04:00', '08:00', '12:00', '16:00', '20:00' ];

/**
 * Empty-state placeholder for an area/line chart card: a faint skeleton curve
 * behind a centered message, framed by static value/time axes.
 *
 * @param {Object}        root0
 * @param {string}        root0.title             headline (e.g. "No analytics yet").
 * @param {string}        [root0.description]     supporting line under the headline.
 * @param {boolean}       [root0.unavailable]     this card's own read failed; left
 *                                                undefined it follows the page
 * @param {string}        [root0.unavailableText] the card's own sentence for the
 *                                                unavailable state; the shared one when absent.
 * @param {Function}      [root0.icon]            icon component (defaults to a line chart).
 * @param {string[]}      [root0.yAxisLabels]     static y-axis tick labels (top→bottom).
 * @param {string[]}      [root0.xAxisLabels]     static x-axis tick labels.
 * @param {number|string} [root0.height]          explicit height; fills the parent otherwise.
 */
export const AreaChartPlaceholder = ( {
	title,
	description,
	unavailable,
	unavailableText,
	icon = LineChartIcon,
	yAxisLabels = DEFAULT_Y_AXIS,
	xAxisLabels = DEFAULT_X_AXIS,
	height,
} ) => (
	<div
		className={ `${ styles.placeholder } ${ styles.axes }` }
		style={ height ? { height } : undefined }
	>
		<div className={ styles.yAxis }>
			{ yAxisLabels.map( ( label ) => (
				<span key={ label } className={ styles.yLabel }>
					{ label }
				</span>
			) ) }
		</div>
		<div className={ styles.plot }>
			<div className={ styles.curve }>
				<PlaceholderCurve />
			</div>
		</div>
		<PlaceholderMessage
			icon={ icon }
			title={ title }
			description={ description }
			unavailable={ unavailable }
			unavailableText={ unavailableText }
		/>
		<div className={ styles.xAxis }>
			{ xAxisLabels.map( ( label, index ) => (
				<span key={ `${ label }-${ index }` }>{ label }</span>
			) ) }
		</div>
	</div>
);
