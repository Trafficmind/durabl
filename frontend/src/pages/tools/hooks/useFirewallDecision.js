import { useMemo } from '@wordpress/element';
import { firewallDecision } from './firewallDecision';

/**
 * Business hook for the Live Traffic "Firewall decision" card: the layer, the
 * action, the matched rule and the OWASP matches of the row, or `null` when
 * the firewall decided nothing about it.
 *
 * @param {Object} row A decorated `GET /request-logs` row.
 * @return {?Object} The decision ({@see firewallDecision}).
 */
export const useFirewallDecision = ( row ) =>
	useMemo( () => firewallDecision( row ), [ row ] );
