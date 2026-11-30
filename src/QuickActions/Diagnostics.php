<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubscriptionState;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Installer\AsnDatabaseInstaller;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Installer\GeoIpDatabaseInstaller;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Logging\LogsDirectory;
use Durabl\Plugin\Logging\RecentLogs;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Repository\Query\SchemaInventory;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Service\FirewallStatusService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The diagnostics report support asks for: the plugin's own state and the
 * environment it runs in, as one JSON document.
 *
 * Nothing secret and nothing about people: no keys, tokens, passwords, email
 * addresses or IP addresses. Of the plugin's own log it carries counts and the most
 * frequent messages, which {@see \Durabl\Plugin\Logging\LogSanitizer} has already
 * scrubbed. Every value is read locally — building the report calls no remote service.
 * The download also carries the plugin's settings as the settings file has them
 * ({@see SettingsTransfer::snapshot()}): no secret, nothing bound to this site, and
 * the fields an administrator writes in their own words reduced to a count or a flag
 * ({@see self::FREE_TEXT}).
 */
class Diagnostics {

	public const FORMAT = 'durabl-diagnostics';
	public const KEY    = 'download_diagnostics';

	/** PHP extensions worth knowing about when something fails. */
	private const EXTENSIONS = array( 'curl', 'openssl', 'mbstring', 'sodium', 'gmp', 'bcmath', 'intl', 'zip', 'json', 'zlib' );

	/** A cron event this late has not run when it should have. */
	private const OVERDUE_SECONDS = 600;

	/** @var ActionJournal */
	private $journal;

	/** @var SchemaInventory */
	private $schema;

	/** @var FirewallStatusService */
	private $firewall;

	/** @var ScanRunsRepository */
	private $scan_runs;

	/** @var RecentLogs */
	private $logs;

	/** @var SettingsTransfer */
	private $settings;

	/** Scan errors are cut to this many characters. */
	private const SCAN_ERROR_CHARS = 200;

	/**
	 * Settings an administrator fills in with their own words — logins, names, contact
	 * details — and what the report carries in place of each value: `count` (how many
	 * entries a list holds) or `set` (whether the field is filled in). Masking the text
	 * instead would catch an email address and miss a name or a phone number.
	 */
	private const FREE_TEXT = array(
		'login_limit' => array(
			'blocked_usernames' => 'count',
			'block_message'     => 'set',
		),
	);

	public function __construct( ActionJournal $journal, SchemaInventory $schema, FirewallStatusService $firewall, ScanRunsRepository $scan_runs, RecentLogs $logs, SettingsTransfer $settings ) {
		$this->journal   = $journal;
		$this->schema    = $schema;
		$this->firewall  = $firewall;
		$this->scan_runs = $scan_runs;
		$this->logs      = $logs;
		$this->settings  = $settings;
	}

	/**
	 * Build the report and record that it was downloaded.
	 *
	 * @return array<string, mixed>
	 */
	public function report(): array {
		$report = $this->collect();

		// The plugin's own settings as the settings file carries them: no secret and
		// nothing bound to this site. Here and not in collect(), which Site Health runs on
		// every visit and which would read every settings route each time.
		$report['settings'] = self::without_free_text( $this->settings->snapshot() );

		// Kept in an option rather than a file, and reading it unpacks the whole
		// catalogue: here and not in collect() for the same reason.
		$report['data_files']['malware_signatures'] = $this->signatures();

		$this->journal->record( self::KEY, ActionJournal::STATUS_SUCCESS, array( 'sections' => array_slice( array_keys( $report ), 2 ) ) );

		return $report;
	}

	/**
	 * The settings with every {@see self::FREE_TEXT} value replaced by a fact about it.
	 *
	 * @param array<string, mixed> $settings The settings file's groups.
	 * @return array<string, mixed>
	 */
	public static function without_free_text( array $settings ): array {
		foreach ( self::FREE_TEXT as $group => $fields ) {
			foreach ( $fields as $field => $fact ) {
				if ( ! isset( $settings[ $group ] ) || ! is_array( $settings[ $group ] ) || ! array_key_exists( $field, $settings[ $group ] ) ) {
					continue;
				}
				$value = $settings[ $group ][ $field ];

				if ( 'count' === $fact ) {
					$entries   = is_array( $value ) ? $value : explode( ',', (string) $value );
					$non_empty = static function ( string $entry ): bool {
						return '' !== $entry;
					};
					$value     = array( 'count' => count( array_filter( array_map( 'trim', array_map( 'strval', $entries ) ), $non_empty ) ) );
				} else {
					$value = array( 'set' => '' !== trim( (string) $value ) );
				}

				$settings[ $group ][ $field ] = $value;
			}
		}

		return $settings;
	}

