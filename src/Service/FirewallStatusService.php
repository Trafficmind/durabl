<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\IpBlacklistKeyLink;
use Durabl\Plugin\Access\IpBlacklistKeyRefusal;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\FirewallOverride;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;

defined( 'ABSPATH' ) || exit;

class FirewallStatusService {

	private const WEIGHT_OWASP        = 40;
	private const WEIGHT_ACCESS_RULES = 15;
	private const WEIGHT_RATE_LIMIT   = 15;
	private const WEIGHT_CUSTOM_RULES = 15;
	private const WEIGHT_IP_BLACKLIST = 15;

	/**
	 * What the edge item earns while the edge serves every blog: everything but the
	 * OWASP share, which is scored off the edge's own mode. The layers the local
	 * score counts one by one — access rules, rate limits, custom rules, the IP
	 * blacklist — are the panel's set there, listed on the WAF page and not counted
	 * here: that would be one panel read per table on every Dashboard load.
	 */
	private const WEIGHT_EDGE = 100 - self::WEIGHT_OWASP;

	/** @var AccessRulesRepository */
	private $access_rules;
	/** @var CustomRulesRepository */
	private $custom_rules;
	/** @var RateLimitsRepository */
	private $rate_limits;
	/** @var LocalPipelineSites */
	private $pipeline_sites;
	/** @var OWASPSettingsService */
	private $owasp;

	public function __construct(
		AccessRulesRepository $access_rules,
		CustomRulesRepository $custom_rules,
		RateLimitsRepository $rate_limits,
		LocalPipelineSites $pipeline_sites,
		OWASPSettingsService $owasp
	) {
		$this->access_rules   = $access_rules;
		$this->custom_rules   = $custom_rules;
		$this->rate_limits    = $rate_limits;
		$this->pipeline_sites = $pipeline_sites;
		$this->owasp          = $owasp;
	}

	/**
	 * Raw per-layer readiness signals — the single source of truth shared by
	 * {@see status()} (dashboard percent/items) and {@see \Durabl\Plugin\Scanner\Checks\WafStatusCheck}
	 * (scan posture finding), so the two never drift on what "ready" means — in
	 * either posture: the local layers, or the edge's OWASP mode once the edge
	 * carries every blog (`edge_owasp_mode`).
	 *
	 * The layer counts are always the **local** set — the tables and options the
	 * request-path pipeline enforces — and the first five keys say whether that set
	 * is the one in force, in {@see WafEnforcementService::state()}'s vocabulary:
	 *
	 * - `protection` — where protection runs, `local`/`edge`/`mixed`
	 *   ({@see self::protection()}), the verdict every surface states.
	 * - `local_pipeline_sites` — blogs the local pipeline still filters, the WAF
	 *   page's own count ({@see LocalPipelineSites}); network-wide, never the blog
	 *   serving the request, because the route and the scan are the network's.
	 * - `edge_protected` — that count is zero: the edge carries every blog, the local
	 *   layers are not even registered, and their tables describe nothing in force.
	 *   A network with one blog left behind is **not** edge-protected.
	 * - `configured` — the set the WAF page reads and writes (`remote` once a zone is
	 *   bound). `remote` while the local set still enforces is the bound-not-proxied
	 *   divergence: the counts below describe a set the page no longer edits.
	 * - `network` — whether the installation is a network at all, the subject the
	 *   wording takes ({@see Scope::network_installation()}), never inferred from the
	 *   count.
	 *
	 * `edge_owasp_mode` is the OWASP mode the edge enforces — the WAF page's own,
	 * {@see OWASPSettingsService::configured_mode()}, cached per zone — read only
	 * while `edge_protected` holds, since only then is it the mode in force; `null`
	 * otherwise, and also when the panel has not answered for the zone (no mode at
	 * all, never the local option no request reaches). `owasp_mode` stays the local
	 * option either way.
	 *
	 * `ip_blacklist_ready` is the layer's own gate ({@see IpBlacklistFirewall::is_enabled()},
	 * its consent and a connected installation), never re-derived here, **and** a snapshot pair on
	 * disk ({@see IpBlacklistInstaller::is_installed()}): without one every lookup
	 * answers "not listed", so the layer runs and checks nothing. A connected site
	 * can be in that state for a whole quota window — an installation without
	 * `threat_intel_daily` whose account ceiling is spent, or whose first download was refused — and the score
	 * must not credit it there. The plan only changes how fresh the snapshot is.
	 *
	 * `firewall_disabled_by` is the emergency switch ({@see FirewallOverride::disabled_by()}):
	 * `config` or `cli` while it keeps every local layer from registering, `null` otherwise.
	 * The layer signals keep describing the configuration, which the switch leaves alone.
	 *
	 * @return array{protection:string,local_pipeline_sites:int,edge_protected:bool,firewall_disabled_by:?string,configured:string,network:bool,owasp_mode:string,edge_owasp_mode:?string,access_count:int,custom_count:int,rate_count:int,ip_blacklist_ready:bool,ip_blacklist_state:string,challenge_ready:bool}
	 */
	public function readiness(): array {
		$protection = $this->protection();
		$edge       = 0 === $protection['local_pipeline_sites'];

		return $protection + array(
			'edge_protected'       => $edge,
			'firewall_disabled_by' => FirewallOverride::disabled_by(),
			'configured'           => AccessGate::domain_linked() ? WafEnforcementService::SOURCE_REMOTE : WafEnforcementService::SOURCE_LOCAL,
			'network'              => Scope::network_installation(),
			'owasp_mode'           => $this->owasp_mode(),
			'edge_owasp_mode'      => $edge ? $this->owasp->configured_mode() : null,
		) + $this->rule_counts() + array(
			'ip_blacklist_ready' => IpBlacklistFirewall::is_enabled() && IpBlacklistInstaller::is_installed(),
			'ip_blacklist_state' => self::ip_blacklist_state(),
			'challenge_ready'    => ChallengeService::is_enabled(),
		);
	}

