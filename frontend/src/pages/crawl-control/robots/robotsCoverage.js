import { __, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/utils';

/**
 * Explain the observed subset without turning missing coverage into a zero.
 *
 * @param {Object} coverage Optional local coverage of the availability report.
 * @return {Object} Local-only copy: `note` explains what the local view
 *                  measures, `details` carries its counts and retention;
 *                  absent metadata preserves the edge view.
 */
export const robotsCoverageView = ( coverage ) => {
	if ( coverage?.source !== 'local' ) {
		return {
			isLocal: false,
			note: undefined,
			details: undefined,
			emptyLabel: undefined,
		};
	}

	const notes = [
		__(
			'Only requests reaching WordPress are counted. Static robots.txt files and background checks are excluded.'
		),
	];
	const details = [];
	if ( coverage.collection_enabled === false ) {
		notes.push( __( 'Collection is off; showing retained data' ) );
	}
	if ( Number.isInteger( coverage.unknown_requests ) ) {
		details.push(
			sprintf(
				/* translators: %d: requests without a known robots.txt policy result. */
				__( 'Unknown: %d' ),
				coverage.unknown_requests
			)
		);
	}
	if ( Number.isInteger( coverage.pending_requests ) ) {
		details.push(
			sprintf(
				/* translators: %d: requests still awaiting background policy evaluation. */
				__( 'Pending: %d' ),
				coverage.pending_requests
			)
		);
	}
	if (
		Number.isInteger( coverage.retention_days ) &&
		Number.isInteger( coverage.row_limit )
	) {
		details.push(
			sprintf(
				/* translators: 1: retention in days, 2: maximum retained request count. */
				__(
					'Data retained for up to %1$d days or %2$s requests; coverage may be incomplete.'
				),
				coverage.retention_days,
				formatCount( coverage.row_limit )
			)
		);
	}
	return {
		isLocal: true,
		note: notes.join( ' ' ),
		details: details.length ? details.join( ' · ' ) : undefined,
		emptyLabel: __(
			'No robots.txt requests recorded. Availability could not be assessed.'
		),
	};
};