	/**
	 * The report without recording it — what Site Health shows on every visit.
	 *
	 * @return array<string, mixed>
	 */
	public function collect(): array {
		return array(
			'format'       => self::FORMAT,
			'generated_at' => gmdate( 'c' ),
			'plugin'       => $this->plugin(),
			'connection'   => $this->connection(),
			'protection'   => $this->protection(),
			'heartbeat'    => Heartbeat::last_attempt(),
			'scan'         => $this->scan(),
			'recent_logs'  => $this->logs->summary(),
			'filesystem'   => $this->filesystem(),
			'data_files'   => $this->data_files(),
			'ip_detection' => $this->ip_detection(),
			'wordpress'    => $this->wordpress(),
			'server'       => $this->server(),
			'database'     => $this->database(),
			'theme'        => $this->theme(),
			'plugins'      => $this->plugins(),
			'environment'  => $this->environment(),
			'cron'         => $this->cron(),
		);
	}

	/**
	 * The plugin's version and schema.
	 *
	 * @return array<string, mixed>
	 */
	private function plugin(): array {
		return array(
			'version'        => DURABL_PLUGIN_VERSION,
			'schema_version' => (int) NetworkOptions::get( Migrator::OPTION_SCHEMA_VERSION, 0 ),
			'missing_tables' => $this->schema->missing_tables(),
			'tables'         => $this->schema->sizes(),
		);
	}

	/**
	 * The account, domain and subscription, without any credential.
	 *
	 * @return array<string, mixed>
	 */
	private function connection(): array {
		$status       = TrafficmindService::status();
		$domain       = DomainState::installation_fields();
		$subscription = SubscriptionState::subscription();

		return array(
			'state'                    => $status['state'],
			'connected'                => $status['connected'],
			'domain_linked'            => $status['domain_linked'],
			'last_sync'                => $status['last_sync'],
			'sync_age'                 => $status['sync_age'],
			'domain_binding'           => $domain['domain_binding'],
			'domain_assignment_status' => $domain['domain_assignment_status'],
			'features'                 => FeaturesState::features(),
			'subscription_status'      => $subscription['status'] ?? null,
			'subscription_live'        => $subscription['is_live'] ?? null,
		);
	}

	/**
	 * Where protection runs, and what Live Traffic records.
	 *
	 * @return array<string, mixed>
	 */
	private function protection(): array {
		return array_merge(
			$this->firewall->protection(),
			array( 'live_traffic_logging' => LiveTrafficSettingsService::logging_mode() )
		);
	}

	/**
	 * Whether the plugin can write where it needs to. Folders are named, never given
	 * as server paths.
	 *
	 * @return array<string, mixed>
	 */
	private function filesystem(): array {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$uploads = wp_upload_dir( null, false );

		$storage = PrivateStorage::root();
		$logs    = LogsDirectory::stored_root();

		return array(
			'private_storage'         => $this->folder( $storage ),
			// The tree's own folders, named — the logs folder's real name is kept out on purpose.
			'private_storage_folders' => array(
				'logs'             => null === $logs ? null : $this->folder( $logs ),
				'geoip'            => $this->folder( $storage . '/' . GeoIpDatabaseInstaller::DIRECTORY ),
				'blacklist_ip'     => $this->folder( $storage . '/' . IpBlacklistInstaller::DIRECTORY ),
				'domain_blocklist' => $this->folder( $storage . '/' . DomainBlocklistInstaller::DIRECTORY ),
				'cdn'              => $this->folder( $storage . '/cdn' ),
			),
			'wp_content'              => $this->folder( WP_CONTENT_DIR ),
			'uploads'                 => $this->folder( (string) ( $uploads['basedir'] ?? '' ) ),
			'plugins'                 => $this->folder( WP_PLUGIN_DIR ),
			// What Reinstall plugins and Reinstall WordPress core need.
			'direct_access'           => 'direct' === get_filesystem_method(),
		);
	}

