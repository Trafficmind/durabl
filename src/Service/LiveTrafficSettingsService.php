<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\Tools\StaticProxyProbe;

defined( 'ABSPATH' ) || exit;

/**
 * The Live Traffic settings screen — a network administrator's screen, whole.
 *
 * Its fields describe the shared `request_logs` table and minimal Crawl Control inputs: what is written
 * (the logging mode and collection switch; the ignore rules are {@see IgnoreRulesService}'s), how much
 * is kept (the row budget and the age limit) and the static-file prefix the server has to route for it. None of that is a
 * single blog's to decide once the table is shared, so the route requires
 * `manage_network_options` for reads as well as writes and this class holds no capability
 * check of its own — see {@see \Durabl\Plugin\Api\LiveTrafficSettingsController}.
 *
 * The blog's own view of the log — the Live Traffic listing — is a different surface
 * (`RequestLogsController`) and stays site-scoped: the rows belong to the blog that wrote
 * them, and reading your own traffic needs no network capability.
 */
class LiveTrafficSettingsService {

	/** @var StaticProxyProbe */
	private $probe;

	public function __construct( StaticProxyProbe $probe ) {
		$this->probe = $probe;
	}

	// Options keys. **All network-scoped** — read and written through {@see NetworkOptions},
	// never `get_option()`: they describe shared logging and measurement policies; a per-blog copy is a
	// value nothing honours. See the class docblock; the request-path readers below are what
	// keeps that decision out of the consumers.
	public const OPTION_CRAWL_COLLECTION = 'durabl_crawl_collection_enabled';
	public const OPTION_LOGGING_MODE     = 'durabl_live_traffic_logging_mode';
	public const OPTION_MAX_ROWS         = 'durabl_live_traffic_max_rows';
	public const OPTION_MAX_AGE_DAYS     = 'durabl_live_traffic_max_age_days';
	public const OPTION_ANONYMIZE_IP     = 'durabl_live_traffic_anonymize_ip';
	public const OPTION_EXCLUDE_PERSONAL = 'durabl_live_traffic_exclude_personal_data';
	public const OPTION_LOG_ADMIN        = 'durabl_live_traffic_log_admin';
	// wp-cron.php hits from this machine; on by default, they are our own housekeeping.
	public const OPTION_IGNORE_LOCAL_CRON = 'durabl_live_traffic_ignore_local_cron';
	// Requests of signed-in administrators, editors and authors.
	public const OPTION_IGNORE_PUBLISHERS = 'durabl_live_traffic_ignore_publishers';

	// Mode values
	public const MODE_SECURITY_ONLY = 'security_only';
	public const MODE_ALL_TRAFFIC   = 'all_traffic';

	// Defaults
	public const CRAWL_COLLECTION_DEFAULT  = true;
	public const LOGGING_MODE_DEFAULT      = self::MODE_ALL_TRAFFIC;
	public const ANONYMIZE_IP_DEFAULT      = false;
	public const EXCLUDE_PERSONAL_DEFAULT  = false;
	public const LOG_ADMIN_DEFAULT         = true;
	public const IGNORE_LOCAL_CRON_DEFAULT = true;
	public const IGNORE_PUBLISHERS_DEFAULT = false;

	// Bounds
	public const MAX_ROWS_MIN     = 1;
	public const MAX_ROWS_MAX     = 1000000;
	public const MAX_ROWS_DEFAULT = 20000;
	// The default before it was raised: the admin screens alone filled it within a working day.
	private const MAX_ROWS_LEGACY_DEFAULT = 2000;
	// Marks the one-time raise of the legacy default as done, so a later choice of that value stays.
	private const OPTION_MAX_ROWS_RAISED = 'durabl_live_traffic_max_rows_raised';

	public const MAX_AGE_DAYS_MIN     = 1;
	public const MAX_AGE_DAYS_MAX     = 30;
	public const MAX_AGE_DAYS_DEFAULT = 30;

