<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\LicenseSnapshot;
use Durabl\Plugin\Access\PlanSnapshot;
use Durabl\Plugin\Access\SubscriptionStanding;
use Durabl\Plugin\Access\SubscriptionState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\LicenseConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\UrlUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The remote license/subscription lifecycle — everything that talks to the
 * account-scoped {@see LicenseConnection}. The resolved per-installation state
 * lives behind {@see LicenseSnapshot}; this class only mutates it as a side
 * effect of a remote confirmation.
 *
 * Remote touchpoints: {@see self::activate_license()} /
 * {@see self::activate_subscription()} bind the first seat to this site,
 * {@see self::switch_subscription()} atomically replaces an existing binding,
 * {@see self::deactivate_license()} frees it, {@see self::subscriptions()}
 * reads the account's subscription inventory for the management screen, and
 * {@see self::sync()} re-reads this installation's own snapshot.
 *
 * The local license snapshot is populated two ways, both writing through
 * {@see LicenseSnapshot::ingest()}: the hourly heartbeat echoes it (also fired
 * once immediately after connecting, via the one-off heartbeat
 * {@see \Durabl\Plugin\Service\TrafficmindService::complete_connection()}
 * schedules), and {@see self::refresh_license_snapshot()} pulls it live right after
 * {@see self::activate_license()} / {@see self::activate_subscription()} /
 * {@see self::switch_subscription()} confirm — plus {@see self::sync()}, the one
 * pull with no local mutation behind it, for a seat the panel bound on its own
 * (a completed checkout).
 * The `/license` REST read never triggers any of them — it stays a plain cache
 * read (see {@see \Durabl\Plugin\Api\LicenseController}).
 *
 * A confirmed activation also fires {@see self::LICENSE_ACTIVATED_HOOK}
 * (after the snapshot pull) so the domain-assignment status is recomputed for a
 * domain still bound across the lapse — see
 * {@see DomainSettingsService::refresh_assignment_status()}.
 */
class LicenseService {

	/** Fired when a license/subscription becomes active on this site — from an activation here or an OAuth connect. */
	public const LICENSE_ACTIVATED_HOOK = DURABL_PREFIX . 'license_activated';

	/**
	 * Canonical dashed UUID — how the panel identifies a subscription.
	 *
	 * The plugin stores nothing about subscriptions, so the identifier is an
	 * opaque panel-owned string it only forwards. Only the canonical form is
	 * accepted (the panel never emits any other), which keeps this a format
	 * check with no translation layer to keep in sync — unlike the plugin's own
	 * UUID entities, which travel as 32-char hex and are mapped in the WAF
	 * connections.
	 *
	 * Held delimiter-less so {@see \Durabl\Plugin\Api\LicenseController}
	 * can reuse the same grammar in its REST validator: one grammar, one place
	 * to change it. Both letter cases are spelled out, and the tail is anchored
	 * with `\z` rather than `$` (which admits a trailing newline), so every
	 * caller can apply the expression without flags.
	 */
	public const UUID_PATTERN = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z';

	/** @var LicenseConnection */
	private $connection;

	/**
	 * Whether the value is a well-formed subscription identifier. A local guard
	 * only: it rejects an obviously malformed id before a pointless round-trip,
	 * and the panel still resolves and authorizes the subscription itself.
	 */
	private static function is_subscription_uuid( string $value ): bool {
		return 1 === preg_match( '/' . self::UUID_PATTERN . '/', $value );
	}

	/**
	 * What a subscription can renew on.
	 */
	public const BILLING_INTERVALS = array( 'month', 'year' );

	/** The panel's error type for a purchase on a site that already has a subscription. */
	private const SUBSCRIPTION_EXISTS = 'subscription_exists';

