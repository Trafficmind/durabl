import { MutationCache, QueryClient } from '@tanstack/react-query';
import {
	errorMessage,
	isEntitlementError,
	validationReasons,
	vettedErrorMessage,
} from 'lib/apiError';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { toastBus } from 'lib/toastBus';

// A refused parameter comes first: core wraps a `validate_callback`'s sentence
// in "Invalid parameter(s): <field>", which only repeats the red border, so the
// validator's own reason is read out of `data.params` (`validationReasons`).
// Anything else adds only a message the backend's taxonomy vetted.
const resolveErrorMessage = ( error ) =>
	validationReasons( error ) ?? vettedErrorMessage( error );

// One place decides how every mutation reports to the user (see frontend
// CLAUDE.md "Toasts"). Queries are intentionally left out: a failed GET must
// degrade to a NoData empty-state, never a toast.
// Set by a successful write, cleared once the Getting started flags are re-read.
let setupRefreshDue = false;

const mutationCache = new MutationCache( {
	// Every failed mutation is a user-action error → error toast. A mutation
	// with bespoke error handling (a confirm flow, a 409 reconcile) opts out
	// with meta.skipErrorToast; meta.errorToast overrides the generic title.
	//
	// The opt-out is `true` or a predicate on the error, because the mutations
	// that have a bespoke surface mostly have it for *one* failure — Scan's
	// save/restore lock the form on the 409 "a scan started mid-edit", Stop
	// reconciles "already stopped". A blanket `true` there silently swallowed
	// every other failure, which is how a save could fail with nothing on
	// screen at all once the inline banners moved to toasts.
	onError: ( error, _variables, _onMutateResult, mutation ) => {
		const meta = mutation.options.meta;
		const skip = meta?.skipErrorToast;
		if ( 'function' === typeof skip ? skip( error ) : skip ) {
			return;
		}
		// A plan refusal (402) is not a failure of the action: the request was
		// fine and the answer is "buy this first", so it is reported as a
		// warning carrying the backend's own sentence instead of a red
		// "Something went wrong" whose description repeats it.
		if ( isEntitlementError( error ) ) {
			toastBus.warning( errorMessage( error ) );
			return;
		}
		toastBus.error(
			meta?.errorToast ??
				__( 'The requested change could not be completed' ),
			{
				description: resolveErrorMessage( error ),
			}
		);
	},
	// Success is opt-in: Save/Create/Delete/Import/Export set meta.successToast.
	// Toggle/Checkbox/Select mutations leave it unset and stay silent.
	//
	// Every successful write also re-reads the setup checklist. Its steps are
	// done on other screens (the OWASP mode, Live Traffic, the scan schedule,
	// IP Detection, the consents, connecting), while the banner that counts
	// them is mounted on every page and holds its status for the default
	// staleTime — so "Review setup" right after a save showed the step still
	// pending until a reload. Naming those writes one by one would miss the
	// next screen that grows a step; the re-read is one request, and only while
	// the banner is on screen (an unobserved query is merely marked stale). The
	// writes that answer with the status themselves opt out with
	// meta.onboardingStatus, since they seed the cache with the same answer.
	//
	// Settings → General's Getting started steps outside the onboarding status
	// (`GET /settings/setup`: scan report emails, brute force protection, the
	// account's own 2FA, the recommended security headers) are re-read the same
	// way and for the same reason — the Email notifications and Security headers
	// tabs stay mounted beside General. That re-read waits
	// for the last write in flight (the cache subscription below), so a form
	// saving two sections at once costs one request. A write that leaves those
	// flags current — it answers with them, or cannot change them — opts out
	// with meta.setupStatus.
	onSuccess: ( _data, _variables, _onMutateResult, mutation ) => {
		const meta = mutation.options.meta;
		if ( meta?.successToast ) {
			toastBus.success( meta.successToast );
		}
		if ( ! meta?.onboardingStatus ) {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.onboarding(),
			} );
		}
		if ( ! meta?.setupStatus ) {
			setupRefreshDue = true;
		}
		// Security Tasks derives its states from settings saved on many screens
		// (2FA, brute force, XML-RPC, the firewall, the scan schedule…), so it is
		// re-read after any write, for the onboarding status's reason above.
		queryClient.invalidateQueries( {
			queryKey: queryKeys.securityTasks(),
		} );
	},
} );

export const queryClient = new QueryClient( {
	mutationCache,
	defaultOptions: {
		queries: {
			staleTime: 60_000, // 1 min — WP admin data changes slowly
			gcTime: 5 * 60_000, // 5 min — keep cache while switching tabs
			// Nothing retries — queries and mutations alike. A failed read is
			// reported once, immediately, and the operator decides what to do.
			//
			// This was `1`, and the retry cost more than it bought. What it
			// bought: recovery from a transient blip. What it cost: every
			// failure doubled (a page of ~14 reads fired ~28 requests against a
			// host that was already refusing them), and, because TanStack keeps
			// a first-time query in `pending` *while* it retries, the failure
			// only surfaced after the ~1s backoff — longer once the retries
			// queued behind the first wave on the browser's six connections. So
			// `components/PageErrorBanner` appeared seconds after the cards had
			// already gone empty, at a different moment on every page.
			//
			// The transient case that actually happens here is already handled
			// one layer down: `api/http.js` refreshes an expired nonce and
			// replays the request itself, which is the blip a WP admin session
			// really produces. What was left for this to catch was an upstream
			// that is down, where a second attempt 1s later fails too.
			//
			// Set this back to a non-zero value and two things follow that are
			// easy to miss: the banner goes back to lagging the empty cards, and
			// the panel-proxied reads whose 4xx is a *permanent* answer (a 409
			// "site not registered") start double-firing again — they each
			// carried their own `retry: false` for that reason before this
			// became the default, and those overrides are gone now.
			retry: 0,
			refetchOnWindowFocus: false, // admin users don't expect background refresh
			// A browser `online` event (wake from sleep, a Wi-Fi or VPN switch)
			// would re-read every stale query of every open tab at once, hidden
			// tabs included: a few plugin tabs sent 50+ admin-ajax requests in
			// one second and hit the edge rate limit (TM-3312). Polled reads
			// recover on their own interval; the rest on the next page load.
			refetchOnReconnect: false,
		},
		mutations: {
			retry: 0,
		},
	},
} );

// The Getting started re-read, once no write is in flight any more. Read off the
// cache's `updated` event for a settled write, which fires after its status has
// left `pending`: inside the settle callbacks the write still counts as pending,
// so two writes whose async callbacks overlap each counted the other and both
// skipped the re-read. A failed write that ends a batch flushes it too.
mutationCache.subscribe( ( event ) => {
	const settled =
		'updated' === event.type &&
		( 'success' === event.action?.type || 'error' === event.action?.type );
	if ( settled && setupRefreshDue && 0 === queryClient.isMutating() ) {
		setupRefreshDue = false;
		queryClient.invalidateQueries( {
			queryKey: queryKeys.settingsSetupExtras(),
		} );
	}
} );
