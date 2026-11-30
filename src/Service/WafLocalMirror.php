<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\AccessRulesConnection;
use Durabl\Plugin\Client\ChallengeSettingsConnection;
use Durabl\Plugin\Client\CustomRulesConnection;
use Durabl\Plugin\Client\OwaspConnection;
use Durabl\Plugin\Client\RateLimitsConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\OWASPRulesRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\Tools\Expression\ExpressionValidator;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\Challenge\ChallengeService;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the local WAF tables a copy of the zone's configuration while a zone is
 * bound, so the rules the WAF page shows are the rules the local pipeline runs.
 *
 * The panel owns the configuration from the moment a zone is bound, but the local
 * pipeline keeps filtering every host the edge does not serve yet — for as long
 * as DNS takes, and for good on a network blog the zone never covers. Without a
 * copy that window showed one set and enforced another. With it there is one rule
 * set: the cloud is the source, the local tables follow it, and only *where* the
 * rules run changes.
 *
 * Two ways in, both no-ops until {@see WafHandoverService::complete()}: before the
 * local set has been moved to the cloud the local tables are still the operator's
 * own pre-link rules, and replacing them with the cloud's would drop whatever the
 * move has not carried yet.
 *
 * - **Write-through** — the WAF services hand every successful upstream write to the
 *   matching method here (`custom_rule()`, `forget_custom_rule()`, …), so an edit
 *   applies locally in the same request.
 * - **{@see self::sync()}** — a full pull of every section, for what changed on the
 *   panel side (its own screens, another installation's edits) and to heal a
 *   write-through that failed. Run after a completed handover and hourly
 *   ({@see \Durabl\Plugin\Plugin::handle_heartbeat()}, once per network).
 *
 * **Best-effort and never in the way.** The cloud write has already succeeded when
 * a write-through runs, so nothing here throws or returns an error to the caller:
 * a failure is logged and the next sync repairs it. A section whose upstream read
 * fails is left exactly as it was — a partial answer is never taken for an empty set.
 *
 * **Edge-only rules.** A rule written in the panel may use expr-lang the local
 * engine cannot compile. It is not copied (an uncompilable row would be skipped by
 * the firewall anyway) and is counted, so the WAF page can say that it runs only at
 * the edge ({@see self::edge_only()}). An access rule the local firewall cannot
 * apply is edge-only the same way ({@see self::access_rule_edge_only()}): an action
 * outside the plugin's vocabulary, such as the panel's IP-tables ban, or an `allow`
 * limited to some edge systems — its access-rule listing does not filter them out,
 * unlike the custom-rule and rate-limit listings.
 *
 * Access rules: only the operator's own (`manual`, `manual_custom`) are copied, and
 * only the local permanent `manual` rows are replaced — the local pipeline's own
 * bans (`auto`, `ip_blacklist`) are runtime state of this server, the panel's
 * automatic sources describe bans made at the edge, and a temporary manual ban
 * never moves to the zone (it has no expiry) so it keeps running here until it ends.
 * A rule created through the page is copied by reading the section again, never
 * from the create's answer: the panel answers the request echoed back, without the
 * id it stored.
 *
 * **The copy's baseline is kept** (`zone`, `synced_at` and `ids` in
 * {@see self::OPTION_STATE}), so a move after a lapse or a relink can tell what
 * changed on this server since the copy was made: a rule deleted here meanwhile
 * (mirrored, now gone locally — {@see WafHandoverService} deletes it in the zone), a
 * rule created in the zone meanwhile (never mirrored — it stays), and a copied rule
 * nobody changed here since the last sync (`updated_at` not past `synced_at`), which
 * the move leaves to the zone whether the zone still holds it or deleted it. The
 * settings follow the same rule: an OWASP setting, Under Attack Mode or rule override
 * still holding the value the copy last took is left to the zone
 * ({@see self::setting_unchanged()}, {@see self::changed_overrides()}). The
 * baseline survives an unlink ({@see self::forget()}): the local tables keep the copy
 * under the zone's ids, and a rule deleted in either place while unlinked must not
 * come back on a relink. It belongs to the zone it was taken from, and reads as empty
 * for any other ({@see self::mirrored_ids()}), so a link to another zone moves every
 * local rule.
 *
 * **Writes are serialised with the sync.** The sync reads a section's listing and
 * writes the local tables afterwards, so a write-through landing in between — a rule
 * deleted on the page — would be undone by the stale listing, and a rule created then
 * dropped. Both take the network lock {@see self::LOCK}: a write-through waits for it
 * up to {@see self::WRITE_WAIT_SECONDS}, so an admin request stays bounded, and asks
 * for a re-read before it waits ({@see self::OPTION_RESYNC}); a sync re-reads every
 * section once more when such a request arrived while it ran, and a write-through
 * that could not get the lock in time still applies its write.
 *
 * **Weaker zone settings wait for the operator.** On a binding whose zone keeps its own
 * settings ({@see WafHandoverService::settings_review()}: a link to a zone that
 * existed, or a subscription back for one), the zone's OWASP settings or Under Attack
 * Mode are not copied while they are weaker than this server's — a lower OWASP mode or
 * paranoia level, a higher anomaly threshold, Under Attack Mode off while it is on
 * here — unless this server's value is still the one the last sync of the same zone
 * took. The local value stays in force, the difference is recorded (`divergence`,
 * {@see self::settings_divergence()}) and the WAF page offers the choice
 * ({@see WafHandoverService::resolve_settings()}). The review ends at the first sync
 * that finds nothing to keep.
 *
 * **A local write that fails fails its section.** A row the local tables refused —
 * an insert, an update, a delete, a retirement or an OWASP override — is not
 * counted as copied: the section keeps its previous state and ids, the cause is
 * logged, and the next sync tries again. A write-through that fails the same way
 * is logged and leaves its id in the record of the copied set. A rule this server
 * once retired under the same id (an access rule soft-deleted here) is restored
 * rather than inserted a second time under a primary key it still holds.
 *
 * **Not on an installation running several networks.** The WAF tables carry no
 * owner, so they are one set for every network, while each network binds its own
 * zone: a copy of one network's zone would replace the rules every other network's
 * local pipeline runs. There the copy is off ({@see self::supported()}), the tables
 * keep the rules written while unbound, and the WAF page states nothing about a move.
 */
class WafLocalMirror {