	/**
	 * The panel's checkout error types the checkout screen tells apart: a site with
	 * a plan, a checkout already running, a VAT ID refused or still being checked,
	 * a plan change to the plan the subscription already has.
	 */
	private const PANEL_CHECKOUT_CODES = array( self::SUBSCRIPTION_EXISTS, 'checkout_in_progress', 'invalid_vat_id', 'vat_id_pending', 'nothing_to_change' );

	/** The error code of a checkout call on a site with no connected account. */
	public const NOT_CONNECTED = 'checkout_not_connected';

	/** The error code of a call starting a purchase while the panel rejects the token. */
	public const RECONNECT_REQUIRED = 'checkout_reconnect_required';

	/** The panel's error type for a payment provider asking to slow down (503). */
	private const PAYMENT_PROVIDER_BUSY = 'payment_provider_busy';

	/**
	 * The panel's error type for a subscription that covers several sites (403):
	 * its plan and card are changed in the Trafficmind account, not from one site.
	 */
	public const MANAGED_IN_PANEL = 'managed_in_panel';

	/**
	 * Guards {@see self::sync()} against a burst of returns calling the panel per
	 * request. A **site** transient, because what it throttles is network-wide: the
	 * pull rewrites the installation's licence options, so per blog a burst spread
	 * over several blogs' admins would still reach the panel once per blog. Public so
	 * {@see \Durabl\Plugin\Lifecycle\Uninstaller} can drop it by key.
	 */
	public const TRANSIENT_SYNC_GUARD = DURABL_PREFIX . 'license_sync_guard';

	/**
	 * Shortest gap between two *completed* live snapshot pulls from
	 * {@see self::sync()}. Long enough to collapse a burst (several tabs restoring
	 * the same return URL, a double-submitted return), short enough that a genuine
	 * second return — the buyer goes back and buys again — is not served the stale
	 * snapshot. Not a rate limit on a loop: there is no loop, one return is one call.
	 */
	private const SYNC_MIN_INTERVAL = 2;

	/**
	 * The panel adapter is used only by the remote lifecycle methods; local
	 * feature reads / gates never construct the service at all — they are static
	 * on {@see FeaturesState}.
	 */
	public function __construct( LicenseConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Activate a subscription from a license key the admin entered on the
	 * Settings page. Forwards it to the panel via
	 * {@see LicenseConnection::activate_license()} and, on a confirmed key
	 * (`valid: true`), does a best-effort {@see self::refresh_license_snapshot()} — the
	 * activation response itself carries no entitlement data.
	 *
	 * License-only: the stored installation token/connection state are left
	 * untouched (connecting an account is the OAuth flow's job, {@see
	 * \Durabl\Plugin\Service\TrafficmindService}). Returns `true` on
	 * success; an empty key (400), a rejected key (422), and a transport/upstream
	 * failure (502 or the upstream status) each come back as a `WP_Error`.
	 *
	 * @return bool|\WP_Error
	 */
	public function activate_license( string $key ) {
		$key = trim( $key );
		if ( '' === $key ) {
			return ApiError::validation(
				'license_key_required',
				__( 'Enter a license key to activate the subscription', 'durabl' )
			);
		}

		try {
			$result = $this->connection->activate_license( $key );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'License activation failed.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return self::too_many_attempts( $e, 'license_activation_failed' );
			}
			return ApiError::from_upstream(
				$e,
				'license_activation_failed',
				__( 'Could not activate the license key. Please try again.', 'durabl' )
			);
		}

		if ( empty( $result['valid'] ) ) {
			return ApiError::unprocessable(
				'license_key_invalid',
				__( 'The entered subscription license key is invalid', 'durabl' )
			);
		}

		Logger::log_info( 'Subscription activated from a license key.' );

		$this->refresh_license_snapshot();
		do_action( self::LICENSE_ACTIVATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return true;
	}

