import { __ } from 'lib/i18n';
import { OwaspMatches } from 'components/OwaspMatches';
import { SecurityEventActionBadge } from '../../../waf/common/ActionBadge';
import { useFirewallDecision } from '../../hooks/useFirewallDecision';
import { DetailCard, DetailField } from '../DetailCard';

/**
 * Why the firewall decided what it did about this request: the layer, the
 * action, the matched rule, and for an OWASP match its total anomaly score and
 * the matched rules. Nothing for a request no layer decided anything about.
 * Every value is rendered as text.
 *
 * @param {Object}  props
 * @param {Object}  props.row    The decorated Live Traffic row.
 * @param {boolean} [props.wide] Spans the whole panel.
 */
export const FirewallDecisionCard = ( { row, wide = false } ) => {
	const decision = useFirewallDecision( row );

	if ( ! decision ) {
		return null;
	}

	return (
		<DetailCard title={ __( 'Firewall decision' ) } wide={ wide }>
			<DetailField label={ __( 'Service' ) } value={ decision.service } />
			<DetailField
				label={ __( 'Action taken' ) }
				value={
					<SecurityEventActionBadge action={ decision.action } />
				}
			/>
			{ decision.rule && (
				<DetailField label={ __( 'Rule' ) } value={ decision.rule } />
			) }
			{ decision.allowedBy && (
				<DetailField
					label={ __( 'Allow' ) }
					value={ decision.allowedBy }
				/>
			) }
			{ null !== decision.score && (
				<DetailField
					label={ __( 'Anomaly score' ) }
					value={ decision.score }
				/>
			) }
			{ decision.groups.length > 0 && (
				<OwaspMatches groups={ decision.groups } />
			) }
		</DetailCard>
	);
};
