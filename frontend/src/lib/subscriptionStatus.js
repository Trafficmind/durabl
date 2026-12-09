import { __ } from 'lib/i18n';

/**
 * How long before a scheduled cancellation takes effect a subscription reads as
 * "expiring soon". Presentation-only threshold — nothing functional depends on
 * it, so it lives on the frontend rather than in the panel's entitlement logic.
 * Tests must reference this constant, never the literal.
 */
export const EXPIRING_SOON_WINDOW_HOURS = 72;

/**
 * The states {@link subscriptionStatusView} can resolve to. Import these at every
 * comparison instead of a bare string, for the same reason as `lib/featureKeys.js`:
 * a literal turns a rename into a silent downgrade rather than an import error.
 *
 * The five real statuses mirror the panel's vocabulary verbatim
 * (`admin.PluginSubscriptionStatus`) so the two sides can be compared by eye. Only
 * `EXPIRING_SOON` is ours — a presentation state derived from a live subscription
 * with a scheduled cancellation, see {@link isExpiringSoon}.
 *
 * `incomplete` is absent on purpose: the panel filters it out of the plugin's
 * inventory (a creation artifact that can hold no seat), so it never arrives.
 */
export const SubscriptionStatusKeys = {
	TRIALING: 'trialing',
	ACTIVE: 'active',
	PAST_DUE: 'past_due',
	UNPAID: 'unpaid',
	CANCELED: 'canceled',
	/** Derived, not a panel status: live + a cancellation inside the window. */
	EXPIRING_SOON: 'expiring_soon',
	/** A status this build doesn't know, or a payload we can't trust. */
	UNKNOWN: 'unknown',
};

const EXPIRING_SOON_WINDOW_MS = EXPIRING_SOON_WINDOW_HOURS * 60 * 60 * 1000;

/**
 * The panel statuses this build names. Not a second vocabulary — the keys mirror
 * the statuses, which is the point of them. Used only to decide whether the
 * unknown branch may echo the panel's raw token: echoing `active` for a payload
 * that failed the liveness guard would print a word that reads as healthy.
 */
const NAMED_STATUSES = new Set( [
	SubscriptionStatusKeys.TRIALING,
	SubscriptionStatusKeys.ACTIVE,
	SubscriptionStatusKeys.PAST_DUE,
	SubscriptionStatusKeys.UNPAID,
	SubscriptionStatusKeys.CANCELED,
] );

/**
 * Parse a panel timestamp to epoch ms, or null when it is missing/unparseable.
 * A date we can't read is treated as unknown, never as "now".
 *
 * @param {string|number|null|undefined} value Wire timestamp.
 * @return {number|null} Epoch ms, or null.
 */
const periodEndMs = ( value ) => {
	if ( ! value ) {
		return null;
	}
	const ms = new Date( value ).getTime();
	return Number.isNaN( ms ) ? null : ms;
};

/**
 * Whether a live subscription's scheduled cancellation lands inside the window.
 *
 * All three inputs are required, and each rules out a distinct false positive:
 * - `is_live === false` → the subscription is already over; that state is named
 *   by its own status, not by "expiring soon";
 * - `cancel_at_period_end === false` → the subscription **renews** at the period
 *   end. Calling an auto-renewing plan "expiring soon" is the one outright lie
 *   this helper exists to prevent;
 * - no parseable end date → nothing to compare against, so no claim.
 *
 * The end date is `paid_until`, or `trial_ends_at` for a trial — the panel nulls
 * `paid_until` while trialing (nothing was paid for that period), so a trial whose
 * cancellation is scheduled would otherwise read as a healthy green plan hours
 * before its access ends. The two are mutually exclusive on the wire.
 *
 * Deliberately unbounded below: a `paid_until` already in the past still counts.
 * That is the window between the period ending and Stripe's cancellation webhook
 * arriving, where "Expiring soon" is closer to the truth than "Active" —
 * and `is_live` still governs every functional claim, so nothing is unlocked by it.
 *
 * @param {Object} subscription Raw subscription/license entry.
 * @param {number} [now]        Epoch ms, injectable for tests.
 * @return {boolean} True when a scheduled cancellation is within the window.
 */
