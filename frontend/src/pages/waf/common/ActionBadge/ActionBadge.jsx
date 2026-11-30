import { __ } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';
import { humanizeKey, ownLabel } from '../../../../lib/humanizeKey';
import { ACTION_LABELS_BY_SYSTEM_TYPE } from '../../../../lib/securityEventLabels';
import { WAF_ACTION_LABELS } from '../../constants';

/**
 * Coloured action pill. Block is the strongest tone (critical), Challenge
 * caution, Allow success, and Log silver — a passive "observed" outcome, the
 * colour AI Bot Detection gives the same label. The tone follows the action
 * key; the text comes from the vocabulary of the surface:
 *
 * - `ActionBadge`: a WAF rule's action (`WAF_ACTION_LABELS`) — the rule
 *   tables (Custom Rules, Rate Limiting, the IP access list and its history);
 * - `SecurityEventActionBadge`: a security event's action
 *   (`ACTION_LABELS_BY_SYSTEM_TYPE`, where `challenge` is "Managed
 *   Challenge") — the WAF Events log, the Dashboard's Firewall Events card and
 *   Live Traffic's firewall decision, so they read as the event filter and
 *   detail do.
 *
 * An action the vocabulary does not name is shown in its readable form
 * (`lib/humanizeKey`), an empty or missing one as "Unknown"; neither has a
 * tone, and neither is ever the raw value or an empty pill.
 */
const ACTION_TONE = {
	challenge: BadgeTones.CAUTION,
	block: BadgeTones.CRITICAL,
	allow: BadgeTones.SUCCESS,
	log: BadgeTones.SILVER,
};

const UNKNOWN = __( 'Unknown' );

const actionPill = ( labels, action ) => {
	const key = String( action ?? '' );
	return (
		<Badge tone={ ownLabel( ACTION_TONE, key ) }>
			{ ownLabel( labels, key ) ?? ( humanizeKey( key ) || UNKNOWN ) }
		</Badge>
	);
};

export const ActionBadge = ( { action } ) =>
	actionPill( WAF_ACTION_LABELS, action );

export const SecurityEventActionBadge = ( { action } ) =>
	actionPill( ACTION_LABELS_BY_SYSTEM_TYPE, action );
