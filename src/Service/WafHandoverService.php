<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\AccessRulesConnection;
use Durabl\Plugin\Client\AiCrawlerConnection;
use Durabl\Plugin\Client\ChallengeSettingsConnection;
use Durabl\Plugin\Client\CustomRulesConnection;
use Durabl\Plugin\Client\OwaspConnection;
use Durabl\Plugin\Client\RateLimitsConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\OWASPRulesRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\Challenge\ChallengeService;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the local WAF configuration into the bound zone — once, automatically —
 * so the site keeps one rule set when the panel takes ownership of it.
 *
 * Requested when a zone becomes the owner of the configuration: a domain is linked
 * ({@see \Durabl\Plugin\Plugin::handle_domain_connected()}) or a subscription
 * comes back with a zone still bound ({@see \Durabl\Plugin\Plugin::handle_features_granted()}).
 * A request only marks the move `pending` and books a one-off event; the move itself
 * runs from that event, from the hourly heartbeat and from `POST /waf/export`, which
 * the WAF page sends itself when it sees `pending` (so an operator who opens the page
 * sees it done rather than waiting on WP-Cron) and as "Try again" after a partial
 * run — always under one network lock. `GET /waf/enforcement` never runs it.
 *
 * **What moves, and how it avoids duplicates.** The zone's rules are read first and
 * the local rows are compared with them by id: a rule the zone already holds under
 * the same id (a copy {@see WafLocalMirror} made) is updated if the local one
 * differs, and anything else is created with the local id as the panel's
 * `client_ref`, so a repeated run adopts what an earlier one created. A copy nobody
 * changed on this server since the last sync of the same zone is not pushed at all —
 * on a renewal or a relink the zone is authoritative for it, so neither an edit made
 * there nor a deletion made there is undone. The enabled flag follows the create in a
 * second call (the panel takes none on create); a created row whose flag cannot be set
 * is deleted again, so the edge never runs the opposite of this server.
 *
 * **A retry pushes only what has not landed yet.** Between a partial run and its
 * retry the page edits the cloud, so re-pushing anything an earlier run of the
 * same move already reconciled would bring back a rule deleted there or revert a
 * toggle made there. The record therefore keeps the local ids reconciled per row
 * section (`moved` — created, updated or found equal, and only once the enabled
 * flag matches too) and the sections that completed without a failure
 * (`settled`); a retry skips both. After a lapse, a rule the copy held (its id is
 * in {@see WafLocalMirror::mirrored_ids()}) that is gone from this server was
 * deleted here meanwhile, so it is deleted in the zone too; a zone rule the copy
 * never held was created there and stays. The scalars — OWASP mode, paranoia
 * level, anomaly threshold, Under Attack Mode — and the OWASP rule overrides are
 * pushed as they are locally when the link created the zone (they are the
 * operator's settings), and after a lapse only where they were changed on this
 * server since the last sync of the zone: a value still holding what the copy last
 * took is left to the zone ({@see WafLocalMirror::setting_unchanged()},
 * {@see WafLocalMirror::changed_overrides()}), like an unchanged copied row. A link to a zone that already existed
 * leaves them, and the crawler blocklist, as the zone holds them: there the local
 * values may be nothing but defaults, and pushing them would weaken a tuned zone.
 * That decision belongs to the binding (`zone_settings` in the record), so every
 * later move of it — a lapse while the first move is still `partial` included —
 * leaves them too.
 * The AI-crawler blocklist and the blocked-crawler response move on every plan
 * (TM-2942). The local list follows the zone's once the zone owns it — it is that
 * list's mirror ({@see BlockedCrawlersService::mirror()}) — so the zone owns it only
 * from the moment this move settled it ({@see self::zone_owns_crawler_section()});
 * until then the mirror leaves the local list alone, or the zone's default answer
 * would lift every local block before this move pushed them. The first move of a
 * binding blocks the whole local list (`crawlers_pushed`); a later one — a
 * subscription back after a lapse — pushes only what changed here since the zone and
 * this server last agreed ({@see BlockedCrawlersService::synced_codes()}), blocks and
 * unblocks alike, so a lapse-time edit is neither lost nor reverted, and an edit made
 * on the panel meanwhile is left as it is. The response is pushed the same way, when
 * it differs from what the zone last agreed on ({@see CrawlerBlockResponse::synced()}).
 * A blocked code the panel's catalogue does not list is skipped and logged, never a
 * failed item — while the zone owns the list nothing on this server can remove it.
 *
 * **Complete or partial.** A run that would write more than {@see self::MAX_ITEMS}
 * items is refused and recorded as `partial`, so the page says so instead of waiting
 * on a move that never starts — rows the zone already holds unchanged (the local copy
 * of it) and rows this move already reconciled are not counted
 * ({@see self::count_items()}). A run with no failed item is `complete`: from then on
 * the local tables follow the cloud ({@see WafLocalMirror::sync()} runs at once and
 * hourly after). A run with failures is `partial` and the local tables are left as
 * they are, because replacing them with the cloud's would drop exactly what failed
 * to move — the WAF page lists those items and offers to try again, or, when every
 * failure is a single row, to finish the move without them and use the zone's rules
 * ({@see self::finish_without_failed()}).
 *
 * **Passes.** A run is bounded by {@see self::TIME_BUDGET_SECONDS} and writes its
 * progress as it goes (after every section and every {@see self::CHECKPOINT_ROWS}
 * rows), so a request killed mid-run loses little and a large set never restarts from
 * nothing. A run out of time stops between two items, stays `pending` and books
 * {@see self::RUN_HOOK}; the next pass skips what the earlier ones reconciled, settled
 * or saw fail, and the pass that reaches the end records `complete` or `partial` for
 * the whole move. Every pass does at least one item, so a move always ends.
 */
class WafHandoverService {

	/**
	 * `{ state, at, failed, moved, settled, stray, crawlers_pushed, zone_settings,
	 * settings_review }`, plus `tried` and `attempted` while a move spans several passes
	 * ({@see self::$pass}) — network-scoped, born there, read by the WAF page and the
	 * mirror, so in neither {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}
	 * nor its prime; evicted by name on uninstall and dropped with the binding.
	 */
	public const OPTION_STATE = DURABL_PREFIX . 'waf_handover';

	/** The one-off event a request books. */
	public const RUN_HOOK = DURABL_PREFIX . 'waf_handover';

	public const STATE_NONE     = 'none';
	public const STATE_PENDING  = 'pending';
	public const STATE_COMPLETE = 'complete';
	public const STATE_PARTIAL  = 'partial';

	/**
	 * Upper bound on items pushed in one synchronous run — one to two blocking calls
	 * each, so an unbounded run could exhaust the request's time budget mid-loop.
	 * A run over it is refused up front rather than started and killed.
	 */
	public const MAX_ITEMS = 500;

	/**
	 * Wall-clock budget of one pass, in seconds. A pass that reaches it stops between
	 * two items, keeps the move `pending` with what it has reconciled so far and books
	 * {@see self::RUN_HOOK} to continue, so a large set moves over several requests and
	 * each of them makes durable progress. Below the common 30-second execution limit,
	 * with room for the item in flight when the budget runs out.
	 */
	public const TIME_BUDGET_SECONDS = 15;

	/**
	 * Rows a pass reconciles between two writes of its progress, besides the write
	 * after every section — so a pass killed mid-way (an execution limit, a gateway
	 * timeout on `POST /waf/export`, a fatal) loses at most this many rows of work.
	 */
	public const CHECKPOINT_ROWS = 20;

	/** The sections pushed row by row, whose reconciled rows a retry must not push again. */
	private const ROW_SECTIONS = array( 'custom_rules', 'rate_limits', 'access_rules' );

	/**
	 * The sections whose values the zone, not this server, holds current: on a binding
	 * made before this release the zone has owned them since the link and the local
	 * values are as they stood before it ({@see self::adopt_binding()}); on a link to a
	 * zone that already existed they are the operator's panel settings, and the local
	 * ones may be no more than defaults ({@see self::request()}).
	 */
	private const ZONE_OWNED_SECTIONS = array( 'owasp_settings', 'owasp_rules', 'captcha', 'blocked_crawlers', 'crawler_response', 'managed_robots' );

	/** Network lock serialising runs; fail-fast — a second caller reads the state. */
	private const LOCK = 'waf_handover';

	/** @var CustomRulesRepository */
	private $custom_rules;
	/** @var CustomRulesConnection */
	private $custom_rules_panel;
	/** @var RateLimitsRepository */
	private $rate_limits;
	/** @var RateLimitsConnection */
	private $rate_limits_panel;
	/** @var AccessRulesRepository */
	private $access_rules;
	/** @var AccessRulesConnection */
	private $access_rules_panel;
	/** @var OWASPRulesRepository */
	private $owasp_rules;
	/** @var OwaspConnection */
	private $owasp_panel;
	/** @var OWASPSettingsService */
	private $owasp_settings;
	/** @var ChallengeSettingsConnection */
	private $challenge_panel;
	/** @var BlockedCrawlersService */
	private $blocked_crawlers;
	/** @var AiCrawlerConnection */
	private $crawlers_panel;
	/** @var WafLocalMirror */
	private $mirror;
	/** @var RemoteZoneService */
	private $remote;

	/**
	 * Progress of the move in flight, carried from pass to pass while it stays
	 * `pending`: the ids reconciled per row section (`moved`) and the sections settled,
	 * plus — until the move ends — the ids that failed in it per row section (`tried`),
	 * the sections it finished with a failure (`attempted`) and the failed items. A
	 * continuation skips all of them, so every pass gets further than the last.
	 * `stray` holds the zone ids of rows this move created whose enabled flag could
	 * not be set and whose removal failed too ({@see self::align_created()}); it
	 * outlives the move until a retry adopts them or a finish removes them.
	 *
	 * @var array{moved: array<string, string[]>, settled: string[], tried: array<string, string[]>, attempted: string[], failed: array<int, array{section: string, name: string, message: string}>, stray: array<string, string[]>}
	 */
	private $pass = array(
		'moved'     => array(),
		'settled'   => array(),
		'tried'     => array(),
		'attempted' => array(),
		'failed'    => array(),
		'stray'     => array(),
	);

	/** @var float When the pass in flight runs out of time ({@see self::now()}). */
	private $deadline = 0.0;

	/** @var bool Whether the pass in flight has run out of time. */
	private $out_of_time = false;

	/**
	 * Whether the pass in flight has done anything durable yet: an item attempted or
	 * a section finished. The first one is never refused, so a slow upstream read
	 * cannot leave every pass without progress.
	 *
	 * @var bool
	 */
	private $progressed = false;

	/** @var int Rows reconciled since the last progress write. */
	private $since_checkpoint = 0;

	public function __construct(
		CustomRulesRepository $custom_rules,
		CustomRulesConnection $custom_rules_panel,
		RateLimitsRepository $rate_limits,
		RateLimitsConnection $rate_limits_panel,
		AccessRulesRepository $access_rules,
		AccessRulesConnection $access_rules_panel,
		OWASPRulesRepository $owasp_rules,
		OwaspConnection $owasp_panel,
		OWASPSettingsService $owasp_settings,
		ChallengeSettingsConnection $challenge_panel,
		BlockedCrawlersService $blocked_crawlers,
		AiCrawlerConnection $crawlers_panel,
		WafLocalMirror $mirror,
		RemoteZoneService $remote
	) {
		$this->custom_rules       = $custom_rules;
		$this->custom_rules_panel = $custom_rules_panel;
		$this->rate_limits        = $rate_limits;
		$this->rate_limits_panel  = $rate_limits_panel;
		$this->access_rules       = $access_rules;
		$this->access_rules_panel = $access_rules_panel;
		$this->owasp_rules        = $owasp_rules;
		$this->owasp_panel        = $owasp_panel;
		$this->owasp_settings     = $owasp_settings;
		$this->challenge_panel    = $challenge_panel;
		$this->blocked_crawlers   = $blocked_crawlers;
		$this->crawlers_panel     = $crawlers_panel;
		$this->mirror             = $mirror;
		$this->remote             = $remote;
	}

	// ── State ──────────────────────────────────────────────────────────────────

	/**
	 * The stored state, normalised. `finishable` says whether the move can be finished
	 * without its failed items ({@see self::finishable()}), so the WAF page offers that
	 * only where the backend accepts it.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>, finishable: bool}
	 */
	public static function state(): array {
		$stored = NetworkOptions::get( self::OPTION_STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$state  = (string) ( $stored['state'] ?? self::STATE_NONE );
		$state  = in_array( $state, array( self::STATE_PENDING, self::STATE_COMPLETE, self::STATE_PARTIAL ), true ) ? $state : self::STATE_NONE;
		$failed = is_array( $stored['failed'] ?? null ) ? array_values( $stored['failed'] ) : array();

		return array(
			'state'      => $state,
			'at'         => (string) ( $stored['at'] ?? '' ),
			'failed'     => $failed,
			'finishable' => self::finishable( $state, $failed ),
		);
	}

	/**
	 * Whether a move can be finished without its failed items: it is `partial`, and
	 * every failure is one row of a row section the move went through row by row.
	 *
	 * Finishing replaces the local tables with the zone's, so it is safe only where
	 * everything else did land. A failure of a whole section — its listing could not be
	 * read, a setting could not be pushed — or the refusal of the whole run (`all`, more
	 * than {@see self::MAX_ITEMS} items) means the zone may hold none of this server's
	 * configuration, and finishing would delete every local rule and reset the OWASP
	 * settings and Under Attack Mode to the zone's defaults.
	 *
	 * @param array<int, mixed> $failed
	 */
	private static function finishable( string $state, array $failed ): bool {
		if ( self::STATE_PARTIAL !== $state || array() === $failed ) {
			return false;
		}

		foreach ( $failed as $item ) {
			$section = is_array( $item ) ? (string) ( $item['section'] ?? '' ) : '';
			$name    = is_array( $item ) ? (string) ( $item['name'] ?? '' ) : '';
			if ( ! in_array( $section, self::ROW_SECTIONS, true ) || '' === $name ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The stored record as it is, or an empty one.
	 *
	 * @return array<string, mixed>
	 */
	private static function record(): array {
		$stored = NetworkOptions::get( self::OPTION_STATE, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Local ids the current move has already reconciled with the zone, per section.
	 *
	 * @return array<string, string[]>
	 */
	private static function moved(): array {
		$stored = self::record();

		return is_array( $stored['moved'] ?? null ) ? $stored['moved'] : array();
	}

	/**
	 * Sections the current move has already completed without a failure — and, on a
	 * binding whose zone owns its settings ({@see self::zone_owns_settings()}), the
	 * sections it owns, whatever the record says: no move of that binding pushes them.
	 *
	 * @return string[]
	 */
	private static function settled(): array {
		$stored  = self::record();
		$settled = is_array( $stored['settled'] ?? null ) ? array_values( array_map( 'strval', $stored['settled'] ) ) : array();

		return self::zone_owns_settings() ? array_values( array_unique( array_merge( $settled, self::ZONE_OWNED_SECTIONS ) ) ) : $settled;
	}

	/**
	 * Whether the AI-crawler blocklist has already been pushed to the bound zone.
	 */
	private static function crawlers_pushed(): bool {
		return ! empty( self::record()['crawlers_pushed'] );
	}

	/**
	 * Whether the bound zone, not this server, holds the current value of an
	 * AI-crawler section (`blocked_crawlers`, `crawler_response`, `managed_robots`), so the local copy
	 * may follow it ({@see AICrawlersService}).
	 *
	 * True with no move recorded (a binding older than the move, which the zone has
	 * owned since its link), for a zone that keeps its own settings, once a move is
	 * `complete`, and once this move settled the section. False while the section is
	 * still to be pushed — the zone then holds its defaults, or what it held before a
	 * lapse — and the local value is what the move will send, so it must not be
	 * replaced by the zone's.
	 *
	 * The blocklist additionally needs proof that it reached the zone
	 * (`crawlers_pushed`, or a zone that keeps its own settings). An earlier build
	 * settled that section without pushing it on a plan without Crawl Control, so a
	 * recorded move alone does not prove it: mirroring the zone's answer there would
	 * lift every local block. {@see self::reopen_unpushed_crawlers()} books the push.
	 *
	 * @param string $section `blocked_crawlers`, `crawler_response` or `managed_robots`.
	 */
	public static function zone_owns_crawler_section( string $section ): bool {
		$state = self::state()['state'];
		if ( self::STATE_NONE === $state ) {
			return true;
		}
		if ( 'blocked_crawlers' === $section && ! self::crawlers_pushed() && ! self::zone_owns_settings() ) {
			return false;
		}
		if ( self::STATE_COMPLETE === $state ) {
			return true;
		}

		return in_array( $section, self::settled(), true );
	}

	/**
	 * Book the push of a blocklist an earlier build recorded as moved without sending it.
	 *
	 * Before TM-2942 the move skipped the blocklist on a plan without Crawl Control and
	 * still recorded the section settled, without `crawlers_pushed`. Such a zone never
	 * received the local list, and {@see self::zone_owns_crawler_section()} keeps the
	 * mirror off it, so the section is reopened: a `complete` move becomes `pending`
	 * with every other section settled (the zone has owned them since), a `pending` or
	 * `partial` one only loses the section from its settled list. The next pass then
	 * pushes the whole local list ({@see self::move_blocked_crawlers()}) and marks it
	 * pushed, which makes this a no-op from then on.
	 *
	 * No upstream call: run from {@see \Durabl\Plugin\Lifecycle\Upgrader} on `init`;
	 * the booked event or the heartbeat runs the move.
	 *
	 * @return bool Whether the section was reopened.
	 */
	public static function reopen_unpushed_crawlers(): bool {
		$record = self::record();
		$state  = self::state()['state'];
		if ( self::STATE_NONE === $state || self::crawlers_pushed() || self::zone_owns_settings() ) {
			return false;
		}

		$settled = is_array( $record['settled'] ?? null ) ? array_values( array_map( 'strval', $record['settled'] ) ) : array();
		if ( self::STATE_COMPLETE !== $state && ! in_array( 'blocked_crawlers', $settled, true ) ) {
			return false;
		}

		if ( self::STATE_COMPLETE === $state ) {
			$settled             = array_merge( self::ROW_SECTIONS, self::ZONE_OWNED_SECTIONS );
			$record['state']     = self::STATE_PENDING;
			$record['failed']    = array();
			$record['tried']     = array();
			$record['attempted'] = array();
		}
		$record['settled'] = array_values( array_diff( $settled, array( 'blocked_crawlers' ) ) );
		NetworkOptions::update( self::OPTION_STATE, $record, false );

		if ( self::STATE_PENDING === $record['state'] && false === wp_next_scheduled( self::RUN_HOOK ) ) {
			wp_schedule_single_event( time(), self::RUN_HOOK );
		}

		Logger::log_info(
			'WafHandover: the AI-crawler blocklist was recorded as moved without reaching the zone and is moved again.',
			array( 'action' => 'move_crawlers' )
		);

		return true;
	}

	/**
	 * Whether the bound zone owns its OWASP settings and overrides, Under Attack Mode
	 * and AI-crawler blocklist ({@see self::ZONE_OWNED_SECTIONS}): it existed before the
	 * link, or was bound before the move existed. Decided once per binding and kept
	 * with it, like `crawlers_pushed`, so a later move of the same binding — a
	 * subscription back after a lapse, while the first move is still `partial` or
	 * `pending` — never pushes the local values, which may be nothing but defaults,
	 * over the zone's. Dropped with the binding ({@see self::forget()}).
	 */
	private static function zone_owns_settings(): bool {
		return ! empty( self::record()['zone_settings'] );
	}

	/**
	 * Whether the zone's OWASP settings and Under Attack Mode wait for the operator
	 * where they are weaker than this server's ({@see WafLocalMirror::settings_divergence()}).
	 * Opened by a move that leaves the zone its settings ({@see self::request()}), so
	 * a relink or a renewal never weakens this server silently; closed by the first
	 * sync that finds nothing to keep back, by a setting written on the WAF page, or
	 * by the operator's choice ({@see self::resolve_settings()}).
	 */
	public static function settings_review(): bool {
		return ! empty( self::record()['settings_review'] );
	}

	/** Close the review of the zone's settings ({@see self::settings_review()}). */
	public static function end_settings_review(): void {
		$record = self::record();
		if ( empty( $record['settings_review'] ) ) {
			return;
		}

		$record['settings_review'] = false;
		NetworkOptions::update( self::OPTION_STATE, $record, false );
	}

	/**
	 * Zone ids of rows a move created that hold the opposite enabled state and could
	 * not be removed, per row section ({@see self::align_created()}).
	 *
	 * @return array<string, string[]>
	 */
	private static function stray(): array {
		$stray = self::record()['stray'] ?? null;
		$out   = array();
		foreach ( self::ROW_SECTIONS as $section ) {
			$ids = self::ids( is_array( $stray ) ? ( $stray[ $section ] ?? null ) : null );
			if ( array() !== $ids ) {
				$out[ $section ] = $ids;
			}
		}

		return $out;
	}

	/**
	 * Whether the local set has been moved and the local tables follow the cloud.
	 */
	public static function complete(): bool {
		return self::STATE_COMPLETE === self::state()['state'];
	}

	/**
	 * Drop the record — with the binding it describes (unlink, disconnect), so the
	 * next link moves the local set again.
	 */
	public static function forget(): void {
		NetworkOptions::delete( self::OPTION_STATE );
		wp_clear_scheduled_hook( self::RUN_HOOK );
	}

	// ── Requests and runs ──────────────────────────────────────────────────────

	/**
	 * Mark the move pending and book it. A no-op without a bound zone.
	 *
	 * `$zone_owns_settings` is stated by a link, and decides for the binding it makes:
	 * `true` for a link to a zone that existed before it, whose OWASP settings and
	 * overrides, Under Attack Mode and AI-crawler blocklist are the operator's, tuned on
	 * the panel, while the local values may be nothing but this plugin's defaults. Those
	 * sections are settled up front, as for {@see self::adopt_binding()}, so only the
	 * rule rows move and the local copy then takes the zone's settings
	 * ({@see WafLocalMirror::sync()}); `false` for a zone the link created, which takes
	 * the local values. The decision is kept with the binding
	 * ({@see self::zone_owns_settings()}), so a request that does not state it — a
	 * subscription back with the zone still bound — follows it: such a zone keeps its
	 * settings on every later move, and any other takes the local values. Where the
	 * zone keeps them, the move opens the review of those settings
	 * ({@see self::settings_review()}), so a zone value weaker than this server's never
	 * replaces it unannounced.
	 *
	 * @param bool|null $zone_owns_settings Whether the zone's own settings stay as they
	 *                                      are; `null` keeps the binding's decision.
	 */
	public function request( ?bool $zone_owns_settings = null ): void {
		if ( null === $this->remote->zone_id() ) {
			return;
		}

		$zone_owns = null === $zone_owns_settings ? self::zone_owns_settings() : $zone_owns_settings;

		// A new move: nothing of it has been reconciled with the zone yet.
		$this->store( self::STATE_PENDING, array(), array(), $zone_owns ? self::ZONE_OWNED_SECTIONS : array() );
		if ( null !== $zone_owns_settings ) {
			$this->mark_binding( 'zone_settings', $zone_owns_settings );
		}
		// The zone keeps its settings, so the copy will take them once the move ends:
		// where they are weaker than this server's (Under Attack Mode switched on while
		// unlinked, a stricter OWASP mode), they wait for the operator instead.
		$this->mark_binding( 'settings_review', $zone_owns );
		if ( $zone_owns ) {
			// The local list never goes to this binding as a whole: the zone keeps its
			// own, and the crawler sections are settled with the other settings.
			$this->mark_crawlers_pushed();
		}

		if ( false === wp_next_scheduled( self::RUN_HOOK ) ) {
			wp_schedule_single_event( time(), self::RUN_HOOK );
		}
	}

	/**
	 * Start the move for a zone bound before this release, once.
	 *
	 * Such a binding never raised {@see \Durabl\Plugin\Service\DomainSettingsService::DOMAIN_CONNECTED_HOOK}
	 * under a build that requests a move, so its record is `none` while the zone is
	 * bound — and stays so, since every other trigger needs a new link or a renewed
	 * subscription: the local copy never starts and the page reads two rule sets. This
	 * marks the move pending without an upstream call (the heartbeat that calls it runs
	 * it next; `POST /waf/export` runs it at once).
	 *
	 * Only the rows move. The OWASP settings and overrides, Under Attack Mode and the
	 * AI-crawler blocklist are settled up front: the zone has owned them since the link
	 * and was edited on the panel meanwhile, while the local values are as they stood
	 * before it — pushing them would revert those edits. Rows are reconciled by their
	 * `client_ref`, so a rule an earlier export created is adopted, not duplicated.
	 *
	 * A no-op unless a zone is bound and owns the configuration, a copy is possible
	 * ({@see WafLocalMirror::supported()}) and no move has been recorded for it.
	 *
	 * @return bool Whether a move was requested.
	 */
	public function adopt_binding(): bool {
		if ( self::STATE_NONE !== self::state()['state'] || ! WafLocalMirror::supported() || null === $this->remote->zone_id() ) {
			return false;
		}

		$this->store( self::STATE_PENDING, array(), array(), self::ZONE_OWNED_SECTIONS );
		// The zone owns its settings and its crawler list for as long as this binding
		// lasts: no later move of it pushes them.
		$this->mark_binding( 'zone_settings', true );
		$this->mark_crawlers_pushed();

		if ( false === wp_next_scheduled( self::RUN_HOOK ) ) {
			wp_schedule_single_event( time(), self::RUN_HOOK );
		}

		Logger::log_info(
			'WafHandover: a zone bound before the local copy existed takes over the WAF configuration.',
			array( 'action' => 'move_rows' )
		);

		return true;
	}

	/**
	 * Run the move if one is pending — the booked event and the heartbeat come
	 * through here.
	 */
	public function run_if_pending(): void {
		if ( self::STATE_PENDING === self::state()['state'] ) {
			$this->run();
		}
	}

	/**
	 * Run the move for `POST /waf/export`: only one still to finish (`pending`, or
	 * `partial` — "Try again"), or the first one of a zone bound before this release
	 * ({@see self::adopt_binding()}). A complete move is not repeated: the local copy may
	 * be an hour old, and pushing it would overwrite what changed in the zone since.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>}|\WP_Error
	 */
	public function retry() {
		$this->adopt_binding();

		$state = self::state();
		if ( ! in_array( $state['state'], array( self::STATE_PENDING, self::STATE_PARTIAL ), true ) ) {
			return $state;
		}

		return $this->run();
	}

	/**
	 * Finish a `partial` move without the items it could not move, for
	 * `POST /waf/export/finish` — the operator's choice to use the zone's rules.
	 *
	 * A row the panel always refuses (an expression its validator rejects, an access
	 * rule its natural-key guard refuses) would otherwise keep the move `partial` for
	 * good: while the zone is bound the WAF page reads and writes the zone, so the row
	 * can be neither seen nor edited nor deleted, "Try again" sends it again, and the
	 * local copy never starts following the zone. This records the move `complete` with
	 * no failed item and syncs the copy at once ({@see WafLocalMirror::sync()}), which
	 * replaces the local tables with the zone's set — a local item the zone did not take
	 * is discarded from this server, and a rule deleted here during a lapse whose zone
	 * deletion was refused ({@see self::deleted_meanwhile()}) is restored from the zone.
	 * Nothing of this server's is pushed.
	 *
	 * Only a move whose failures are single rows ({@see self::finishable()}): a `pending`
	 * one is still running, a `complete` or absent one has nothing to give up, and one
	 * refused as a whole or with a whole section failed may have moved nothing — the
	 * sync would then delete every local rule and reset the settings to the zone's.
	 * A row this move created that holds the opposite enabled state at the edge
	 * (`stray`, {@see self::align_created()}) is removed from the zone first, so neither
	 * side keeps a half-moved copy of a discarded item; when that removal fails the
	 * move stays `partial`. Under the move's lock, so it never races a pass.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>, finishable: bool}|\WP_Error
	 *         The resulting state; a 409 when the move cannot be finished this way or a run
	 *         holds the lock, a 502 when a stray row could not be removed from the zone.
	 */
	public function finish_without_failed() {
		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$result = NamedLock::with_network(
			self::LOCK,
			0,
			function () use ( $zone ) {
				$state = self::state();
				if ( self::STATE_PARTIAL !== $state['state'] ) {
					return ApiError::precondition(
						'waf_handover_not_partial',
						__( 'Only a move that ended with items it could not move can be finished without them', 'durabl' )
					);
				}
				if ( ! $state['finishable'] ) {
					return ApiError::precondition(
						'waf_handover_not_finishable',
						__( 'The move cannot be completed because some firewall items failed to transfer. This server keeps its existing rules. Fix the errors and try again.', 'durabl' )
					);
				}

				$error = $this->remove_stray( $zone );
				if ( null !== $error ) {
					return $error;
				}

				$this->store( self::STATE_COMPLETE, array(), self::moved(), self::settled() );
				$this->mirror->sync();

				Logger::log_warning(
					'WafHandover: the move was finished without the items it could not move; the zone\'s rules replace them on this server.',
					array(
						'action' => 'finish_without_failed',
						'count'  => count( $state['failed'] ),
					)
				);

				return self::state();
			}
		);

		if ( null === $result ) {
			return ApiError::precondition(
				'waf_handover_running',
				__( 'The firewall rules are being moved right now. Please try again in a moment.', 'durabl' )
			);
		}

		return $result;
	}

	/**
	 * Remove from the zone every row this move created with the opposite enabled state
	 * ({@see self::stray()}), and drop it from the record.
	 *
	 * @return \WP_Error|null The failure that left a row in the zone, or null.
	 */
	private function remove_stray( string $zone ): ?\WP_Error {
		$stray = self::stray();
		foreach ( $stray as $section => $ids ) {
			foreach ( $ids as $id ) {
				try {
					$this->delete_remote( $section, $zone, $id );
				} catch ( \Throwable $e ) {
					Logger::log_error(
						'WafHandover: a row the move created could not be removed from the zone.',
						array(
							'section'   => $section,
							'exception' => get_class( $e ),
							'message'   => $e->getMessage(),
						)
					);

					return ApiError::upstream( 'waf_handover_cleanup_failed' );
				}
				$stray[ $section ] = array_values( array_diff( $stray[ $section ], array( $id ) ) );
				$this->mark_binding( 'stray', $stray );
			}
		}

		return null;
	}

	/**
	 * The operator's answer to zone settings the copy kept back as weaker than this
	 * server's ({@see WafLocalMirror::settings_divergence()}), for
	 * `POST /waf/export/settings`: `zone` takes the zone's OWASP settings and Under
	 * Attack Mode here, `local` pushes this server's to the zone. Either way the review
	 * ends and the copy syncs at once, so both sides hold one value again.
	 *
	 * @param string $choice `zone` or `local`.
	 * @return array{settings_review: null}|\WP_Error A 409 when there is nothing to
	 *         resolve or a run holds the lock; the panel's refusal, or a 502 when it
	 *         cannot be reached, when a push fails.
	 */
	public function resolve_settings( string $choice ) {
		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$result = NamedLock::with_network(
			self::LOCK,
			0,
			function () use ( $zone, $choice ) {
				$divergence = WafLocalMirror::settings_divergence();
				if ( ! self::complete() || null === $divergence ) {
					return ApiError::precondition(
						'waf_settings_not_diverging',
						__( 'The firewall settings on this server and in your Trafficmind account no longer differ', 'durabl' )
					);
				}

				if ( 'local' === $choice ) {
					// The call that failed names the message: the panel answers a threshold
					// it does not accept with 422, and an Under Attack Mode it does not let
					// this deployment change with 405, both in generic words.
					$call = 'owasp_settings';
					try {
						if ( isset( $divergence['owasp_settings'] ) ) {
							$this->move_owasp_settings( $zone );
						}
						$call = 'captcha';
						if ( isset( $divergence['captcha'] ) ) {
							$this->move_captcha( $zone );
						}
					} catch ( \Durabl\Plugin\Client\ApiException $e ) {
						Logger::log_error(
							'WafHandover: this server\'s firewall settings could not be pushed to the zone.',
							array(
								'call'      => $call,
								'exception' => get_class( $e ),
								'message'   => $e->getMessage(),
							)
						);

						if ( 'captcha' === $call && 405 === $e->status ) {
							return ApiError::from_upstream( $e, 'waf_settings_push_failed', __( 'Under Attack Mode cannot be synchronized with the current firewall settings', 'durabl' ) );
						}
						if ( 'owasp_settings' === $call && 422 === $e->status ) {
							return ApiError::from_upstream( $e, 'waf_settings_push_failed', __( 'The selected firewall anomaly threshold is not valid', 'durabl' ) );
						}

						return ApiError::from_upstream( $e, 'waf_settings_push_failed' );
					}
				}

				self::end_settings_review();
				$this->mirror->sync();

				Logger::log_info(
					'WafHandover: the operator resolved the difference between the zone\'s firewall settings and this server\'s.',
					array( 'action' => 'zone' === $choice ? 'use_zone' : 'push_local' )
				);

				return array( 'settings_review' => null );
			}
		);

		if ( null === $result ) {
			return ApiError::precondition(
				'waf_handover_running',
				__( 'The firewall rules are being moved right now. Please try again in a moment.', 'durabl' )
			);
		}

		return $result;
	}

	/**
	 * Run the move now.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>}|\WP_Error
	 *         The resulting state; the current one when another run holds the lock.
	 */
	public function run() {
		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$total = $this->count_items();
		if ( $total > self::MAX_ITEMS ) {
			$error = ApiError::unprocessable(
				'waf_export_too_large',
				sprintf(
					/* translators: 1: number of WAF items found, 2: the supported maximum. */
					__( 'Too many firewall items to move automatically (%1$d; limit %2$d). Contact support.', 'durabl' ),
					$total,
					self::MAX_ITEMS
				)
			);
			// Recorded, so the page names the refusal instead of waiting on a move
			// that will never start.
			$this->store(
				self::STATE_PARTIAL,
				array(
					array(
						'section' => 'all',
						'name'    => '',
						'message' => $error->get_error_message(),
					),
				),
				self::moved(),
				self::settled()
			);

			return $error;
		}

		$result = NamedLock::with_network(
			self::LOCK,
			0,
			function () use ( $zone ) {
				return $this->move( $zone );
			}
		);

		return is_array( $result ) ? $result : self::state();
	}

	/**
	 * Push every section, record the outcome and, on a clean run, sync the copy.
	 *
	 * Progress is written as it is made — after every section and every
	 * {@see self::CHECKPOINT_ROWS} rows — and a pass that reaches
	 * {@see self::TIME_BUDGET_SECONDS} stops between two items, stays `pending` and
	 * books its continuation. The next pass skips what this one recorded, so the
	 * reconciled ids are what keeps a resumed pass from creating a row twice.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>}
	 */
	private function move( string $zone ): array {
		$this->begin_pass();

		// Settings before the rule overrides, so the panel's paranoia-derived defaults
		// line up with the local ones the overrides were computed against. The rule
		// sections track what this move has reconciled; the settings are one push each.
		// A section records each failed item in the pass as it happens
		// ({@see self::record_failure()}), or throws when it fails as a whole.
		$sections = array(
			// A setting still holding the value the copy of this zone last took is left
			// to the zone: pushing it would revert what was changed there meanwhile.
			'owasp_settings'   => function () use ( $zone ) {
				if ( ! WafLocalMirror::setting_unchanged( 'owasp_settings', $zone, $this->owasp_settings->get_local() ) ) {
					$this->move_owasp_settings( $zone );
				}
			},
			'owasp_rules'      => function () use ( $zone ) {
				$this->move_owasp_rules( $zone );
			},
			'captcha'          => function () use ( $zone ) {
				if ( ! WafLocalMirror::setting_unchanged( 'captcha', $zone, ChallengeService::is_enabled() ) ) {
					$this->move_captcha( $zone );
				}
			},
			'custom_rules'     => function () use ( $zone ) {
				$this->move_custom_rules( $zone, $this->pass['moved']['custom_rules'], $this->pass['tried']['custom_rules'] );
			},
			'rate_limits'      => function () use ( $zone ) {
				$this->move_rate_limits( $zone, $this->pass['moved']['rate_limits'], $this->pass['tried']['rate_limits'] );
			},
			'access_rules'     => function () use ( $zone ) {
				$this->move_access_rules( $zone, $this->pass['moved']['access_rules'], $this->pass['tried']['access_rules'] );
			},
			'blocked_crawlers' => function () use ( $zone ) {
				$this->move_blocked_crawlers( $zone );
			},
			'crawler_response' => function () use ( $zone ) {
				$this->move_crawler_response( $zone );
			},
			'managed_robots'   => function () use ( $zone ) {
				$this->move_managed_robots( $zone );
			},
		);

		foreach ( $sections as $section => $push ) {
			// Completed by an earlier run of this move: the zone owns it since, and
			// pushing it again would overwrite what was changed there meanwhile. Or
			// finished with a failure by an earlier pass of it: the failure is recorded.
			if ( in_array( $section, $this->pass['settled'], true ) || in_array( $section, $this->pass['attempted'], true ) ) {
				continue;
			}
			if ( $this->budget_spent() ) {
				break;
			}

			try {
				$push();
			} catch ( \Throwable $e ) {
				$this->pass['failed'][] = $this->failure( $section, '', $e );
			}

			// Stopped part-way: neither settled nor attempted — the rows not reached
			// yet are the continuation's.
			if ( $this->out_of_time ) {
				break;
			}

			// Settled only when no row of it failed in any pass of this move: a
			// continuation carries the earlier passes' failures, and a section resumed
			// after one of its rows failed there is not clean because this pass added
			// nothing. Settled, a retry would skip it and complete without the row.
			if ( ! $this->section_failed( $section ) ) {
				$this->pass['settled'][] = $section;
			} else {
				$this->pass['attempted'][] = $section;
			}
			$this->progressed = true;
			$this->checkpoint();
		}

		if ( $this->out_of_time ) {
			return $this->continue_later();
		}

		$failed = $this->pass['failed'];
		$state  = array() === $failed ? self::STATE_COMPLETE : self::STATE_PARTIAL;
		$this->store( $state, $failed, self::detached( $this->pass['moved'] ), $this->pass['settled'], self::detached( $this->pass['stray'] ) );

		if ( self::STATE_COMPLETE === $state ) {
			$this->mirror->sync();
		} else {
			Logger::log_warning(
				'WafHandover: some WAF items could not be moved to the zone; the local rule set stays in force.',
				array( 'failed' => count( $failed ) )
			);
		}

		return self::state();
	}

	// ── Sections ───────────────────────────────────────────────────────────────

	/**
	 * Create the custom rules the zone lacks and update the ones that differ.
	 *
	 * A copy of the zone's rule nobody changed here since the last sync is left to the
	 * zone ({@see self::unchanged_copy()}): updating it would revert what the zone
	 * changed meanwhile, and creating it again would bring back a rule deleted there.
	 *
	 * The panel creates a custom rule enabled and takes no enabled flag on create or
	 * update (`dto.RequestCustomRule`; `WAFService.CreateCustomRule` sets
	 * `rule.Enabled = true`), so the flag is set by a toggle afterwards — and a created
	 * row whose toggle fails is removed again ({@see self::align_created()}), so a rule
	 * disabled here never stays live at the edge. A rule the zone already holds is
	 * disabled before its update and enabled after it, so the edge never runs this
	 * server's version of a rule this server keeps off.
	 *
	 * @param string[] $done  Local ids this move has already reconciled with the zone.
	 * @param string[] $tried Ids that already failed in this move; a continuation skips them.
	 */
	private function move_custom_rules( string $zone, array &$done, array &$tried ): void {
		$cloud = $this->by_id( $this->mirror->cloud_custom_rules( $zone ) );
		$local = array();

		foreach ( $this->custom_rules->all() as $rule ) {
			$local[ $rule->id ] = true;
			// Reconciled by an earlier run of this move: the zone owns it since. Or
			// failed in an earlier pass of it: that failure is already recorded.
			if ( in_array( $rule->id, $done, true ) || in_array( $rule->id, $tried, true )
				|| $this->unchanged_copy( 'custom_rules', $zone, $rule ) ) {
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}

			try {
				$remote = $cloud[ $rule->id ] ?? null;
				$fields = array(
					'name'       => $rule->name,
					'action'     => $rule->action,
					'expression' => $rule->expression,
				);

				if ( null === $remote ) {
					$created = CustomRule::from_row( $this->custom_rules_panel->create_custom_rule( $zone, $fields + array( 'client_ref' => $rule->id ) ) );
					$this->align_created(
						'custom_rules',
						$zone,
						$created->id,
						$created->enabled !== $rule->enabled,
						function () use ( $zone, $created, $rule ) {
							$this->custom_rules_panel->toggle_custom_rule( $zone, $created->id, $rule->enabled );
						}
					);
				} else {
					$toggle = function () use ( $zone, $remote, $rule ) {
						$this->custom_rules_panel->toggle_custom_rule( $zone, $remote->id, $rule->enabled );
					};
					$switch = $remote->enabled !== $rule->enabled;
					if ( $switch && ! $rule->enabled ) {
						$toggle();
					}
					if ( $remote->name !== $rule->name || $remote->action !== $rule->action || $remote->expression !== $rule->expression ) {
						$this->custom_rules_panel->update_custom_rule( $zone, $rule->id, $fields );
					}
					if ( $switch && $rule->enabled ) {
						$toggle();
					}
				}

				// Only once the zone matches this server, the enabled flag included.
				$done[] = $rule->id;
			} catch ( \Throwable $e ) {
				$this->record_failure( 'custom_rules', $rule->name, $e );
				$tried[] = $rule->id;
			}
		}

		foreach ( $this->deleted_meanwhile( 'custom_rules', $zone, $cloud, $local ) as $id ) {
			if ( in_array( $id, $tried, true ) ) {
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}
			try {
				$this->custom_rules_panel->delete_custom_rule( $zone, $id );
			} catch ( \Throwable $e ) {
				$this->record_failure( 'custom_rules', $cloud[ $id ]->name, $e );
				$tried[] = $id;
			}
		}
	}

	/**
	 * Create the rate limits the zone lacks and update the ones that differ — see
	 * {@see self::move_custom_rules()}. The panel creates a rate limit disabled
	 * (`RateLimitService.CreateZoneRateLimit`: `Enabled: false`; `dto.RequestZoneRateLimit`
	 * has no enabled field), so a rate limit enabled here is switched on after its create,
	 * and removed again when that fails rather than left off at the edge.
	 *
	 * @param string[] $done  Local ids this move has already reconciled with the zone.
	 * @param string[] $tried Ids that already failed in this move; a continuation skips them.
	 */
	private function move_rate_limits( string $zone, array &$done, array &$tried ): void {
		$cloud = $this->by_id( $this->mirror->cloud_rate_limits( $zone ) );
		$local = array();

		foreach ( $this->rate_limits->all() as $rule ) {
			$local[ $rule->id ] = true;
			// Reconciled by an earlier run of this move: the zone owns it since. Or
			// failed in an earlier pass of it: that failure is already recorded.
			if ( in_array( $rule->id, $done, true ) || in_array( $rule->id, $tried, true )
				|| $this->unchanged_copy( 'rate_limits', $zone, $rule ) ) {
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}

			try {
				$remote = $cloud[ $rule->id ] ?? null;
				$fields = array(
					'name'               => $rule->name,
					'scope_type'         => $rule->scope_type,
					'threshold'          => $rule->threshold,
					'threshold_interval' => $rule->threshold_interval,
					'threshold_action'   => $rule->threshold_action,
					'action_duration'    => $rule->action_duration,
					'content_types'      => $rule->content_types,
					'expression'         => $rule->expression,
				);

				if ( null === $remote ) {
					$created = RateLimit::from_row( $this->rate_limits_panel->create_rate_limit( $zone, $fields + array( 'client_ref' => $rule->id ) ) );
					$this->align_created(
						'rate_limits',
						$zone,
						$created->id,
						$created->enabled !== $rule->enabled,
						function () use ( $zone, $created, $rule ) {
							$this->rate_limits_panel->toggle_rate_limit( $zone, $created->id, $rule->enabled );
						}
					);
				} else {
					$toggle = function () use ( $zone, $remote, $rule ) {
						$this->rate_limits_panel->toggle_rate_limit( $zone, $remote->id, $rule->enabled );
					};
					$switch = $remote->enabled !== $rule->enabled;
					if ( $switch && ! $rule->enabled ) {
						$toggle();
					}
					if ( $this->rate_limit_differs( $remote, $rule ) ) {
						$this->rate_limits_panel->update_rate_limit( $zone, $rule->id, $fields );
					}
					if ( $switch && $rule->enabled ) {
						$toggle();
					}
				}

				// Only once the zone matches this server, the enabled flag included.
				$done[] = $rule->id;
			} catch ( \Throwable $e ) {
				$this->record_failure( 'rate_limits', $rule->name, $e );
				$tried[] = $rule->id;
			}
		}

		foreach ( $this->deleted_meanwhile( 'rate_limits', $zone, $cloud, $local ) as $id ) {
			if ( in_array( $id, $tried, true ) ) {
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}
			try {
				$this->rate_limits_panel->delete_rate_limit( $zone, $id );
			} catch ( \Throwable $e ) {
				$this->record_failure( 'rate_limits', $cloud[ $id ]->name, $e );
				$tried[] = $id;
			}
		}
	}

	/**
	 * Manual access rules the zone does not hold yet. An expiring rule is left
	 * behind: the panel has no expiry, and it would become permanent there — it is
	 * temporary by construction and is not reported as a failure. A copy of a zone
	 * rule is never created again: the panel never edits an access rule, so a copy
	 * the zone no longer holds was deleted there.
	 *
	 * @param string[] $done  Local ids this move has already reconciled with the zone.
	 * @param string[] $tried Ids that already failed in this move; a continuation skips them.
	 */
	private function move_access_rules( string $zone, array &$done, array &$tried ): void {
		$cloud    = $this->by_id( $this->mirror->cloud_access_rules( $zone ) );
		$mirrored = array_flip( WafLocalMirror::mirrored_ids( 'access_rules', $zone ) );
		$local    = array();

		foreach ( $this->access_rules->all_manual() as $rule ) {
			$local[ $rule->id ] = true;
			if ( null !== $rule->expires_at || in_array( $rule->id, $done, true ) || in_array( $rule->id, $tried, true )
				|| isset( $mirrored[ $rule->id ] ) ) {
				continue;
			}
			// Already in the zone: reconciled, so a retry does not create it again
			// after it was deleted there meanwhile.
			if ( isset( $cloud[ $rule->id ] ) ) {
				$done[] = $rule->id;
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}

			try {
				$this->access_rules_panel->create_access_rule(
					$zone,
					array(
						'config_type' => $rule->configuration_type,
						'value'       => $rule->configuration_value,
						'action'      => $rule->action,
						'notes'       => $rule->notes ?? '',
						'client_ref'  => $rule->id,
					)
				);
				$done[] = $rule->id;
			} catch ( \Throwable $e ) {
				$this->record_failure( 'access_rules', $rule->configuration_value, $e );
				$tried[] = $rule->id;
			}
		}

		foreach ( $this->deleted_meanwhile( 'access_rules', $zone, $cloud, $local ) as $id ) {
			if ( in_array( $id, $tried, true ) ) {
				continue;
			}
			if ( ! $this->proceed() ) {
				return;
			}
			try {
				$this->access_rules_panel->delete_access_rule( $zone, $id );
			} catch ( \Throwable $e ) {
				$this->record_failure( 'access_rules', $cloud[ $id ]->configuration_value, $e );
				$tried[] = $id;
			}
		}
	}

	/**
	 * Whether a local row is the copy of a zone rule that nobody changed on this server
	 * since the last sync of this zone: its id is in the copied set and its `updated_at`
	 * is not past `synced_at`. Such a row says nothing the zone does not already know —
	 * the zone is authoritative for it, whether it still holds the rule (the zone's
	 * version may be newer) or deleted it meanwhile.
	 *
	 * @param CustomRule|RateLimit $row
	 */
	private function unchanged_copy( string $section, string $zone, $row ): bool {
		$synced_at = WafLocalMirror::synced_at( $zone );

		return '' !== $synced_at
			&& (string) $row->updated_at <= $synced_at
			&& in_array( (string) $row->id, WafLocalMirror::mirrored_ids( $section, $zone ), true );
	}

	/**
	 * Give a row this move just created the enabled flag this server has, or take it
	 * out of the zone again. The panel takes no enabled flag on create, so the flag is
	 * a second call; when it fails, the created row is deleted, because the edge would
	 * otherwise run the opposite of this server — a rule disabled here live there, or
	 * one enabled here off — and finishing the move would copy that back here. A row
	 * whose removal fails too is recorded as stray: a retry adopts it through its
	 * `client_ref` and switches it again, and a finish removes it first.
	 *
	 * @param callable(): void $toggle Switches the created row.
	 * @throws \Throwable The toggle's failure, once the row is handled.
	 */
	private function align_created( string $section, string $zone, string $id, bool $differs, callable $toggle ): void {
		if ( '' === $id ) {
			return;
		}

		if ( $differs ) {
			try {
				$toggle();
			} catch ( \Throwable $e ) {
				try {
					$this->delete_remote( $section, $zone, $id );
					$this->unstray( $section, $id );
				} catch ( \Throwable $cleanup ) {
					$this->pass['stray'][ $section ]   = $this->pass['stray'][ $section ] ?? array();
					$this->pass['stray'][ $section ][] = $id;
					$this->pass['stray'][ $section ]   = array_values( array_unique( $this->pass['stray'][ $section ] ) );
					Logger::log_error(
						'WafHandover: a created row whose enabled flag could not be set could not be removed either; it is removed before the move is finished.',
						array(
							'section'   => $section,
							'exception' => get_class( $cleanup ),
							'message'   => $cleanup->getMessage(),
						)
					);
				}

				throw $e;
			}
		}

		$this->unstray( $section, $id );
	}

	/** Drop a row from the stray ones of the pass in flight: it now matches this server, or is gone. */
	private function unstray( string $section, string $id ): void {
		if ( isset( $this->pass['stray'][ $section ] ) ) {
			$this->pass['stray'][ $section ] = array_values( array_diff( $this->pass['stray'][ $section ], array( $id ) ) );
		}
	}

	/**
	 * Delete one row of a row section in the zone.
	 *
	 * @throws \Throwable When the panel refuses or cannot be reached.
	 */
	private function delete_remote( string $section, string $zone, string $id ): void {
		if ( 'custom_rules' === $section ) {
			$this->custom_rules_panel->delete_custom_rule( $zone, $id );
		} elseif ( 'rate_limits' === $section ) {
			$this->rate_limits_panel->delete_rate_limit( $zone, $id );
		} else {
			$this->access_rules_panel->delete_access_rule( $zone, $id );
		}
	}

	/**
	 * The OWASP mode, paranoia level and anomaly threshold, as they are here.
	 */
	private function move_owasp_settings( string $zone ): void {
		$this->owasp_panel->update_settings( $zone, $this->owasp_settings->get_local() );
		// The push bypasses OWASPSettingsService::update(), so drop the mode the
		// Dashboard checklist caches.
		$this->owasp_settings->forget_configured_mode();
	}

	/**
	 * The operator's explicit per-rule overrides, in two bulk calls. Rules left at
	 * the paranoia default are not touched — the settings above align them — and an
	 * override still holding the value the copy of this zone last took is left to the
	 * zone ({@see WafLocalMirror::changed_overrides()}).
	 */
	private function move_owasp_rules( string $zone ): void {
		$enable  = array();
		$disable = array();
		foreach ( WafLocalMirror::changed_overrides( $zone, $this->owasp_rules->overrides() ) as $override ) {
			if ( $override['enabled'] ) {
				$enable[] = $override['id'];
			} else {
				$disable[] = $override['id'];
			}
		}

		if ( array() !== $enable ) {
			$this->owasp_panel->enable_rules( $zone, $enable );
		}
		if ( array() !== $disable ) {
			$this->owasp_panel->disable_rules( $zone, $disable );
		}
	}

	/**
	 * Under Attack Mode, on or off — the zone ends up matching this server.
	 */
	private function move_captcha( string $zone ): void {
		$this->challenge_panel->update_settings( $zone, ChallengeService::is_enabled() ? 'challenge' : '' );
	}

	/**
	 * The locally blocked AI crawlers, addressed by the panel's own crawler ids, on
	 * every plan: the list is enforced locally on every plan, and the zone's list is
	 * written and applied by the edge without a Crawl Control entitlement (TM-2942).
	 *
	 * The first move of a binding blocks the whole local list. A later one pushes only
	 * the difference from the list the zone last agreed on: blocks made here since,
	 * and unblocks made here since — nothing at all when there is no such record, the
	 * zone having held the list since it was last read. Either way the pushed list is
	 * then what the two agree on, and the mirror takes over from it
	 * ({@see self::zone_owns_crawler_section()}).
	 *
	 * A code the panel's catalogue does not list is skipped and logged rather than
	 * failed: while the zone owns the list nothing on this server can remove it, so a
	 * failure would keep the move partial for good.
	 */
	private function move_blocked_crawlers( string $zone ): void {
		$codes = $this->blocked_crawlers->blocked_codes();
		if ( self::crawlers_pushed() ) {
			$synced = $this->blocked_crawlers->synced_codes( $zone );
			if ( null === $synced ) {
				return;
			}
			$block = array_values( array_diff( $codes, $synced ) );
			$allow = array_values( array_diff( $synced, $codes ) );
		} else {
			$block = $codes;
			$allow = array();
		}

		if ( array() !== $block || array() !== $allow ) {
			$ids = array();
			foreach ( $this->crawlers_panel->get_ai_crawlers( $zone, AnalyticsPeriod::DEFAULT_PERIOD ) as $row ) {
				$code = is_array( $row ) ? (string) ( $row['code'] ?? '' ) : '';
				if ( '' !== $code && isset( $row['id'] ) ) {
					$ids[ $code ] = (int) $row['id'];
				}
			}

			$skipped = array();
			foreach ( array(
				'blocked' => $block,
				'allowed' => $allow,
			) as $status => $wanted ) {
				$found = array();
				foreach ( $wanted as $code ) {
					if ( isset( $ids[ $code ] ) && $ids[ $code ] > 0 ) {
						$found[] = $ids[ $code ];
					} else {
						$skipped[] = $code;
					}
				}
				// The panel takes at most 100 ids per call.
				foreach ( array_chunk( $found, 100 ) as $chunk ) {
					$this->crawlers_panel->update_ai_crawlers_status_batch( $zone, $chunk, $status );
				}
			}

			if ( array() !== $skipped ) {
				// The codes are the local catalogue's fixed vocabulary, validated on write.
				Logger::log_warning(
					'WafHandover: AI-crawler statuses the Trafficmind catalogue does not list were not moved to the zone.',
					array(
						'value' => implode( ',', $skipped ),
						'count' => count( $skipped ),
					)
				);
			}
		}

		$this->blocked_crawlers->record_synced( $zone, $codes );
		$this->mark_crawlers_pushed();
	}

	/**
	 * The blocked-crawler response (402/403 and its message), pushed when it differs
	 * from what the zone last agreed on — always on the first move, which has no such
	 * record — so a response the operator set before the link is not replaced by the
	 * zone's default on the first mirror, and one changed on the panel meanwhile is
	 * not reverted by a value nobody changed here.
	 */
	private function move_crawler_response( string $zone ): void {
		$policy = CrawlerBlockResponse::get();
		if ( CrawlerBlockResponse::synced( $zone ) === $policy ) {
			return;
		}

		$this->crawlers_panel->update_ai_settings( $zone, $policy['response_code'], $policy['response_message'] );
		CrawlerBlockResponse::record_synced( $zone, $policy );
	}

	/**
	 * The Managed robots.txt switch, pushed like the crawler response: when it differs
	 * from what the zone last agreed on, so a switch turned on before the link is not
	 * turned off by the zone's default on the first mirror. A switch never written here
	 * is nobody's choice — a move recorded before TM-3180, a fresh link — and pushing its
	 * default would turn off one the operator set on the panel, so the zone keeps its own.
	 */
	private function move_managed_robots( string $zone ): void {
		if ( ! ManagedRobotsTxt::stored() ) {
			return;
		}
		$enabled = ManagedRobotsTxt::enabled();
		if ( ManagedRobotsTxt::synced( $zone ) === $enabled ) {
			return;
		}

		$this->crawlers_panel->switch_ai_robots( $zone, $enabled );
		ManagedRobotsTxt::record_synced( $zone, $enabled );
	}

	// ── Pass budget and progress ───────────────────────────────────────────────

	/**
	 * Start a pass: its deadline, and the progress of the move it belongs to. A move
	 * still `pending` carries on from what its earlier passes recorded; a retry of a
	 * `partial` one keeps what was reconciled and settled, and tries everything else
	 * again.
	 */
	private function begin_pass(): void {
		$record     = self::record();
		$continuing = self::STATE_PENDING === self::state()['state'];
		$moved      = self::moved();
		$tried      = $continuing && is_array( $record['tried'] ?? null ) ? $record['tried'] : array();
		foreach ( self::ROW_SECTIONS as $section ) {
			$moved[ $section ] = self::ids( $moved[ $section ] ?? null );
			$tried[ $section ] = self::ids( $tried[ $section ] ?? null );
		}

		$this->pass             = array(
			'moved'     => $moved,
			'settled'   => self::settled(),
			'tried'     => $tried,
			'attempted' => $continuing ? self::ids( $record['attempted'] ?? null ) : array(),
			'failed'    => $continuing ? self::state()['failed'] : array(),
			'stray'     => self::stray(),
		);
		$this->deadline         = $this->now() + self::TIME_BUDGET_SECONDS;
		$this->out_of_time      = false;
		$this->progressed       = false;
		$this->since_checkpoint = 0;
	}

	/**
	 * Whether the pass in flight is out of time. Never before it has done anything
	 * durable, so each pass gets at least one item or one section further.
	 */
	private function budget_spent(): bool {
		if ( ! $this->out_of_time && $this->progressed && $this->now() >= $this->deadline ) {
			$this->out_of_time = true;
		}

		return $this->out_of_time;
	}

	/**
	 * Whether the pass in flight may attempt its next row. An attempted row is
	 * progress either way — reconciled (`moved`) or failed (`tried`) — and the
	 * progress is written every {@see self::CHECKPOINT_ROWS} rows.
	 */
	private function proceed(): bool {
		if ( $this->budget_spent() ) {
			return false;
		}

		$this->progressed = true;
		if ( ++$this->since_checkpoint >= self::CHECKPOINT_ROWS ) {
			$this->checkpoint();
		}

		return true;
	}

	/**
	 * Write the progress of the move in flight: still `pending`, with everything its
	 * passes have reconciled, settled and tried so far. The time of the record is
	 * kept, so the WAF page does not read a progress write as a finished run.
	 */
	private function checkpoint(): void {
		$this->since_checkpoint = 0;
		$at                     = (string) ( self::record()['at'] ?? '' );

		NetworkOptions::update(
			self::OPTION_STATE,
			array(
				'state'           => self::STATE_PENDING,
				'at'              => '' !== $at ? $at : (string) current_time( 'mysql', true ),
				'failed'          => $this->pass['failed'],
				'moved'           => self::detached( $this->pass['moved'] ),
				'settled'         => array_values( array_unique( $this->pass['settled'] ) ),
				'tried'           => self::detached( $this->pass['tried'] ),
				'attempted'       => array_values( array_unique( $this->pass['attempted'] ) ),
				'stray'           => self::detached( $this->pass['stray'] ),
				'crawlers_pushed' => self::crawlers_pushed(),
				'zone_settings'   => self::zone_owns_settings(),
				'settings_review' => self::settings_review(),
			),
			false
		);
	}

	/**
	 * End a pass that ran out of time: record its progress, keep the move `pending`
	 * and book the next pass.
	 *
	 * @return array{state: string, at: string, failed: array<int, array{section: string, name: string, message: string}>}
	 */
	private function continue_later(): array {
		$this->checkpoint();

		if ( false === wp_next_scheduled( self::RUN_HOOK ) ) {
			wp_schedule_single_event( time(), self::RUN_HOOK );
		}

		Logger::log_info(
			'WafHandover: the move reached its time budget for this pass and continues in the next one.',
			array(
				'action' => 'continue',
				'count'  => array_sum( array_map( 'count', $this->pass['moved'] ) ),
			)
		);

		return self::state();
	}

	/**
	 * A copy of per-section id lists that shares nothing with the pass in flight. The
	 * row sections append to those lists through references, and PHP keeps a
	 * reference inside an array when the array is copied — so the record written (and
	 * the option cache holding it) would otherwise keep changing with the pass.
	 *
	 * @param array<string, string[]> $lists
	 * @return array<string, string[]>
	 */
	private static function detached( array $lists ): array {
		return array_map( 'array_values', $lists );
	}

	/**
	 * A stored list of ids, normalised.
	 *
	 * @param mixed $ids
	 * @return string[]
	 */
	private static function ids( $ids ): array {
		return is_array( $ids ) ? array_values( array_map( 'strval', $ids ) ) : array();
	}

	/** Wall-clock now, in seconds. Seam for deterministic tests. */
	protected function now(): float {
		return microtime( true );
	}

	// ── Helpers ────────────────────────────────────────────────────────────────

	/**
	 * Items a run would write one by one — the sections that scale with the
	 * operator's configuration; the settings and Under Attack Mode are one call each. An
	 * OWASP rule override counts only where it was changed here since the last sync.
	 *
	 * Counted against what the run does, not against the size of the tables: after a
	 * completed move the local rows are the copy of the zone, and a copied row the zone
	 * still holds unchanged costs the run no write. A section this move has settled
	 * counts nothing, a row it has already reconciled (`moved`) counts nothing, and a
	 * row the copy holds ({@see WafLocalMirror::mirrored_ids()}) counts only when it was
	 * written here after the last sync — the one case that costs an update. A copied
	 * rule gone from this server costs a delete and counts. Counting every row instead
	 * would refuse, for good, the move back of a zone that held more than
	 * {@see self::MAX_ITEMS} rules when the subscription lapsed.
	 */
	private function count_items(): int {
		$settled   = self::settled();
		$moved     = self::moved();
		$zone      = (string) $this->remote->zone_id();
		$synced_at = WafLocalMirror::synced_at( $zone );

		$sections = array(
			'custom_rules' => function (): array {
				return $this->custom_rules->all();
			},
			'rate_limits'  => function (): array {
				return $this->rate_limits->all();
			},
			'access_rules' => function (): array {
				return $this->access_rules->all_manual();
			},
		);

		$total = 0;
		foreach ( $sections as $section => $rows ) {
			if ( in_array( $section, $settled, true ) ) {
				continue;
			}
			$done   = isset( $moved[ $section ] ) && is_array( $moved[ $section ] ) ? $moved[ $section ] : array();
			$total += $this->pending_rows( $section, $zone, $rows(), $done, $synced_at );
		}

		if ( ! in_array( 'owasp_rules', $settled, true ) ) {
			$total += count( WafLocalMirror::changed_overrides( $zone, $this->owasp_rules->overrides() ) );
		}

		return $total;
	}

	/**
	 * Rows of one section the run would write: see {@see self::count_items()}.
	 *
	 * @param array<CustomRule|RateLimit|AccessRule> $rows      The section's local rows.
	 * @param string[]                               $done      Local ids this move has already reconciled.
	 * @param string                                 $synced_at When the copy of this zone was last synced, `''` before the first.
	 */
	private function pending_rows( string $section, string $zone, array $rows, array $done, string $synced_at ): int {
		$mirrored = array_flip( WafLocalMirror::mirrored_ids( $section, $zone ) );
		$done     = array_flip( array_map( 'strval', $done ) );
		$local    = array();
		$count    = 0;

		foreach ( $rows as $row ) {
			$id           = (string) $row->id;
			$local[ $id ] = true;
			if ( isset( $done[ $id ] ) ) {
				continue;
			}

			if ( 'access_rules' === $section ) {
				// An expiring ban stays behind, and a copied rule is already in the zone:
				// the panel never edits an access rule, so there is nothing to update.
				if ( ( $row instanceof AccessRule && null !== $row->expires_at ) || isset( $mirrored[ $id ] ) ) {
					continue;
				}
			} elseif ( isset( $mirrored[ $id ] ) && '' !== $synced_at && (string) $row->updated_at <= $synced_at ) {
				continue;
			}

			++$count;
		}

		return $count + count( array_diff_key( $mirrored, $local ) );
	}

	/**
	 * Zone rules this server's copy held and this server no longer has: deleted here
	 * while the zone did not own the configuration. A zone rule the copy never held
	 * was created there meanwhile and is left alone.
	 *
	 * @param array<string, CustomRule|RateLimit|AccessRule> $cloud The zone's rules by id.
	 * @param array<string, bool>                            $local This server's rule ids.
	 * @return string[]
	 */
	private function deleted_meanwhile( string $section, string $zone, array $cloud, array $local ): array {
		$ids = array();
		foreach ( WafLocalMirror::mirrored_ids( $section, $zone ) as $id ) {
			if ( isset( $cloud[ $id ] ) && ! isset( $local[ $id ] ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Key a list of models by id.
	 *
	 * @template T of CustomRule|RateLimit|AccessRule
	 * @param array<T> $rows
	 * @return array<string, T>
	 */
	private function by_id( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row->id ] = $row;
		}

		return $out;
	}

	private function rate_limit_differs( RateLimit $remote, RateLimit $local ): bool {
		return $remote->name !== $local->name
			|| $remote->scope_type !== $local->scope_type
			|| $remote->threshold !== $local->threshold
			|| $remote->threshold_interval !== $local->threshold_interval
			|| $remote->threshold_action !== $local->threshold_action
			|| $remote->action_duration !== $local->action_duration
			|| $remote->content_types !== $local->content_types
			|| (string) $remote->expression !== (string) $local->expression;
	}

	/**
	 * Record a failed row in the pass in flight, at the moment it fails. The caller
	 * adds the row's id to `tried` next to it, before anything else runs, so every
	 * progress write ({@see self::checkpoint()}) carries the failure together with the
	 * id that makes a continuation skip the row: a pass killed after that write still
	 * ends the move `partial` with the row named, instead of skipping it unreported
	 * and completing.
	 */
	private function record_failure( string $section, string $name, \Throwable $e ): void {
		$this->pass['failed'][] = $this->failure( $section, $name, $e );
	}

	/**
	 * Whether the move in flight holds a failure of `$section`, recorded by this pass
	 * or by an earlier pass it continues.
	 */
	private function section_failed( string $section ): bool {
		return in_array( $section, array_column( array_filter( $this->pass['failed'], 'is_array' ), 'section' ), true );
	}

	/**
	 * Log a failed item and shape its entry. The message is the panel's own
	 * sentence for a refusal it answered with its error envelope — the reasons listed
	 * under `error.details` when there are any — and a fixed one otherwise — a 4xx without a body (an intermediary's page, or the client's own
	 * diagnostic of an unexpected answer) is not the panel's sentence, and the entry
	 * is stored and served by `GET /waf/enforcement`. A 405 to the Under Attack Mode
	 * push has a fixed sentence of its own: the panel's is generic. The raw message
	 * stays in the log.
	 *
	 * @return array{section: string, name: string, message: string}
	 */
	private function failure( string $section, string $name, \Throwable $e ): array {
		Logger::log_error(
			'WafHandover: an item could not be moved.',
			array(
				'section'   => $section,
				'exception' => get_class( $e ),
				'message'   => $e->getMessage(),
			)
		);

		if ( $e instanceof \Durabl\Plugin\Client\ApiException ) {
			if ( 'captcha' === $section && 405 === $e->status ) {
				// The panel's deployment does not let Under Attack Mode be changed, and
				// says so in generic words.
				$message = __( 'Under Attack Mode cannot be changed with the current firewall settings', 'durabl' );
			} elseif ( $e->status >= 500 && null !== $e->body ) {
				// The panel answered with its envelope, and failed: not a network fault
				// to look for. A bare 5xx is a gateway in front of it and reads as below.
				$message = __( 'Trafficmind could not complete the request', 'durabl' );
			} elseif ( $e->is_permission_denied() ) {
				// The account's permissions, the same for every item: the plugin's own
				// sentence, not the panel's untranslated one.
				$message = ApiError::permission_denied_message();
			} elseif ( $e->is_upstream_unavailable() ) {
				$message = __( 'Trafficmind could not be reached', 'durabl' );
			} elseif ( null === $e->body ) {
				$message = ApiError::rejected_message();
			} else {
				// The reasons the envelope lists say what was wrong with this item; its
				// own message is often only the refusal's category ("Validation error").
				$message = $e->details_message() ?? $e->getMessage();
			}
		} else {
			// Not an upstream answer at all (a local read, or a zone listing too
			// large to compare): a fixed sentence, the cause is in the log above.
			$message = __( 'This item could not be moved. The plugin log has the details.', 'durabl' );
		}

		return array(
			'section' => $section,
			'name'    => $name,
			'message' => $message,
		);
	}

	/**
	 * Record the move's state. `stray`, `crawlers_pushed`, `zone_settings` and
	 * `settings_review` outlive the move: they describe the binding and the zone's rows,
	 * and go with the binding ({@see self::forget()}).
	 *
	 * @param array<int, array{section: string, name: string, message: string}> $failed
	 * @param array<string, string[]>                                           $moved   Local ids reconciled with the zone, per section.
	 * @param string[]                                                          $settled Sections completed without a failure.
	 * @param array<string, string[]>|null                                      $stray   Created rows left in the zone with the opposite enabled flag; null keeps the recorded ones.
	 */
	private function store( string $state, array $failed, array $moved, array $settled, ?array $stray = null ): void {
		NetworkOptions::update(
			self::OPTION_STATE,
			array(
				'state'           => $state,
				'at'              => (string) current_time( 'mysql', true ),
				'failed'          => $failed,
				'moved'           => $moved,
				'settled'         => array_values( array_unique( $settled ) ),
				'stray'           => null === $stray ? self::stray() : $stray,
				'crawlers_pushed' => self::crawlers_pushed(),
				'zone_settings'   => self::zone_owns_settings(),
				'settings_review' => self::settings_review(),
			),
			false
		);
	}

	/**
	 * Record that the blocklist has been pushed to the bound zone.
	 */
	private function mark_crawlers_pushed(): void {
		$this->mark_binding( 'crawlers_pushed', true );
	}

	/**
	 * Set one of the binding's entries (`crawlers_pushed`, `zone_settings`,
	 * `settings_review`, `stray`) in the record.
	 *
	 * @param mixed $value
	 */
	private function mark_binding( string $flag, $value ): void {
		$record          = self::record();
		$record[ $flag ] = $value;
		NetworkOptions::update( self::OPTION_STATE, $record, false );
	}
}
