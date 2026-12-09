<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Waf\FirewallOverride;
use Durabl\Plugin\Waf\OriginLock;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Service\PublicSuffixListUpdater;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates plugin activation. Resolved once through the container at the
 * activation boundary ({@see \Durabl\Plugin\Plugin::activate()}); its
 * dependencies arrive via constructor injection rather than a service locator.
 *
 * A fresh install also claims its first-run values before provisioning: background file
 * monitoring and the administrator email as the first notification recipient.
 *
 * Three scopes, in order, and the split is the whole point of this class:
 *
 *  1. **Network state** — the identity copy-up, which must happen before anything
 *     can mint a second one ({@see NetworkOptionsMigrator::run_once()}).
 *  2. **Per blog** — schema, seeded defaults, the blog's own version stamp and cron
 *     ({@see SiteProvisioner}). A network-wide activation runs this for every blog
 *     of the network; the single-blog pass is single-site's, since a network only
 *     ever activates network-wide (`Network: true`, refused in {@see self::run()}).
 *  3. **Once per network** — the network's half of the version stamp
 *     ({@see Upgrader::OPTION_VERSION}), the "Protect system folders" rules that
 *     deactivation took out, the cached loopback strategy and the immediate
 *     trusted-proxy preset fetch, all network-scoped.
 *
 * Until the first-run setup screen is accepted, the preset fetch is the only download
 * activation starts; the downloads that wait for the acceptance are listed on
 * {@see SetupConsent}.
 */
class Activator {

	public const OPTION_SETUP_REDIRECT = DURABL_PREFIX . 'setup_redirect';
	public const OPTION_SETUP_REQUIRED = DURABL_PREFIX . 'setup_required';

	/** @var SiteProvisioner */
	private $provisioner;

	public function __construct(
		SiteProvisioner $provisioner
	) {
		$this->provisioner = $provisioner;
	}

