import { Badge, BadgeTones } from 'components/Badge';
import { ownLabel } from '../../../../../lib/humanizeKey';
import { actionLabel } from '../../constants';
import s from './styles.module.css';

// "Log" is the grey badge; the acting verdicts keep their own colours. The
// tone follows the raw action, whatever the label reads; an action these maps
// do not hold as their own property takes none.
const ACTION_TONE = {
	block: BadgeTones.CRITICAL,
	challenge: BadgeTones.CAUTION,
	allow: BadgeTones.SUCCESS,
	processed: BadgeTones.SILVER,
};

// Rate limit's ground is the stronger pink tint, which no Badge tone covers.
const ACTION_CLASS = {
	rate_limit: s.rateLimit,
};

const ActionBadge = ( { action } ) => (
	<Badge
		tone={ ownLabel( ACTION_TONE, String( action ?? '' ) ) }
		className={ ownLabel( ACTION_CLASS, String( action ?? '' ) ) }
	>
		{ actionLabel( action ) }
	</Badge>
);

export default ActionBadge;