export const isExpiringSoon = ( subscription, now = Date.now() ) => {
	if (
		true !== subscription?.is_live ||
		true !== subscription?.cancel_at_period_end
	) {
		return false;
	}

	const endsAt = periodEndMs(
		subscription?.paid_until ?? subscription?.trial_ends_at
	);

	return null !== endsAt && endsAt <= now + EXPIRING_SOON_WINDOW_MS;
};

/**
 * Canonical presentation of one subscription's lifecycle — **the only** place a
 * status becomes a label and a tone. Every surface (the owned table, the
 * activated-websites list, the current-binding card, the offline fallback) reads
 * this, so one subscription can never read differently in two places.
 *
 * The label names the panel's status and nothing else, so what the operator sees
 * here and what they see in the panel are the same word. `is_live` is never
 * re-derived from it — it only decides whether a status may be presented as
 * running — and `cancel_at_period_end` plus the end date only separate a plan that
 * is about to end from one that renews or converts.
 *
 * Tone follows the consequence: `trialing`/`active` are `on`; `past_due`/`unpaid`/
 * `expiring_soon` are `warn` (protection is running, but something needs the
 * user); `canceled` is `critical`; anything unrecognised is `warn` too.
 *
 * `key` is the stable machine identifier. Branch on `key` (or `is_live`), never
 * on `label` — the label is translated and must not carry meaning.
 *
 * @param {Object} subscription Raw subscription/license entry.
 * @param {number} [now]        Epoch ms, injectable for tests.
 * @return {{key: string, label: string, tone: string}} Presentation of the state.
 */
export const subscriptionStatusView = ( subscription, now = Date.now() ) => {
	const raw = subscription?.status;
	const status = 'string' === typeof raw && '' !== raw ? raw : null;

	// The one status the panel reports as not live, so it is answered before the
	// liveness guard below rather than through it.
	if ( 'canceled' === status ) {
		return {
			key: SubscriptionStatusKeys.CANCELED,
			label: __( 'Canceled' ),
			tone: 'critical',
		};
	}

	// Everything else must prove it is live before it may be named. A status
	// string alone never implies protection: a malformed or version-skewed
	// payload has to read as unknown, never as a green "Active".
	if ( true === subscription?.is_live ) {
		switch ( status ) {
			// A trial ends for good only when its cancellation is already
			// scheduled; otherwise it converts, which is not an expiry.
			case 'trialing':
				return isExpiringSoon( subscription, now )
					? {
							key: SubscriptionStatusKeys.EXPIRING_SOON,
							label: __( 'Expiring soon' ),
							tone: 'warn',
					  }
					: {
							key: SubscriptionStatusKeys.TRIALING,
							label: __( 'Trial' ),
							tone: 'on',
					  };
			case 'active':
				return isExpiringSoon( subscription, now )
					? {
							key: SubscriptionStatusKeys.EXPIRING_SOON,
							label: __( 'Expiring soon' ),
							tone: 'warn',
					  }
					: {
							key: SubscriptionStatusKeys.ACTIVE,
							label: __( 'Active' ),
							tone: 'on',
					  };
			// Both are failed payments that keep protection running, so neither
			// outranks the end date the way a dead status would.
			case 'past_due':
				return {
					key: SubscriptionStatusKeys.PAST_DUE,
					label: __( 'Past due' ),
					tone: 'warn',
				};
			case 'unpaid':
				return {
					key: SubscriptionStatusKeys.UNPAID,
					label: __( 'Unpaid' ),
					tone: 'warn',
				};
		}
	}

	// Unrecognised. A status from a newer panel is echoed verbatim rather than given
	// an invented meaning; a status we do name but that failed the liveness guard is
	// not, or the pill would print "active" for a payload we just refused to trust.
	// `warn` either way — never `on` (would claim protection), never `critical`
	// (would claim it is gone).
	return {
		key: SubscriptionStatusKeys.UNKNOWN,
		label:
			status && ! NAMED_STATUSES.has( status ) ? status : __( 'Unknown' ),
		tone: 'warn',
	};
};