	/**
	 * The copy's record — network-scoped, born there, read by the WAF page and by
	 * {@see WafHandoverService}, so in neither
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} nor its
	 * prime; evicted by name on uninstall.
	 *
	 * The baseline — `zone` (the zone the copy was taken from), `synced_at` (when the
	 * last full sync, or a later write-through of a rule, finished), `ids` (the copied
	 * ids per row section) and `settings` (the OWASP settings, Under Attack Mode and
	 * OWASP rule overrides the copy last took) — survives an unlink ({@see self::forget()}). The rest describes the last sync and the binding:
	 * `edge_only` (total) and `edge_only_sections`, `failed` (sections), and
	 * `divergence` (the zone settings kept back, {@see self::settings_divergence()}).
	 */
	public const OPTION_STATE = DURABL_PREFIX . 'waf_mirror';

	/**
	 * Set by a write-through that found the copy locked: the sync holding the lock
	 * may have read a listing older than that write, and re-reads every section once
	 * before it ends. Network-scoped, born there, outside
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} and its
	 * prime; evicted by name on uninstall.
	 */
	public const OPTION_RESYNC = DURABL_PREFIX . 'waf_mirror_resync';

	/** Network lock serialising the sync and the write-throughs. */
	private const LOCK = 'waf_mirror';

	/**
	 * How long a write-through waits for {@see self::LOCK}, in seconds — short, so
	 * the admin request behind it stays bounded while a sync pages through the zone.
	 */
	public const WRITE_WAIT_SECONDS = 5;

	/** Access-rule types and actions the local firewall applies. */
	private const LOCAL_ACCESS_TYPES   = array( 'ips', 'subnets', 'countries' );
	private const LOCAL_ACCESS_ACTIONS = array( 'allow', 'block', 'challenge' );

	/** Ranks of the OWASP modes, weakest first; an unknown mode runs as `log`. */
	private const OWASP_MODE_RANK = array(
		OWASPSettingsService::OWASP_MODE_OFF   => 0,
		OWASPSettingsService::OWASP_MODE_LOG   => 1,
		OWASPSettingsService::OWASP_MODE_BLOCK => 2,
	);

	/** Rows per upstream page while pulling a section, unless the panel answers fewer. */
	private const PAGE_SIZE = 100;

	/** Upper bound on rows per section — the same order as the handover's cap. */
	private const MAX_ROWS = 1000;

	/**
	 * Upper bound on upstream requests per section, so a panel capping its pages far
	 * below {@see self::PAGE_SIZE} fails the section instead of paging without end.
	 */
	private const MAX_PAGES = 20;

	/**
	 * Panel access-rule sources that are the operator's own rules — requested one by
	 * one, so the automatic bans the edge makes (`script`, `web_server`,
	 * `bot_detection`, …) never count against {@see self::MAX_ROWS}.
	 */
	private const OPERATOR_SOURCES = array( 'manual', 'manual_custom' );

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
	/** @var ChallengeSettingsConnection */
	private $challenge_panel;
	/** @var RemoteZoneService */
	private $remote;
	/** @var ExpressionValidator */
	private $validator;

	public function __construct(
		CustomRulesRepository $custom_rules,
		CustomRulesConnection $custom_rules_panel,
		RateLimitsRepository $rate_limits,
		RateLimitsConnection $rate_limits_panel,
		AccessRulesRepository $access_rules,
		AccessRulesConnection $access_rules_panel,
		OWASPRulesRepository $owasp_rules,
		OwaspConnection $owasp_panel,
		ChallengeSettingsConnection $challenge_panel,
		RemoteZoneService $remote,
		ExpressionValidator $validator
	) {
		$this->custom_rules       = $custom_rules;
		$this->custom_rules_panel = $custom_rules_panel;
		$this->rate_limits        = $rate_limits;
		$this->rate_limits_panel  = $rate_limits_panel;
		$this->access_rules       = $access_rules;
		$this->access_rules_panel = $access_rules_panel;
		$this->owasp_rules        = $owasp_rules;
		$this->owasp_panel        = $owasp_panel;
		$this->challenge_panel    = $challenge_panel;
		$this->remote             = $remote;
		$this->validator          = $validator;
	}

	/**
	 * Whether the local tables follow the cloud right now: a zone is bound, the
	 * local set has been moved into it, and the installation runs one network.
	 */
	public function active(): bool {
		return self::supported() && null !== $this->remote->zone_id() && WafHandoverService::complete();
	}

	/**
	 * Whether a copy is possible at all — see the class docblock on several networks.
	 */
	public static function supported(): bool {
		return ! BlogScope::multi_network();
	}

	/**
	 * The ids last copied from `$zone` for a section (`custom_rules`, `rate_limits`,
	 * `access_rules`); none when the copy was taken from another zone, whose ids mean
	 * nothing in this one.
	 *
	 * @return string[]
	 */
	public static function mirrored_ids( string $section, string $zone ): array {
		$state = self::stored_state();
		if ( ! self::taken_from( $state, $zone ) ) {
			return array();
		}
		$ids = is_array( $state['ids'][ $section ] ?? null ) ? $state['ids'][ $section ] : array();

		return array_values( array_map( 'strval', $ids ) );
	}

	/**
	 * When the copy of `$zone` last matched the zone (UTC, `Y-m-d H:i:s`) — the last
	 * full sync, or a later write-through of a rule ({@see self::remember()}) — `''`
	 * before the first and for another zone. A copied row whose `updated_at` is past it
	 * was changed on this server, not by the copy.
	 */
	public static function synced_at( string $zone ): string {
		$state = self::stored_state();

		return self::taken_from( $state, $zone ) ? (string) ( $state['synced_at'] ?? '' ) : '';
	}

	/**
	 * Whether this server's value of a zone setting is still the one the copy of `$zone`
	 * last took (`settings` in the baseline): `owasp_settings` as
	 * `{ mode, paranoia_level, anomaly_threshold }`, `captcha` as a bool. Such a value
	 * says nothing the zone does not already know, so a move after a lapse leaves the
	 * zone's own, possibly newer, value in place. False before the first copy of
	 * `$zone`, and for another zone.
	 *
	 * @param mixed $local
	 */
	public static function setting_unchanged( string $section, string $zone, $local ): bool {
		$settings = self::baseline_settings( $zone );

		return array_key_exists( $section, $settings ) && $settings[ $section ] === $local;
	}