	/**
	 * Where protection runs for this network — the verdict of the one read model
	 * ({@see LocalPipelineSites::coverage()}) plus the count behind it, resolved once.
	 *
	 * For the surfaces that state it without scoring anything (the first-run
	 * checklist, {@see OnboardingService}); {@see self::readiness()} carries the same
	 * two keys.
	 *
	 * @return array{protection:string,local_pipeline_sites:int}
	 */
	public function protection(): array {
		$coverage = $this->pipeline_sites->coverage();

		return array(
			'protection'           => LocalPipelineSites::protection( $coverage ),
			'local_pipeline_sites' => $coverage['total'] - $coverage['edge'],
		);
	}

	/**
	 * The three local rule counts {@see self::readiness()} reports — enabled, and not
	 * an `allow` whitelist — without the rest of it.
	 *
	 * Country access rules count only while the visitor country can be resolved:
	 * {@see \Durabl\Plugin\Tools\Ip\GeoIpResolver::country_for()} answers
	 * `''` without the `geo_ip` consent, so such a rule never matches and must not
	 * be credited as protection. The IP blacklist layer's own rows count only while
	 * its consent is granted, for the same reason: the access-rule layer ignores
	 * them otherwise ({@see IpBlacklistFirewall::enforces_generated_rules()}).
	 *
	 * For callers that need only the counts ({@see WafEnforcementService::local_rule_count()}):
	 * `readiness()` also resolves {@see self::protection()}, which on a network
	 * whose edge index is not built yet is a walk over every blog.
	 *
	 * @return array{access_count:int,custom_count:int,rate_count:int}
	 */
	public function rule_counts(): array {
		return array(
			'access_count' => $this->access_rules->count_active_protective(
				ConsentService::granted( ConsentService::AGREEMENT_GEO_IP ),
				IpBlacklistFirewall::enforces_generated_rules()
			),
			'custom_count' => $this->custom_rules->count_active_protective(),
			'rate_count'   => $this->rate_limits->count_enabled(),
		);
	}

	/** Blogs the local WAF pipeline still filters — see {@see LocalPipelineSites::count()}. */
	public function local_pipeline_sites(): int {
		return $this->pipeline_sites->count();
	}

	/**
	 * `{ edge, total }` behind {@see self::local_pipeline_sites()} — the blogs the
	 * edge serves and all of them ({@see LocalPipelineSites::coverage()}).
	 *
	 * @return array{edge: int, total: int}
	 */
	public function pipeline_coverage(): array {
		return $this->pipeline_sites->coverage();
	}

