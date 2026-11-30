import { __ } from 'lib/i18n';
import { Note } from 'components/Note';
import { domainLinkHref } from 'components/DomainLinkNotice';
import { useEdgePendingNotice } from './hooks/useEdgePendingNotice';

import styles from './styles.module.css';

/**
 * One line above an edge-settings tab while the zone it writes to does not serve
 * every site yet (TM-2909). A standing state, not an event and not a failed read,
 * so it is a `Note` — no live region, and not the page's `PageErrorBanner`.
 *
 * Drawn like `DomainLinkNotice`, the line the same pages show one step earlier
 * (no domain linked yet): both name the next step of the same setup and lead to
 * the same tab, so they read as one sequence rather than two unrelated warnings.
 */
export const EdgePendingNotice = () => {
	const notice = useEdgePendingNotice();

	if ( ! notice ) {
		return null;
	}

	const href = domainLinkHref();

	return (
		<Note fill>
			<span>
				{ notice }
				{ href && (
					<>
						{ ' ' }
						<a className={ styles.link } href={ href }>
							{ __( 'Finish domain setup' ) }
						</a>
					</>
				) }
			</span>
		</Note>
	);
};