	/**
	 * The OWASP rule overrides changed on this server since the copy of `$zone` last
	 * took them — an override the baseline lacks or holds with the other value — in the
	 * shape {@see OWASPRulesRepository::overrides()} answers. All of them before the
	 * first copy of `$zone`, and for another zone.
	 *
	 * @param array<int, array{id: int, enabled: bool}> $overrides This server's overrides.
	 * @return array<int, array{id: int, enabled: bool}>
	 */
	public static function changed_overrides( string $zone, array $overrides ): array {
		$settings = self::baseline_settings( $zone );
		if ( ! is_array( $settings['owasp_rules'] ?? null ) ) {
			return $overrides;
		}

		$copied = $settings['owasp_rules'];

		return array_values(
			array_filter(
				$overrides,
				static function ( array $override ) use ( $copied ): bool {
					return ! array_key_exists( $override['id'], $copied ) || (bool) $copied[ $override['id'] ] !== $override['enabled'];
				}
			)
		);
	}

	/**
	 * The settings the copy of `$zone` last took, or none.
	 *
	 * @return array<string, mixed>
	 */
	private static function baseline_settings( string $zone ): array {
		$state = self::stored_state();
		if ( ! self::taken_from( $state, $zone ) ) {
			return array();
		}

		return is_array( $state['settings'] ?? null ) ? $state['settings'] : array();
	}

	/**
	 * Cloud rules the local engine cannot run, as counted by the last full sync.
	 */
	public static function edge_only_count(): int {
		return (int) ( self::stored_state()['edge_only'] ?? 0 );
	}

	/**
	 * The zone settings the copy keeps back while this server's are stricter, or null:
	 * `{ owasp_settings?: { zone, local }, captcha?: { zone, local } }`, the OWASP values
	 * as `{ mode, paranoia_level, anomaly_threshold }` and Under Attack Mode as a bool.
	 * Only while the binding's review is open ({@see WafHandoverService::settings_review()}).
	 *
	 * @return array<string, array{zone: mixed, local: mixed}>|null
	 */
	public static function settings_divergence(): ?array {
		$divergence = self::stored_state()['divergence'] ?? null;

		return WafHandoverService::settings_review() && is_array( $divergence ) && array() !== $divergence ? $divergence : null;
	}

	/**
	 * Drop the record of the last sync — with the binding it describes (unlink,
	 * disconnect) — except the copy's baseline: the local tables keep that copy, and
	 * the next move of the same zone compares this server's rows with it (see the
	 * class docblock).
	 */
	public static function forget(): void {
		$state    = self::stored_state();
		$baseline = array_intersect_key( $state, array_flip( array( 'zone', 'synced_at', 'ids', 'settings' ) ) );

		if ( array() === $baseline ) {
			NetworkOptions::delete( self::OPTION_STATE );
			return;
		}

		NetworkOptions::update( self::OPTION_STATE, $baseline, false );
	}

	/**
	 * True when the local engine cannot run this custom-rule expression.
	 */
	public function edge_only( string $expression ): bool {
		return ! $this->validator->is_valid( $expression );
	}

	/**
	 * True when the local firewall cannot apply this access rule: it matches an IP
	 * address, a subnet or a country, with `allow`, `block` or `challenge`. The
	 * panel's IP-tables ban, an `allow` limited to some edge systems, and a subnet
	 * wider than the edge applies, run only at the edge.
	 */
	public function access_rule_edge_only( AccessRule $rule ): bool {
		if ( ! in_array( $rule->configuration_type, self::LOCAL_ACCESS_TYPES, true )
			|| ! in_array( $rule->action, self::LOCAL_ACCESS_ACTIONS, true ) ) {
			return true;
		}

		// The local firewall has no such systems: a copy would exempt the address
		// from every local check, not only from the systems the zone names.
		if ( array() !== $rule->allowed_systems ) {
			return true;
		}

		if ( 'subnets' === $rule->configuration_type ) {
			$subnet = IpUtil::normalize_subnet( $rule->configuration_value );

			return '' === $subnet || IpUtil::is_subnet_too_wide( $subnet );
		}

		return 'ips' === $rule->configuration_type && ! IpUtil::is_valid( $rule->configuration_value );
	}

	/**
	 * True when the local engine cannot run this rate limit: only an expression
	 * scope carries anything to compile.
	 */
	public function rate_limit_edge_only( RateLimit $rule ): bool {
		return 'expression' === $rule->scope_type && $this->edge_only( (string) $rule->expression );
	}

	/**
	 * Mark rows of a cloud listing the local engine cannot run, in place.
	 *
	 * @param array<int, mixed> $rows CustomRule, RateLimit or AccessRule models.
	 * @return array<int, mixed>
	 */
	public function flag_edge_only( array $rows ): array {
		foreach ( $rows as $row ) {
			if ( $row instanceof CustomRule ) {
				$row->edge_only = $this->edge_only( $row->expression );
			} elseif ( $row instanceof RateLimit ) {
				$row->edge_only = $this->rate_limit_edge_only( $row );
			} elseif ( $row instanceof AccessRule ) {
				$row->edge_only = $this->access_rule_edge_only( $row );
			}
		}

		return $rows;
	}

	// ── Write-through ──────────────────────────────────────────────────────────

	public function custom_rule( CustomRule $rule ): void {
		$this->guarded(
			'custom-rule',
			function () use ( $rule ) {
				$this->remember( 'custom_rules', $rule->id, $this->store_custom_rule( $rule ) );
			}
		);
	}

	public function forget_custom_rule( string $hex ): void {
		$this->guarded(
			'custom-rule-delete',
			function () use ( $hex ) {
				$this->delete_custom_rule( $hex );
				$this->remember( 'custom_rules', $hex, false );
			}
		);
	}

	public function rate_limit( RateLimit $rule ): void {
		$this->guarded(
			'rate-limit',
			function () use ( $rule ) {
				$this->remember( 'rate_limits', $rule->id, $this->store_rate_limit( $rule ) );
			}
		);
	}

	public function forget_rate_limit( string $hex ): void {
		$this->guarded(
			'rate-limit-delete',
			function () use ( $hex ) {
				$this->delete_rate_limit( $hex );
				$this->remember( 'rate_limits', $hex, false );
			}
		);
	}

