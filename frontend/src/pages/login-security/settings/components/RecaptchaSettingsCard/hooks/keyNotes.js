import { KEY_CHECK } from './siteKeyCheck';

/**
 * Which note the key rows show, and where. A note about one key sits in that
 * key's row, beside the field it frames: the site key's format, or Google not
 * accepting the site key. The note beside Save keys, in the secret key's row,
 * speaks for the pair and the check itself — checking, accepted, Google out of
 * reach — else a secret in the wrong format, else, switched on in the draft with
 * no pair stored, that Save changes waits for the keys. One note at a time: while
 * the site key is refused, nothing is said beside Save keys.
 *
 * @param {Object}      state
 * @param {string|null} state.keyCheck        the check's outcome (`KEY_CHECK`)
 * @param {boolean}     state.siteKeyFormat   the site key is in the wrong format
 * @param {boolean}     state.secretKeyFormat the secret key is in the wrong format
 * @param {boolean}     state.keysMissing     on in the draft with no pair stored
 * @return {{siteKey: string|null, pair: string|null}} a `KEY_CHECK` outcome,
 *                                                       `format` or `missing`
 */
export const keyNotes = ( {
	keyCheck,
	siteKeyFormat,
	secretKeyFormat,
	keysMissing,
} ) => {
	if ( KEY_CHECK.FAILS === keyCheck ) {
		return { siteKey: KEY_CHECK.FAILS, pair: null };
	}

	return {
		siteKey: siteKeyFormat ? 'format' : null,
		pair:
			keyCheck ??
			( secretKeyFormat ? 'format' : null ) ??
			( keysMissing ? 'missing' : null ),
	};
};
