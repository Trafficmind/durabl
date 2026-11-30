import { BarChart3Icon } from 'assets/icons';
import { PlaceholderMessage } from './PlaceholderMessage';
import styles from './styles.module.css';

// Decorative skeleton bars (percent widths, decreasing) — a pure placeholder
// for an empty horizontal-bar chart, matching Figma 173:9995.
const BAR_WIDTHS = [ 61, 48, 28, 22, 18, 15, 12, 10, 8, 5 ];

// Default value axis; mirrors `formatNumberShort` output so the empty state
// reads like the real chart before any data arrives.
const DEFAULT_X_AXIS = [ '0', '3.5k', '7k', '10.5k', '14k' ];

/**
 * Empty-state placeholder for a horizontal-bar chart card: faint skeleton bars
 * behind a centered message, with a static value axis.
 *
 * @param {Object}        root0
 * @param {string}        root0.title             headline (e.g. "No traffic data yet").
 * @param {string}        [root0.description]     supporting line under the headline.
 * @param {boolean}       [root0.unavailable]     this card's own read failed; left
 *                                                undefined it follows the page
 * @param {string}        [root0.unavailableText] the card's own sentence for the
 *                                                unavailable state; the shared one when absent.
 * @param {Function}      [root0.icon]            icon component (defaults to a bar chart).
 * @param {boolean}       [root0.compact]         tighter layout for short chart areas.
 * @param {string[]}      [root0.xAxisLabels]     static x-axis tick labels.
 * @param {number|string} [root0.height]          explicit height; fills the parent otherwise.
 */
export const BarChartPlaceholder = ( {
	title,
	description,
	unavailable,
	unavailableText,
	icon = BarChart3Icon,
	compact = false,
	xAxisLabels = DEFAULT_X_AXIS,
	height,
} ) => (
	<div
		className={ `${ styles.placeholder } ${
			compact ? styles.compact : ''
		}` }
		style={ height ? { height } : undefined }
	>
		<div className={ styles.plot }>
			<div className={ styles.bars }>
				{ BAR_WIDTHS.map( ( width ) => (
					<div
						key={ width }
						className={ styles.bar }
						style={ { width: `${ width }%` } }
					/>
				) ) }
			</div>
			<PlaceholderMessage
				icon={ icon }
				title={ title }
				description={ description }
				unavailable={ unavailable }
				unavailableText={ unavailableText }
			/>
		</div>
		<div className={ styles.xAxis }>
			{ xAxisLabels.map( ( label ) => (
				<span key={ label }>{ label }</span>
			) ) }
		</div>
	</div>
);
