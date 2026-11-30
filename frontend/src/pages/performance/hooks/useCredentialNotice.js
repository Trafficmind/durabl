import { usePerformanceUsageQuery } from './usePerformanceApi';
import { credentialStateOf } from '../credential';

/**
 * The page banner's sentence while the site has no credential yet (its key is
 * being registered, or Trafficmind refused it), and null otherwise. Read off the
 * allowance, which every visit of the list view sends; the history answers the
 * same state. The page error banner no longer sees it: the reads keep it as
 * their data (`credentialStateOrThrow`), not as an error. A failed re-read
 * ends the notice: the page banner shows that failure instead.
 *
 * @return {?string} the vetted sentence, or null
 */
export const useCredentialNotice = () => {
	const usage = usePerformanceUsageQuery();

	return credentialStateOf( usage )?.message ?? null;
};
