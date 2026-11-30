import { __ } from 'lib/i18n';
import ActionBadge from '../ActionBadge';
import s from './styles.module.css';

const Item = ( { label, children } ) => (
	<>
		<span className={ s.label }>{ label }</span>
		<span className={ s.value }>{ children }</span>
	</>
);

/**
 * What a log row decided and where its traffic came from, shown above the score
 * breakdown (Figma 12120:376167): the action, how the score met the threshold,
 * and the host, ASN, provider and User-Agent behind it — labels in one line,
 * their values under them. Items the row does not have are left out.
 *
 * @param {Object}  root0
 * @param {string}  root0.action   `block`, `challenge`, `allow` or `processed`
 * @param {boolean} root0.isManual
 * @param {Object}  root0.evidence from `buildEvidence`
 */
const DecisionEvidence = ( { action, isManual, evidence } ) => (
	<section className={ s.card }>
		<div className={ s.head }>
			<h2 className={ s.title }>{ __( 'Decision' ) }</h2>
		</div>
		<div className={ s.items }>
			<Item label={ __( 'Action' ) }>
				{ 'processed' === action ? (
					__( 'No action' )
				) : (
					<ActionBadge action={ action } />
				) }
			</Item>
			{ isManual && (
				<Item label={ __( 'Source' ) }>{ __( 'Manual' ) }</Item>
			) }
			{ evidence.threshold && (
				<Item label={ __( 'Threshold' ) }>{ evidence.threshold }</Item>
			) }
			{ evidence.skipReason && (
				<Item label={ __( 'No action because' ) }>
					{ evidence.skipReason }
				</Item>
			) }
			{ evidence.host && (
				<Item label={ __( 'Host' ) }>{ evidence.host }</Item>
			) }
			{ evidence.asn && (
				<Item label={ __( 'Network' ) }>{ evidence.asn }</Item>
			) }
			{ evidence.userAgent && (
				<Item label={ __( 'User-Agent' ) }>
					<span className={ s.userAgent }>
						{ evidence.userAgent }
					</span>
				</Item>
			) }
		</div>
	</section>
);

export default DecisionEvidence;