	/**
	 * Copy an access rule just created in the zone, by reading the section again.
	 *
	 * The panel's create answers the request echoed back, without the id it stored
	 * (`PluginWAFHandler::CreateAccessRule`: "the plugin refetches the list after
	 * create"), so a row built from that answer would be stored under an id of its
	 * own — and a later delete by the zone's id would find nothing to retire here.
	 */
	public function access_rule_created(): void {
		$this->guarded(
			'access-rule',
			function ( string $zone ) {
				$state = self::state_of( $zone );
				$this->run_section( 'access_rules', $zone, $state );
				NetworkOptions::update( self::OPTION_STATE, $this->with_edge_total( $state ), false );
			}
		);
	}

	public function forget_access_rule( string $hex ): void {
		$this->guarded(
			'access-rule-delete',
			function () use ( $hex ) {
				$this->retire_access_rule( $hex );
				$this->remember( 'access_rules', $hex, false );
			}
		);
	}

	/**
	 * Copy the OWASP settings the zone was just given. Written on the WAF page, so it
	 * is the operator's choice: a difference kept back for review ends with it.
	 *
	 * @param array<string, mixed> $settings `{ mode, paranoia_level, anomaly_threshold }`.
	 */
	public function owasp_settings( array $settings ): void {
		$this->guarded(
			'owasp-settings',
			function ( string $zone ) use ( $settings ) {
				$values = self::owasp_values( $settings );
				OWASPSettingsService::store_local( $values );
				$this->settled_by_operator( 'owasp_settings', $values, $zone );
			}
		);
	}

	/**
	 * Copy the per-rule OWASP switches the zone was just given.
	 *
	 * @param int[] $ids
	 */
	public function owasp_rules( array $ids, bool $enabled ): void {
		$this->guarded(
			'owasp-rules',
			function ( string $zone ) use ( $ids, $enabled ) {
				if ( array() !== $ids ) {
					$this->override_owasp_rules( $ids, $enabled );
					$this->settled_by_operator( 'owasp_rules', $this->override_map(), $zone );
				}
			}
		);
	}

	/**
	 * Copy the Under Attack Mode the zone was just given; see {@see self::owasp_settings()}.
	 */
	public function captcha( bool $enabled ): void {
		$this->guarded(
			'captcha',
			function ( string $zone ) use ( $enabled ) {
				ChallengeService::set_enabled( $enabled );
				$this->settled_by_operator( 'captcha', $enabled, $zone );
			}
		);
	}

	// ── Full sync ──────────────────────────────────────────────────────────────

	/**
	 * Pull every section from the zone into the local tables, under {@see self::LOCK}.
	 *
	 * @return array<string, mixed>|null The record written (`synced_at`, `edge_only`,
	 *         `failed`, …); null when the mirror is not active (no zone, or the
	 *         handover is not complete) or another sync holds the copy.
	 */
	public function sync(): ?array {
		$zone = $this->remote->zone_id();
		if ( null === $zone || ! self::supported() || ! WafHandoverService::complete() ) {
			return null;
		}

		$state = NamedLock::with_network(
			self::LOCK,
			self::WRITE_WAIT_SECONDS,
			function () use ( $zone ) {
				return $this->sync_locked( $zone );
			}
		);

		if ( null === $state ) {
			Logger::log_info( 'WafLocalMirror: the local copy is being written by another request; this sync is skipped.' );
		}

		return $state;
	}

	/**
	 * The sync itself, with {@see self::LOCK} held.
	 *
	 * @return array<string, mixed>
	 */
	private function sync_locked( string $zone ): array {
		// A re-read asked for before this run is covered by it: every listing below is
		// read after that request's upstream write.
		NetworkOptions::delete( self::OPTION_RESYNC );

		$state  = self::stored_state();
		$state  = self::taken_from( $state, $zone ) ? $state : array();
		$failed = $this->run_sections( self::sections(), $zone, $state );

		// A write-through that found this run holding the lock asked for a re-read: its
		// upstream write may postdate a listing read above. The delete above listed the
		// key as absent in this request's option cache (`notoptions`), so without a
		// persistent object cache a plain read would answer false without a query: drop
		// that view first, so the read reaches what the other request wrote.
		NetworkOptions::flush_cache( self::OPTION_RESYNC );
		if ( false !== NetworkOptions::get( self::OPTION_RESYNC, false ) ) {
			NetworkOptions::delete( self::OPTION_RESYNC );
			$failed = $this->run_sections( self::sections(), $zone, $state );
		}

		$state['zone']      = $zone;
		$state['synced_at'] = (string) current_time( 'mysql', true );
		$state['failed']    = $failed;
		$state              = $this->with_edge_total( $state );
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		// Nothing left to keep back, and both settings were read: the review is over.
		if ( WafHandoverService::settings_review()
			&& array() === ( $state['divergence'] ?? array() )
			&& array() === array_intersect( $failed, array( 'owasp_settings', 'captcha' ) ) ) {
			WafHandoverService::end_settings_review();
		}

		return $state;
	}

	/**
	 * The sections, in the order a sync runs them: the settings before the rule
	 * overrides, since the paranoia level decides which rules are on by default and
	 * the overrides are computed against it.
	 *
	 * @return string[]
	 */
	private static function sections(): array {
		return array( 'owasp_settings', 'owasp_rules', 'captcha', 'custom_rules', 'rate_limits', 'access_rules' );
	}

	/**
	 * Run sections into `$state`, logging each one that fails.
	 *
	 * @param string[]             $sections
	 * @param array<string, mixed> $state The copy's record, updated in place.
	 * @return string[] The sections that failed.
	 */
	private function run_sections( array $sections, string $zone, array &$state ): array {
		$failed = array();
		foreach ( $sections as $section ) {
			try {
				$this->run_section( $section, $zone, $state );
			} catch ( \Throwable $e ) {
				$failed[] = $section;
				Logger::log_warning(
					'WafLocalMirror: a section could not be synced; the local copy keeps its previous state.',
					array(
						'section'   => $section,
						'exception' => get_class( $e ),
						'message'   => $e->getMessage(),
					)
				);
			}
		}

		return $failed;
	}

