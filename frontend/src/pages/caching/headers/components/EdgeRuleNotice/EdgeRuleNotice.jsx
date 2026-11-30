import { __, _n, sprintf } from 'lib/i18n';

import { Note } from 'components/Note';
import { Button } from 'components/Button';
import { useEdgeRuleNotice } from './hooks/useEdgeRuleNotice';

import styles from './styles.module.css';

const RulesLink = ( { href, children } ) =>
	href ? (
		<a className={ styles.link } href={ href }>
			{ children }
		</a>
	) : null;

/**
 * Page caching's edge notices: the plugin's rule missing or switched off, with
 * the button that fixes it, and the rules that override the page cache TTL.
 * Shown under the Caching page's header on the Configuration tab
 * (`PageCachingNotices`), not inside the Page caching card.
 */
export const EdgeRuleNotice = () => {
	const {
		ready,
		ruleText,
		ruleAction,
		rulesUrl,
		busy,
		handleEnsure,
		conflictNames,
		conflictMore,
		modified,
	} = useEdgeRuleNotice();

	if (
		! ready ||
		( ! ruleText && ! modified && 0 === conflictNames.length )
	) {
		return null;
	}

	return (
		<div className={ styles.stack }>
			{ ruleText && (
				<Note tone="caution" fill>
					<span className={ styles.text }>
						{ ruleText }{ ' ' }
						<RulesLink href={ rulesUrl }>
							{ __( 'Set up manually in Rules' ) }
						</RulesLink>
					</span>
					<Button onClick={ handleEnsure } disabled={ busy }>
						{ ruleAction }
					</Button>
				</Note>
			) }
			{ modified && (
				<Note tone="caution" fill>
					<span className={ styles.text }>
						{ __(
							"The plugin's edge rule was changed by hand, so the edge no longer uses the page cache TTL"
						) }{ ' ' }
						<RulesLink href={ rulesUrl }>
							{ __( 'Review rules' ) }
						</RulesLink>
					</span>
				</Note>
			) }
			{ conflictNames.length > 0 && (
				<Note tone="caution" fill>
					<span className={ styles.text }>
						{ sprintf(
							/* translators: %s: comma-separated cache rule names */
							__(
								'Other zone rules may override the page cache TTL: %s. The edge can select different matching rules.'
							),
							conflictNames.join( ', ' )
						) }
						{ conflictMore > 0 &&
							` ${ sprintf(
								/* translators: %d: number of further rules */
								_n(
									'And %d more',
									'And %d more',
									conflictMore
								),
								conflictMore
							) }` }{ ' ' }
						<RulesLink href={ rulesUrl }>
							{ __( 'Review rules' ) }
						</RulesLink>
					</span>
				</Note>
			) }
		</div>
	);
};
