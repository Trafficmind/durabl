/**
 * The pill tones a reputation row's verdict is drawn in (`ReputationCard` maps
 * them to `Badge` tones): red for a listing, amber for a match that carries no
 * penalty, grey for a provider that gave no answer. The projection
 * (`overview/hooks/reputationCardData.js`) names a row's pills with them.
 */
export const PillTone = {
	CRITICAL: 'critical',
	CAUTION: 'caution',
	NEUTRAL: 'neutral',
};