	/**
	 * Pull one section into the local tables. A section that throws leaves its ids and
	 * its edge-only count as they were.
	 *
	 * @param array<string, mixed> $state The copy's record, updated in place.
	 */
	private function run_section( string $section, string $zone, array &$state ): void {
		switch ( $section ) {
			case 'owasp_settings':
				$this->sync_owasp_settings( $zone, $state );
				return;
			case 'owasp_rules':
				$this->sync_owasp_rules( $zone, $state );
				return;
			case 'captcha':
				$this->sync_captcha( $zone, $state );
				return;
			case 'custom_rules':
				$copied = $this->sync_custom_rules( $zone );
				break;
			case 'rate_limits':
				$copied = $this->sync_rate_limits( $zone );
				break;
			default:
				$copied = $this->sync_access_rules( $zone );
		}

		$state['ids'][ $section ]                = $copied['ids'];
		$state['edge_only_sections'][ $section ] = $copied['edge_only'];
	}

	/**
	 * The record with its `edge_only` total recomputed from the per-section counts.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function with_edge_total( array $state ): array {
		$sections           = is_array( $state['edge_only_sections'] ?? null ) ? $state['edge_only_sections'] : array();
		$state['edge_only'] = (int) array_sum( array_map( 'intval', $sections ) );

		return $state;
	}

	/**
	 * Copy the zone's OWASP settings, unless they are weaker than this server's while
	 * the binding's review is open ({@see self::keeps_local()}).
	 *
	 * @param array<string, mixed> $state
	 */
	private function sync_owasp_settings( string $zone, array &$state ): void {
		$remote = self::owasp_values( $this->owasp_panel->get_settings( $zone ) );
		$local  = array(
			'mode'              => OWASPSettingsService::mode(),
			'paranoia_level'    => OWASPSettingsService::paranoia_level(),
			'anomaly_threshold' => OWASPSettingsService::anomaly_threshold(),
		);

		if ( $this->keeps_local( 'owasp_settings', self::owasp_weaker( $remote, $local ), $local, $state ) ) {
			$state['divergence']['owasp_settings'] = array(
				'zone'  => $remote,
				'local' => $local,
			);
			return;
		}

		OWASPSettingsService::store_local( $remote );
		unset( $state['divergence']['owasp_settings'] );
		$state['settings']['owasp_settings'] = $remote;
	}

	/**
	 * The panel answers a boolean per rule; locally a rule is on by its paranoia
	 * level unless overridden. Only the rules whose local answer differs are
	 * written, as explicit overrides — the same thing a local toggle stores. The
	 * overrides that result are the baseline a move after a lapse compares this
	 * server's with ({@see self::changed_overrides()}).
	 *
	 * @param array<string, mixed> $state
	 */
	private function sync_owasp_rules( string $zone, array &$state ): void {
		$remote = array();
		foreach ( $this->owasp_panel->list_rules( $zone ) as $row ) {
			$remote[ (int) $row['rule_id'] ] = (bool) $row['enabled'];
		}

		$enable  = array();
		$disable = array();
		foreach ( $this->owasp_rules->find_all( array(), OWASPSettingsService::paranoia_level() ) as $rule ) {
			if ( ! array_key_exists( $rule->id, $remote ) || $remote[ $rule->id ] === $rule->enabled ) {
				continue;
			}

			if ( $remote[ $rule->id ] ) {
				$enable[] = $rule->id;
			} else {
				$disable[] = $rule->id;
			}
		}

		if ( array() !== $enable ) {
			$this->override_owasp_rules( $enable, true );
		}
		if ( array() !== $disable ) {
			$this->override_owasp_rules( $disable, false );
		}

		$state['settings']['owasp_rules'] = $this->override_map();
	}

	/**
	 * This server's OWASP rule overrides, `id => enabled`.
	 *
	 * @return array<int, bool>
	 */
	private function override_map(): array {
		$map = array();
		foreach ( $this->owasp_rules->overrides() as $override ) {
			$map[ $override['id'] ] = $override['enabled'];
		}

		return $map;
	}

	/**
	 * Copy the zone's Under Attack Mode, unless it is off while it is on here and the
	 * binding's review is open ({@see self::keeps_local()}).
	 *
	 * @param array<string, mixed> $state
	 */
	private function sync_captcha( string $zone, array &$state ): void {
		$settings = $this->challenge_panel->get_settings( $zone );
		// An answer without a type is not "off": storing it would switch Under Attack
		// Mode off on every host the edge does not serve yet.
		if ( ! isset( $settings['type'] ) ) {
			throw new \RuntimeException( 'Trafficmind answered the CAPTCHA settings without a type.' );
		}

		$remote = 'challenge' === $settings['type'];
		$local  = ChallengeService::is_enabled();

		if ( $this->keeps_local( 'captcha', $local && ! $remote, $local, $state ) ) {
			$state['divergence']['captcha'] = array(
				'zone'  => $remote,
				'local' => $local,
			);
			return;
		}

		ChallengeService::set_enabled( $remote );
		unset( $state['divergence']['captcha'] );
		$state['settings']['captcha'] = $remote;
	}

	/**
	 * Whether a sync keeps this server's value of a setting instead of the zone's: the
	 * binding's review is open, the zone's value is weaker, and this server's is not
	 * simply the one the last sync of this zone took — a value nobody changed here
	 * since is the zone's own earlier one, and the zone's current one replaces it.
	 *
	 * @param mixed                $local
	 * @param array<string, mixed> $state
	 */
	private function keeps_local( string $section, bool $zone_weaker, $local, array $state ): bool {
		if ( ! $zone_weaker || ! WafHandoverService::settings_review() ) {
			return false;
		}

		return ! array_key_exists( $section, (array) ( $state['settings'] ?? array() ) )
			|| $state['settings'][ $section ] !== $local;
	}

	/**
	 * Whether the zone's OWASP settings protect less than this server's in any respect.
	 *
	 * @param array{mode: string, paranoia_level: int, anomaly_threshold: int} $remote
	 * @param array{mode: string, paranoia_level: int, anomaly_threshold: int} $local
	 */
	private static function owasp_weaker( array $remote, array $local ): bool {
		$rank = static function ( string $mode ): int {
			return self::OWASP_MODE_RANK[ $mode ] ?? self::OWASP_MODE_RANK[ OWASPSettingsService::OWASP_MODE_LOG ];
		};

		return $rank( $remote['mode'] ) < $rank( $local['mode'] )
			|| $remote['paranoia_level'] < $local['paranoia_level']
			|| $remote['anomaly_threshold'] > $local['anomaly_threshold'];
	}

