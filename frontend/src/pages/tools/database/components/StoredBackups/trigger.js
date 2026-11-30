import { __ } from 'lib/i18n';

// The reasons a safety backup can carry (`reason.kind`), each its own trigger.
const SAFETY_REASONS = [ 'find_replace', 'restore' ];

const LABEL = {
	manual: __( 'Manual' ),
	scheduled: __( 'Scheduled' ),
	uploaded: __( 'Uploaded' ),
	find_replace: __( 'Find and replace' ),
	restore: __( 'Before restore' ),
	safety: __( 'Safety backup' ),
};

// `BadgeTones` values: a safety backup reads as caution, as in the design.
const TONE = {
	manual: 'accent',
	scheduled: 'silver',
	uploaded: 'silver',
	find_replace: 'caution',
	restore: 'caution',
	safety: 'caution',
};

/**
 * What started a backup, as the Available backups table names it: the backup's
 * type, and for a safety backup the operation it was taken before (Find and
 * replace, or a restore). A type the tab does not know keeps its own name and
 * no tone.
 *
 * @param {Object}  backup        a backup from the backups read
 * @param {string}  backup.type   `manual` | `scheduled` | `safety` | `uploaded`
 * @param {?Object} backup.reason why a safety backup was taken (`kind`)
 * @return {{key: string, label: string, tone: (string|undefined)}} the trigger
 */
export const backupTrigger = ( { type, reason } ) => {
	let key = type;
	if ( 'safety' === type && SAFETY_REASONS.includes( reason?.kind ) ) {
		key = reason.kind;
	}

	return { key, label: LABEL[ key ] ?? type, tone: TONE[ key ] };
};