	/**
	 * Seed every default, once per network.
	 *
	 * Through `claim()` rather than `add()` throughout: activation runs on every blog and
	 * `wp_sitemeta` has no unique index on `site_id + meta_key`, so a bare insert lets two
	 * first-touch requests both write. Autoloaded, because all but the two retention values
	 * are read on the request path — on single-site that is the plain autoloaded option
	 * these keys always were, and on a network the bulk prime covers them
	 * ({@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}).
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_CRAWL_COLLECTION, (int) self::CRAWL_COLLECTION_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_LOGGING_MODE, self::LOGGING_MODE_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_MAX_ROWS, self::MAX_ROWS_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_MAX_AGE_DAYS, self::MAX_AGE_DAYS_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_ANONYMIZE_IP, (int) self::ANONYMIZE_IP_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_EXCLUDE_PERSONAL, (int) self::EXCLUDE_PERSONAL_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_LOG_ADMIN, (int) self::LOG_ADMIN_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_IGNORE_LOCAL_CRON, (int) self::IGNORE_LOCAL_CRON_DEFAULT, true );
		NetworkOptions::claim( self::OPTION_IGNORE_PUBLISHERS, (int) self::IGNORE_PUBLISHERS_DEFAULT, true );
		// The static-asset proxy is one switch on this screen, but the option is
		// owned by the class that reads it on the request path.
		StaticAssetProxy::create_defaults();
	}

	/**
	 * Raise the entry limit, once, for an install that still holds the old default (the
	 * default changed from 2000 to 20000).
	 *
	 * The model: the first call on a network claims the marker and decides. A stored
	 * value of exactly 2000 at that moment is the old default and becomes 20000; any
	 * other value, or no value, stays as it is. Every later call finds the marker and
	 * changes nothing, so a value of 2000 chosen after it is the administrator's and is
	 * kept. Called from both places where this build first runs on a network:
	 * {@see \Durabl\Plugin\Lifecycle\Activator::run()} before provisioning, and
	 * {@see \Durabl\Plugin\Lifecycle\Upgrader}'s network half on every release. On a fresh
	 * install the activation therefore claims the marker before the new default is
	 * seeded, and an install reactivated on this build is raised on that activation,
	 * which stamps the version and so skips the update's network half.
	 *
	 * The marker goes through {@see NetworkOptions::claim()}: activation is not
	 * serialised, and a bare insert would let two first requests both decide.
	 */
	public static function raise_legacy_max_rows(): void {
		if ( ! NetworkOptions::claim( self::OPTION_MAX_ROWS_RAISED, 1, false )['claimed'] ) {
			return;
		}

		NetworkOptions::unprime( self::OPTION_MAX_ROWS );
		if ( self::MAX_ROWS_LEGACY_DEFAULT === (int) NetworkOptions::get( self::OPTION_MAX_ROWS, 0 ) ) {
			NetworkOptions::update( self::OPTION_MAX_ROWS, self::MAX_ROWS_DEFAULT, true );
		}
	}

