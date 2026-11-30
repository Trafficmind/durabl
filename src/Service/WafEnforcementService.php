<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * Where the WAF rule set runs, for the status line on the WAF page.
 *
 * There is one rule set. Once a zone is bound the panel owns it
 * ({@see AccessGate::domain_linked()}), and the local tables are a copy of it
 * ({@see WafLocalMirror}) once the local set has been moved there
 * ({@see WafHandoverService}). What still differs per site is *where* the set
 * runs: the edge for a host it serves ({@see AccessGate::domain_proxied()}), the
 * local pipeline for every other host — for as long as DNS takes, and for good on
 * a network blog the zone never covers. This service reports that, and the state
 * of the move.
 *
 * It also records the moment a subscription lapses, when `domain_linked()` goes
 * false and the page falls back to the local tables — which hold the last copy of
 * the cloud set, so the rules keep running here — so the page can say so once
 * ({@see self::mark_lapsed()}).
 */
class WafEnforcementService {

	/** The set the WAF page reads and writes, and the set the request path enforces. */
	public const SOURCE_LOCAL  = 'local';
	public const SOURCE_REMOTE = 'remote';

	/**
	 * UTC timestamp of the moment the `edge` capability was last lost — the moment
	 * the WAF page swapped the panel's rule set for the local one. Empty while the
	 * subscription is current.
	 *
	 * **Network-scoped** ({@see NetworkOptions}): the WAF is one firewall for the
	 * network, configured on a page only the network admin gets, so there is one
	 * answer to "whose rules are running" per installation. Born network-scoped and
	 * never read on the request path, so — like `network_auto_bind` — it is
	 * deliberately in neither {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}
	 * (nothing to copy up) nor its `prime_keys()` hot list (nothing to warm).
	 */
	public const OPTION_LAPSED_SINCE = DURABL_PREFIX . 'waf_local_fallback_since';

	/**
	 * The {@see self::OPTION_LAPSED_SINCE} value this user has already dismissed.
	 *
	 * Per user rather than per network, the shape {@see \Durabl\Plugin\Admin\CriticalFindingsNotice}
	 * already uses: every network administrator has to see that the rule set on their
	 * screen changed under them, so one of them closing the notice must not hide it
	 * from the others. Keyed on the timestamp rather than a bare flag so a *later*
	 * lapse reports itself again instead of being silenced by a dismissal of the
	 * previous one. Swept on uninstall by the `durabl_`-prefixed user-meta pass.
	 */
	public const META_DISMISSED = DURABL_PREFIX . 'waf_fallback_dismissed';

	/**
	 * The cached blog walk behind {@see LocalPipelineSites::coverage()}, stored as
	 * `{edge, total}` — not the `local_pipeline_sites()` count itself, which is
	 * `total − edge` read off it. Besides this page, the dashboard score and the scan
	 * finding (through `coverage()`), the admin status strip reads it directly through
	 * {@see LocalPipelineSites::known()}. Owned by {@see LocalPipelineSites}; named
	 * here too because the uninstall sweeps it by this name.
	 */
	public const SITES_TRANSIENT = LocalPipelineSites::TRANSIENT;

	/** @var FirewallStatusService */
	private $firewall;

	public function __construct( FirewallStatusService $firewall ) {
		$this->firewall = $firewall;
	}

