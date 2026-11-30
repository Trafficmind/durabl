<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\OwaspConnection;

defined( 'ABSPATH' ) || exit;

/**
 * OWASP settings (mode / paranoia level / anomaly threshold). Local options by
 * default; when the site is connected they are read from and written to the
 * platform (the panel owns them per domain, alongside the rule state).
 * Values match 1:1 on both sides (`mode` off/log/block, paranoia 1–4), so no
 * translation is needed. A successful upstream write is applied to the local
 * options too ({@see WafLocalMirror}), so the mode shown is the mode the local
 * firewall runs; an upstream failure is a `WP_Error` on reads and writes alike.
 *
 * The three local keys are **network-scoped** ({@see NetworkOptions}), like the rule
 * set they configure: the whole WAF is one firewall for the network, the page and its
 * routes belong to the network admin alone, and {@see \Durabl\Plugin\Waf\OWASP\OWASPFirewall}
 * reads them in whichever blog serves the request. Per blog, `block` set on the WAF
 * screen would be stored on the main site and every other blog would inspect nothing —
 * with no page or route on a subsite able to change that.
 */
class OWASPSettingsService {

	use ResolvesRemoteOrLocal;

	// Options keys — read through NetworkOptions, never get_option(); see the class docblock.
	public const OPTION_OWASP_MODE              = DURABL_PREFIX . 'owasp_mode';
	public const OPTION_OWASP_PARANOIA_LEVEL    = DURABL_PREFIX . 'owasp_paranoia_level';
	public const OPTION_OWASP_ANOMALY_THRESHOLD = DURABL_PREFIX . 'owasp_anomaly_threshold';

	/**
	 * Action fired after the firewall mode was changed through {@see self::update()} — the
	 * WAF page, Getting started's "Enable the firewall" — and by `wp durabl firewall disable`
	 * (`Cli\FirewallCommand`), with `( ?string $previous, string $mode, string $source )`. `$previous`
	 * is `null` when it could not be read; `$source` is `settings` or `cli`. Fired by the service, never
	 * by an option hook: {@see WafLocalMirror} and the WAF handover store the same option to copy the
	 * zone's settings, and that is not a change anybody made.
	 */
	public const MODE_CHANGED_HOOK = DURABL_PREFIX . 'firewall_mode_changed';

	// Mode values
	public const OWASP_MODE_OFF   = 'off';
	public const OWASP_MODE_LOG   = 'log';
	public const OWASP_MODE_BLOCK = 'block';

	/**
	 * Log on a fresh install: matches are recorded and nothing is blocked until
	 * Getting started's "Enable the firewall" switches the mode to Block.
	 */
	public const DEFAULT_MODE              = self::OWASP_MODE_LOG;
	public const DEFAULT_PARANOIA_LEVEL    = 1;
	public const DEFAULT_ANOMALY_THRESHOLD = 5;

	/**
	 * The bound zone's OWASP mode as {@see self::configured_mode()} last read it,
	 * stored as `{zone, mode, seen, until}` so a rebind to another zone reads as a
	 * miss. A site transient: the zone, the page and the settings are the network's.
	 * `until` is when the next panel read is due; `seen` is when the panel last
	 * answered, and a failed read carries it over unchanged, so the last verdict for
	 * the same zone is fallen back on for {@see self::CONFIGURED_MODE_KEEP} past that
	 * answer and no longer — a failure never restarts the window.
	 * Dropped by every successful write ({@see self::forget_configured_mode()}), so the
	 * operator's own write is seen on the next read; a change made on the panel itself
	 * shows within {@see self::CONFIGURED_MODE_TTL}.
	 */
	public const CONFIGURED_MODE_TRANSIENT = DURABL_PREFIX . 'owasp_configured_mode';

	/** How long a successful panel read answers before the next one is due. */
	private const CONFIGURED_MODE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * How long a failed panel read holds off the next one. Short, so a recovered panel
	 * is seen soon; non-zero, so a panel outage does not make every Dashboard load
	 * wait out the client timeout again.
	 */
	private const CONFIGURED_MODE_RETRY = MINUTE_IN_SECONDS;

	/** How long past the panel's last answer (`seen`) a failed read may still fall back on it. */
	private const CONFIGURED_MODE_KEEP = DAY_IN_SECONDS;

	/** @var OwaspConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var WafLocalMirror */
	private $mirror;