	/**
	 * The account screen payload — the subscriptions the connected user owns and
	 * the license activations they hold across sites, shaped by the panel
	 * ({@see LicenseConnection::get_subscriptions()}). Returns empty lists (not an
	 * error) when the site isn't connected, so the caller needn't guard the
	 * connection state itself; a transport / upstream failure on a connected site
	 * comes back as a `WP_Error` (502 or the upstream status).
	 *
	 * @return array{subscriptions: array<int, array<string, mixed>>, active_licenses: array<int, array<string, mixed>>}|\WP_Error
	 */
	public function subscriptions() {
		if ( ! AccessGate::connected() ) {
			return array(
				'subscriptions'   => array(),
				'active_licenses' => array(),
			);
		}

		try {
			$payload = $this->connection->get_subscriptions();
			// This is a live panel call, so it is the freshest view of this site's
			// binding — reconcile the local snapshot from it instead of waiting up
			// to an hour for the heartbeat. Also covers post-activation, which
			// refetches this payload.
			$this->reconcile_account_view( $payload );
			return $payload;
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Failed to list subscriptions.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return ApiError::from_upstream(
				$e,
				'subscriptions_failed',
				__( 'Could not load your subscriptions. Please try again.', 'durabl' )
			);
		}
	}

	/**
	 * Hand this site's activation (`is_current_site`) from a successful account
	 * payload to {@see LicenseSnapshot::ingest_account_view()}, which refreshes the
	 * cached plan label and the subscription lifecycle — the latter is what keeps
	 * the global expiry notice from lagging the account screen by up to an hour.
	 * Entitlements are not refreshed here; see that method for why.
	 *
	 * Best-effort: a payload without a usable `active_licenses` list just no-ops,
	 * and no current-site entry means the site holds no seat.
	 *
	 * @param array<string, mixed> $payload The `get_subscriptions()` result.
	 */
	private function reconcile_account_view( array $payload ): void {
		$licenses = $payload['active_licenses'] ?? null;
		if ( ! is_array( $licenses ) ) {
			return;
		}

		foreach ( $licenses as $license ) {
			if ( is_array( $license ) && ! empty( $license['is_current_site'] ) ) {
				LicenseSnapshot::ingest_account_view( $license );
				return;
			}
		}

		LicenseSnapshot::ingest_account_view( null );
	}

	/**
	 * Activate a subscription the connected user owns on **this** site — the
	 * keyless self-service path. Forwards `$subscription_uuid` to the panel via
	 * {@see LicenseConnection::activate_subscription()}, which binds a free seat
	 * to this installation, and on success does a best-effort
	 * {@see self::refresh_license_snapshot()} so the premium flag flips immediately —
	 * consistent with {@see self::activate_license()}.
	 *
	 * A malformed id (400), a subscription with no free seat / not owned that
	 * the panel reports `activated: false` (422), and a transport / upstream
	 * failure (502 or the upstream status) each come back as a `WP_Error`,
	 * consistent with {@see self::activate_license()}.
	 *
	 * @return bool|\WP_Error
	 */
	public function activate_subscription( string $subscription_uuid ) {
		if ( ! self::is_subscription_uuid( $subscription_uuid ) ) {
			return ApiError::validation(
				'subscription_uuid_required',
				__( 'Choose a subscription to activate', 'durabl' )
			);
		}

		try {
			$result = $this->connection->activate_subscription( $subscription_uuid );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Subscription activation failed.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return self::too_many_attempts( $e, 'subscription_activation_failed' );
			}
			return ApiError::from_upstream(
				$e,
				'subscription_activation_failed',
				__( 'Could not activate the subscription. Please try again.', 'durabl' )
			);
		}

		if ( empty( $result['activated'] ) ) {
			// 402, not a validation status: the uuid was right and the panel
			// understood it — the subscription just does not cover another site.
			return ApiError::entitlement(
				'subscription_no_free_seat',
				__( 'That subscription has no free seat to activate here', 'durabl' )
			);
		}

		Logger::log_info( 'Subscription activated on this site.' );

