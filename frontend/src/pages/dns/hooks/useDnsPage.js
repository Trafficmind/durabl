import { useCallback, useState } from '@wordpress/element';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { useGate } from 'hooks/useFeatureGate';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import { useDomainBinding } from 'hooks/useDomainBinding';
import { PAGE_GATES } from 'lib/pageGates';
import { DNS_QUERIES_DEFAULTS } from '../queries/constants';

/**
 * Page-level DNS state: the active Records / Queries tab, the header's reporting
 * period, and the Queries top-N row count.
 *
 * The period lives here because the selector that drives it renders in the
 * shared `PageHeader`, which this page owns — the same arrangement as Crawl
 * Control, CDN and the rest. Records has no time dimension, so the header only
 * shows the selector on the Queries tab.
 *
 * `items` is here for a different reason: its control renders inside the Queries
 * tab, but the CSV export button renders in the header, so the page is their
 * nearest common ancestor. Held inside the tab it was unreachable from the
 * button, which then exported a fixed top 5 while the table showed whatever the
 * operator had picked — and, since `items` is part of the query key, fetched a
 * second copy of the report to do it.
 *
 * **Access.** The subscription gate locks the page as a whole — except one case:
 * no active subscription while a zone is still bound (`lapsed`, `lib/domainBinding`).
 * That zone keeps answering for the domain, so the Records tab lists its records
 * read-only with Export (`GET /dns/records` admits it server-side), while every
 * write, the import and the Queries analytics — its CSV download included — stay
 * locked. `recordsReadOnly` is that state; `locked` is what the page shows behind
 * the upsell overlay.
 *
 * @param {string[]} tabKeys Ordered tab keys; the first is the default tab.
 */
export const useDnsPage = ( tabKeys ) => {
	const tabbed = useTabbedPage( tabKeys, { withPeriod: true } );
	const [ items, setItems ] = useState( DNS_QUERIES_DEFAULTS.items );
	const { unlocked, reason, capability, loading } = useGate(
		PAGE_GATES.dns.requires
	);
	// A gated screen always re-reads the license, so a just-bought (or
	// cancelled) add-on shows here without the page-load sync's 60s window.
	useGatedPageLicenseSync();
	const { lapsed } = useDomainBinding();

	const handleItemsChange = useCallback(
		( e ) => setItems( e.target.value ),
		[]
	);

	const recordsReadOnly = ! loading && ! unlocked && lapsed;
	const locked =
		! unlocked && ! ( recordsReadOnly && 'records' === tabbed.activeTab );

	return {
		...tabbed,
		items,
		handleItemsChange,
		unlocked,
		reason,
		capability,
		loading,
		recordsReadOnly,
		locked,
	};
};