	/**
	 * The full picture for one viewer: which side owns the configuration, where it
	 * runs, the state of the move into the zone, and whether this user still has a
	 * lapse to be told about.
	 *
	 * **`enforced` is the network's answer, not this blog's.** The rule set is the
	 * network's, but where it runs is decided per blog off that blog's own
	 * `domain_assignment_status`, and the page is always served from the main site —
	 * which may be the one blog the edge serves. `local_pipeline_sites` and
	 * `edge_sites` carry the split; `network` says whether the installation is a
	 * network at all, which neither count can (one blog left behind counts `1`,
	 * exactly like an unproxied single site).
	 *
	 * `edge_only` counts the cloud rules the local engine cannot run, as the last
	 * sync found them — they protect only the hosts the edge serves.
	 *
	 * `settings_review` names the zone settings the local copy keeps back because they
	 * are weaker than this server's ({@see WafLocalMirror::settings_divergence()}), null
	 * when there are none; the page offers the choice beside it.
	 *
	 * `show_lapse_notice` is about *this viewer*, so it is false without one: a
	 * dismissal is stored per user, and a notice offered to a caller with no resolved
	 * user is one nothing can ever close. `lapsed_since` is the fact itself and is
	 * reported either way.
	 *
	 * `firewall_disabled_by` is what switched the firewall off on this server
	 * ({@see FirewallOverride::disabled_by()}: `config`, `cli`, or null while it is on),
	 * and `firewall_disabled_with_cli` whether `wp durabl firewall disable` switched it
	 * off, whatever the constant says.
	 *
	 * @return array{configured: string, enforced: string, local_pipeline_sites: int, edge_sites: int, network: bool, lapsed_since: string, show_lapse_notice: bool, handover: array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>, finishable: bool}, edge_only: int, settings_review: array<string, array{zone: mixed, local: mixed}>|null, firewall_disabled_by: string|null, firewall_disabled_with_cli: bool}
	 */
	public function state( int $user_id = 0 ): array {
		$lapsed_since = $this->lapsed_since();
		$coverage     = $this->firewall->pipeline_coverage();
		$edge_sites   = (int) $coverage['edge'];
		$local_sites  = max( 0, (int) $coverage['total'] - $edge_sites );
		$configured   = AccessGate::domain_linked() ? self::SOURCE_REMOTE : self::SOURCE_LOCAL;
		$handover     = WafHandoverService::state();
		// Without a local copy (several networks share the WAF tables) the move's
		// record would promise a rule set this server does not run.
		$mirrored = self::SOURCE_REMOTE === $configured && WafLocalMirror::supported();

		return array(
			'configured'                 => $configured,
			'enforced'                   => 0 === $local_sites ? self::SOURCE_REMOTE : self::SOURCE_LOCAL,
			'local_pipeline_sites'       => $local_sites,
			'edge_sites'                 => $edge_sites,
			'network'                    => Scope::network_installation(),
			'lapsed_since'               => $lapsed_since,
			'show_lapse_notice'          => $user_id > 0
				&& '' !== $lapsed_since
				&& $this->dismissed_lapse( $user_id ) !== $lapsed_since,
			// A move recorded for a binding that is gone describes nothing on screen.
			'handover'                   => $mirrored
				? $handover
				: array(
					'state'      => WafHandoverService::STATE_NONE,
					'at'         => '',
					'failed'     => array(),
					'finishable' => false,
				),
			'edge_only'                  => $mirrored ? WafLocalMirror::edge_only_count() : 0,
			'settings_review'            => $mirrored ? WafLocalMirror::settings_divergence() : null,
			'firewall_disabled_by'       => FirewallOverride::disabled_by(),
			'firewall_disabled_with_cli' => FirewallOverride::disabled_with_cli(),
		);
	}

	public function local_pipeline_sites(): int {
		return $this->firewall->local_pipeline_sites();
	}

	/**
	 * Local rules that are actually in force right now.
	 *
	 * Read off {@see FirewallStatusService::rule_counts()} — the counts
	 * {@see FirewallStatusService::readiness()} reports, without its pipeline-site
	 * walk — rather than counted here, so
	 * "a rule that protects the site" keeps one definition across the dashboard score,
	 * the scan's posture finding and the lapse log line: enabled, and not an `allow`
	 * whitelist (which blocks nothing). The OWASP mode and Under Attack Mode are
	 * deliberately not folded in — they are switches, not rules, and adding them would
	 * make the number on the screen disagree with the tables it names.
	 */
	public function local_rule_count(): int {
		$counts = $this->firewall->rule_counts();

		return (int) $counts['custom_count']
			+ (int) $counts['rate_count']
			+ (int) $counts['access_count'];
	}