	/**
	 * Build the firewall readiness score and the explanatory item list.
	 *
	 * `source` names the set the score measures, `configured` the set the WAF page
	 * edits — the same `local`/`remote` pair {@see WafEnforcementService::state()}
	 * reports, so the dashboard and the WAF page describe one rule set:
	 *
	 * - edge-protected network ({@see self::edge_status()}): `source: remote`, the edge
	 *   and the edge's own OWASP mode, nothing counted from the local tables, which no
	 *   request reaches;
	 * - otherwise `source: local` — the set the pipeline enforces on at least one blog.
	 *   With `configured: remote` (bound, not proxied everywhere) the page edits the
	 *   panel's set, which cannot change this score, so the gaps are worded as the
	 *   local set's state rather than as actions on a screen that no longer shows it.
	 *
	 * `protection` is {@see self::readiness()}'s, so the score's subject and the
	 * checklist's "Already working" column cannot disagree.
	 *
	 * `coverage_known` says whether `edge`/`protection` rest on the network's real
	 * coverage ({@see LocalPipelineSites::coverage_known()}): false only past
	 * {@see \Durabl\Plugin\Lifecycle\NetworkSites::too_large()} with no edge
	 * index, where the local verdict is the safe fallback rather than a walk's
	 * answer. The score keeps that fallback; a surface that would tell the operator
	 * no site is proxied (the edge-settings tabs' notice) stays silent instead.
	 *
	 * @return array{percent:int,firewall_disabled_by:?string,edge:bool,source:string,configured:string,protection:string,local_pipeline_sites:int,network:bool,coverage_known:bool,ip_blacklist_state:string,threat_intel_updated_at:?string,threat_intel_next_update_at:?string,items:array<int,array<string,mixed>>}
	 */
	public function status(): array {
		$readiness = $this->readiness();

		if ( $readiness['edge_protected'] ) {
			return $this->edge_status( $readiness );
		}

		$delegated          = WafEnforcementService::SOURCE_REMOTE === $readiness['configured'];
		$owasp_mode         = $readiness['owasp_mode'];
		$access_ready       = $readiness['access_count'] > 0;
		$rate_ready         = $readiness['rate_count'] > 0;
		$custom_ready       = $readiness['custom_count'] > 0;
		$ip_blacklist_ready = $readiness['ip_blacklist_ready'];
		$challenge_ready    = $readiness['challenge_ready'];

		$items = array(
			$this->scored_item(
				'owasp',
				__( 'OWASP firewall', 'durabl' ),
				self::WEIGHT_OWASP,
				OWASPSettingsService::OWASP_MODE_BLOCK === $owasp_mode,
				$this->owasp_percent( $owasp_mode ),
				$this->owasp_status( $owasp_mode, $delegated )
			),
			$this->scored_item(
				'access_rules',
				__( 'Access rules', 'durabl' ),
				self::WEIGHT_ACCESS_RULES,
				$access_ready,
				$access_ready ? self::WEIGHT_ACCESS_RULES : 0,
				$access_ready
					? __( 'Protective rule active', 'durabl' )
					: ( $delegated ? __( 'No protective rule in the local set', 'durabl' ) : __( 'Add a block or challenge rule', 'durabl' ) )
			),
			$this->scored_item(
				'rate_limits',
				__( 'Rate limiting', 'durabl' ),
				self::WEIGHT_RATE_LIMIT,
				$rate_ready,
				$rate_ready ? self::WEIGHT_RATE_LIMIT : 0,
				$rate_ready
					? __( 'Enabled rule active', 'durabl' )
					: ( $delegated ? __( 'No enabled rate-limit rule in the local set', 'durabl' ) : __( 'Add an enabled rate-limit rule', 'durabl' ) )
			),
			$this->scored_item(
				'custom_rules',
				__( 'Custom rules', 'durabl' ),
				self::WEIGHT_CUSTOM_RULES,
				$custom_ready,
				$custom_ready ? self::WEIGHT_CUSTOM_RULES : 0,
				$custom_ready
					? __( 'Protective rule active', 'durabl' )
					: ( $delegated ? __( 'No non-allow custom rule in the local set', 'durabl' ) : __( 'Add a non-allow custom rule', 'durabl' ) )
			),
			$this->scored_item(
				'ip_blacklist',
				__( 'IP blacklist', 'durabl' ),
				self::WEIGHT_IP_BLACKLIST,
				$ip_blacklist_ready,
				$ip_blacklist_ready ? self::WEIGHT_IP_BLACKLIST : 0,
				$this->ip_blacklist_status( $readiness['ip_blacklist_state'] )
			),
			array(
				'key'     => 'challenge',
				'title'   => __( 'Under Attack Mode', 'durabl' ),
				'scored'  => false,
				'done'    => $challenge_ready,
				'status'  => $challenge_ready
					? __( 'Emergency challenge mode enabled', 'durabl' )
					: __( 'Emergency challenge mode is off', 'durabl' ),
				'percent' => 0,
				'weight'  => 0,
			),
		);

		// The switch keeps every local layer from running, whatever each one is set to.
		if ( null !== $readiness['firewall_disabled_by'] ) {
			$off = FirewallOverride::SOURCE_CONFIG === $readiness['firewall_disabled_by']
				/* translators: %s: name of the PHP constant. */
				? sprintf( __( 'Firewall switched off by %s in wp-config.php', 'durabl' ), FirewallOverride::DISABLE_CONSTANT )
				: __( 'Firewall switched off with wp durabl firewall disable', 'durabl' );
			foreach ( $items as &$item ) {
				$item['done']    = false;
				$item['percent'] = 0;
				$item['status']  = $off;
			}
			unset( $item );
		}

		$percent = 0;
		foreach ( $items as $item ) {
			$percent += ! empty( $item['scored'] ) ? (int) $item['percent'] : 0;
		}

		$intel = self::threat_intel_times( $readiness['ip_blacklist_state'] );

		return array(
			'percent'                     => min( 100, max( 0, $percent ) ),
			'firewall_disabled_by'        => $readiness['firewall_disabled_by'],
			'edge'                        => false,
			'source'                      => WafEnforcementService::SOURCE_LOCAL,
			'configured'                  => $readiness['configured'],
			'protection'                  => $readiness['protection'],
			'local_pipeline_sites'        => $readiness['local_pipeline_sites'],
			'network'                     => $readiness['network'],
			'coverage_known'              => $this->pipeline_sites->coverage_known(),
			'ip_blacklist_state'          => $readiness['ip_blacklist_state'],
			'threat_intel_updated_at'     => $intel['threat_intel_updated_at'],
			'threat_intel_next_update_at' => $intel['threat_intel_next_update_at'],
			'items'                       => $items,
		);
	}

