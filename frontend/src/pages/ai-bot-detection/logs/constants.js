import { __ } from 'lib/i18n';
import { humanizeKey, ownLabel } from '../../../lib/humanizeKey';

// The two listings behind the Logs tab. They come from different stores upstream
// (`mode` on the actions endpoint) and share no rows: `actions` is the access
// rules the detector or an operator created, `logs` is the detections that
// never became one.
export const LIST_MODES = {
	ACTIONS: 'actions',
	LOGS: 'logs',
};

export const DEFAULT_LIST_MODE = LIST_MODES.ACTIONS;

export const LIST_MODE_OPTIONS = [
	{ value: LIST_MODES.ACTIONS, label: __( 'Actions' ) },
	{ value: LIST_MODES.LOGS, label: __( 'Logs' ) },
];

const UNKNOWN = __( 'Unknown' );

// What a row's action is called: the action badge and the action filter.
export const ACTION_LABELS = {
	block: __( 'Block' ),
	challenge: __( 'Challenge' ),
	allow: __( 'Allow' ),
	rate_limit: __( 'Rate Limit' ),
	// Analyzed but not acted on — a plain log row with no rule behind it.
	processed: __( 'Log' ),
};

// What a row's rule status is called: the status badge and the status filter.
export const STATUS_LABELS = {
	active: __( 'Active' ),
	expired: __( 'Expired' ),
	deleted: __( 'Deleted' ),
};

/**
 * The label of a value in one of the maps above, matched exactly; a value the
 * map does not name yet in its readable form (`lib/humanizeKey`,
 * `new_action` → "New action"); an empty or missing value "Unknown". Never
 * the raw key.
 *
 * @param {Object} labels the label map
 * @param {*}      value  the wire value
 * @return {string} the label
 */
const labelOf = ( labels, value ) =>
	ownLabel( labels, String( value ?? '' ) ) ??
	( humanizeKey( value ) || UNKNOWN );

export const actionLabel = ( action ) => labelOf( ACTION_LABELS, action );
export const statusLabel = ( status ) => labelOf( STATUS_LABELS, status );

// The values each filter offers, in its order. The label maps above only name
// them; a value a map names is not offered for that reason alone.
export const FILTERABLE_ACTIONS = [
	'challenge',
	'block',
	'rate_limit',
	'allow',
];
export const FILTERABLE_STATUSES = [ 'active', 'expired', 'deleted' ];

export const ACTION_FILTER_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...FILTERABLE_ACTIONS.map( ( value ) => ( {
		value,
		label: actionLabel( value ),
	} ) ),
];

export const STATUS_FILTER_OPTIONS = [
	{ value: '', label: __( 'All statuses' ) },
	...FILTERABLE_STATUSES.map( ( value ) => ( {
		value,
		label: statusLabel( value ),
	} ) ),
];
