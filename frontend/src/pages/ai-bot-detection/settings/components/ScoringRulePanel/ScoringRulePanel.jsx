import { __, sprintf } from 'lib/i18n';

import { Select } from 'components/Select';
import { HeaderSelect } from 'components/HeaderSelect';
import { Toggle } from 'components/Toggle';
import { NumberInput } from 'components/NumberInput';
import { Slider } from 'components/Slider';
import {
	DURATION_OPTIONS,
	MODE_OPTIONS,
	RATE_LIMIT_INTERVAL_OPTIONS,
	RATE_LIMIT_THRESHOLD,
	SCORING_ACTION_OPTIONS,
} from '../../constants';
import { useScoringRulePanel } from './hooks/useScoringRulePanel';
import { PageCard } from 'components/PageCard';

import s from './styles.module.css';

const MIN = 10;
const MAX = 100;

const RATE_LIMIT_THRESHOLD_HINT_ID = 'scoring-rate-limit-threshold-hint';

/**
 * The Scoring Rule card of the Settings tab (Figma): the detection mode in the
 * header, then one row — score-threshold slider, response action, action
 * duration and the Enable Rule switch — and, for the rate limit action, a row
 * with the requests limit and its interval. Editing the rule is disabled unless
 * the mode is "custom". Edits are saved automatically by the tab's form hook.
 * @param {Object}   root0
 * @param {Object}   root0.form
 * @param {Function} root0.setForm
 * @param {boolean}  root0.ready         the saved settings have actually been read
 * @param {string}   [root0.placeholder] shown in the selects while `! ready`
 */
const ScoringRulePanel = ( { form, setForm, ready, placeholder } ) => {
	const {
		isRuleDisabled,
		isRateLimit,
		isRateLimitThresholdInvalid,
		updateScoringRule,
	} = useScoringRulePanel( {
		form,
		setForm,
	} );
	const {
		threshold,
		action,
		duration,
		enabled,
		rate_limit_threshold: rateLimitThreshold,
		rate_limit_interval_ms: rateLimitIntervalMs,
	} = form.scoring_rule;
	// Until the rule has been read the draft only holds `buildInitialSettings()`,
	// so nothing here may render as a chosen value: the slider sits at its
	// minimum (an empty track, the handle at the start), the value box shows a
	// dash and the selects fall back to the placeholder. Left on the draft's 60
	// the slider would report `aria-valuenow=60` as the zone's threshold.

	return (
		<PageCard
			title={ __( 'Scoring rule' ) }
			subtitle={ __(
				'Set the bot score threshold, action and duration'
			) }
			actions={
				<HeaderSelect
					options={ MODE_OPTIONS }
					value={ ready ? form.mode : undefined }
					placeholder={ placeholder }
					onChange={ ( mode ) =>
						setForm( ( prev ) => ( { ...prev, mode } ) )
					}
					ariaLabel={ __( 'Detection mode' ) }
				/>
			}
			contentClassName={ s.content }
		>
			<div className={ `${ s.field } ${ s.thresholdField }` }>
				<label htmlFor="scoring-threshold" className={ s.fieldLabel }>
					{ __( 'Score threshold' ) }
				</label>
				<div className={ s.sliderRow }>
					<Slider
						id="scoring-threshold"
						min={ MIN }
						max={ MAX }
						step={ 10 }
						value={ ready ? threshold : MIN }
						ariaValueText={ ready ? undefined : placeholder }
						disabled={ isRuleDisabled }
						onChange={ ( value ) =>
							updateScoringRule( { threshold: value } )
						}
					/>
					<span
						className={ `${ s.valueBox } ${
							isRuleDisabled ? '' : s.valueBoxActive
						}` }
					>
						{ ready ? threshold : '—' }
					</span>
				</div>
			</div>

			<div className={ s.field }>
				<span id="bot-scoring-action" className={ s.fieldLabel }>
					{ __( 'Action' ) }
				</span>
				<Select
					className={ s.select }
					ariaLabelledBy="bot-scoring-action"
					options={ SCORING_ACTION_OPTIONS }
					value={ ready ? action : undefined }
					placeholder={ placeholder }
					disabled={ isRuleDisabled }
					onChange={ ( value ) =>
						updateScoringRule( { action: value } )
					}
				/>
			</div>
			<div className={ s.field }>
				<span id="bot-scoring-duration" className={ s.fieldLabel }>
					{ __( 'Action duration' ) }
				</span>
				<Select
					className={ s.select }
					ariaLabelledBy="bot-scoring-duration"
					options={ DURATION_OPTIONS }
					value={ ready ? duration : undefined }
					placeholder={ placeholder }
					disabled={ isRuleDisabled }
					onChange={ ( value ) =>
						updateScoringRule( {
							duration: Number( value ),
						} )
					}
				/>
			</div>
			<div className={ `${ s.field } ${ s.toggleField }` }>
				<span className={ s.fieldLabel }>{ __( 'Enable rule' ) }</span>
				<div className={ s.toggleSlot }>
					<Toggle
						active={ Boolean( enabled ) }
						unknown={ ! ready }
						disabled={ isRuleDisabled }
						onClick={ () =>
							updateScoringRule( { enabled: ! enabled } )
						}
						label={ __( 'Enable rule' ) }
					/>
				</div>
			</div>

			{ isRateLimit && (
				<div className={ s.rateLimitRow }>
					<div className={ s.field }>
						<label
							htmlFor="scoring-rate-limit-threshold"
							className={ s.fieldLabel }
						>
							{ __( 'Requests limit' ) }
						</label>
						<NumberInput
							id="scoring-rate-limit-threshold"
							min={ RATE_LIMIT_THRESHOLD.min }
							max={ RATE_LIMIT_THRESHOLD.max }
							value={ ready ? rateLimitThreshold : '' }
							placeholder={ placeholder }
							invalid={ isRateLimitThresholdInvalid }
							ariaDescribedBy={ RATE_LIMIT_THRESHOLD_HINT_ID }
							disabled={ isRuleDisabled }
							onChange={ ( value ) =>
								updateScoringRule( {
									rate_limit_threshold: Number( value ),
								} )
							}
						/>
					</div>
					<div className={ s.field }>
						<span
							id="bot-scoring-interval"
							className={ s.fieldLabel }
						>
							{ __( 'Per interval' ) }
						</span>
						<Select
							className={ s.select }
							ariaLabelledBy="bot-scoring-interval"
							options={ RATE_LIMIT_INTERVAL_OPTIONS }
							value={ ready ? rateLimitIntervalMs : undefined }
							placeholder={ placeholder }
							disabled={ isRuleDisabled }
							onChange={ ( value ) =>
								updateScoringRule( {
									rate_limit_interval_ms: Number( value ),
								} )
							}
						/>
					</div>
					<p
						id={ RATE_LIMIT_THRESHOLD_HINT_ID }
						aria-live="polite"
						className={ `${ s.rateLimitHint } ${
							isRateLimitThresholdInvalid ? s.rateLimitError : ''
						}` }
					>
						{ isRateLimitThresholdInvalid
							? sprintf(
									/* translators: 1: the lowest requests limit, 2: the highest requests limit */
									__(
										'Enter a whole number from %1$d to %2$d. Changes are not saved until then.'
									),
									RATE_LIMIT_THRESHOLD.min,
									RATE_LIMIT_THRESHOLD.max
							  )
							: __(
									'Requests over the limit are answered with 429 Too Many Requests.'
							  ) }
					</p>
				</div>
			) }
		</PageCard>
	);
};

export default ScoringRulePanel;