	/**
	 * Whether a folder exists and can be written to, whether PHP owns it, and — when it
	 * is missing — whether it could be created.
	 *
	 * @return array<string, bool|null>
	 */
	private function folder( string $path ): array {
		$exists = '' !== $path && is_dir( $path );

		$folder = array(
			'exists'        => $exists,
			'writable'      => $exists && wp_is_writable( $path ),
			// A folder another user owns (a WP-CLI run as root) is the usual reason it is not writable.
			'owner_matches' => $exists ? $this->owned_by_php( $path ) : null,
		);
		if ( ! $exists ) {
			$parent               = dirname( $path );
			$folder['can_create'] = '' !== $path && is_dir( $parent ) && wp_is_writable( $parent );
		}

		return $folder;
	}

	/** Whether PHP runs as the folder's owner; `null` where that cannot be told (no POSIX). */
	private function owned_by_php( string $path ): ?bool {
		if ( ! function_exists( 'posix_geteuid' ) ) {
			return null;
		}
		$owner = @fileowner( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return false === $owner ? null : posix_geteuid() === $owner;
	}

	/**
	 * The data files the plugin downloads, and how old each copy is.
	 *
	 * @return array<string, mixed>
	 */
	private function data_files(): array {
		$storage = PrivateStorage::root() . '/';
		$files   = array(
			'geoip_country'    => GeoIpDatabaseInstaller::DIRECTORY . '/' . GeoIpDatabaseInstaller::FILENAME,
			'geoip_asn'        => AsnDatabaseInstaller::DIRECTORY . '/' . AsnDatabaseInstaller::FILENAME,
			'ip_blacklist_v4'  => IpBlacklistInstaller::DIRECTORY . '/' . IpBlacklistInstaller::FILENAME_V4,
			'ip_blacklist_v6'  => IpBlacklistInstaller::DIRECTORY . '/' . IpBlacklistInstaller::FILENAME_V6,
			'domain_blocklist' => DomainBlocklistInstaller::DIRECTORY . '/' . DomainBlocklistInstaller::FILENAME,
		);

		$report = array();
		foreach ( $files as $key => $relative ) {
			$path           = $storage . $relative;
			$modified       = is_file( $path ) ? (int) @filemtime( $path ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$report[ $key ] = 0 === $modified ? null : array(
				'size'       => (int) @filesize( $path ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				'updated_at' => gmdate( 'c', $modified ),
				'age_days'   => (int) floor( ( time() - $modified ) / DAY_IN_SECONDS ),
			);
		}

		return $report;
	}

	/**
	 * The age of the malware signature cache, null when it was never downloaded.
	 *
	 * @return array<string, mixed>|null
	 */
	private function signatures(): ?array {
		$signatures = NetworkOptions::get( MalwareSignaturesProvider::OPTION_CACHE, array() );
		$fetched    = is_array( $signatures ) ? (int) ( $signatures['fetched_at'] ?? 0 ) : 0;

		return 0 === $fetched ? null : array(
			'version'    => (string) ( $signatures['version'] ?? '' ),
			'count'      => count( (array) ( $signatures['signatures'] ?? array() ) ),
			'updated_at' => gmdate( 'c', $fetched ),
			'age_days'   => (int) floor( ( time() - $fetched ) / DAY_IN_SECONDS ),
		);
	}

	/**
	 * Whether a scan is running, and how the last closed one ended.
	 *
	 * @return array<string, mixed>
	 */
	private function scan(): array {
		$run = $this->scan_runs->latest_closed();

		return array(
			'running'  => $this->scan_runs->has_active_run(),
			'last_run' => null === $run ? null : array(
				'status'      => $run->status,
				'started_at'  => $run->started_at,
				'finished_at' => $run->finished_at,
				'duration'    => $run->duration,
				'issues'      => array(
					'critical' => $run->count_critical,
					'high'     => $run->count_high,
					'medium'   => $run->count_medium,
					'low'      => $run->count_low,
				),
				'error'       => null === $run->error ? null : mb_substr( RecentLogs::scrub( $run->error ), 0, self::SCAN_ERROR_CHARS ),
			),
		);
	}

	/**
	 * How the visitor's address is read: the chosen source and which proxy headers this
	 * request carried. Never an address itself — the administrator's is the only one here.
	 *
	 * @return array<string, mixed>
	 */
	private function ip_detection(): array {
		$headers = array();
		foreach ( IpResolver::FORWARDING_HEADERS as $header ) {
			$headers[ $header ] = isset( $_SERVER[ $header ] );
		}

		return array(
			'method'          => (string) NetworkOptions::get( IpResolver::OPTION_HOW_GET_IPS, IpResolver::METHOD_AUTO ),
			'recommended'     => (string) NetworkOptions::get( IpResolver::OPTION_RECOMMENDATION, '' ),
			'trusted_preset'  => (string) NetworkOptions::get( IpResolver::OPTION_TRUSTED_PRESET, '' ),
			'trusted_proxies' => count( IpUtil::parse_proxy_list( (string) NetworkOptions::get( IpResolver::OPTION_TRUSTED, '' ) ) ),
			'headers_present' => $headers,
		);
	}

	/**
	 * WordPress and its configuration constants.
	 *
	 * @return array<string, mixed>
	 */
	private function wordpress(): array {
		return array(
			'version'           => get_bloginfo( 'version' ),
			'home'              => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'multisite'         => Scope::network_installation(),
			'subdomain_install' => Scope::network_installation() && is_subdomain_install(),
			'sites'             => Scope::network_installation() ? (int) get_blog_count() : 1,
			'locale'            => get_locale(),
			'timezone'          => (string) get_option( 'timezone_string' ),
			'permalinks'        => '' !== (string) get_option( 'permalink_structure' ),
			'https'             => is_ssl(),
			'external_cache'    => (bool) wp_using_ext_object_cache(),
			'wp_debug'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_cron_disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'wp_memory_limit'   => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'automatic_updater' => ! ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ),
		);
	}

	/**
	 * PHP and the web server.
	 *
	 * @return array<string, mixed>
	 */
	private function server(): array {
		$extensions = array();
		foreach ( self::EXTENSIONS as $name ) {
			$extensions[ $name ] = extension_loaded( $name );
		}

		return array(
			'php_version'         => PHP_VERSION,
			'php_sapi'            => PHP_SAPI,
			'os'                  => PHP_OS,
			'software'            => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'memory_limit'        => (string) ini_get( 'memory_limit' ),
			'max_execution_time'  => (int) ini_get( 'max_execution_time' ),
			'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
			'post_max_size'       => (string) ini_get( 'post_max_size' ),
			'extensions'          => $extensions,
		);
	}

	/**
	 * The database server.
	 *
	 * @return array<string, mixed>
	 */
	private function database(): array {
		global $wpdb;

		return array(
			'version' => (string) $wpdb->db_version(),
			'charset' => (string) $wpdb->charset,
			'collate' => (string) $wpdb->collate,
		);
	}

	/**
	 * The active theme.
	 *
	 * @return array<string, mixed>
	 */
	private function theme(): array {
		$theme  = wp_get_theme();
		$parent = $theme->parent();

		return array(
			'name'    => (string) $theme->get( 'Name' ),
			'version' => (string) $theme->get( 'Version' ),
			'parent'  => false !== $parent ? (string) $parent->get( 'Name' ) : null,
		);
	}

	/**
	 * Active plugins of this site and of the network, by file.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = (array) get_option( 'active_plugins', array() );
		if ( Scope::network_installation() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$installed = get_plugins();
		$plugins   = array();
		foreach ( array_unique( $active ) as $file ) {
			$plugins[] = array(
				'file'    => (string) $file,
				'name'    => (string) ( $installed[ $file ]['Name'] ?? '' ),
				'version' => (string) ( $installed[ $file ]['Version'] ?? '' ),
			);
		}

		return $plugins;
	}

	/**
	 * What else shapes a request: drop-ins (object cache, page cache) and must-use plugins.
	 *
	 * @return array<string, mixed>
	 */
	private function environment(): array {
		if ( ! function_exists( 'get_dropins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$mu_plugins = array();
		foreach ( get_mu_plugins() as $file => $data ) {
			$mu_plugins[] = array(
				'file'    => (string) $file,
				'name'    => (string) ( $data['Name'] ?? '' ),
				'version' => (string) ( $data['Version'] ?? '' ),
			);
		}

		return array(
			'drop_ins'   => array_keys( get_dropins() ),
			'mu_plugins' => $mu_plugins,
		);
	}

	/**
	 * The plugin's cron events on this site: when each runs next, and whether it is late.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function cron(): array {
		$cron   = _get_cron_array();
		$events = array();
		$now    = time();

		foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( array_keys( $hooks ) as $hook ) {
				if ( ! is_string( $hook ) || ! Str::starts_with( $hook, DURABL_PREFIX ) || isset( $events[ $hook ] ) ) {
					continue;
				}
				$events[ $hook ] = array(
					'next_run' => gmdate( 'c', (int) $timestamp ),
					'overdue'  => (int) $timestamp < $now - self::OVERDUE_SECONDS,
				);
			}
		}
		ksort( $events );

		return $events;
	}
}