	/**
	 * Activate the plugin, across the whole network when WordPress says so.
	 *
	 * @param bool $network_wide As WordPress passes it to `activate_{$plugin}`: true
	 *                           when the plugin was activated for the whole network.
	 */
	public function run( bool $network_wide = false ): void {
		// On a network the plugin is activated for the network or not at all. Core is
		// what enforces that — `Network: true` in the plugin header hides the plugin
		// from every subsite's list, turns away a hand-built `?action=activate`, drops
		// it from bulk activation and from the REST plugins controller, and makes
		// `activate_plugin()` promote any remaining call to network-wide — so this
		// branch is unreachable through core and exists because the header is one
		// deleted line away from being gone.
		//
		// A per-blog activation on a network is not a smaller install, it is a broken
		// one: the tables live under `$wpdb->base_prefix` and the panel identity is
		// network-scoped, so one blog would be provisioning state the whole network
		// shares, while `wp_initialize_site` / `wp_uninitialize_site` no-op unless the
		// plugin is network-active ({@see NetworkSites::plugin_network_active()}) —
		// leaving new blogs unprovisioned and a deleted blog's rows unswept forever.
		if ( is_multisite() && ! $network_wide ) {
			wp_die( esc_html( self::network_only_message() ) );
		}

		// A database left behind by a pre-release build cannot be upgraded — the schema
		// was replaced, not extended. `wp_die()` rather than a silent skip: activation is
		// the one moment an admin is looking at the screen, and every alternative leaves
		// the plugin running against tables that do not match the code. Ahead of every
		// step below, so nothing is provisioned on top of a schema the chain refuses.
		if ( Migrator::has_legacy_schema() ) {
			wp_die( esc_html( Migrator::legacy_schema_message() ) );
		}

		// Before any seeding: on an existing network the identity already lives on the
		// main site, and the per-blog seeding below would otherwise mint a second
		// `plugin_instance_id` into network scope. Idempotent and network-guarded.
		NetworkOptionsMigrator::run_once();
		OriginLock::create_defaults();
		FirewallOverride::create_defaults();

		// The one-time raise of the Live Traffic entry limit settles here as well as in
		// the update: this activation stamps the version, so the update's network half
		// does not run for this build. After the copy-up, so it reads the network's value;
		// before provisioning, so a fresh install claims the marker before the new
		// default is seeded and a later choice of the old value survives every update.
		LiveTrafficSettingsService::raise_legacy_max_rows();

		// Background file monitoring is on for a fresh install and left off for one
		// that already existed (no version stamp yet = never activated). A claim, so a
		// value the operator already chose is never overwritten; before provisioning,
		// so the scheduling below books the monitoring chains straight away.
		$fresh_install = false === NetworkOptions::get( Upgrader::OPTION_VERSION, false );
		if ( $fresh_install ) {
			NetworkOptions::claim( ScanAdvanced::OPTION_PREFIX . 'incremental_monitoring', (int) ScanAdvanced::FRESH_INSTALL_INCREMENTAL_MONITORING, false );
			// The administrator email as the first notification recipient. Before provisioning:
			// after a failed one the version is stamped by Upgrader::run(), and this block never
			// runs again. Create-only, and the options need no schema.
			NotificationSettingsService::seed_site_recipient();
		}

		$provisioned = $network_wide
			? $this->activate_every_blog()
			: $this->provisioner->activate( null, true );

		// The network's half of the version stamp — the per-blog echo is the
		// provisioner's ({@see Upgrader::OPTION_VERSION_BLOG}). Written once here, not
		// once per blog, because what it records is network work: one copy of the files,
		// one set of network-scoped upgrade steps. Skipped when the schema did not come
		// up, so {@see Upgrader::run()} retries that half on a later request instead of
		// recording it as done.
		if ( $provisioned ) {
			NetworkOptions::update( Upgrader::OPTION_VERSION, DURABL_PLUGIN_VERSION, true );
		}

		// A fresh install arms the setup screen whether or not its provisioning succeeded:
		// the marker is also the consent the deferred downloads wait for (SetupConsent), and
		// a fresh install without it would read as accepted. The screen and its acceptance
		// need network options only, no schema. This is the one place it is armed: the
		// retry in Upgrader::run() stamps the version and leaves the marker alone, and
		// after that stamp this activation is no fresh install any more.
		$setup_armed = $fresh_install;
		if ( $setup_armed ) {
			NetworkOptions::update( self::OPTION_SETUP_REDIRECT, true, true );
			NetworkOptions::update( self::OPTION_SETUP_REQUIRED, true, true );
		}

		// Once per installation, outside the per-blog pass: the switch is a network
		// option, readable since the copy-up above, and the folders are shared.
		self::restore_folder_protection();

		// Clear the cached loopback strategy so the next scan re-detects the
		// working URL for the current environment. Network-scoped, hence once.
		LoopbackDetector::invalidate();

		// Fetch the trusted-proxy presets and platform user agents right away rather
		// than waiting for the daily tick — but off this request: a blocking panel
		// call would stall the admin's "Activate" click for up to
		// ApiClient::TIMEOUT_SECONDS on a host that cannot reach the panel. Same
		// shape as GeoIpDatabaseInstaller::schedule_for_consent(): a due-now
		// one-shot plus a best-effort cron nudge. Sites with WP-Cron disabled run it
		// on their configured cron runner instead.
		//
		// A network job, booked on the blog this request runs on — which is the main
		// site, because network activation happens in Network Admin. It must stay
		// after the per-blog pass above: the recurring tick it replaces is booked
		// there (see DetectProxyService::schedule_presets_refresh()).
		DetectProxyService::schedule_presets_refresh_now();

		// The passkey policy's Public Suffix List, the same way: fetched once in the
		// background when none is stored yet, never on this request. Until then the
		// built-in fallback answers. Unlike the presets it waits for the setup screen's
		// acceptance, which books it then (SetupConsent): a fresh install has just armed
		// the screen, and a reactivation after "Cancel installation" still has it armed.
		// The presets download above is the only download activation starts before it.
		if ( ! $setup_armed && ! SetupConsent::pending() ) {
			PublicSuffixListUpdater::schedule_fetch();
		}
		spawn_cron();
	}