/**
 * The lifecycle fields every normalized subscription row carries — the frontend
 * mirror of the panel's embedded `WPSubscriptionLifecycle`, and the single
 * producer of them, exactly as `subscriptionLifecycle()` is on the Go side.
 *
 * This is the **only** place a raw wire entry turns into row fields. Two shapes
 * travel through this feature — the snake_case entry off the wire and the
 * camelCase row the UI holds — and every predicate below speaks the row shape,
 * so a consumer never has to re-read `status`/`is_live` itself. That is what
 * keeps a literal like `'canceled' === row.status` from reappearing at a call
 * site that had nothing else to reach for.
 *
 * `is_live` is read here with one strict comparison, so a truthy-but-not-`true`
 * value fails closed the same way it does inside {@link subscriptionStatusView}
 * instead of being coerced differently per builder.
 *
 * @param {Object|null|undefined} entry Raw subscription/license entry off the wire.
 * @param {number}                [now] Epoch ms, injectable for tests.
 * @return {{status: string|null, isLive: boolean, statusKey: string, statusLabel: string, statusTone: string}} Row lifecycle fields.
 */
export const subscriptionLifecycle = ( entry, now = Date.now() ) => {
	const view = subscriptionStatusView( entry, now );

	return {
		status: entry?.status ?? null,
		isLive: true === entry?.is_live,
		statusKey: view.key,
		statusLabel: view.label,
		statusTone: view.tone,
	};
};

/**
 * Whether a row's protection is off — the plugin's definition of "expired", shared
 * by the global notice and the binding card so they cannot drift.
 *
 * Two conditions, each ruling out a distinct false positive:
 * - not live. Read off `isLive` rather than testing for `canceled`, because the
 *   panel's live-status set is the single lever for both entitlements and this
 *   presentation: moving a status out of it there turns the expired state on here
 *   with no second edit. Today that lever makes `canceled` the only match.
 * - a status this build recognises. A row that resolved to `UNKNOWN` is missing,
 *   malformed, or from a newer panel — protection may well be off, but saying
 *   "your subscription expired" would be a guess, and it also covers the
 *   never-synced snapshot, which is not a lapse at all.
 *
 * Takes a row, not a raw wire entry — the wire shape has no `isLive`, so a raw
 * entry silently answers "not expired". Normalize with
 * {@link subscriptionLifecycle} first.
 *
 * @param {Object|null|undefined} row Normalized subscription row.
 * @return {boolean} True only when the row is recognised and not live.
 */
export const isExpired = ( row ) =>
	false === row?.isLive && SubscriptionStatusKeys.UNKNOWN !== row?.statusKey;

/**
 * Whether the row's end-of-period auto-renew may be toggled (the owned table's
 * Cancel/Resume pair). The panel's auto-renew validation accepts `active` and
 * `trialing`, so offering the buttons on a failed payment would only produce a
 * failed request.
 *
 * The one predicate here that reads the row's **raw `status`** rather than its
 * resolved `statusKey`, and it has to: a scheduled cancellation resolves to
 * `EXPIRING_SOON` while the underlying status is still `active`, and that row is
 * the one that most needs Resume. Keying on `statusKey` would hide it exactly
 * there. Lives here rather than inline in the table so the rule sits next to the
 * other lifecycle predicates instead of being a bare status comparison at a call
 * site — see the note on {@link isExpired}.
 *
 * @param {Object|null|undefined} row Normalized subscription row.
 * @return {boolean} True only for a row the panel will accept the toggle for.
 */
export const canToggleAutoRenew = ( row ) =>
	[ SubscriptionStatusKeys.ACTIVE, SubscriptionStatusKeys.TRIALING ].includes(
		row?.status
	);

