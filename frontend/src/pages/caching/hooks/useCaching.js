import { useTabbedPage } from 'hooks/useTabbedPage';

/**
 * Page-level caching state: the active tab and the header period selector.
 *
 * @param {string[]} tabKeys Ordered tab keys; the first is the default tab.
 */
export const useCaching = ( tabKeys ) =>
	useTabbedPage( tabKeys, { withPeriod: true } );
