import { __, sprintf } from 'lib/i18n';

/* translators: 1: a sentence without its closing period, 2: the sentence that follows it. */
const TWO_SENTENCES = __( '%1$s. %2$s' );

// A question mark, exclamation mark or ellipsis already closes the first sentence.
const CLOSED = /[!?…]$/;

/**
 * Two texts shown as consecutive sentences. A message that is a single
 * sentence carries no closing period, so a plain space between two of them
 * reads as one sentence; the pattern supplies the period between them and a
 * translator can change it. A period the first part already carries is not
 * doubled, and the end of the second part is left as it is.
 *
 * @param {string} first  Translated sentence, with or without closing punctuation.
 * @param {string} second Translated sentence that follows it.
 * @return {string} Both sentences, or the one that is not empty.
 */
export const joinSentences = ( first, second ) => {
	const lead = typeof first === 'string' ? first.trim() : '';
	const rest = typeof second === 'string' ? second.trim() : '';

	if ( ! lead || ! rest ) {
		return lead || rest;
	}

	if ( CLOSED.test( lead ) ) {
		return `${ lead } ${ rest }`;
	}

	return sprintf( TWO_SENTENCES, lead.replace( /[.\s]+$/, '' ), rest );
};