	/**
	 * Why a network install refuses a per-blog activation. Surfaced to whoever reached
	 * it, so — like {@see Migrator::legacy_schema_message()} — it names the action
	 * rather than the cause.
	 */
	public static function network_only_message(): string {
		return __(
			'Durabl runs network-wide. Activate it from Network Admin → Plugins → Network Activate; it cannot be activated on a single site of a network.',
			'durabl'
		);
	}

	/**
	 * Write back the "Protect system folders" rules deactivation took out, while that
	 * switch is stored as on. Not gated on {@see FolderProtection::supported()}: the
	 * switch can only have been stored as on where the server reads `.htaccess`, and a
	 * WP-CLI activation has no `$is_apache`. No loopback check.
	 *
	 * A switch stored as on must never stand without its rules, so a failed restore
	 * takes out whatever it wrote and stores the switch off, as a save from Settings
	 * does on a failed check. No Site Hardening lock is taken: a save needs the plugin's
	 * REST routes, and `activate_plugin()` marks the plugin active only after this
	 * hook. The failure is logged and never stops the activation.
	 */
	private static function restore_folder_protection(): void {
		try {
			if ( ! HardeningSettings::enabled( HardeningSettings::PROTECT_SYSTEM_FOLDERS ) || FolderProtection::apply() ) {
				return;
			}

			$context = array( 'reason' => FolderProtection::refusal() ?? 'not_written' );
		} catch ( \Throwable $e ) {
			$context = array(
				'reason'  => 'error',
				'message' => $e->getMessage(),
			);
		}

		// Context keys from LogSanitizer's whitelist: `state` says what became of the
		// rules, `disabled` whether the switch was stored off, `error` a failed cleanup.
		try {
			// The folders are shared by every network of an installation running several,
			// so there they are left to the networks whose rules they still hold.
			if ( BlogScope::multi_network() ) {
				$context['state'] = 'kept_for_other_networks';
			} else {
				$context['state'] = FolderProtection::remove() ? 'removed' : 'not_removed';
			}
			$context['disabled'] = HardeningSettings::set( HardeningSettings::PROTECT_SYSTEM_FOLDERS, false );
		} catch ( \Throwable $e ) {
			$context['error'] = $e->getMessage();
		}

		Logger::log_warning(
			'The folder protection rules could not be restored on activation, so the switch was turned off.',
			$context
		);
	}

	/**
	 * Activate every blog of the network.
	 *
	 * `true` is passed down rather than detected: `activate_plugin()` records the
	 * plugin in `active_sitewide_plugins` only *after* it fires the activation hook,
	 * so {@see NetworkSites::plugin_network_active()} would answer `false` here and
	 * every blog would book the network-scoped cron jobs for itself.
	 *
	 * This request provisions blogs for one step budget and leaves the rest to
	 * {@see ActivationSweep}, whatever the network's size; a blog no step has reached
	 * yet provisions itself on its first request ({@see Upgrader::run()}). WP-CLI has
	 * no time limit and walks them all, short of `wp_is_large_network()`.
	 *
	 * @return bool Whether every blog it reached came up with its schema in place.
	 */
	private function activate_every_blog(): bool {
		$provisioned = true;
		$activate    = function () use ( &$provisioned ): void {
			$provisioned = $this->provisioner->activate( true, true ) && $provisioned;
		};

		// A pass an earlier activation left unfinished is replaced by this one.
		NetworkOptions::delete( ActivationSweep::OPTION_CURSOR );

		if ( ! is_multisite() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			if ( null === NetworkSites::each_blog( $activate, 'activation' ) ) {
				return $this->provisioner->activate( true, true );
			}

			return $provisioned;
		}

		$cursor = NetworkSites::each_blog_after( 0, $this->deadline(), $activate, 'activation' );
		if ( 0 !== $cursor ) {
			ActivationSweep::continue_after( $cursor );
		}

		return $provisioned;
	}

	/** The wall-clock deadline of this request's share of the per-blog pass. */
	protected function deadline(): float {
		return microtime( true ) + BackgroundStep::budget();
	}
}
