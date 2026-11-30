import { __, _n, sprintf } from 'lib/i18n';
import { token } from 'lib/colors';
import { formatCount } from 'lib/format';

import { Button } from 'components/Button';
import { ChartTooltip } from 'components/ChartTooltip';
import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { ColumnGraphic } from 'components/graphics/ColumnGraphic';
import { RotateCcwIcon } from 'assets/icons';

import styles from './styles.module.css';

const COLOR_BY_LABEL = { count: token( 'bg-accent' ) };

const SCORE_AXIS = [
	'0.0',
	'0.1',
	'0.2',
	'0.3',
	'0.4',
	'0.5',
	'0.6',
	'0.7',
	'0.8',
	'0.9',
	'1.0',
];

const PLACEHOLDER_TITLE = {
	loading: __( 'Loading…' ),
	empty: __( 'No scores recorded yet' ),
};

const renderTooltip = ( { active, payload, label } ) => {
	if ( ! active || ! payload?.length ) {
		return null;
	}
	const hits = Number( payload[ 0 ]?.value ?? 0 );
	return (
		<ChartTooltip
			title={ sprintf(
				/* translators: %s: reCAPTCHA score bucket, e.g. 0.5 */
				__( 'Score %s' ),
				label
			) }
			mutedTitle
			valueText={ sprintf(
				/* translators: %s: number of requests */
				_n( '%s request', '%s requests', hits ),
				formatCount( hits )
			) }
		/>
	);
};

/**
 * "Activity over time" (Figma's title and subtitle): how every stored scored
 * request spreads over Google's 0.0–1.0 scale, in a box of its own with the
 * reset in its header. Pure render; the card's hook owns the state.
 *
 * @param {Object} props
 * @param {Object} props.chart the `chart` slice of `useRecaptchaSettingsCard`
 */
export const RecaptchaScoreChart = ( { chart } ) => (
	<section
		className={ styles.box }
		aria-labelledby="tm-ls-recaptcha-scores"
		aria-describedby="tm-ls-recaptcha-scores-description"
	>
		<div className={ styles.head }>
			<div className={ styles.heading }>
				<h3 id="tm-ls-recaptcha-scores" className={ styles.title }>
					{ __( 'Activity over time' ) }
				</h3>
				<p
					id="tm-ls-recaptcha-scores-description"
					className={ styles.subtitle }
				>
					{ __( 'Track uploads, refreshes and deletions over time' ) }
				</p>
			</div>
			{ /* Figma 11418:310932: the set's s in its neutral outline, a 16px
			     icon at a 1.3px line (1.95 in its 24-unit box). */ }
			<Button
				variant="secondary"
				icon={ <RotateCcwIcon size={ 16 } strokeWidth={ 1.95 } /> }
				disabled={ ! chart.canReset }
				loading={ chart.isResetting }
				onClick={ chart.openReset }
			>
				{ __( 'Reset statistics' ) }
			</Button>
		</div>
		<div className={ styles.plot }>
			{ chart.hasScores ? (
				<ColumnGraphic
					data={ chart.data }
					seriesKeys={ [ 'count' ] }
					colorByLabel={ COLOR_BY_LABEL }
					formatterType="number"
					height="100%"
					barSize={ 20 }
					barRadius={ [ 8, 8, 0, 0 ] }
					scale="point"
					// The Y labels 4px further from the plot than the default
					// (`standardAxes` turns the offset into tick margin).
					dxYAxis={ -4 }
					// Every score bucket keeps its label (ColumnGraphic's
					// `standardAxes` note on the automatic interval).
					customTickInterval={ 0 }
					tooltipContent={ renderTooltip }
					hideCursor
					useCalculatedYDomain
					standardAxes
					XAxisFontSize={ 12 }
					XAxisTickMargin={ 12 }
					dyXAxis={ 2 }
					margin={ { top: 24, right: 0, bottom: 0 } }
				/>
			) : (
				<ColumnChartPlaceholder
					unavailable={ chart.unavailable }
					title={
						PLACEHOLDER_TITLE[
							chart.isLoading ? 'loading' : 'empty'
						]
					}
					description={ __(
						'Scores appear after reCAPTCHA has evaluated sign-in or registration requests'
					) }
					xAxisLabels={ SCORE_AXIS }
				/>
			) }
		</div>
	</section>
);
