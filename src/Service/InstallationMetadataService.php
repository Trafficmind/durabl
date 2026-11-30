<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Compat\Network;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the site metadata sent to the platform.
 *
 * Reused by the connect exchange and the heartbeat cron so the
 * payload is collected in one place and never drifts between call sites. The
 * plugin sends raw signals only — site/home URL + an environment hint; the
 * service classifies production/staging/local/unknown.
 *
 * Resolved via the DI container; inject it wherever the metadata payload is
 * needed rather than re-collecting it.
 */
class InstallationMetadataService {

	/**
	 * Panel-facing route of the inbound webhook receiver. A literal (not
	 * `Api\WebhookController`'s constants) to keep the Service layer from reaching up
	 * into Api — same convention as `DetectProxyService::initiate()`'s
	 * `rest_url( 'detect-proxy/v1/callback' )`.
	 */
	private const WEBHOOK_ROUTE = 'durabl-webhook/v1/events';

	/** @var NetworkSitesInventory */
	private $inventory;

	public function __construct(
		NetworkSitesInventory $inventory
	) {
		$this->inventory = $inventory;
	}

	/**
	 * Collect the metadata payload.
	 *
	 * `has_webhook_secret` + `webhook_url` drive lazy provisioning of the panel→plugin
	 * webhook signing secret over the heartbeat: the panel mints and returns a secret
	 * (and remembers where to POST) the first time it sees `has_webhook_secret` false,
	 * without any change to the connect/token contract. See {@see WebhookSecretState}.
	 *
	 * **One installation per network, not per blog.** On multisite the identity is the
	 * *network's* (`network_site_url()`/`network_home_url()`), never the blog whose
	 * request happens to be collecting it: the installation token is network-scoped
	 * ({@see \Durabl\Plugin\Access\InstallationTokenState}), so every blog reports
	 * under the same identity — and the panel treats a changed `site_url` as identity
	 * drift, so per-blog values would flag a healthy network as suspicious after a
	 * handful of hourly ticks (its churn rule trips at five per hour). Reporting the
	 * network makes every blog's payload byte-identical instead.
	 *
	 * Single-site is untouched except for the added `is_multisite: false`, which is
	 * what tells the panel to clear network state on a network switched back off.
	 *
	 * @return array{site_url:string, home_url:string, wp_version:string, site_environment:string, has_webhook_secret:bool, webhook_url:string, origin_auth_kids:string[], is_multisite:bool, network_home_url?:string, network_sites_count?:int, network_sites_digest?:string}
	 */
	public function gather(): array {
		$multisite = is_multisite();

		$metadata = array(
			// Through the shared helper, so the address the panel keys the installation
			// on is derived in exactly one place — the unauthenticated log route names
			// the same install by the same rule ({@see self::installation_site_url()}).
			'site_url'           => self::installation_site_url(),
			// `untrailingslashit`: the network helpers always end in a slash (the
			// network's path is `/`), while `home_url()` never does — and the payload
			// must not describe one address in two shapes.
			'home_url'           => $multisite ? untrailingslashit( network_home_url() ) : home_url(),
			'wp_version'         => get_bloginfo( 'version' ),
			'site_environment'   => $this->site_environment(),
			'has_webhook_secret' => WebhookSecretState::has(),
			'webhook_url'        => $this->webhook_url(),
			'origin_auth_kids'   => OriginAuthKeys::kids(),
			'is_multisite'       => $multisite,
		);

		return $multisite ? array_merge( $metadata, $this->network_topology() ) : $metadata;
	}

