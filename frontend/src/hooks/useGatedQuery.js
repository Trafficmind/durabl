import { useQuery } from '@tanstack/react-query';
import { usePageGate } from 'hooks/useFeatureGate';

/**
 * `useQuery` for a read behind a page's plan gate (`lib/pageGates`): it is sent
 * only once the licence holds the features the page needs, so a locked page
 * never fires a request that can only come back 402 — which the page banner
 * would print as "not included in your subscription" over the upsell. Every
 * read of Caching that the gate covers goes through it — `GET /cache-headers`
 * is free on every plan and deliberately stays a plain `useQuery` — and a
 * gated read on another page should prefer it to pairing `usePageGate` with
 * `useQuery` by hand.
 *
 * While the page is locked, `preview` stands in as `placeholderData` (a value or
 * a function, `lib/premiumPreview`), so the blurred backdrop shows the feature
 * alive; leave it out for a read with no sample. `enabled` is combined with the
 * gate, never instead of it.
 *
 * @param {string}  pageKey           A key of `PAGE_GATES`, e.g. `'caching'`.
 * @param {Object}  options           `useQuery` options, plus:
 * @param {boolean} [options.enabled] the caller's own condition, beside the gate.
 * @param {*}       [options.preview] placeholder data while the page is locked.
 * @return {Object} The query.
 */
export const useGatedQuery = (
	pageKey,
	{ enabled = true, preview, ...options }
) => {
	const gate = usePageGate( pageKey );

	return useQuery( {
		...options,
		enabled: gate.enabled && enabled,
		placeholderData:
			gate.preview && undefined !== preview
				? preview
				: options.placeholderData,
	} );
};