	/**
	 * OWASP settings in the local shape, refused unless all three values are present
	 * and valid. A missing or unknown value is not a default: `off` for an absent mode
	 * would switch the local OWASP engine off on every host the edge does not serve
	 * yet, and paranoia 1 / threshold 5 for absent numbers would weaken it — so a
	 * partial or renamed-field answer fails its section and leaves the stored values
	 * in force. Both the sync and the write-through store only what passes here.
	 *
	 * @param array<string, mixed> $settings
	 * @return array{mode: string, paranoia_level: int, anomaly_threshold: int}
	 * @throws \RuntimeException When a value is missing or out of range.
	 */
	private static function owasp_values( array $settings ): array {
		$mode = $settings['mode'] ?? null;
		if ( ! is_string( $mode ) || ! isset( self::OWASP_MODE_RANK[ $mode ] ) ) {
			throw new \RuntimeException( 'Trafficmind answered the OWASP settings without a valid mode.' );
		}

		$paranoia = self::whole_number( $settings['paranoia_level'] ?? null );
		if ( null === $paranoia || $paranoia < 1 || $paranoia > 4 ) {
			throw new \RuntimeException( 'Trafficmind answered the OWASP settings without a valid paranoia level.' );
		}

		$threshold = self::whole_number( $settings['anomaly_threshold'] ?? null );
		if ( null === $threshold || $threshold < 1 ) {
			throw new \RuntimeException( 'Trafficmind answered the OWASP settings without a valid anomaly threshold.' );
		}

		return array(
			'mode'              => $mode,
			'paranoia_level'    => $paranoia,
			'anomaly_threshold' => $threshold,
		);
	}

	/**
	 * An integer, or a string holding one; null for anything else — a float, a bool,
	 * an empty or non-numeric string — which a cast would quietly turn into a number.
	 *
	 * @param mixed $value
	 */
	private static function whole_number( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		return is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ? (int) $value : null;
	}

	/**
	 * A setting written on the WAF page: the operator chose it, so it is the copy's
	 * baseline and no longer a difference kept back — and the review ends with the
	 * last such difference.
	 *
	 * @param mixed $value
	 */
	private function settled_by_operator( string $section, $value, string $zone ): void {
		$state                         = self::state_of( $zone );
		$state['settings'][ $section ] = $value;
		$had_divergence                = isset( $state['divergence'][ $section ] );
		unset( $state['divergence'][ $section ] );
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		if ( $had_divergence && array() === ( $state['divergence'] ?? array() ) ) {
			WafHandoverService::end_settings_review();
		}
	}

	/**
	 * Replace the local custom rules with the zone's.
	 *
	 * @return array{ids: string[], edge_only: int} The ids now copied, and the rules the
	 *         local engine cannot run.
	 */
	private function sync_custom_rules( string $zone ): array {
		$keep      = array();
		$edge_only = 0;
		foreach ( $this->cloud_custom_rules( $zone ) as $rule ) {
			if ( $this->store_custom_rule( $rule ) ) {
				$keep[ $rule->id ] = true;
			} else {
				++$edge_only;
			}
		}

		$this->retire_all(
			$this->custom_rules->all(),
			$keep,
			function ( string $id ) {
				$this->delete_custom_rule( $id );
			}
		);

		return array(
			'ids'       => array_map( 'strval', array_keys( $keep ) ),
			'edge_only' => $edge_only,
		);
	}

	/**
	 * Replace the local rate limits with the zone's.
	 *
	 * @return array{ids: string[], edge_only: int} See {@see self::sync_custom_rules()}.
	 */
	private function sync_rate_limits( string $zone ): array {
		$keep      = array();
		$edge_only = 0;
		foreach ( $this->cloud_rate_limits( $zone ) as $rule ) {
			if ( $this->store_rate_limit( $rule ) ) {
				$keep[ $rule->id ] = true;
			} else {
				++$edge_only;
			}
		}

		$this->retire_all(
			$this->rate_limits->all(),
			$keep,
			function ( string $id ) {
				$this->delete_rate_limit( $id );
			}
		);

		return array(
			'ids'       => array_map( 'strval', array_keys( $keep ) ),
			'edge_only' => $edge_only,
		);
	}

	/**
	 * Replace the local permanent manual access rules with the zone's. A rule the local
	 * firewall cannot apply ({@see self::access_rule_edge_only()}) is counted, not stored.
	 *
	 * @return array{ids: string[], edge_only: int} See {@see self::sync_custom_rules()}.
	 */
	private function sync_access_rules( string $zone ): array {
		$keep      = array();
		$edge_only = 0;
		foreach ( $this->cloud_access_rules( $zone ) as $rule ) {
			if ( $this->access_rule_edge_only( $rule ) ) {
				++$edge_only;
				continue;
			}
			$keep[ $rule->id ] = $rule;
		}

		// Retire first: the unique key would otherwise refuse a cloud copy of a local
		// rule stored under another id.
		// A temporary ban never moved to the zone (it has no expiry): it stays.
		$error = null;
		foreach ( $this->access_rules->all_manual() as $local ) {
			if ( null === $local->expires_at && ! isset( $keep[ $local->id ] ) ) {
				try {
					$this->retire_access_rule( $local->id );
				} catch ( \Throwable $e ) {
					$error = $e;
				}
			}
		}

		// Every rule is attempted even after one fails — the local rows are already
		// retired — and the section then fails, keeping its previous ids.
		foreach ( $keep as $rule ) {
			try {
				$this->store_access_rule( $rule );
			} catch ( \Throwable $e ) {
				$error = $e;
			}
		}
		if ( null !== $error ) {
			throw $error;
		}

		return array(
			'ids'       => array_map( 'strval', array_keys( $keep ) ),
			'edge_only' => $edge_only,
		);
	}

	/**
	 * Every custom rule of the zone. Throws when any page fails.
	 *
	 * @return CustomRule[]
	 */
	public function cloud_custom_rules( string $zone ): array {
		return $this->pull(
			function ( int $page, int $per_page ) use ( $zone ) {
				return $this->custom_rules_panel->list_custom_rules( $zone, array(), $page, $per_page, true );
			}
		);
	}

	/**
	 * Every rate limit of the zone. Throws when any page fails.
	 *
	 * @return RateLimit[]
	 */
	public function cloud_rate_limits( string $zone ): array {
		return $this->pull(
			function ( int $page, int $per_page ) use ( $zone ) {
				return $this->rate_limits_panel->list_rate_limits( $zone, array(), $page, $per_page, true );
			}
		);
	}

