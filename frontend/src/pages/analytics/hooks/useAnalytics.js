import { useTabbedPage } from 'hooks/useTabbedPage';

/**
 * Page-level analytics state: the active tab and the header period selector.
 *
 * @param {string[]} tabKeys Ordered tab keys; the first is the default tab.
 */
export const useAnalytics = ( tabKeys ) =>
	useTabbedPage( tabKeys, { withPeriod: true } );
