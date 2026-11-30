import { useCallback } from '@wordpress/element';
import { RATE_LIMIT_ACTION } from '../../../constants';
import { draftValid } from '../../../Settings/hooks/botDetectionSettingsDraft';

/**
 * Scoring-rule field editing for the Scoring Rule panel. Derives the
 * disabled state (only editable in "custom" mode), whether the rate limit
 * fields show, whether the requests limit is out of range (the form hook does
 * not save it then), and a partial-update helper over the shared settings
 * draft.
 * @param {Object}   root0
 * @param {Object}   root0.form
 * @param {Function} root0.setForm
 */
export const useScoringRulePanel = ( { form, setForm } ) => {
	const isRuleDisabled = form.mode !== 'custom';
	const isRateLimit = form.scoring_rule.action === RATE_LIMIT_ACTION;
	// The same rule that holds the autosave, so the error shows exactly when
	// the draft is not saved.
	const isRateLimitThresholdInvalid = ! draftValid( form );

	const updateScoringRule = useCallback(
		( changes ) =>
			setForm( ( prev ) => ( {
				...prev,
				scoring_rule: { ...prev.scoring_rule, ...changes },
			} ) ),
		[ setForm ]
	);

	return {
		isRuleDisabled,
		isRateLimit,
		isRateLimitThresholdInvalid,
		updateScoringRule,
	};
};
