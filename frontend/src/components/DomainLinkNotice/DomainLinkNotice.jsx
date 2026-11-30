import { __, sprintf } from 'lib/i18n';
import { Note } from 'components/Note';
import { canManageNetwork } from 'lib/networkScope';
import { joinSentences } from 'lib/sentences';

import styles from './styles.module.css';

// Translated up front, so no ternary ever chooses between two `__()` calls —
// the minifier folds those into one call the extractor cannot read.
const GENERIC_TEXT = __( 'Link your domain to use this feature' );

const NO_LINK_HINT = __( 'A network administrator can link it in Settings' );

/**
 * Text of the notice for a page.
 *
 * @param {string} [feature] Translated page name; the generic sentence without it.
 * @return {string} The sentence.
 */
export const domainLinkText = ( feature ) =>
	feature
		? sprintf(
				/* translators: %s: the name of the page that needs a linked domain, e.g. "DNS". */
				__( 'Link your domain to use %s' ),
				feature
		  )
		: GENERIC_TEXT;

/**
 * Where the notice leads: Settings (`settingsDomain`, which opens on the activation
 * banner whose next step links the domain), offered only on a screen that
 * manages the network — the tab is registered nowhere else, so a subsite screen
 * gets the sentence and who can act on it instead of a link that would `wp_die()`.
 *
 * @return {string|null} The URL, or null.
 */
export const domainLinkHref = () => {
	const href = window.durabl?.adminUrls?.settingsDomain;

	return canManageNetwork() && href ? href : null;
};

/**
 * The page's answer to a read refused with `domain_not_registered`
 * (`RemoteZoneService::zone_or_error()`): the installation has a subscription and
 * no linked domain, so the page names the next step instead of printing the 409
 * as a red error. Rendered by `PageErrorBanner` in place of the error banner, so
 * every page that mounts that banner gets it with no wiring of its own.
 *
 * A standing state, not an event, so it is a `Note` — no live region.
 *
 * `text` is for a page that is not one feature: the Dashboard shows several, and
 * neither a single name nor "this feature" says which of them needs the domain.
 *
 * `action` is for a later step of the same setup on the same Settings tab — a
 * linked domain the edge does not serve yet — which names that step instead.
 *
 * @param {Object} props
 * @param {string} [props.feature] Translated name of the page, e.g. "DNS".
 * @param {string} [props.text]    Translated whole sentence replacing the named one.
 * @param {string} [props.action]  Translated link label replacing "Link domain".
 */
export const DomainLinkNotice = ( { feature, text, action } ) => {
	const href = domainLinkHref();
	const sentence = text || domainLinkText( feature );

	return (
		<Note fill>
			<span>
				{ href ? (
					<>
						{ sentence }{ ' ' }
						<a className={ styles.link } href={ href }>
							{ action || __( 'Link domain' ) }
						</a>
					</>
				) : (
					joinSentences( sentence, NO_LINK_HINT )
				) }
			</span>
		</Note>
	);
};