	/** IP blacklist states {@see self::ip_blacklist_state()} answers. */
	public const IP_BLACKLIST_OFF                 = 'off';
	public const IP_BLACKLIST_REGISTERING         = 'registering';
	public const IP_BLACKLIST_REGISTRATION_PAUSED = 'registration_paused';
	public const IP_BLACKLIST_REFUSED             = 'refused';
	public const IP_BLACKLIST_DOWNLOADING         = 'downloading';
	public const IP_BLACKLIST_DOWNLOAD_PAUSED     = 'download_paused';
	public const IP_BLACKLIST_READY               = 'ready';

	/**
	 * Where the IP blacklist layer stands, from local state only — no request to the
	 * panel, so it is safe on every read of the firewall status (TM-2984):
	 *
	 * - `off`: the consent is not granted;
	 * - `refused` / `registering` / `registration_paused`: no account, and the
	 *   restricted key's registration was refused or the IP blacklist routes refused
	 *   the key for good (checked first: neither is undone, whatever pause is set),
	 *   the key is being registered, or it waits for the registration limit of this
	 *   server;
	 * - `downloading` / `download_paused`: a credential exists but no snapshot pair
	 *   is on disk yet, the second while the download quota is spent;
	 * - `ready`: the layer runs, matching against a snapshot pair on disk.
	 *
	 * Only `ready` is scored. The same value is the readiness row's status text and
	 * the Settings consent row's state badge.
	 */
	public static function ip_blacklist_state(): string {
		if ( ! IpBlacklistFirewall::enforces_generated_rules() ) {
			return self::IP_BLACKLIST_OFF;
		}
		if ( ! IpBlacklistFirewall::is_enabled() ) {
			if ( RestrictedKey::rejected() || IpBlacklistKeyRefusal::refused() ) {
				return self::IP_BLACKLIST_REFUSED;
			}
			return RestrictedKeyRegistration::paused()
				? self::IP_BLACKLIST_REGISTRATION_PAUSED
				: self::IP_BLACKLIST_REGISTERING;
		}
		if ( ! IpBlacklistInstaller::is_installed() ) {
			return false !== get_site_transient( IpBlacklistInstaller::QUOTA_BACKOFF_TRANSIENT )
				? self::IP_BLACKLIST_DOWNLOAD_PAUSED
				: self::IP_BLACKLIST_DOWNLOADING;
		}
		return self::IP_BLACKLIST_READY;
	}

