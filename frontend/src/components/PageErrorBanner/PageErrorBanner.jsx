import ErrorBanner from 'components/ErrorBanner';
import { DomainLinkNotice } from 'components/DomainLinkNotice';
import { useDomainNotLinked, usePageErrors } from 'hooks/usePageErrors';

/**
 * The page's own "why is everything empty" line, under the `PageHeader`.
 *
 * Failed reads are deliberately silent everywhere else — `lib/queryClient`
 * keeps queries out of the toast pipeline so a failed GET degrades to a
 * `NoData` empty-state. That is right for a card and wrong for a page: an
 * unreachable panel, an expired nonce and a genuinely empty account all paint
 * the same grid of "Data unavailable" boxes, and the reason never reaches the
 * operator. This prints it once, at the top, while the cards keep their
 * empty-states underneath.
 *
 * Mounted by every page root rather than by `lib/mountApp`'s `wrap()`, because
 * the design puts it inside the page, beneath the header — and because a page
 * root is where someone editing that page will see it. The messages come from
 * whatever that page actually mounted; the one prop only names the page.
 *
 * **One sentence, however many reads failed.** `usePageErrors()` already
 * collapses the identical ones, which is the ordinary case — one upstream down
 * fails every query on the page with the same text. What is left is a page where
 * reads failed for genuinely *different* reasons, and printing all of them was
 * worse than printing one: a dozen stacked near-identical lines pushed the
 * content off the screen and read as a stack trace, while the operator's next
 * move (reload, reconnect, check the panel) is the same whichever line they
 * read. So the first is printed and the rest are dropped; they are all still in
 * the network tab, which is where someone debugging a mixed failure is looking
 * anyway.
 *
 * `flush` — every page root gaps its children with a `PageContainer`, so the
 * banner's own margin would double the space under it.
 *
 * **No linked domain is not a failure.** A read refused with
 * `domain_not_registered` (`RemoteZoneService::zone_or_error()`) is left out of
 * the messages and answered by `DomainLinkNotice` instead — the next step, with a
 * link to Settings — above whatever genuine failure remains.
 *
 * @param {Object} props
 * @param {string} [props.feature]    Translated page name for that notice, e.g. "DNS".
 * @param {string} [props.domainText] Translated whole sentence for that notice, for
 *                                    a page that is not one feature (the Dashboard).
 */
export const PageErrorBanner = ( { feature, domainText } ) => {
	const [ message ] = usePageErrors();
	const domainNotLinked = useDomainNotLinked();

	return (
		<>
			{ domainNotLinked && (
				<DomainLinkNotice feature={ feature } text={ domainText } />
			) }
			<ErrorBanner message={ message } flush />
		</>
	);
};
