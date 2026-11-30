import { Fragment } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';
import { ChevronDownIcon } from 'assets/icons';
import { TruncatedLabel } from '../TruncatedLabel';
import { useOwaspMatches } from './hooks/useOwaspMatches';
import s from './styles.module.css';

// A label / value pair used in the Coraza rule columns.
const Slot = ( { label, children } ) => (
	<div className={ s.slot }>
		<span className={ s.slotLabel }>{ label }</span>
		<span className={ s.slotValue }>{ children }</span>
	</div>
);

// One "• Label   value" line inside Match Details.
const MatchLine = ( { label, value } ) => (
	<div className={ s.matchLine }>
		<span className={ s.matchLabel }>{ label }</span>
		<span className={ s.matchValue }>{ value }</span>
	</div>
);

/**
 * The matched OWASP rules of one request, one collapsible accordion per rule
 * group (all collapsed at first): rule id, description, score, match count and
 * the match details. Every value is rendered as text. Shared by the WAF Events
 * row and the Live Traffic request details.
 *
 * @param {Object}                                       props
 * @param {Array<{group: string, rules: Array<Object>}>} props.groups From `parseOwaspGroups()`.
 */
export const OwaspMatches = ( { groups } ) => {
	const { isOpen, toggle } = useOwaspMatches();

	return (
		<div className={ s.groups }>
			{ groups.map( ( { group, rules } ) => (
				<div key={ group } className={ s.accordion }>
					<button
						type="button"
						className={ classNames( s.accordionHeader, {
							[ s.accordionHeaderOpen ]: isOpen( group ),
						} ) }
						onClick={ () => toggle( group ) }
						aria-expanded={ isOpen( group ) }
					>
						<TruncatedLabel
							bare
							className={ s.accordionTitle }
							text={ group }
						/>
						<ChevronDownIcon
							size={ 18 }
							className={ classNames( s.chevron, {
								[ s.chevronOpen ]: isOpen( group ),
							} ) }
						/>
					</button>
					{ isOpen( group ) &&
						rules.map( ( rule ) => (
							<div key={ rule.rule_id } className={ s.ruleBody }>
								<div className={ s.ruleLeft }>
									<Slot label={ __( 'Rule ID' ) }>
										{ rule.rule_id }
									</Slot>
									<Slot label={ __( 'Description' ) }>
										{ rule.rule_description }
									</Slot>
									<div className={ s.slot }>
										<span className={ s.slotLabel }>
											{ __( 'Anomaly Score' ) }
										</span>
										<Badge tone={ BadgeTones.CRITICAL }>
											{ rule.anomaly_score ?? 0 }
										</Badge>
									</div>
								</div>
								<div className={ s.ruleRight }>
									<Slot label={ __( 'Match Count' ) }>
										{ rule.match_count ?? 0 }
									</Slot>
									<div className={ s.slot }>
										<span className={ s.slotLabel }>
											{ __( 'Match Details:' ) }
										</span>
										<div className={ s.matchList }>
											{ ( rule.match_details ?? [] ).map(
												( d, idx ) => (
													<Fragment key={ idx }>
														{ d.message && (
															<MatchLine
																label={ __(
																	'Messages'
																) }
																value={
																	d.message
																}
															/>
														) }
														{ d.value && (
															<MatchLine
																label={ __(
																	'Value'
																) }
																value={
																	d.value
																}
															/>
														) }
														{ d.data && (
															<MatchLine
																label={ __(
																	'Data'
																) }
																value={ d.data }
															/>
														) }
													</Fragment>
												)
											) }
										</div>
									</div>
								</div>
							</div>
						) ) }
				</div>
			) ) }
		</div>
	);
};