	/**
	 * The operator's own access rules of the zone — not the bans the edge made
	 * itself, which are left out of the request rather than filtered afterwards: a
	 * zone under attack holds far more of those than one pull takes. Throws when any
	 * page fails.
	 *
	 * @return AccessRule[]
	 */
	public function cloud_access_rules( string $zone ): array {
		$rows = array();
		foreach ( self::OPERATOR_SOURCES as $source ) {
			$rows = array_merge(
				$rows,
				$this->pull(
					function ( int $page, int $per_page ) use ( $zone, $source ) {
						return $this->access_rules_panel->list_access_rules( $zone, array( 'source' => $source ), $page, $per_page, true );
					}
				)
			);
		}

		// The panel filters by source exactly; checked again so a panel that ignored
		// the filter could not hand the automatic bans to the local tables.
		return array_values(
			array_filter(
				$rows,
				static function ( AccessRule $rule ): bool {
					return in_array( $rule->source, self::OPERATOR_SOURCES, true );
				}
			)
		);
	}

	/**
	 * Every row of a paged upstream listing, up to {@see self::MAX_ROWS}. The
	 * listings are read strictly (a 2xx without items or a total throws), and an
	 * exception from any page propagates, so a section is never replaced from a
	 * partial or malformed read.
	 *
	 * The distinct rows must reach the total the panel states: the callers delete every
	 * local row the answer does not hold, so a listing that ends short of it — an empty
	 * page under a larger total, a cached or truncated page, pages that overlap — throws
	 * rather than reading as the whole set. A first page shorter than asked while more rows remain is the
	 * panel capping its page size, and paging continues at that size; a short page
	 * past the first one under a larger total throws, since the windows no longer line
	 * up with what was read.
	 *
	 * @param callable(int, int): array{data: array<int, mixed>, total: int} $page_of A page, by number and size.
	 * @return array<int, mixed>
	 * @throws \RuntimeException When the listing ends short of its total or exceeds {@see self::MAX_ROWS}.
	 */
	private function pull( callable $page_of ): array {
		$rows     = array();
		$seen     = array();
		$per_page = self::PAGE_SIZE;

		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$result = $page_of( $page, $per_page );
			$data   = is_array( $result['data'] ?? null ) ? array_values( $result['data'] ) : array();
			$total  = (int) ( $result['total'] ?? 0 );

			if ( $total > self::MAX_ROWS ) {
				break;
			}

			// A row is counted once. Pages ordered by a key many rows share (a move
			// creates hundreds in the same second) can overlap, and a listing that
			// repeats some rows while missing others still reaches its total by count.
			foreach ( $data as $row ) {
				$id = is_object( $row ) && isset( $row->id ) ? (string) $row->id : '';
				if ( '' !== $id ) {
					if ( isset( $seen[ $id ] ) ) {
						continue;
					}
					$seen[ $id ] = true;
				}
				$rows[] = $row;
			}
			if ( count( $rows ) >= $total ) {
				return $rows;
			}

			if ( array() === $data ) {
				throw new \RuntimeException( 'The zone listing ended before the total it stated.' );
			}
			if ( count( $data ) < $per_page ) {
				if ( 1 !== $page ) {
					throw new \RuntimeException( 'The zone listing returned a short page before the total it stated.' );
				}
				// The panel caps its page size below the one asked for: page at its size.
				$per_page = count( $data );
			}
		}

