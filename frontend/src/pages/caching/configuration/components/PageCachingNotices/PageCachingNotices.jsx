import { EdgeRuleNotice } from '../../../headers/components/EdgeRuleNotice';
import { usePageCachingNotices } from './hooks/usePageCachingNotices';

/**
 * Page caching's edge notices on the Configuration tab: the plugin's rule missing,
 * switched off or changed by hand, and the rules overriding the page cache TTL.
 * Mounted by the page under its header, beside the domain notices, not inside the
 * Page caching card.
 */
export const PageCachingNotices = () =>
	usePageCachingNotices() ? <EdgeRuleNotice /> : null;