		$this->refresh_license_snapshot();
		do_action( self::LICENSE_ACTIVATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return true;
	}

	/**
	 * Atomically replace this site's current license with a free seat from
	 * another live subscription owned by the connected user.
	 *
	 * The panel preserves the current binding when the target is unavailable or
	 * the request fails. Local features are likewise left untouched on every
	 * failure path. After a confirmed switch, refresh the resolved entitlements
	 * and fire the same activation hook used by the initial activation flows.
	 *
	 * @return bool|\WP_Error
	 */
	public function switch_subscription( string $subscription_uuid ) {
		if ( ! self::is_subscription_uuid( $subscription_uuid ) ) {
			return ApiError::validation(
				'subscription_uuid_required',
				__( 'Choose a subscription to activate', 'durabl' )
			);
		}

		try {
			$result = $this->connection->switch_subscription( $subscription_uuid );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Subscription switch failed.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return self::too_many_attempts( $e, 'subscription_switch_failed' );
			}
			return ApiError::from_upstream(
				$e,
				'subscription_switch_failed',
				__( 'Could not switch the subscription. Please try again.', 'durabl' )
			);
		}

		if ( empty( $result['switched'] ) ) {
			// Same refusal as activation's, from the same cause — see there.
			return ApiError::entitlement(
				'subscription_switch_unavailable',
				__( 'That subscription has no free seat to activate here', 'durabl' )
			);
		}

		Logger::log_info( 'Subscription switched on this site.' );

		$this->refresh_license_snapshot();
		do_action( self::LICENSE_ACTIVATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return true;
	}

	/**
	 * Schedule an owned subscription to end at the current billing period end.
	 * Entitlements are unchanged until then, so no feature refresh is triggered.
	 * A malformed id (400) and a transport / upstream failure (502 or the
	 * upstream status) come back as a `WP_Error`.
	 *
	 * @return bool|\WP_Error
	 */
	public function cancel_subscription( string $subscription_uuid ) {
		return $this->set_auto_renew( $subscription_uuid, true );
	}

	/**
	 * Clear a pending end-of-period cancellation so the subscription renews again.
	 * Mirrors {@see self::cancel_subscription()} error handling.
	 *
	 * @return bool|\WP_Error
	 */
	public function resume_subscription( string $subscription_uuid ) {
		return $this->set_auto_renew( $subscription_uuid, false );
	}

	/**
	 * Toggle the end-of-period cancellation on an owned subscription. `$cancel`
	 * true schedules the cancellation, false resumes renewal. No feature refresh:
	 * entitlements do not change until the period actually ends.
	 *
	 * @return bool|\WP_Error
	 */
	private function set_auto_renew( string $subscription_uuid, bool $cancel ) {
		if ( ! self::is_subscription_uuid( $subscription_uuid ) ) {
			return ApiError::validation(
				'subscription_uuid_required',
				__( 'Choose a subscription', 'durabl' )
			);
		}

		try {
			if ( $cancel ) {
				$this->connection->cancel_subscription( $subscription_uuid );
			} else {
				$this->connection->resume_subscription( $subscription_uuid );
			}
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Subscription auto-renew update failed.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return self::too_many_attempts( $e, 'subscription_update_failed' );
			}
			return ApiError::from_upstream(
				$e,
				'subscription_update_failed',
				__( 'Could not update the subscription. Please try again.', 'durabl' )
			);
		}

		Logger::log_info(
			$cancel
				? 'Subscription set to cancel at period end.'
				: 'Subscription auto-renew resumed.'
		);