/**
 * Whether the row may be cancelled at once: a subscription whose last payment
 * failed (`past_due`, `unpaid`) has no paid period left to run, so cancelling it
 * ends it now and stops the payment attempts instead of scheduling an end.
 * Resume stays with {@link canToggleAutoRenew}. Reads the raw `status`, as that
 * predicate does.
 *
 * The panel accepts this from TM-3506 on; until then it refuses the request and
 * the shared mutation toast says so (TM-3503, prepared ahead of the panel).
 *
 * @param {Object|null|undefined} row Normalized subscription row.
 * @return {boolean} True for past_due and unpaid.
 */
export const canCancelNow = ( row ) =>
	[ SubscriptionStatusKeys.PAST_DUE, SubscriptionStatusKeys.UNPAID ].includes(
		row?.status
	);

/**
 * Whether the card a row is paid with may be changed: a current plan, and one
 * whose last payment failed, which the new card pays.
 *
 * @param {Object|null|undefined} row Normalized subscription row.
 * @return {boolean} True for active, trialing, past_due and unpaid.
 */
export const canUpdateCard = ( row ) =>
	[
		SubscriptionStatusKeys.ACTIVE,
		SubscriptionStatusKeys.TRIALING,
		SubscriptionStatusKeys.PAST_DUE,
		SubscriptionStatusKeys.UNPAID,
	].includes( row?.status );

/**
 * Whether the Plans page can manage this subscription's plan: the panel changes
 * the add-ons of an active or trialing subscription, and for one whose last
 * payment failed the page points to Update card. An ended one has nothing left
 * to manage there.
 *
 * @param {Object|null|undefined} row Normalized subscription row.
 * @return {boolean} True while the subscription runs.
 */
export const canManageSubscriptionPlan = ( row ) =>
	[
		SubscriptionStatusKeys.ACTIVE,
		SubscriptionStatusKeys.TRIALING,
		SubscriptionStatusKeys.PAST_DUE,
		SubscriptionStatusKeys.UNPAID,
	].includes( row?.status );

/**
 * Whether this installation has a usable panel connection. The Settings account
 * query and local subscription notices share this boundary so neither presents
 * account state for a disconnected or reconnect-required installation.
 *
 * @param {Object|null|undefined} licenseState Resolved `LicenseService::state()` payload.
 * @return {boolean} True when the installation connection is usable.
 */
export const hasUsableConnection = ( licenseState ) =>
	true === licenseState?.has_installation_token &&
	false === licenseState?.reconnect_required;

/**
 * Whether the global expired-subscription notice may render, given the state of
 * the license query. Kept pure so the whole must-not-show matrix — disconnected,
 * reconnect required, wrong status, missing or malformed snapshot — is
 * unit-testable without rendering a hook.
 *
 * Fails closed everywhere: the notice needs a snapshot the panel actually
 * confirmed and whose protection is off — today only `canceled`.
 *
 * The `isLoading`/`isError` guards are defence-in-depth, not a live-fetch guard:
 * the query is seeded from the per-page bootstrap, so today it starts settled and
 * never refetches within a page's life. They keep the notice honest if that
 * caching ever changes.
 *
 * @param {Object}  root0           License query state.
 * @param {Object}  root0.data      Resolved `LicenseService::state()` payload.
 * @param {boolean} root0.isLoading Whether the first read is still in flight.
 * @param {boolean} root0.isError   Whether the read failed.
 * @return {boolean} True only for a confirmed expired subscription on this site.
 */
export const resolveExpiredNoticeVisibility = ( {
	data,
	isLoading,
	isError,
} = {} ) => {
	if ( ! hasUsableConnection( data ) ) {
		return false;
	}

	if ( false !== isLoading || false !== isError ) {
		return false;
	}

	// The heartbeat snapshot is a raw `{status, is_live}` entry, so it goes through
	// the same normalization as every table row before being asked the question —
	// one shape reaches `isExpired`, never two. A missing snapshot normalizes to
	// the UNKNOWN key, which `isExpired` already refuses, so "never synced" needs
	// no guard of its own here.
	return isExpired( subscriptionLifecycle( data?.subscription ) );
};
