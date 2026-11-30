import { __, _n, sprintf } from 'lib/i18n';

/**
 * What the Public Suffix List row says about the list in use: only that the
 * built-in list stands in for the full one. A downloaded list needs no note.
 *
 * @param {Object|undefined} summary `public_suffix_list` from the passkeys answer
 * @return {string} one line, empty until the answer is read and for a
 *         downloaded list
 */
export const suffixListStatus = ( summary ) => {
	if (
		! summary ||
		( 'downloaded' === summary.source && summary.updated_at )
	) {
		return '';
	}

	return __( 'Using the built-in list until the full list is downloaded' );
};

/**
 * How an update's answer is reported.
 *
 * @param {Object} data the update route's answer
 * @return {{held: Object|null, message: string, tone: string}} `held` is the
 *         candidate waiting for a confirmation; otherwise `message` is shown as a
 *         toast of `tone`.
 */
export const suffixListOutcome = ( data ) => {
	if ( 'confirmation_required' === data?.status ) {
		return {
			held: {
				token: data.confirmation_token,
				affected: data.affected ?? [],
				total: data.affected_total ?? 0,
			},
			message: '',
			tone: '',
		};
	}

	if ( 'up_to_date' === data?.status ) {
		return {
			held: null,
			message: __( 'The Public Suffix List is already up to date' ),
			tone: 'info',
		};
	}

	return {
		held: null,
		message: __( 'Public Suffix List updated' ),
		tone: 'success',
	};
};

/**
 * The confirmation dialog's list: one line per host the held list would move, with
 * the passkeys there, and how many more the server counted beyond those it listed.
 *
 * @param {Object|null} held the candidate from {@see suffixListOutcome}
 * @return {string[]} lines to show
 */
export const heldHostLines = ( held ) => {
	const affected = held?.affected ?? [];
	const lines = affected.map( ( host ) =>
		sprintf(
			/* translators: 1: a site's host; 2: its current passkey domain; 3: the new one; 4: passkeys registered there */
			_n(
				'%1$s: %2$s → %3$s (%4$d passkey)',
				'%1$s: %2$s → %3$s (%4$d passkeys)',
				host.passkeys
			),
			host.host,
			host.current,
			host.proposed,
			host.passkeys
		)
	);
	const more = ( held?.total ?? 0 ) - affected.length;

	if ( more > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: sites affected beyond the ones listed */
				_n( 'and %d more site', 'and %d more sites', more ),
				more
			)
		);
	}

	return lines;
};
