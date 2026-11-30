import { useLicenseQuery } from 'hooks/useLicense';
import { feature } from 'lib/requirements';
import { PAGE_GATES } from 'lib/pageGates';

/**
 * Evaluate an ordered list of access requirements (`lib/requirements`) against
 * the resolved license, short-circuiting on the first failure — the frontend
 * mirror of the backend's `RestController::require_all()`. Returns
 * `{ unlocked, reason, capability, loading }`; fails closed while loading
 * (`unlocked` false, `reason` null) so no banner flashes before the real state
 * is known. `capability` is the one the failing requirement asked for, which the
 * upgrade offer names the add-on by.
 *
 * `options.passive` reads the cached license state without triggering a
 * refetch on mount — for gate checks that mount/unmount repeatedly (e.g. one
 * per data hook across a page's tabs) while a page-level `useGate` already owns
 * the on-mount refresh. Without it, every tab switch would refire the license
 * read.
 *
 * @param requires      Array of requirement predicates `(ctx) => null | { reason }`.
 * @param root0
 * @param root0.passive Read cached state without refetching on mount.
 */
export const useGate = ( requires, { passive = false } = {} ) => {
	const query = useLicenseQuery( passive ? { refetchOnMount: false } : {} );
	const loading = query.isLoading;

	const features = query.data?.features ?? [];
	const ctx = {
		hasFeature: ( key ) => features.includes( key ),
		isPaid: () => features.length > 0,
	};

	const failure = loading
		? null
		: requires
				.map( ( requirement ) => requirement( ctx ) )
				.find( Boolean ) ?? null;

	return {
		unlocked: ! loading && ! failure,
		reason: failure?.reason ?? null,
		capability: failure?.capability ?? null,
		loading,
	};
};

/**
 * Sugar for the common single-feature gate — `useGate([ feature( key ) ])`.
 * Kept for call sites that gate on exactly one `FeatureKeys` value (e.g. the
 * SSL/TLS sub-component write backstops).
 *
 * @param featureKey One of `FeatureKeys` (`lib/featureKeys`).
 */
export const useFeatureGate = ( featureKey ) =>
	useGate( [ feature( featureKey ) ] );

/**
 * The single gate check for a gated page's data hooks — one `useGate` call
 * instead of the two identically-argued calls this replaces, so `pageKey`
 * is written once per hook, not twice (a typo'd second literal used to be
 * silent). Returns:
 *
 * - `enabled` — `true` only once the license resolves and the page's gate is
 *   satisfied. Pass it as a query's `enabled` so a locked page never fires a
 *   request that can only come back 402.
 * - `preview` — whether the page should render *sample* data instead of
 *   nothing, so its blurred backdrop shows the feature alive rather than an
 *   all-zero page: `placeholderData: preview ? FIXTURE : undefined`. NOT
 *   simply `! enabled`: `enabled` fails *closed* while the license resolves,
 *   which is right for gating (never leak premium content) but backwards for
 *   previewing — it would flash fabricated numbers at a licensed user for the
 *   first frames of every page load. `preview` requires a *settled* locked
 *   verdict, so it stays false while loading and the page shows its ordinary
 *   empty state for that instant instead. See `lib/premiumPreview` for the
 *   rules preview fixtures must follow, in particular that they are only ever
 *   safe behind an overlay that blurs them.
 *
 * Passive by design: called from every gated data hook, it would otherwise
 * refire the license read on each tab switch (the hooks re-mount per tab). The
 * page-level `useGate` on each gated page keeps the license refreshed on mount.
 *
 * @param pageKey A key of `PAGE_GATES` (`lib/pageGates`), e.g. `'cdn'`.
 */
export const usePageGate = ( pageKey ) => {
	const { unlocked, loading } = useGate( PAGE_GATES[ pageKey ].requires, {
		passive: true,
	} );
	return {
		enabled: unlocked,
		preview: ! loading && ! unlocked,
	};
};