	public function __construct( OwaspConnection $platform, RemoteZoneService $remote, WafLocalMirror $mirror ) {
		$this->platform = $platform;
		$this->remote   = $remote;
		$this->mirror   = $mirror;
	}

	/**
	 * Return the OWASP settings from the panel or the local options.
	 *
	 * @return array{mode: string, paranoia_level: int, anomaly_threshold: int}|\WP_Error
	 */
	public function get() {
		return $this->remote_or_local(
			'owasp:get-settings',
			function ( string $zone ) {
				return $this->normalize( $this->platform->get_settings( $zone ) );
			},
			function () {
				return $this->get_local();
			}
		);
	}

	/**
	 * Update the OWASP settings upstream or locally.
	 *
	 * @param array{mode: string, paranoia_level: int, anomaly_threshold: int} $data
	 */
	public function update( array $data ): ?\WP_Error {
		// Only a change to Off is announced, so the previous mode is read only for one: the read
		// can cost a panel call on a bound zone, and the other modes have no use for it.
		$to_off   = self::OWASP_MODE_OFF === $data['mode'];
		$previous = $to_off ? $this->configured_mode() : null;

		$result = $this->remote_write_or_local(
			'owasp:update-settings',
			function ( string $zone ) use ( $data ) {
				$this->platform->update_settings( $zone, $data );
				$this->forget_configured_mode();
				$this->mirror->owasp_settings( $data );
				return null;
			},
			function () use ( $data ) {
				$this->update_local( $data );
				return null;
			}
		);

		// After a successful write only: a refused one changed nothing.
		if ( $to_off && ! ( $result instanceof \WP_Error ) ) {
			do_action( self::MODE_CHANGED_HOOK, $previous, $data['mode'], 'settings' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		return $result;
	}

	/**
	 * The mode of the set the WAF page edits — the local option while no zone is
	 * bound, the panel's once one is (the same selector {@see self::get()} and
	 * {@see self::update()} use) — or null when the panel could not answer and no
	 * earlier answer for this zone is known.
	 *
	 * For a status that must follow the page's own control (the Dashboard
	 * checklist's OWASP step): once a zone is bound the page writes upstream and
	 * never to {@see self::OPTION_OWASP_MODE}, so reading that option there would
	 * describe a switch nobody can reach. The bound read is cached
	 * ({@see self::CONFIGURED_MODE_TRANSIENT}) because its callers are page loads,
	 * not configuration screens. A failed read answers with the last verdict known
	 * for the same zone while the panel answered within {@see self::CONFIGURED_MODE_KEEP}
	 * — an unreachable panel is not a changed mode — and holds off
	 * the next attempt for {@see self::CONFIGURED_MODE_RETRY}, so an outage costs one
	 * client timeout per window rather than one per page load.
	 *
	 * Not for the request path, which enforces the local option whatever the page
	 * shows ({@see self::mode()}).
	 *
	 * @param int|null $timeout Seconds the panel read may take; null for the client's default.
	 */
	public function configured_mode( ?int $timeout = null ): ?string {
		$zone = $this->remote->zone_id();
		if ( null === $zone ) {
			return self::mode();
		}

		$now    = time();
		$cached = get_site_transient( self::CONFIGURED_MODE_TRANSIENT );
		$known  = null;
		$seen   = null;
		if ( is_array( $cached ) && ( $cached['zone'] ?? null ) === $zone ) {
			if ( is_int( $cached['seen'] ?? null ) && $now - $cached['seen'] < self::CONFIGURED_MODE_KEEP ) {
				$known = is_string( $cached['mode'] ?? null ) ? $cached['mode'] : null;
				$seen  = $cached['seen'];
			}
			if ( is_int( $cached['until'] ?? null ) && $cached['until'] > $now ) {
				return $known;
			}
		}

		$settings = $this->remote->read(
			'owasp:get-settings',
			function () use ( $zone, $timeout ) {
				return $this->normalize( $this->platform->get_settings( $zone, $timeout ) );
			}
		);

		$failed = $settings instanceof \WP_Error;
		$mode   = $failed ? $known : (string) $settings['mode'];

		set_site_transient(
			self::CONFIGURED_MODE_TRANSIENT,
			array(
				'zone'  => $zone,
				'mode'  => $mode,
				'seen'  => $failed ? $seen : $now,
				'until' => $now + ( $failed ? self::CONFIGURED_MODE_RETRY : self::CONFIGURED_MODE_TTL ),
			),
			self::CONFIGURED_MODE_KEEP
		);

		return $mode;
	}

	/**
	 * Drop the cached {@see self::configured_mode()} after a write that changed the
	 * zone's OWASP settings — {@see self::update()}, and the WAF move's push of the
	 * local settings ({@see WafHandoverService}), which reaches the panel directly.
	 */
	public function forget_configured_mode(): void {
		delete_site_transient( self::CONFIGURED_MODE_TRANSIENT );
	}

	/**
	 * The locally-stored settings, bypassing the remote branch. Public so
	 * {@see WafHandoverService} can push them to the zone that takes them over.
	 *
	 * @return array{mode: string, paranoia_level: int, anomaly_threshold: int}
	 */
	public function get_local(): array {
		return array(
			'mode'              => self::mode(),
			'paranoia_level'    => self::paranoia_level(),
			'anomaly_threshold' => self::anomaly_threshold(),
		);
	}

	/**
	 * The stored mode, unvalidated — the callers that care do their own checking
	 * ({@see \Durabl\Plugin\Service\FirewallStatusService}), and the firewall
	 * treats anything it does not recognise as `log`, which is the safe direction.
	 *
	 * Static, like the other two: {@see \Durabl\Plugin\Waf\OWASP\OWASPFirewall}
	 * reads them at `plugins_loaded`, before the container exists.
	 */
	public static function mode(): string {
		return (string) NetworkOptions::get( self::OPTION_OWASP_MODE, self::DEFAULT_MODE );
	}

	public static function paranoia_level(): int {
		return (int) NetworkOptions::get( self::OPTION_OWASP_PARANOIA_LEVEL, self::DEFAULT_PARANOIA_LEVEL );
	}

	public static function anomaly_threshold(): int {
		return (int) NetworkOptions::get( self::OPTION_OWASP_ANOMALY_THRESHOLD, self::DEFAULT_ANOMALY_THRESHOLD );
	}

	/**
	 * Autoload stated explicitly on all three: they were plain autoloaded options
	 * before the move to network scope, and the firewall reads every one of them on
	 * every front-end request — `update_site_option()`'s single-site fall-through would
	 * force `autoload = false` and drop them out of `alloptions`.
	 *
	 * @param array{mode: string, paranoia_level: int, anomaly_threshold: int} $data
	 */
	private function update_local( array $data ): void {
		self::store_local( $data );
	}

	/**
	 * Write the three local settings. Public for {@see WafLocalMirror}, which keeps
	 * them a copy of the zone's while a zone is bound.
	 *
	 * @param array{mode: string, paranoia_level: int, anomaly_threshold: int} $data
	 */
	public static function store_local( array $data ): void {
		NetworkOptions::update( self::OPTION_OWASP_MODE, $data['mode'], true );
		NetworkOptions::update( self::OPTION_OWASP_PARANOIA_LEVEL, $data['paranoia_level'], true );
		NetworkOptions::update( self::OPTION_OWASP_ANOMALY_THRESHOLD, $data['anomaly_threshold'], true );
	}

	/**
	 * Coerce the panel payload to the local wire shape/types.
	 *
	 * @param array<string, mixed> $data
	 * @return array{mode: string, paranoia_level: int, anomaly_threshold: int}
	 */
	private function normalize( array $data ): array {
		return array(
			'mode'              => (string) ( $data['mode'] ?? self::OWASP_MODE_OFF ),
			'paranoia_level'    => (int) ( $data['paranoia_level'] ?? self::DEFAULT_PARANOIA_LEVEL ),
			'anomaly_threshold' => (int) ( $data['anomaly_threshold'] ?? self::DEFAULT_ANOMALY_THRESHOLD ),
		);
	}

	/**
	 * Seeded through claim() rather than add(): this runs on every blog's activation and
	 * `wp_sitemeta` has no unique index on `site_id + meta_key`, so a bare insert would
	 * leave duplicate rows behind on a network-wide activation.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_OWASP_MODE, self::DEFAULT_MODE, true );
		NetworkOptions::claim( self::OPTION_OWASP_PARANOIA_LEVEL, self::DEFAULT_PARANOIA_LEVEL, true );
		NetworkOptions::claim( self::OPTION_OWASP_ANOMALY_THRESHOLD, self::DEFAULT_ANOMALY_THRESHOLD, true );
	}
}