	/**
	 * Where the panel POSTs webhooks.
	 *
	 * Pinned to the **main site's** REST root. Every blog serves this route and the state
	 * behind it is network-scoped, so any of them would work — but `rest_url()` answers
	 * for whichever blog is collecting, so the stored target would follow whichever blog
	 * last sent a heartbeat. One fixed endpoint per network is also what the panel's host
	 * check anchors on ({@see network_home_url()}).
	 *
	 * Unconditional, the same derivation the connect handshake paths use
	 * ({@see TrafficmindService::handshake_rest_url()}): `get_main_site_id()` answers 1 on
	 * single-site and `get_rest_url()` ignores a blog id there, so this *is* `rest_url()`
	 * on a single-site install — no branch to keep in step.
	 */
	private function webhook_url(): string {
		return get_rest_url( Network::main_site_id(), self::WEBHOOK_ROUTE );
	}

	/**
	 * The network's shape: its own home URL, how many blogs it has, and a fingerprint
	 * of what those blogs are.
	 *
	 * The digest replaces the capped list of subsite URLs this used to send. The list
	 * was diagnostic; the fingerprint is a *question* — the panel compares it with the
	 * one it hashes over its own registry and answers `sync_network_sites` when they
	 * differ ({@see NetworkSitesSyncService}), which is what starts the chunked walk
	 * that keeps the registry current. A list could never do that job: it was capped at
	 * fifty and carried no `blog_id`, the only stable identity a blog has.
	 *
	 * Unlike the list, the digest is **not** skipped on a large network. It is read
	 * through a day-long cache invalidated by the site lifecycle hooks
	 * ({@see NetworkSitesInventory::forget_digest()}), so the enumeration WordPress
	 * avoids happens once a day at most — and the registry those blogs need is the
	 * whole point of reporting them.
	 *
	 * @return array{network_home_url:string, network_sites_count:int, network_sites_digest:string}
	 */
	private function network_topology(): array {
		return array(
			'network_home_url'     => untrailingslashit( network_home_url() ),
			// A real COUNT, not `get_blog_count()`: WordPress stops maintaining that
			// cached total once a network counts as large — exactly where the operator
			// most needs a truthful number. Counted by the inventory, so it is scoped to
			// **this** network like the digest beside it and the sync that fills the
			// registry: `WP_Site_Query` reads a missing `network_id` as every network, and
			// a count over all of them disagreed with both of its neighbours here.
			'network_sites_count'  => $this->inventory->count(),
			'network_sites_digest' => $this->inventory->digest(),
		);
	}

	/**
	 * The current installation's canonical site URL. Used by both authenticated
	 * metadata and unauthenticated log shipping, which has no token to name the
	 * install by and so must name it by address
	 * ({@see \Durabl\Plugin\Client\PlatformConnection::submit_logs()}).
	 *
	 * **One installation per network**, the same rule the token and the plugin
	 * instance id follow ({@see \Durabl\Plugin\Access\InstallationTokenState},
	 * {@see TrafficmindService::plugin_instance_id()}): on multisite this is the
	 * *network's* address, never the blog whose request happens to be naming it.
	 * Both callers depend on that. The panel reads a changed `site_url` as identity
	 * drift, and the anonymous log sink has nothing but this address plus the
	 * network-scoped instance id to group a batch by — a per-blog value there would
	 * scatter one installation's diagnostics across as many claimed installs as the
	 * network has blogs, and none of them would match the identity the heartbeat
	 * reports.
	 *
	 * `untrailingslashit`: `network_site_url()` always ends in a slash (the network's
	 * path is `/`) while `get_site_url()` never does, and the two modes must not
	 * describe one address in two shapes.
	 *
	 * Static because it reads WordPress state only — a caller that wants the
	 * address need not construct the service.
	 */
	public static function installation_site_url(): string {
		return is_multisite() ? untrailingslashit( network_site_url() ) : get_site_url();
	}

	/**
	 * Map WordPress' environment type onto the service's enum. The service does
	 * the final classification — this only normalises known WP values and folds
	 * anything unrecognised to `unknown`.
	 */
	private function site_environment(): string {
		$wp_env = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : '';

		$map = array(
			'production'  => 'production',
			'staging'     => 'staging',
			'local'       => 'local',
			'development' => 'local',
		);

		return $map[ $wp_env ] ?? 'unknown';
	}
}