		throw new \RuntimeException( 'The zone holds more WAF rules than the local copy takes.' );
	}

	// ── Row stores ─────────────────────────────────────────────────────────────

	/**
	 * Store one cloud custom rule locally under its own id.
	 *
	 * @return bool False when the local engine cannot run it (and no copy is kept).
	 */
	private function store_custom_rule( CustomRule $rule ): bool {
		if ( $this->edge_only( $rule->expression ) ) {
			$this->delete_custom_rule( $rule->id );
			return false;
		}

		$fields = array(
			'name'       => $rule->name,
			'action'     => $rule->action,
			'enabled'    => $rule->enabled ? 1 : 0,
			'expression' => $rule->expression,
		);

		$local = $this->custom_rules->find( $rule->id );
		if ( null === $local ) {
			$stored = $this->custom_rules->create( array( 'id' => $rule->id ) + $fields );
		} elseif ( $local->name !== $rule->name || $local->action !== $rule->action || $local->enabled !== $rule->enabled || $local->expression !== $rule->expression ) {
			$stored = $this->custom_rules->update( $rule->id, $fields );
		} else {
			$stored = $local;
		}

		if ( null === $stored ) {
			throw new \RuntimeException( 'The local copy of a custom rule could not be written.' );
		}

		return true;
	}

	/**
	 * Store one cloud rate limit locally under its own id.
	 *
	 * @return bool False when the local engine cannot run it (and no copy is kept).
	 */
	private function store_rate_limit( RateLimit $rule ): bool {
		if ( $this->rate_limit_edge_only( $rule ) ) {
			$this->delete_rate_limit( $rule->id );
			return false;
		}

		$fields = array(
			'name'               => $rule->name,
			'scope_type'         => $rule->scope_type,
			'threshold'          => $rule->threshold,
			'threshold_interval' => $rule->threshold_interval,
			'threshold_action'   => $rule->threshold_action,
			'action_duration'    => $rule->action_duration,
			'content_types'      => $rule->content_types,
			'expression'         => $rule->expression,
			'enabled'            => $rule->enabled ? 1 : 0,
		);

		if ( null === $this->rate_limits->find( $rule->id ) ) {
			$stored = $this->rate_limits->create( array( 'id' => $rule->id ) + $fields );
		} else {
			$stored = $this->rate_limits->update( $rule->id, $fields );
		}

		if ( null === $stored ) {
			throw new \RuntimeException( 'The local copy of a rate limit could not be written.' );
		}

		return true;
	}

	/**
	 * Store one cloud access rule locally under its own id. The panel creates and
	 * deletes access rules but never edits one, so a row already present is current.
	 * A row retired here under the same id still holds its primary key, so it is
	 * restored rather than inserted again — {@see AccessRulesRepository::find()}
	 * does not see it.
	 */
	private function store_access_rule( AccessRule $rule ): void {
		if ( null !== $this->access_rules->find( $rule->id ) ) {
			return;
		}

		$data = array(
			'id'           => $rule->id,
			'action'       => $rule->action,
			'config_type'  => $rule->configuration_type,
			'value'        => $rule->configuration_value,
			'source'       => 'manual',
			'notes'        => $rule->notes,
			'country_code' => $rule->country_code,
		);

		if ( $this->access_rules->restore( $rule->id, $data ) ) {
			return;
		}

		$created = $this->access_rules->create( $data );
		if ( $created instanceof \WP_Error ) {
			throw new \RuntimeException( 'The local copy of an access rule could not be written.' );
		}
	}

	/**
	 * Delete the local copy of a custom rule. A row that is not there is not a
	 * failure — the repository reports `false` only when the statement failed.
	 *
	 * @throws \RuntimeException When the local table refused the delete.
	 */
	private function delete_custom_rule( string $id ): void {
		if ( ! $this->custom_rules->delete( $id ) ) {
			throw new \RuntimeException( 'The local copy of a custom rule could not be deleted.' );
		}
	}

	/**
	 * Delete the local copy of a rate limit; see {@see self::delete_custom_rule()}.
	 *
	 * @throws \RuntimeException When the local table refused the delete.
	 */
	private function delete_rate_limit( string $id ): void {
		if ( ! $this->rate_limits->delete( $id ) ) {
			throw new \RuntimeException( 'The local copy of a rate limit could not be deleted.' );
		}
	}

	/**
	 * Retire the local copy of an access rule. The repository answers `false` both
	 * when the statement failed and when no live row matched, so a `false` is a
	 * failure only while the rule is still in force here.
	 *
	 * @throws \RuntimeException When the rule is still in force after the attempt.
	 */
	private function retire_access_rule( string $id ): void {
		if ( ! $this->access_rules->soft_delete( $id ) && null !== $this->access_rules->find( $id ) ) {
			throw new \RuntimeException( 'The local copy of an access rule could not be retired.' );
		}
	}

	/**
	 * Write explicit per-rule OWASP overrides.
	 *
	 * @param int[] $ids Rule ids; never empty (the repository refuses an empty set).
	 * @throws \RuntimeException When the local table refused the write.
	 */
	private function override_owasp_rules( array $ids, bool $enabled ): void {
		if ( ! $this->owasp_rules->set_bulk_override( $ids, $enabled ) ) {
			throw new \RuntimeException( 'The local OWASP rule overrides could not be written.' );
		}
	}

	/**
	 * Remove every local row the zone no longer holds. Every row is attempted even
	 * after one fails, and the first failure is then raised, so the section fails and
	 * keeps its previous ids.
	 *
	 * @param array<CustomRule|RateLimit> $rows   The local rows.
	 * @param array<string, bool>         $keep   Ids the zone holds.
	 * @param callable(string): void      $remove Removes one row; throws on failure.
	 * @throws \Throwable The first failure.
	 */
	private function retire_all( array $rows, array $keep, callable $remove ): void {
		$error = null;
		foreach ( $rows as $row ) {
			if ( isset( $keep[ $row->id ] ) ) {
				continue;
			}
			try {
				$remove( (string) $row->id );
			} catch ( \Throwable $e ) {
				$error = $error ?? $e;
			}
		}

		if ( null !== $error ) {
			throw $error;
		}
	}

	/**
	 * Add an id to, or drop it from, the record of the copied set — of the bound zone.
	 * An empty id is never recorded: it names no row of the zone.
	 *
	 * A row just copied also advances `synced_at`: the write stamped its `updated_at`,
	 * and without the advance the row would read as changed on this server until the
	 * next sync, so a relink in that window would push it over the zone's version. While
	 * the copy is active every local write of a rule comes through here, so no row
	 * changed on this server alone can be covered by the advance.
	 */
	private function remember( string $section, string $id, bool $copied ): void {
		$zone = (string) $this->remote->zone_id();
		if ( '' === $id || '' === $zone ) {
			return;
		}

		$state = self::state_of( $zone );
		$ids   = is_array( $state['ids'][ $section ] ?? null ) ? $state['ids'][ $section ] : array();
		$ids   = array_values( array_diff( array_map( 'strval', $ids ), array( $id ) ) );

		if ( $copied ) {
			$ids[]              = $id;
			$state['synced_at'] = (string) current_time( 'mysql', true );
		}

		$state['ids'][ $section ] = $ids;
		NetworkOptions::update( self::OPTION_STATE, $state, false );
	}

	/**
	 * The stored record, or an empty one.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored_state(): array {
		$state = NetworkOptions::get( self::OPTION_STATE, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * The stored record when it describes a copy of `$zone`, else a new one for it: a
	 * write into the copy of one zone never extends the baseline of another.
	 *
	 * @return array<string, mixed>
	 */
	private static function state_of( string $zone ): array {
		$state = self::stored_state();

		return self::taken_from( $state, $zone ) ? $state : array( 'zone' => $zone );
	}

	/**
	 * Whether the record describes a copy of `$zone`.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function taken_from( array $state, string $zone ): bool {
		return '' !== $zone && ( $state['zone'] ?? null ) === $zone;
	}

	/**
	 * Run one write-through step if the mirror is active, under {@see self::LOCK}, and
	 * log instead of throwing: the upstream write it follows has already succeeded.
	 *
	 * A re-read is asked for before the wait: a sync holding the lock may have read
	 * the section before this write reached the zone, and would store that older
	 * listing over it. When the lock does not come within
	 * {@see self::WRITE_WAIT_SECONDS} the step still runs — the sync's re-read then
	 * settles both.
	 *
	 * @param callable(string): void $step Receives the bound zone.
	 */
	private function guarded( string $context, callable $step ): void {
		if ( ! $this->active() ) {
			return;
		}

		$zone = (string) $this->remote->zone_id();
		NetworkOptions::update( self::OPTION_RESYNC, (string) current_time( 'mysql', true ), false );

		$ran = NamedLock::with_network(
			self::LOCK,
			self::WRITE_WAIT_SECONDS,
			function () use ( $context, $step, $zone ): bool {
				$this->attempt( $context, $step, $zone );
				return true;
			}
		);

		if ( null === $ran ) {
			$this->attempt( $context, $step, $zone );
		}
	}

	/**
	 * Run a write-through step, logging a failure.
	 *
	 * @param callable(string): void $step
	 */
	private function attempt( string $context, callable $step, string $zone ): void {
		try {
			$step( $zone );
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'WafLocalMirror: write-through failed; the next sync repairs the local copy.',
				array(
					'context'   => $context,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
		}
	}
}