		return true;
	}

	/**
	 * Release this site's seat — frees the seat this installation activated so
	 * its key can be reused elsewhere ({@see LicenseConnection::deactivate_license()}).
	 * On success the resolved feature set is cleared so gating fails closed
	 * immediately rather than waiting for the next ingest. Idempotent on the
	 * panel side. A transport / upstream failure comes back as a `WP_Error`
	 * (502 or the upstream status) and leaves the feature set untouched.
	 *
	 * @return bool|\WP_Error
	 */
	public function deactivate_license() {
		try {
			$this->connection->deactivate_license();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'License deactivation failed.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return self::too_many_attempts( $e, 'license_deactivation_failed' );
			}
			return ApiError::from_upstream(
				$e,
				'license_deactivation_failed',
				__( 'Could not deactivate the subscription on this site. Please try again.', 'durabl' )
			);
		}

		// Fail closed straight away: clear every license-derived value before the
		// next heartbeat confirms the now-unbound installation. purge(), not clear(): the
		// seat release is the user's, and nothing rewrites these afterwards
		// ({@see LicenseSnapshot::purge()}).
		LicenseSnapshot::purge();

		Logger::log_info( 'License deactivated on this site.' );

		return true;
	}

	/**
	 * Pull the snapshot live and report the resulting state — the endpoint behind the
	 * checkout return, where the seat is bound on the panel by a Stripe webhook nobody
	 * here witnessed, so there is no local mutation to hang a refresh off, and behind
	 * the frontend's page-load sync (every premium-gated page load, otherwise at most
	 * once a minute per browser; network administrators only), the fallback for a
	 * panel webhook that did not arrive, which would otherwise stay invisible until
	 * the hourly heartbeat. Never on a poll. The account inventory can't answer this: it refreshes the
	 * lifecycle but deliberately not the entitlements `is_premium` reads
	 * ({@see LicenseSnapshot::ingest_account_view()}), so only the license object
	 * flips the premium flag.
	 *
	 * Throttled network-wide so a burst (several tabs, a resubmitted return, several
	 * blogs' admins) collapses into one round-trip and the rest get the last-known state. The guard is
	 * claimed in two stages, because one duration cannot do both jobs: while the call is
	 * in flight it must outlast the call itself, and once it settles it must be short
	 * enough not to refuse a genuine second purchase. **Do not raise
	 * {@see self::SYNC_MIN_INTERVAL} to make the page-load caller cheaper** — that is
	 * the exact job the short floor is doing. See the body.
	 *
	 * Fires {@see self::LICENSE_ACTIVATED_HOOK} when the pull is what turned this
	 * site premium, matching the activation paths so a domain bound across the lapse
	 * gets its assignment status recomputed. Never errors: an unreachable panel
	 * leaves the snapshot alone and returns the current state.
	 *
	 * @return array{has_installation_token: bool, reconnect_required: bool, is_premium: bool, features: string[], feature_names: string[], subscription: array{status:string,is_live:bool,trial_ends_at:string|null}|null, held_by_another_account: bool}
	 */
	public function sync(): array {
		if ( $this->connection->has_credentials() && false === get_site_transient( self::TRANSIENT_SYNC_GUARD ) ) {
			// Claimed before the call, not after, and for as long as the transport can
			// take: a floor shorter than the timeout would expire while the request is
			// still open, letting a second tab (or a PHP process that died mid-call)
			// start another blocking round-trip against a panel that is already slow.
			set_site_transient( self::TRANSIENT_SYNC_GUARD, 1, ApiClient::TIMEOUT_SECONDS );

			// The stored set, not the gated one: while the token is rejected the gated set
			// reads empty, and the pull that clears the flag would re-announce a site
			// that never stopped being premium.
			$was_premium = FeaturesState::is_premium_stored();
			$this->refresh_license_snapshot();

			// Settled — drop the floor to the gap between two pulls, so a later return
			// isn't refused for the remainder of a timeout that never happened.
			set_site_transient( self::TRANSIENT_SYNC_GUARD, 1, self::SYNC_MIN_INTERVAL );

			if ( ! $was_premium && FeaturesState::is_premium_current() ) {
				Logger::log_info( 'License: premium confirmed by a live sync.' );
				do_action( self::LICENSE_ACTIVATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
			}
		}

		return self::state();
	}

	/**
	 * Best-effort live pull of the complete per-installation license snapshot
	 * (`GET /plugin/v1/license`), called right after {@see self::activate_license()},
	 * {@see self::activate_subscription()} or {@see self::switch_subscription()}
	 * confirms, by {@see self::sync()}, and — the only unattended caller — from
	 * `Plugin::handle_heartbeat()` — there only as the *fallback* for a tick whose
	 * own response carried no snapshot, which is what keeps entitlements reconciled
	 * when nobody touches a subscription in the plugin. Do not restore an
	 * unconditional call from the tick ({@see LicenseSnapshot} for why the response
	 * is enough), and do not call it from the `/license` REST read. No-ops when
	 * disconnected; any failure is logged and swallowed, leaving the option/cache
	 * at its last-known value.
	 */
	public function refresh_license_snapshot(): void {
		if ( ! $this->connection->has_credentials() ) {
			return;
		}

		try {
			$result = $this->connection->license();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'License: remote call rejected.',
				array(
					'http'    => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return;
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'License: remote call failed.',
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return;
		}

		LicenseSnapshot::ingest( $result );
	}

	/**
	 * License state for the frontend: whether the site is connected to the
	 * cloud (an installation token is present), whether that stored token has
	 * been rejected and needs a reconnect, the premium flag (set when the
	 * resolved feature set holds at least one capability), the resolved entitlement feature keys
	 * ({@see FeaturesState}), their display names ({@see PlanSnapshot}), and the
	 * current binding's lifecycle state ({@see SubscriptionState} — `status`,
	 * `is_live` and, on a trial binding, `trial_ends_at`) for local-only global
	 * admin notices.
	 * Shared by the admin bootstrap (`window.durabl.license`) and the REST
	 * endpoint so the two can never drift. Static so the container-less
	 * {@see \Durabl\Plugin\Admin\Admin} singleton can call it without a `new`.
	 *
	 * Connection state is derived by consumers as:
	 * - connected: `has_installation_token && ! reconnect_required`;
	 * - reconnect_required: `has_installation_token && reconnect_required`;
	 * - disconnected: `! has_installation_token`.
	 *
	 * @return array{has_installation_token: bool, reconnect_required: bool, is_premium: bool, features: string[], feature_names: string[], subscription: array{status:string,is_live:bool,trial_ends_at:string|null}|null, held_by_another_account: bool}
	 */
	public static function state(): array {
		return array(
			'has_installation_token'  => AccessGate::connected(),
			'reconnect_required'      => InstallationTokenState::reconnect_required(),
			'is_premium'              => FeaturesState::is_premium_current(),
			'features'                => FeaturesState::features(),
			'feature_names'           => PlanSnapshot::names(),
			'subscription'            => SubscriptionState::subscription(),
			// Whose subscription it is, as the account view last said: true only
			// for another account's key (a partner's), never a guess.
			'held_by_another_account' => SubscriptionStanding::held_by_another_account(),
		);
	}

	/**
	 * What the Plans page's checkout opens with on `$billing_interval`, as the
	 * panel sends it. A site with no connected account gets the public catalog in
	 * the currency of the buyer's `$country`, so its checkout shows the prices
	 * before the buyer signs up there, and the same ones after.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function checkout( string $billing_interval, string $country = '' ) {
		if ( ! AccessGate::connected() ) {
			return $this->run_panel_call(
				function () use ( $billing_interval, $country ): array {
					return $this->connection->public_subscription_catalog( $billing_interval, $country );
				},
				'checkout_failed'
			);
		}
		return $this->purchase_call(
			function () use ( $billing_interval ): array {
				return $this->connection->subscription_checkout( $billing_interval );
			},
			'checkout_failed'
		);
	}

	/**
	 * The order summary of a purchase, as Stripe will bill it.
	 *
	 * @param int[]                $feature_ids Add-ons to buy.
	 * @param array<string,string> $tax         `country`, `postal_code`, `vat_id`.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function preview_checkout( array $feature_ids, string $billing_interval, array $tax ) {
		return $this->purchase_call(
			function () use ( $feature_ids, $billing_interval, $tax ): array {
				return $this->connection->preview_subscription_checkout( $feature_ids, $billing_interval, $tax );
			},
			'checkout_preview_failed'
		);
	}

	/**
	 * Start a purchase; the answer carries the client secret the payment form
	 * confirms.
	 *
	 * @param int[]                $feature_ids Add-ons to buy.
	 * @param array<string,string> $tax         `country`, `postal_code`, `vat_id`.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_checkout( array $feature_ids, string $billing_interval, array $tax ) {
		return $this->purchase_call(
			function () use ( $feature_ids, $billing_interval, $tax ): array {
				return $this->connection->create_subscription_checkout( $feature_ids, $billing_interval, $tax );
			},
			'checkout_create_failed'
		);
	}

	/**
	 * Finish a trial purchase once its card is saved.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function complete_checkout( string $subscription_uuid, string $setup_intent_id ) {
		return $this->panel_call(
			function () use ( $subscription_uuid, $setup_intent_id ): array {
				return $this->connection->complete_subscription_checkout( $subscription_uuid, $setup_intent_id );
			},
			'checkout_complete_failed'
		);
	}

	/**
	 * The state of a purchase after its payment.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function checkout_status( string $subscription_uuid ) {
		return $this->panel_call(
			function () use ( $subscription_uuid ): array {
				return $this->connection->subscription_checkout_status( $subscription_uuid );
			},
			'checkout_status_failed'
		);
	}

	/**
	 * What a purchase was paid with, for the purchase-complete screen.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function checkout_receipt( string $subscription_uuid ) {
		return $this->panel_call(
			function () use ( $subscription_uuid ): array {
				$receipt = $this->connection->subscription_checkout_receipt( $subscription_uuid );
				// The page links to it: only a web address, never javascript: or data:.
				$url                    = $receipt['receipt_url'] ?? '';
				$receipt['receipt_url'] = is_string( $url ) ? UrlUtil::safe_url( $url ) : null;
				return $receipt;
			},
			'checkout_receipt_failed'
		);
	}

	/**
	 * What a change of a subscription's add-ons or interval costs.
	 *
	 * @param int[] $feature_ids The full add-on set the subscription should have.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function preview_change( string $subscription_uuid, array $feature_ids, string $billing_interval ) {
		return $this->panel_call(
			function () use ( $subscription_uuid, $feature_ids, $billing_interval ): array {
				return $this->connection->preview_subscription_change( $subscription_uuid, $feature_ids, $billing_interval );
			},
			'subscription_change_preview_failed'
		);
	}

	/**
	 * Change a subscription's add-ons or interval; `payment_required` carries the
	 * client secret of the payment the change waits for.
	 *
	 * @param int[] $feature_ids The full add-on set the subscription should have.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function change( string $subscription_uuid, array $feature_ids, string $billing_interval ) {
		return $this->panel_call(
			function () use ( $subscription_uuid, $feature_ids, $billing_interval ): array {
				return $this->connection->change_subscription( $subscription_uuid, $feature_ids, $billing_interval );
			},
			'subscription_change_failed'
		);
	}

	/**
	 * Drop a switch of the billing period that waits for the end of the paid period.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function cancel_scheduled_change( string $subscription_uuid ) {
		return $this->panel_call(
			function () use ( $subscription_uuid ): array {
				return $this->connection->cancel_scheduled_change( $subscription_uuid );
			},
			'scheduled_change_cancel_failed'
		);
	}

	/**
	 * Whether a change that waited for its payment is applied yet; with the plan
	 * it asked for, whether it expired instead.
	 *
	 * @param int[] $feature_ids The full add-on set the change asked for; none to ask without it.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function change_status( string $subscription_uuid, array $feature_ids = array(), string $billing_interval = '' ) {
		return $this->panel_call(
			function () use ( $subscription_uuid, $feature_ids, $billing_interval ): array {
				return $this->connection->subscription_change_status( $subscription_uuid, $feature_ids, $billing_interval );
			},
			'subscription_change_status_failed'
		);
	}

	/**
	 * Open a card change of the site's subscription.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function start_card_change( string $subscription_uuid ) {
		return $this->panel_call(
			function () use ( $subscription_uuid ): array {
				return $this->connection->start_card_change( $subscription_uuid );
			},
			'card_change_failed'
		);
	}

	/**
	 * Make the confirmed card the subscription's.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function complete_card_change( string $subscription_uuid, string $setup_intent_id ) {
		return $this->panel_call(
			function () use ( $subscription_uuid, $setup_intent_id ): array {
				return $this->connection->complete_card_change( $subscription_uuid, $setup_intent_id );
			},
			'card_change_failed'
		);
	}

	/**
	 * The panel's rate limit: the user waits instead of trying again at once.
	 */
	private static function too_many_attempts( ApiException $e, string $code ): \WP_Error {
		return ApiError::rate_limited(
			$code,
			__( 'Too many attempts. Please wait a few minutes and try again.', 'durabl' ),
			array( 'retry_after' => $e->retry_after )
		);
	}

	/**
	 * {@see self::panel_call()} for a call that starts a purchase (the catalog, the
	 * preview, the checkout itself), refused while the panel rejects the installation
	 * token ({@see InstallationTokenState::reconnect_required()}): the panel would
	 * only answer 401, and the admin is led to reconnect first. The calls that follow
	 * a purchase already started (its status, receipt, a card change) are not
	 * refused here.
	 *
	 * @param callable(): array<string, mixed> $call The connection call.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function purchase_call( callable $call, string $code ) {
		if ( AccessGate::connected() && InstallationTokenState::reconnect_required() ) {
			return ApiError::precondition(
				self::RECONNECT_REQUIRED,
				__( 'Reconnect your Trafficmind account in Settings to buy or change a plan.', 'durabl' )
			);
		}
		return $this->panel_call( $call, $code );
	}

	/**
	 * Run a checkout call; the panel's refusal keeps its own status and sentence.
	 * A 429 is rate limited, and a site that already has a subscription keeps the
	 * panel's code, so the checkout can say either in its own notice. A site with
	 * no connected account is refused here: the panel would only answer 401, and
	 * a purchase must belong to an account.
	 *
	 * @param callable(): array<string, mixed> $call The connection call.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function panel_call( callable $call, string $code ) {
		if ( ! AccessGate::connected() ) {
			return ApiError::precondition(
				self::NOT_CONNECTED,
				__( 'Connect your Trafficmind account in Settings to buy or change a plan.', 'durabl' )
			);
		}
		return $this->run_panel_call( $call, $code );
	}

	/**
	 * {@see self::panel_call()} without the connection check.
	 *
	 * @param callable(): array<string, mixed> $call The connection call.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function run_panel_call( callable $call, string $code ) {
		try {
			return $call();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Checkout call failed.',
				array(
					'code'    => $code,
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 429 === $e->status || self::PAYMENT_PROVIDER_BUSY === $e->type ) {
				return self::too_many_attempts( $e, $code );
			}
			if ( self::MANAGED_IN_PANEL === $e->type ) {
				return ApiError::from_upstream(
					$e,
					self::MANAGED_IN_PANEL,
					__( 'This subscription covers several sites. Manage its plan and card in your Trafficmind account.', 'durabl' )
				);
			}
			if ( in_array( $e->type, self::PANEL_CHECKOUT_CODES, true ) ) {
				return ApiError::from_upstream( $e, $e->type );
			}
			return ApiError::from_upstream( $e, $code );
		}
	}
}
