import { Note } from 'components/Note';
import { useCountryRulesNotice } from './hooks/useCountryRulesNotice';
import styles from './styles.module.css';

/**
 * One-line caution beside a country rule control: the "Country detection" consent
 * is off, so the local firewall resolves no visitor country and the rule never
 * matches. Renders nothing while country rules are enforced.
 *
 * A standing state, not an event, so it is a `Note` rather than a live region. It
 * spans its container (`fill`), which is every place it sits: above the access
 * rule list, in the Create rule dialog and under a country condition.
 */
export const CountryRulesNotice = () => {
	const notice = useCountryRulesNotice();

	if ( ! notice ) {
		return null;
	}

	return (
		<Note tone="caution" fill>
			<span>
				{ notice.message }
				{ notice.hint && <> { notice.hint }</> }
				{ notice.href && (
					<>
						{ ' ' }
						<a className={ styles.link } href={ notice.href }>
							{ notice.actionLabel }
						</a>
					</>
				) }
			</span>
		</Note>
	);
};
