import { Badge, BadgeTones } from 'components/Badge';
import { ownLabel } from '../../../../../lib/humanizeKey';
import { statusLabel } from '../../constants';

// Active is success-green; expired/deleted are the grey badge. The tone follows
// the raw status, whatever the label reads; a status this map does not hold as
// its own property takes none.
const STATUS_TONE = {
	active: BadgeTones.SUCCESS,
	expired: BadgeTones.SILVER,
	deleted: BadgeTones.SILVER,
};

const StatusBadge = ( { status } ) => {
	// Processed rows have no rule lifecycle behind them — the cell stays empty.
	if ( ! status || 'processed' === status ) {
		return null;
	}

	return (
		<Badge tone={ ownLabel( STATUS_TONE, String( status ) ) }>
			{ statusLabel( status ) }
		</Badge>
	);
};

export default StatusBadge;