	/**
	 * Record that the panel's rule set just left the screen, from
	 * {@see \Durabl\Plugin\Access\FeaturesState::FEATURES_REVOKED_HOOK}.
	 *
	 * **Only when there was a cloud rule set to lose.** The hook fires for every way
	 * `edge` can go, and without a bound zone the page was already reading the local
	 * tables — nothing changed on screen, and the notice would announce the loss of
	 * rules that never existed. The zone id outlives the entitlement (it is kept for a
	 * clean renewal), so it is still readable here; the disconnect path, which clears
	 * it *after* announcing, hands the marker to {@see self::forget_lapse()} instead.
	 *
	 * Idempotent on purpose: a marker already standing is left at its original
	 * timestamp. Restamping it would un-dismiss a notice every administrator had
	 * already read, and repeated revoke announcements for the same lapse are ordinary
	 * (the heartbeat re-announces nothing, but a `switch-subscription` and a seat
	 * release both land on this hook).
	 */
	public function mark_lapsed(): void {
		if ( '' !== $this->lapsed_since() || '' === DomainState::zone_id() ) {
			return;
		}

		NetworkOptions::update( self::OPTION_LAPSED_SINCE, (string) current_time( 'mysql', true ), false );

		Logger::log_warning(
			'WafEnforcement: the edge capability was revoked — the local rule set is protecting the site.',
			array( 'local_rules' => $this->local_rule_count() )
		);
	}

	/**
	 * Drop the marker when `edge` comes back, from
	 * {@see \Durabl\Plugin\Access\FeaturesState::FEATURES_GRANTED_HOOK}: the page
	 * reads the panel again, so there is nothing left to report.
	 */
	public function clear_lapse(): void {
		if ( '' === $this->lapsed_since() ) {
			return;
		}

		self::forget_lapse();
	}

	/**
	 * Drop the marker outright, for the one caller that is not an entitlement
	 * announcement: {@see \Durabl\Plugin\Service\TrafficmindService::forget_credentials()}.
	 *
	 * A disconnect and a seat release reach {@see self::mark_lapsed()} through the
	 * same revoke hook as a real lapse, and at that moment nothing tells them apart —
	 * the token and the zone are both still stored, and only cleared afterwards. So
	 * the site that the user deliberately disconnected would be told its subscription
	 * had expired and its cloud rules were unreachable. The teardown clears the marker
	 * with the rest of the local state, which also keeps a later reconnect on the free
	 * tier from resurrecting the notice.
	 *
	 * Static and container-less, the shape {@see DomainSettingsService::clear_options()}
	 * already has there: the teardown is a sequence of local erasures and builds no
	 * service graph. A plain {@see NetworkOptions::delete()}, not `purge()` — that one
	 * exists for a key the main site still holds a per-blog copy of, and this key was
	 * born network-scoped and is in no copy-up list, so there is no source row to leave
	 * behind.
	 */
	public static function forget_lapse(): void {
		NetworkOptions::delete( self::OPTION_LAPSED_SINCE );
	}

	/**
	 * Remember that this user has read the lapse notice. Reports whether there was a
	 * lapse to dismiss at all — a dismissal arriving after the subscription was
	 * renewed has nothing to write and says so.
	 */
	public function dismiss_lapse_notice( int $user_id ): bool {
		$lapsed_since = $this->lapsed_since();
		if ( '' === $lapsed_since || $user_id <= 0 ) {
			return false;
		}

		update_user_meta( $user_id, self::META_DISMISSED, $lapsed_since );

		return true;
	}

	/** The stored marker, '' when the subscription is current. */
	private function lapsed_since(): string {
		return (string) NetworkOptions::get( self::OPTION_LAPSED_SINCE, '' );
	}

	/** The marker this user last dismissed, '' when they never have. */
	private function dismissed_lapse( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		return (string) get_user_meta( $user_id, self::META_DISMISSED, true );
	}
}