	/**
	 * When the IP reputation list was last replaced and when it can be refreshed
	 * next, as ISO 8601 UTC strings. Both are null unless the layer is `ready`: a
	 * list left on disk by a withdrawn consent is not what the firewall blocks with.
	 *
	 * @return array{threat_intel_updated_at:?string,threat_intel_next_update_at:?string}
	 */
	public static function threat_intel_times( string $state ): array {
		$times = array(
			'threat_intel_updated_at'     => null,
			'threat_intel_next_update_at' => null,
		);
		if ( self::IP_BLACKLIST_READY !== $state ) {
			return $times;
		}

		$updated = IpBlacklistInstaller::updated_at();
		$next    = IpBlacklistInstaller::next_update_at();

		$times['threat_intel_updated_at']     = null === $updated ? null : gmdate( 'c', $updated );
		$times['threat_intel_next_update_at'] = null === $next ? null : gmdate( 'c', $next );

		return $times;
	}

	/**
	 * The IP-blacklist row's status text, one per state. A ready row says how fresh
	 * the list is, which is what the plan buys: daily with the `threat_intel_daily`
	 * capability, every 30 days without it.
	 */
	private function ip_blacklist_status( string $state ): string {
		$texts = array(
			self::IP_BLACKLIST_OFF                 => __( 'Turn on IP reputation protection under Privacy and data', 'durabl' ),
			self::IP_BLACKLIST_REGISTERING         => __( 'Registering with the IP reputation service', 'durabl' ),
			self::IP_BLACKLIST_REGISTRATION_PAUSED => __( 'The registration limit for this server is reached; registration retries later', 'durabl' ),
			self::IP_BLACKLIST_REFUSED             => __( 'The IP reputation service refused this installation', 'durabl' ),
			self::IP_BLACKLIST_DOWNLOADING         => __( 'Waiting for the first list download', 'durabl' ),
			self::IP_BLACKLIST_DOWNLOAD_PAUSED     => __( 'The download limit is reached; the list downloads when it resets', 'durabl' ),
		);
		if ( isset( $texts[ $state ] ) ) {
			return $texts[ $state ];
		}
		if ( ! AccessGate::connected() && IpBlacklistKeyLink::unlink_unconfirmed() ) {
			return __( 'List updated every 30 days; the service has not confirmed the account disconnect', 'durabl' );
		}
		return AccessGate::feature( FeaturesState::THREAT_INTEL_DAILY )
			? __( 'List updated daily', 'durabl' )
			: __( 'List updated every 30 days', 'durabl' );
	}

