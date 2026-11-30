import { __ } from 'lib/i18n';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { Badge, BadgeTones } from 'components/Badge';
import styles from './styles.module.css';

const EDGE_ONLY_EXPLANATION = __(
	'This rule is enforced at the Trafficmind edge and does not run on this WordPress server'
);

/**
 * A rule's description, with an "Edge only" badge when this server does not run the
 * rule (`local: 'inactive'` — a CRS rule the local engine cannot evaluate). Its switch
 * still works: the setting is kept and reaches the edge.
 *
 * @param {Object} props
 * @param {Object} props.rule an OWASP rule row (`description`, `local`)
 */
const RuleDescription = ( { rule } ) => (
	<div className={ styles.description }>
		<TruncatedLabel
			text={ rule.description }
			className={ styles.descriptionLabel }
			offsetX={ 1 }
		/>
		{ 'inactive' === rule.local && (
			<span className={ styles.edgeOnly } title={ EDGE_ONLY_EXPLANATION }>
				<Badge tone={ BadgeTones.SILVER } size="sm">
					{ __( 'Edge only' ) }
				</Badge>
				{ /* The title attribute alone is unreachable by keyboard and touch users. */ }
				<span className={ styles.srOnly }>
					{ ' ' + EDGE_ONLY_EXPLANATION }
				</span>
			</span>
		) }
	</div>
);

export default RuleDescription;