	/**
	 * The Live Traffic settings screen's values.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		return array(
			'crawl_collection_enabled'          => self::crawl_collection_enabled(),
			'logging_mode'                      => self::logging_mode(),
			'max_rows'                          => self::max_rows(),
			'max_age_days'                      => self::max_age_days(),
			'anonymize_ip'                      => self::anonymize_ip(),
			'exclude_personal_data'             => self::exclude_personal_data(),
			'log_admin_requests'                => self::log_admin_requests(),
			'ignore_local_cron'                 => self::ignore_local_cron(),
			'ignore_publishers'                 => self::ignore_publishers(),
			// Same name as the option and the class behind it, so a value on the wire
			// can be traced to `durabl_static_proxy_enabled` by eye.
			'static_proxy_enabled'              => StaticAssetProxy::is_enabled(),
			// The same feature for wp-admin, on its own switch — see the constant's
			// docblock for why the two surfaces are not one flag.
			'static_proxy_admin_enabled'        => StaticAssetProxy::is_admin_enabled(),
			// Read-only: not a setting but the URL *shape* the plugin picked for this
			// server. The screen reports it, `update()` does not accept it.
			'static_proxy_compat_suffix'        => StaticAssetProxy::is_compat_suffix_enabled(),
			// Read-only server family hint. It sets the warning's wording and emphasis
			// on the screen, where both variants explain limits of local inspection.
			'static_proxy_access_rules_visible' => StaticAssetProxy::access_rules_visible(),
		);
	}

	/**
	 * Saves the whole screen, and — when this save switches the static-file feature on —
	 * proves the prefix works before letting it stand.
	 *
	 * @param array<string, mixed> $data
	 * @return array{ok:bool,compat_suffix:bool}|null Null when nothing needed proving.
	 */
	public function update( array $data ): ?array {
		if ( null !== ( $data['crawl_collection_enabled'] ?? null ) ) {
			NetworkOptions::update( self::OPTION_CRAWL_COLLECTION, (bool) $data['crawl_collection_enabled'], true );
		}
		NetworkOptions::update( self::OPTION_LOGGING_MODE, self::normalize_mode( (string) $data['logging_mode'] ), true );
		// No capability check here any more: the route itself is network-scoped
		// ({@see \Durabl\Plugin\Api\LiveTrafficSettingsController}), so anyone who
		// reaches this method may write installation state. A second check in the service
		// would only be able to disagree with the first.
		NetworkOptions::update(
			self::OPTION_MAX_ROWS,
			max( self::MAX_ROWS_MIN, min( self::MAX_ROWS_MAX, (int) $data['max_rows'] ) ),
			true
		);
		NetworkOptions::update(
			self::OPTION_MAX_AGE_DAYS,
			max( self::MAX_AGE_DAYS_MIN, min( self::MAX_AGE_DAYS_MAX, (int) $data['max_age_days'] ) ),
			true
		);

		// Null means the field was not sent at all — leave the switch alone, which also
		// protects a default-on switch from a client that never rendered it.
		$switches = array(
			'anonymize_ip'          => self::OPTION_ANONYMIZE_IP,
			'exclude_personal_data' => self::OPTION_EXCLUDE_PERSONAL,
			'log_admin_requests'    => self::OPTION_LOG_ADMIN,
			'ignore_local_cron'     => self::OPTION_IGNORE_LOCAL_CRON,
			'ignore_publishers'     => self::OPTION_IGNORE_PUBLISHERS,
		);
		foreach ( $switches as $field => $option ) {
			if ( null !== ( $data[ $field ] ?? null ) ) {
				NetworkOptions::update( $option, (bool) $data[ $field ] ? 1 : 0, true );
			}
		}

		return $this->apply_static_proxy_switches( $data );
	}

	/**
	 * Writes the two static-file switches, and proves the prefix works before letting the
	 * feature come on. Null for either means the field was not sent — leave it alone.
	 *
	 * The order is forced: `WafKernel::register()` hooks {@see StaticAssetProxy::inspect()}
	 * only while a surface is on, so a probe fired before the option is written would 404
	 * on every server. Hence persist first, roll back on a negative answer.
	 *
	 * Only a **turn-on from nothing** is probed: the server routes the prefix or it does
	 * not, regardless of which pages emit it, and switching off needs no permission.
	 *
	 * @param array<string, mixed> $data
	 * @return array{ok:bool,compat_suffix:bool}|null Null when nothing needed proving.
	 */
	private function apply_static_proxy_switches( array $data ): ?array {
		$enabled       = $data['static_proxy_enabled'] ?? null;
		$admin_enabled = $data['static_proxy_admin_enabled'] ?? null;

		if ( null === $enabled && null === $admin_enabled ) {
			return null;
		}

		$was_enabled       = StaticAssetProxy::is_enabled();
		$was_admin_enabled = StaticAssetProxy::is_admin_enabled();

		if ( null !== $enabled ) {
			StaticAssetProxy::set_enabled( (bool) $enabled );
		}

		if ( null !== $admin_enabled ) {
			StaticAssetProxy::set_admin_enabled( (bool) $admin_enabled );
		}

		if ( $was_enabled || $was_admin_enabled || ! StaticAssetProxy::is_enabled_anywhere() ) {
			return null;
		}

		// Nothing to prove while the domain is served through the Trafficmind edge:
		// `WafKernel::register()` hooks no handler there, so the probe would refuse the
		// switch over the plugin's own decision. It stands as saved and takes effect if
		// the domain stops being proxied.
		if ( AccessGate::domain_proxied() ) {
			return null;
		}

		$check = $this->probe->calibrate();

		if ( ! $check['ok'] ) {
			StaticAssetProxy::set_enabled( $was_enabled );
			StaticAssetProxy::set_admin_enabled( $was_admin_enabled );
		}

		return $check;
	}