	/**
	 * The local layers are not registered while the edge serves every blog
	 * ({@see \Durabl\Plugin\Waf\WafKernel::register()}), so their tables and
	 * options say nothing about the protection in force.
	 *
	 * The OWASP share is scored exactly as the local mode is, off the mode the edge
	 * enforces — `readiness()['edge_owasp_mode']`, the same value the scan's posture
	 * finding reads ({@see \Durabl\Plugin\Scanner\Checks\WafStatusCheck}) — and
	 * its gaps keep the local path's action wording, since the page's switch does
	 * reach the edge here. The rest is the edge item
	 * ({@see self::WEIGHT_EDGE}). A proxied site whose edge only logs attacks
	 * therefore reads 80%, not a flat 100%. A mode the panel has not answered for is
	 * no mode at all: it earns nothing and says so, rather than borrowing the local
	 * option no request reaches.
	 *
	 * @param array{configured:string,protection:string,network:bool,edge_owasp_mode:?string,firewall_disabled_by:?string} $readiness
	 * @return array{percent:int,firewall_disabled_by:?string,edge:bool,source:string,configured:string,protection:string,local_pipeline_sites:int,network:bool,coverage_known:bool,ip_blacklist_state:string,threat_intel_updated_at:?string,threat_intel_next_update_at:?string,items:array<int,array<string,mixed>>}
	 */
	private function edge_status( array $readiness ): array {
		$mode = $readiness['edge_owasp_mode'];

		$items = array(
			$this->scored_item(
				'edge',
				__( 'Trafficmind edge', 'durabl' ),
				self::WEIGHT_EDGE,
				true,
				self::WEIGHT_EDGE,
				__( 'Traffic is filtered at the Trafficmind edge', 'durabl' )
			),
			null === $mode
				? $this->scored_item(
					'owasp',
					__( 'OWASP firewall', 'durabl' ),
					self::WEIGHT_OWASP,
					false,
					0,
					__( 'Check the OWASP mode on the Web Firewall page — Trafficmind did not report it', 'durabl' )
				)
				: $this->scored_item(
					'owasp',
					__( 'OWASP firewall', 'durabl' ),
					self::WEIGHT_OWASP,
					OWASPSettingsService::OWASP_MODE_BLOCK === $mode,
					$this->owasp_percent( $mode ),
					$this->owasp_status( $mode, false )
				),
		);

		$state = self::ip_blacklist_state();
		$intel = self::threat_intel_times( $state );

		return array(
			'percent'                     => self::WEIGHT_EDGE + (int) $items[1]['percent'],
			'firewall_disabled_by'        => $readiness['firewall_disabled_by'],
			'edge'                        => true,
			'source'                      => WafEnforcementService::SOURCE_REMOTE,
			'configured'                  => $readiness['configured'],
			'protection'                  => $readiness['protection'],
			'local_pipeline_sites'        => 0,
			'network'                     => $readiness['network'],
			// A fallback never reads as edge-protected, so this branch is a known answer.
			'coverage_known'              => true,
			'ip_blacklist_state'          => $state,
			'threat_intel_updated_at'     => $intel['threat_intel_updated_at'],
			'threat_intel_next_update_at' => $intel['threat_intel_next_update_at'],
			'items'                       => $items,
		);
	}

	/**
	 * Build a scored status-list item.
	 *
	 * @return array<string,mixed>
	 */
	private function scored_item( string $key, string $title, int $weight, bool $done, int $percent, string $status ): array {
		return array(
			'key'     => $key,
			'title'   => $title,
			'weight'  => $weight,
			'percent' => $percent,
			'done'    => $done,
			'status'  => $status,
			'scored'  => true,
		);
	}

	/**
	 * The **local** OWASP mode — the option the request-path pipeline enforces —
	 * validated to `off`/`log`/`block` (anything else reads as `off`). Public for the
	 * callers describing what the local pipeline runs without the rest of
	 * {@see self::readiness()} ({@see OnboardingService}).
	 */
	public function owasp_mode(): string {
		$mode = OWASPSettingsService::mode();

		return in_array(
			$mode,
			array(
				OWASPSettingsService::OWASP_MODE_OFF,
				OWASPSettingsService::OWASP_MODE_LOG,
				OWASPSettingsService::OWASP_MODE_BLOCK,
			),
			true
		) ? $mode : OWASPSettingsService::OWASP_MODE_OFF;
	}

	private function owasp_percent( string $mode ): int {
		if ( OWASPSettingsService::OWASP_MODE_BLOCK === $mode ) {
			return self::WEIGHT_OWASP;
		}

		if ( OWASPSettingsService::OWASP_MODE_LOG === $mode ) {
			return (int) floor( self::WEIGHT_OWASP / 2 );
		}

		return 0;
	}

	private function owasp_status( string $mode, bool $delegated ): string {
		if ( OWASPSettingsService::OWASP_MODE_BLOCK === $mode ) {
			return __( 'Blocking mode enabled', 'durabl' );
		}

		// The page edits the panel's OWASP settings now, so there is no switch to
		// point at: say what the enforced local set does instead.
		if ( $delegated ) {
			return OWASPSettingsService::OWASP_MODE_LOG === $mode
				? __( 'Log-only in the local set', 'durabl' )
				: __( 'Off in the local set', 'durabl' );
		}

		if ( OWASPSettingsService::OWASP_MODE_LOG === $mode ) {
			return __( 'Switch to blocking mode', 'durabl' );
		}

		return __( 'Enable blocking mode', 'durabl' );
	}
}
