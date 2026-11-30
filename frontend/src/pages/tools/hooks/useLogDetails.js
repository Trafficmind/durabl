import { BadgeTones } from 'components/Badge';
import { canManageNetwork } from 'lib/networkScope';
import { formatDateTimeStamp } from 'lib/dates';
import { getReasonPhrase } from 'lib/httpStatus';
import { RESULT_LABELS, systemTypeBadgeClass } from '../constants';
import { formatTransferSize } from '../lib/logDisplay';
import { useBlockIpMutation } from './useBlockIpApi';

// The result badge's tone, by the tone key `systemTypeBadgeClass()` returns.
const RESULT_TONE = {
	'badge-allow': BadgeTones.SUCCESS,
	'badge-block': BadgeTones.CRITICAL,
	'badge-challenge': BadgeTones.CAUTION,
};

// The header's status badge: a response status as every surface names one
// (`lib/httpStatus` → `getReasonPhrase()`, `404 Not Found`), the dash for a
// row with none (missing, empty or 0 — no response was sent).
const NO_STATUS = '–';

const statusLabelOf = ( status ) =>
	Number( status ) > 0 ? getReasonPhrase( status ) : NO_STATUS;

// The expanded row is rendered straight from the list row. There is no by-id
// re-fetch: the endpoint projected the very same columns as the listing, so it
// re-requested a payload the caller already had, and request-log rows are
// immutable once written.
/**
 * @param {Object}   root0
 * @param {Object}   root0.seed                   the list row the panel details
 * @param {Function} [root0.onViewRecentRequests] `( ip ) => void` — narrows the
 *                                                log to the row's address
 */
export const useLogDetails = ( { seed, onViewRecentRequests } ) => {
	// Its toast reports the block or its failure, as on every Tools tab.
	const block = useBlockIpMutation();

	// Same rule as useLiveTraffic: the access rules are the network's, so a
	// subsite administrator never gets the action.
	const canBlockIp = canManageNetwork();

	// A row with no type was passed through, like `proxy` ("Allowed").
	const tone = systemTypeBadgeClass( seed.system_type );
	const username = seed.username ? String( seed.username ) : '';

	return {
		log: seed,
		hasUser: Number.isFinite( seed.user_id ) && seed.user_id > 0,
		resultLabel: RESULT_LABELS[ tone ],
		resultTone: RESULT_TONE[ tone ],
		statusLabel: statusLabelOf( seed.response_status ),
		time: formatDateTimeStamp( seed.created_at ),
		requestSize: formatTransferSize( seed.bytes_in ),
		responseSize: formatTransferSize( seed.bytes_out ),
		username,
		// The avatar's letter: the first character of the username.
		initial: username ? username.charAt( 0 ).toUpperCase() : '?',
		canBlockIp,
		blocking: block.isPending,
		handleBlockIP: () => {
			if ( canBlockIp && seed.ip ) {
				block.mutate( seed.ip );
			}
		},
		handleViewRecentRequests: () => {
			if ( seed.ip && onViewRecentRequests ) {
				onViewRecentRequests( seed.ip );
			}
		},
	};
};
