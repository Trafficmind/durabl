import { __, sprintf } from 'lib/i18n';
import { skipReasonLabel } from '../ScoreDetails/constants';

// Two decimals at most: the panel stores the score rounded to two, and the
// threshold is a whole number in practice, so "60" must not read "60.00".
const plain = ( value ) => String( Number( Number( value ).toFixed( 2 ) ) );

/**
 * One sentence on how the score met the threshold of the decision, or '' when
 * the row recorded none (a manual action, or a row from before it was stored).
 *
 * The cron's own verdict wins over a comparison here: the stored score is
 * rounded, so 59.996 against 60 is stored as 60 yet was below the threshold.
 *
 * @param {Object}      root0
 * @param {number}      root0.score
 * @param {number|null} root0.threshold
 * @param {string}      root0.skipReason the raw skip reason, '' when none
 */
export const thresholdSentence = ( { score, threshold, skipReason } ) => {
	if ( null === threshold || undefined === threshold ) {
		return '';
	}

	// Both strings are translated unconditionally: a ternary between two
	// __() calls is folded by Terser and drops both from the catalogue.
	const sentence = {
		reached: sprintf(
			/* translators: 1: the score, 2: the threshold it was compared with */
			__( 'Score %1$s reached the threshold of %2$s' ),
			plain( score ),
			plain( threshold )
		),
		below: sprintf(
			/* translators: 1: the score, 2: the threshold it was compared with */
			__( 'Bot score %1$s is below the threshold of %2$s' ),
			plain( score ),
			plain( threshold )
		),
	};
	const below =
		'score_below_threshold' === skipReason ||
		( ! skipReason && Number( score ) < Number( threshold ) );

	return below ? sentence.below : sentence.reached;
};

/**
 * "AS64500 · Example Networks", the number alone when the provider is unknown,
 * or '' when the row has no ASN.
 *
 * @param {number} asn
 * @param {string} organization
 */
export const asnText = ( asn, organization ) => {
	if ( ! ( asn > 0 ) ) {
		return '';
	}

	return organization ? `AS${ asn } · ${ organization }` : `AS${ asn }`;
};

/**
 * The evidence of one log row that the score breakdown does not carry: what was
 * decided, against which threshold, and where the traffic came from.
 *
 * `skipReason` is why a scored row got no action; it sits beside the threshold
 * sentence because a score at or above the threshold reads as if an action
 * should have followed.
 *
 * @param {Object} row a mapped log row
 */
export const buildEvidence = ( row ) => ( {
	// A manual action has no score to compare, so no sentence either.
	threshold: row.isManual
		? ''
		: thresholdSentence( {
				score: row.rawScore,
				threshold: row.threshold,
				skipReason: row.skipReason || '',
		  } ),
	skipReason:
		! row.isManual && 'processed' === row.action && row.skipReason
			? skipReasonLabel( row.skipReason )
			: '',
	// Shown whether or not the Domain column is: the log lists the whole zone,
	// so on a single site a row may come from a host that is not the site.
	host: row.trafficHost || '',
	asn: asnText( row.asn, row.asnOrganization ),
	userAgent: row.userAgent || '',
} );

export const hasEvidence = ( evidence ) =>
	Boolean(
		evidence.threshold ||
			evidence.skipReason ||
			evidence.host ||
			evidence.asn ||
			evidence.userAgent
	);
