<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * License/subscription calls against the platform (namespace /plugin/v1).
 *
 * Account-scoped rather than zone-bound: these endpoints require a connected
 * account — ApiClient attaches the stored installation token
 * (`Authorization: Bearer`) and the panel resolves the account from it. The
 * `license_key` in the activate body is the product key the admin enters, not
 * the transport credential. Consumed by
 * {@see \Durabl\Plugin\Service\LicenseService}.
 */
class LicenseConnection extends AbstractConnection {

	/**
	 * How long a call that reaches Stripe may take — a purchase and its preview,
	 * a trial's completion, a plan change and its preview, a card change, and the
	 * status and receipt reads that ask Stripe when no webhook arrived yet: the
	 * panel calls Stripe several times and may wait for the VAT register, more
	 * than an admin screen's 10 s allows, and a timeout there would also close the
	 * panel to every screen for a while. Kept under the usual 30 s of the web
	 * server in front of PHP.
	 */
	private const CHECKOUT_TIMEOUT_SECONDS = 25;

	/**
	 * Activate a paid subscription from a license key the admin entered on the
	 * Settings page.
	 *
	 * Fires `POST /plugin/v1/activate-license` with `{ license_key }` and returns the
	 * unwrapped payload — the panel reports `{ valid: bool }` (and may add
	 * expiry fields later). Requires a connected account: ApiClient attaches the
	 * stored installation token so the panel can tie the activation to the
	 * account. An invalid key is a normal `{ valid: false }` result, not an error;
	 * ApiException propagates only on transport / non-2xx failures so the service
	 * can tell the two apart.
	 *
	 * @return array<string, mixed>
	 */
	public function activate_license( string $license_key ): array {
		$response = $this->client->post(
			'/activate-license',
			array(
				'license_key' => $license_key,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Load the account screen payload for the connected account.
	 *
	 * Fires `GET /plugin/v1/subscriptions` and returns both lists the panel sends:
	 * `subscriptions` (owned plans: `subscription_uuid`, `status`, `quantity`,
	 * `keys_used`, `keys_free`, `paid_until`, `active_on_this_site`, `features[]`)
	 * and `active_licenses` (the caller's activations across sites:
	 * `subscription_uuid`, `source`, `status`, `is_live`, `paid_until`,
	 * `cancel_at_period_end`, `site_url`, `domain`, `is_current_site`,
	 * `features[]`). Entries of both lists also carry `billing_interval`, and
	 * `price` (the recurring total per interval, in major units) and `currency`
	 * (ISO 4217) when the panel knows them. The lists pass through unfiltered.
	 * Requires a connected account: ApiClient attaches the stored installation
	 * token. ApiException propagates on transport / non-2xx failures.
	 *
	 * @return array{subscriptions: array<int, array<string, mixed>>, active_licenses: array<int, array<string, mixed>>}
	 */
	public function get_subscriptions(): array {
		$response = $this->client->get( '/subscriptions' );
		$resource = $this->resource( $this->payload( $response ) );
		$subs     = $resource['subscriptions'] ?? array();
		$licenses = $resource['active_licenses'] ?? array();

		return array(
			'subscriptions'   => is_array( $subs ) ? array_values( $subs ) : array(),
			'active_licenses' => is_array( $licenses ) ? array_values( $licenses ) : array(),
		);
	}

	/**
	 * Bind a free seat of an owned subscription to this installation — the
	 * keyless self-service activation path.
	 *
	 * Fires `POST /plugin/v1/activate-subscription` with `{ subscription_uuid }` and
	 * returns the unwrapped payload — the panel reports `{ activated: bool }`
	 * (`false` when the sub has no free seat or is not owned, a normal result
	 * rather than an error). Requires a connected account. ApiException
	 * propagates only on transport / non-2xx failures.
	 *
	 * @return array<string, mixed>
	 */
	public function activate_subscription( string $subscription_uuid ): array {
		$response = $this->client->post(
			'/activate-subscription',
			array(
				'subscription_uuid' => $subscription_uuid,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Atomically move this installation from its current seat to a free seat of
	 * another owned subscription.
	 *
	 * Fires `POST /plugin/v1/switch-subscription` with `{ subscription_uuid }` and
	 * returns the unwrapped payload — the panel reports `{ switched: bool }`.
	 * `false` means the target is unavailable and the current seat was preserved.
	 * Requires a connected account. ApiException propagates on transport /
	 * non-2xx failures.
	 *
	 * @return array<string, mixed>
	 */
	public function switch_subscription( string $subscription_uuid ): array {
		$response = $this->client->post(
			'/switch-subscription',
			array(
				'subscription_uuid' => $subscription_uuid,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Schedule an owned subscription to end at the current billing period end.
	 *
	 * Fires `POST /plugin/v1/cancel-subscription` with `{ subscription_uuid }` and
	 * returns the unwrapped payload — `{ cancel_at_period_end: true }`. Licenses
	 * stay active until the period ends; reversible via resume_subscription.
	 * Requires a connected account. ApiException propagates on transport / non-2xx
	 * failures.
	 *
	 * @return array<string, mixed>
	 */
	public function cancel_subscription( string $subscription_uuid ): array {
		$response = $this->client->post(
			'/cancel-subscription',
			array(
				'subscription_uuid' => $subscription_uuid,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Clear a pending end-of-period cancellation so the subscription renews again.
	 *
	 * Fires `POST /plugin/v1/resume-subscription` with `{ subscription_uuid }` and
	 * returns the unwrapped payload — `{ cancel_at_period_end: false }`. Requires
	 * a connected account. ApiException propagates on transport / non-2xx failures.
	 *
	 * @return array<string, mixed>
	 */
	public function resume_subscription( string $subscription_uuid ): array {
		$response = $this->client->post(
			'/resume-subscription',
			array(
				'subscription_uuid' => $subscription_uuid,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Free the seat this installation activated, leaving its key intact for
	 * reuse on another site.
	 *
	 * Fires `POST /plugin/v1/deactivate-license` (no body) and returns the unwrapped
	 * payload — the panel reports `{ deactivated: true }`. Idempotent. Requires
	 * a connected account. ApiException propagates on transport / non-2xx
	 * failures.
	 *
	 * @return array<string, mixed>
	 */
	public function deactivate_license(): array {
		$response = $this->client->post( '/deactivate-license', array() );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Fetch the installation's complete resolved license snapshot.
	 *
	 * Fires `GET /plugin/v1/license` and returns the unwrapped payload — the panel
	 * reports `{ activated: true, subscription_uuid: string, status: string,
	 * is_live: bool, features: string[], feature_names: string[] }`, or
	 * `{ activated: false, is_live: false, features: [], feature_names: [] }`
	 * with no bound seat.
	 *
	 * Both lists are always emitted, empty included — the panel's `WPLicenseResponse`
	 * carries no `omitempty` on either, and a Go test pins that. The distinction
	 * matters to {@see \Durabl\Plugin\Access\LicenseSnapshot::ingest()}: an
	 * explicit `[]` authoritatively revokes, while an absent field would preserve
	 * the last known value. Do not document them as optional again.
	 *
	 * Requires a connected account: ApiClient attaches the stored installation
	 * token. ApiException propagates on transport / non-2xx failures, so the caller
	 * ({@see \Durabl\Plugin\Service\LicenseService::refresh_license_snapshot()})
	 * can treat it as best-effort.
	 *
	 * @return array<string, mixed>
	 */
	public function license(): array {
		$response = $this->client->get( '/license' );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The add-on catalog: each add-on the account can buy, the capabilities it
	 * grants and its price in the account's currency.
	 *
	 * Fires `GET /plugin/v1/addons`, which needs the installation token but no
	 * subscription — a free installation is the one that needs to know which
	 * add-on unlocks a locked screen. ApiException propagates on transport /
	 * non-2xx failures.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function addons(): array {
		$response = $this->client->get( '/addons' );
		$addons   = $this->resource( $response )['addons'] ?? array();

		return is_array( $addons ) ? array_values( $addons ) : array();
	}

	/**
	 * What the checkout screen opens with on `$billing_interval` (`month` or
	 * `year`): add-ons with prices, bundle discounts, the trial, the Stripe
	 * publishable key and the buyer's last tax details.
	 *
	 * @return array<string, mixed>
	 */
	public function subscription_checkout( string $billing_interval ): array {
		$response = $this->client->get( '/subscription-checkout', array( 'billing_interval' => $billing_interval ) );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The plans a site with no connected account is offered on `$billing_interval`:
	 * add-ons with prices and bundle discounts in the currency of the buyer's
	 * `$country` ('' for none), asked without the installation token. No trial,
	 * tax details or payment key.
	 *
	 * @return array<string, mixed>
	 */
	public function public_subscription_catalog( string $billing_interval, string $country = '' ): array {
		$query = array( 'billing_interval' => $billing_interval );
		if ( '' !== $country ) {
			$query['country'] = $country;
		}
		$response = $this->client->request( 'GET', '/subscription-catalog', null, $query, false );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The order summary of a purchase, as Stripe will bill it.
	 *
	 * @param int[]                $feature_ids Add-ons to buy.
	 * @param array<string,string> $tax         `country`, `postal_code`, `vat_id`.
	 * @return array<string, mixed>
	 */
	public function preview_subscription_checkout( array $feature_ids, string $billing_interval, array $tax ): array {
		$response = $this->client->request( 'POST', '/subscription-checkout/preview', $this->checkout_body( $feature_ids, $billing_interval, $tax ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Start a purchase. The answer carries the client secret the payment form
	 * confirms; a site that already has a subscription is a 409
	 * `subscription_exists`.
	 *
	 * @param int[]                $feature_ids Add-ons to buy.
	 * @param array<string,string> $tax         `country`, `postal_code`, `vat_id`.
	 * @return array<string, mixed>
	 */
	public function create_subscription_checkout( array $feature_ids, string $billing_interval, array $tax ): array {
		$response = $this->client->request( 'POST', '/subscription-checkout', $this->checkout_body( $feature_ids, $billing_interval, $tax ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Open a card change of a subscription: the SetupIntent the card form
	 * confirms and the card it is paid with now.
	 *
	 * @return array<string, mixed>
	 */
	public function start_card_change( string $subscription_uuid ): array {
		$response = $this->client->request( 'POST', '/subscription-card', array( 'subscription_uuid' => $subscription_uuid ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Make the card the form confirmed the subscription's. An overdue invoice
	 * is paid with it, so it gets the purchase's longer timeout.
	 *
	 * @return array<string, mixed>
	 */
	public function complete_card_change( string $subscription_uuid, string $setup_intent_id ): array {
		$response = $this->client->request(
			'POST',
			'/subscription-card/complete',
			array(
				'subscription_uuid' => $subscription_uuid,
				'setup_intent_id'   => $setup_intent_id,
			),
			array(),
			true,
			self::CHECKOUT_TIMEOUT_SECONDS
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Finish a trial checkout once its card is saved. `$setup_intent_id` is empty
	 * when the purchase needed no card confirmation.
	 *
	 * @return array<string, mixed>
	 */
	public function complete_subscription_checkout( string $subscription_uuid, string $setup_intent_id ): array {
		$response = $this->client->request(
			'POST',
			'/subscription-checkout/complete',
			array(
				'subscription_uuid' => $subscription_uuid,
				'setup_intent_id'   => $setup_intent_id,
			),
			array(),
			true,
			self::CHECKOUT_TIMEOUT_SECONDS
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The state of a purchase after its payment, until the panel switches it on.
	 *
	 * @return array<string, mixed>
	 */
	public function subscription_checkout_status( string $subscription_uuid ): array {
		$response = $this->client->request( 'GET', '/subscription-checkout/status', null, array( 'subscription_uuid' => $subscription_uuid ), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The purchase-complete screen: what was paid, with which card, the next
	 * payment and the receipt link.
	 *
	 * @return array<string, mixed>
	 */
	public function subscription_checkout_receipt( string $subscription_uuid ): array {
		$response = $this->client->request( 'GET', '/subscription-checkout/receipt', null, array( 'subscription_uuid' => $subscription_uuid ), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * What a change of add-ons or interval costs: charged now or on the next
	 * invoice.
	 *
	 * @param int[] $feature_ids The full add-on set the subscription should have.
	 * @return array<string, mixed>
	 */
	public function preview_subscription_change( string $subscription_uuid, array $feature_ids, string $billing_interval ): array {
		$response = $this->client->request( 'POST', '/subscription-change/preview', $this->change_body( $subscription_uuid, $feature_ids, $billing_interval ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Change the add-ons or interval of a subscription. `status` is `applied`,
	 * `payment_required` with the `client_secret` of the payment the change
	 * waits for, or `scheduled` with `starts_at`, the end of the paid period.
	 *
	 * @param int[] $feature_ids The full add-on set the subscription should have.
	 * @return array<string, mixed>
	 */
	public function change_subscription( string $subscription_uuid, array $feature_ids, string $billing_interval ): array {
		$response = $this->client->request( 'POST', '/subscription-change', $this->change_body( $subscription_uuid, $feature_ids, $billing_interval ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Drop a switch of the billing period that waits for the end of the paid
	 * period; the subscription keeps renewing as it does now.
	 *
	 * @return array<string, mixed>
	 */
	public function cancel_scheduled_change( string $subscription_uuid ): array {
		$response = $this->client->request( 'POST', '/subscription-change/cancel-scheduled', array( 'subscription_uuid' => $subscription_uuid ), array(), true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Whether a change that waited for its payment is applied yet. With the plan
	 * the change asked for, the panel answers `expired` for a change it no longer
	 * holds and did not apply.
	 *
	 * @param int[] $feature_ids The full add-on set the change asked for; none to ask without it.
	 * @return array<string, mixed>
	 */
	public function subscription_change_status( string $subscription_uuid, array $feature_ids = array(), string $billing_interval = '' ): array {
		$query = array( 'subscription_uuid' => $subscription_uuid );
		if ( array() !== $feature_ids ) {
			$query['feature_ids'] = implode( ',', array_map( 'intval', $feature_ids ) );
			if ( '' !== $billing_interval ) {
				$query['billing_interval'] = $billing_interval;
			}
		}
		$response = $this->client->request( 'GET', '/subscription-change/status', null, $query, true, self::CHECKOUT_TIMEOUT_SECONDS );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The body of a checkout and its preview.
	 *
	 * @param int[]                $feature_ids Add-ons to buy.
	 * @param array<string,string> $tax         `country`, `postal_code`, `vat_id`.
	 * @return array<string, mixed>
	 */
	private function checkout_body( array $feature_ids, string $billing_interval, array $tax ): array {
		return array(
			'feature_ids'      => array_values( array_map( 'intval', $feature_ids ) ),
			'billing_interval' => $billing_interval,
			'country'          => (string) ( $tax['country'] ?? '' ),
			'postal_code'      => (string) ( $tax['postal_code'] ?? '' ),
			'vat_id'           => (string) ( $tax['vat_id'] ?? '' ),
		);
	}

	/**
	 * The body of a change and its preview.
	 *
	 * @param int[] $feature_ids The full add-on set the subscription should have.
	 * @return array<string, mixed>
	 */
	private function change_body( string $subscription_uuid, array $feature_ids, string $billing_interval ): array {
		return array(
			'subscription_uuid' => $subscription_uuid,
			'feature_ids'       => array_values( array_map( 'intval', $feature_ids ) ),
			'billing_interval'  => $billing_interval,
		);
	}
}