	/**
	 * Effective row cap for the shared request log, clamped to the accepted range.
	 *
	 * Static and clamping here rather than at each caller: the cron callbacks that
	 * enforce retention have no container, and a stored value out of range (an older
	 * build, a hand-edited row) must mean the same thing to the trim as to the form.
	 */
	public static function max_rows(): int {
		return max(
			self::MAX_ROWS_MIN,
			min( self::MAX_ROWS_MAX, (int) NetworkOptions::get( self::OPTION_MAX_ROWS, self::MAX_ROWS_DEFAULT ) )
		);
	}

	/** Effective age limit in days, clamped — see {@see self::max_rows()}. */
	public static function max_age_days(): int {
		return max(
			self::MAX_AGE_DAYS_MIN,
			min( self::MAX_AGE_DAYS_MAX, (int) NetworkOptions::get( self::OPTION_MAX_AGE_DAYS, self::MAX_AGE_DAYS_DEFAULT ) )
		);
	}

	/** Local server measurements, independent of browser RUM consent and full-log mode. */
	public static function crawl_collection_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_CRAWL_COLLECTION, self::CRAWL_COLLECTION_DEFAULT );
	}

	/**
	 * Whether the log holds every request. Under `security_only` an ordinary request is
	 * not written, so a total of all traffic counted from the log is incomplete.
	 */
	public static function logs_all_traffic(): bool {
		return self::MODE_ALL_TRAFFIC === self::logging_mode();
	}

	/**
	 * What the shared log records, read straight from network scope.
	 *
	 * These exist so the request path never names
	 * an option key of its own: `RequestRecorder` decides what to skip by asking here, and
	 * which scope the value lives in stays this class's business. Static for the same reason
	 * {@see self::max_rows()} is — the recorder and the crons have no container.
	 */
	public static function logging_mode(): string {
		return self::normalize_mode( (string) NetworkOptions::get( self::OPTION_LOGGING_MODE, self::LOGGING_MODE_DEFAULT ) );
	}

	/** Whether the log stores visitor addresses without their host part. */
	public static function anonymize_ip(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ANONYMIZE_IP, self::ANONYMIZE_IP_DEFAULT );
	}

	/** Whether the referer and query string of signed-out visitors are left out. */
	public static function exclude_personal_data(): bool {
		return (bool) NetworkOptions::get( self::OPTION_EXCLUDE_PERSONAL, self::EXCLUDE_PERSONAL_DEFAULT );
	}

	/** Whether ordinary wp-admin requests are logged. */
	public static function log_admin_requests(): bool {
		return (bool) NetworkOptions::get( self::OPTION_LOG_ADMIN, self::LOG_ADMIN_DEFAULT );
	}

	/** Whether wp-cron.php hits opened from this machine are kept out of the log. */
	public static function ignore_local_cron(): bool {
		return (bool) NetworkOptions::get( self::OPTION_IGNORE_LOCAL_CRON, self::IGNORE_LOCAL_CRON_DEFAULT );
	}

	/** Whether requests of signed-in administrators, editors and authors are kept out of the log. */
	public static function ignore_publishers(): bool {
		return (bool) NetworkOptions::get( self::OPTION_IGNORE_PUBLISHERS, self::IGNORE_PUBLISHERS_DEFAULT );
	}

	public static function normalize_mode( string $mode ): string {
		return self::MODE_ALL_TRAFFIC === $mode ? self::MODE_ALL_TRAFFIC : self::MODE_SECURITY_ONLY;
	}
}
