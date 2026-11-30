/**
 * The draft model behind the AI Bot Detection Settings tab, kept out of the
 * business hook so the two decisions worth getting right here are testable
 * without rendering: whether the screen may write at all, and what exactly it
 * writes.
 *
 * `PUT /ai-bot-detection/settings` rebuilds `mode`, `scoring_rule` and
 * `modules` from the request with no merge (`AiBotDetectionController::
 * update_settings()`), so the payload below is the zone's whole bot policy —
 * and the initial settings are a shape to paint, never a payload.
 */

import {
	RATE_LIMIT_ACTION,
	RATE_LIMIT_DEFAULTS,
	isValidRateLimitThreshold,
	toRateLimitThreshold,
} from '../../rateLimit';

/**
 * The draft's shape before anything has been read. Returns a fresh object each
 * call: it seeds two independent `useState`s, which must not share a reference.
 *
 * @return {Object} An unread settings draft.
 */
export const buildInitialSettings = () => ( {
	mode: 'default',
	scoring_rule: {
		threshold: 60,
		action: 'challenge',
		duration: 1800,
		enabled: true,
		rate_limit_threshold: RATE_LIMIT_DEFAULTS.threshold,
		rate_limit_interval_ms: RATE_LIMIT_DEFAULTS.intervalMs,
	},
	modules: [],
} );

export const cloneState = ( value ) => JSON.parse( JSON.stringify( value ) );

/**
 * Whether the saved settings have actually been read. A query that failed
 * settles with `data` undefined and `isLoading` false, so "not loading" is not
 * "read" — the draft still holds `buildInitialSettings()`, and saving it would
 * replace the zone's scoring rule with the literal defaults and its module set
 * with an empty list.
 *
 * @param {*} settings Query data, as the data layer hands it over.
 * @return {boolean} True once a snapshot has landed.
 */
export const settingsReady = ( settings ) => undefined !== settings;

/**
 * Whether the draft may be saved as it stands. A requests limit outside its
 * range is shown as an error and kept out of the autosave: the payload would
 * otherwise cap it or send 0 (the default) instead of what the field shows.
 * It is checked only in the custom mode and for the rate limit action: outside
 * the custom mode the field is locked, so its value must not hold the save.
 *
 * @param {Object} form The current draft.
 * @return {boolean} False while a field holds a value that cannot be saved.
 */
export const draftValid = ( form ) =>
	form.mode !== 'custom' ||
	form.scoring_rule.action !== RATE_LIMIT_ACTION ||
	isValidRateLimitThreshold( form.scoring_rule.rate_limit_threshold );

/**
 * The wire payload for one autosave. `use_custom_rules` belongs to the Coraza
 * module alone — the panel renders its toggle for no other module, and the
 * mapper on the read side leaves the key undefined everywhere else.
 *
 * @param {Object} form The current draft.
 * @return {Object} The body for `PUT /ai-bot-detection/settings`.
 */
export const toSettingsPayload = ( form ) => ( {
	mode: form.mode,
	scoring_rule: {
		threshold: Number( form.scoring_rule.threshold ),
		action: form.scoring_rule.action,
		duration: Number( form.scoring_rule.duration ),
		enabled: Boolean( form.scoring_rule.enabled ),
		rate_limit_threshold: toRateLimitThreshold(
			form.scoring_rule.rate_limit_threshold
		),
		rate_limit_interval_ms:
			Number( form.scoring_rule.rate_limit_interval_ms ) || 0,
	},
	modules: form.modules.map( ( module ) => ( {
		code: module.code,
		enabled: Boolean( module.enabled ),
		weight: Number( module.weight ),
		...( module.code === 'coraza' && {
			use_custom_rules: Boolean( module.use_custom_rules ),
		} ),
	} ) ),
} );
