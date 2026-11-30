<?php

namespace Durabl\Plugin\Tools\SiteInformation;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\LogsDirectory;
use Durabl\Plugin\Logging\RecentLogs;
use Durabl\Plugin\Repository\Query\SchemaInventory;
use Durabl\Plugin\Scanner\PreloadedFiles;
use Durabl\Plugin\Service\DatabaseStorageService;
use Durabl\Plugin\Service\FirewallStatusService;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Waf\FirewallOverride;
use Durabl\Plugin\Tools\Database\BackupStore;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Site Information: the server, database, WordPress and PHP details a support
 * request needs, read locally like the diagnostics report ({@see \Durabl\Plugin\QuickActions\Diagnostics}).
 *
 * Nothing secret and nothing about people: no password, key, token, address or log line.
 * The one action it offers, phpinfo() (`server.phpinfo_allowed`), is for the network
 * administrator alone and is not part of the text the screen copies. The database's size is the last stored measurement,
 * so a visit runs no `information_schema` query.
 */
class SiteInformation {

	/** What the plugin needs on its database; migrations create, alter and drop tables and indexes. */
	private const PRIVILEGES = array( 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX' );

	/** What an address is replaced with in the masked report. */
	public const MASK = '***';

	/**
	 * The wp-config.php constants that name hosts of the server's own network: the proxy
	 * and the hosts let past WP_HTTP_BLOCK_EXTERNAL, which can be internal ones.
	 */
	private const HOST_CONSTANTS = array( 'WP_PROXY_HOST', 'WP_ACCESSIBLE_HOSTS' );

	/** Accounts web servers and PHP run as by default; they say nothing about the site. */
	private const SERVICE_ACCOUNTS = array( 'www-data', 'apache', 'nginx', 'http', 'httpd', 'nobody', 'daemon', 'www' );

	/**
	 * The constants {@see WpConfigConstants} lists whose values can be server paths. A string
	 * value of one is shortened; any other value is kept. `WP_DEBUG_LOG` is a boolean or,
	 * from WordPress 5.1, the path of the log file. The others hold no server path: URLs,
	 * cookie paths, hosts, table names, numbers and switches.
	 */
	private const PATH_CONSTANTS = array( 'WP_DEBUG_LOG', 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WP_LANG_DIR', 'UPLOADS', 'TEMPLATEPATH', 'STYLESHEETPATH' );

	/** The hooks whose callbacks can refuse a sign-in. */
	private const SIGNIN_HOOKS = array( 'authenticate', 'wp_authenticate_user' );

	/** Characters of a forwarding header shown. */
	private const HEADER_CHARS = 200;

	/** A cron event this late is overdue, as in the diagnostics report. */
	private const CRON_OVERDUE_SECONDS = 600;

	/** @var DatabaseStorageService */
	private $storage;

	/** @var SchemaInventory */
	private $schema;

	/** @var ConnectionTest */
	private $connection;

	/** @var BackupStore */
	private $backups;

	/** @var FirewallStatusService */
	private $firewall;

	/** @var RecentLogs */
	private $logs;

	public function __construct( DatabaseStorageService $storage, SchemaInventory $schema, ConnectionTest $connection, BackupStore $backups, FirewallStatusService $firewall, RecentLogs $logs ) {
		$this->storage    = $storage;
		$this->schema     = $schema;
		$this->connection = $connection;
		$this->backups    = $backups;
		$this->firewall   = $firewall;
		$this->logs       = $logs;
	}

	/**
	 * The report, collected now.
	 *
	 * @return array<string, mixed>
	 */
	public function collect(): array {
		$cron = self::cron();

		return array(
			'collected_at'       => gmdate( 'c' ),
			'durabl'             => self::durabl( $cron ),
			'server'             => $this->server(),
			'database'           => $this->database(),
			'wordpress'          => $this->wordpress(),
			'extensions'         => $this->extensions(),
			'plugins'            => self::plugins(),
			'mu_plugins'         => self::mu_plugins(),
			'dropins'            => self::dropins(),
			'themes'             => self::themes(),
			'cron'               => $cron,
			'client_ip'          => self::client_ip(),
			'file_access'        => self::file_access(),
			'signin_hooks'       => self::signin_hooks(),
			'firewall'           => $this->firewall(),
			'logs'               => $this->logs->stored_files(),
			'connectivity'       => self::connectivity(),
			'connection_targets' => $this->connection->targets(),
		);
	}

	/**
	 * The report as it may leave the site, copied or downloaded for support: addresses
	 * replaced with {@see self::MASK}, server paths shortened to `~/` under ABSPATH and to
	 * their last part elsewhere.
	 *
	 * @param array<string, mixed> $report {@see self::collect()}
	 * @param string|null          $root   The folder paths are shortened against, ABSPATH by default.
	 * @return array<string, mixed>
	 */
	public static function masked( array $report, ?string $root = null ): array {
		$root = trailingslashit( wp_normalize_path( null !== $root ? $root : ABSPATH ) );

		$report['client_ip']['detected'] = self::MASK;
		foreach ( $report['client_ip']['headers'] as $key => $value ) {
			if ( null !== $value ) {
				$report['client_ip']['headers'][ $key ] = self::MASK;
			}
		}

		// A web server's own account is kept; any other one names the hosting account.
		$owner = $report['server']['process_owner'] ?? null;
		if ( null !== $owner && ! in_array( $owner, self::SERVICE_ACCOUNTS, true ) ) {
			$report['server']['process_owner'] = self::MASK;
		}

		if ( null !== $report['connectivity']['internal_ip'] ) {
			$report['connectivity']['internal_ip'] = self::MASK;
		}

		foreach ( array( 'abspath', 'content_dir', 'plugin_dir' ) as $key ) {
			$report['wordpress'][ $key ] = self::short_path( $report['wordpress'][ $key ], $root );
		}
		foreach ( $report['file_access'] as $index => $file ) {
			$report['file_access'][ $index ]['path'] = self::short_path( $file['path'], $root );
		}

		if ( null !== $report['firewall']['log_folder'] ) {
			// The logs folder's random name is what keeps its files from being guessed.
			$folder                           = (string) preg_replace( '/logs-[0-9a-f]+$/', 'logs-' . self::MASK, (string) $report['firewall']['log_folder'] );
			$report['firewall']['log_folder'] = self::short_path( $folder, $root );
		}
		foreach ( $report['firewall']['auto_prepend'] as $index => $prepend ) {
			if ( null !== $prepend['value'] ) {
				$report['firewall']['auto_prepend'][ $index ]['value'] = self::short_path( $prepend['value'], $root );
			}
		}

		foreach ( $report['wordpress']['constants']['groups'] as $group => $section ) {
			foreach ( $section['constants'] as $index => $constant ) {
				if ( ! is_string( $constant['value'] ) ) {
					continue;
				}
				if ( in_array( $constant['name'], self::HOST_CONSTANTS, true ) ) {
					$report['wordpress']['constants']['groups'][ $group ]['constants'][ $index ]['value'] = self::MASK;
				} elseif ( in_array( $constant['name'], self::PATH_CONSTANTS, true ) ) {
					$report['wordpress']['constants']['groups'][ $group ]['constants'][ $index ]['value'] = self::short_path( $constant['value'], $root );
				}
			}
		}

		return $report;
	}

	/**
	 * A server path without the part that tells where the site lives on the server.
	 * A relative path, such as `UPLOADS`, says nothing about that and is kept.
	 *
	 * @param string $root A normalized folder with a trailing slash.
	 */
	private static function short_path( string $path, string $root ): string {
		if ( ! path_is_absolute( $path ) ) {
			return $path;
		}

		$path = wp_normalize_path( $path );
		if ( 0 === strpos( trailingslashit( $path ), $root ) ) {
			return '~/' . ltrim( (string) substr( $path, strlen( $root ) ), '/' );
		}

		return '.../' . basename( $path );
	}

	/**
	 * The plugin itself: its version, its threat data, its cron events and whether its
	 * settings can be saved.
	 *
	 * @param array<int, array<string, mixed>> $cron {@see self::cron()}
	 * @return array<string, mixed>
	 */
	private static function durabl( array $cron ): array {
		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && isset( $updates->response[ DURABL_PLUGIN_BASENAME ] ) ? $updates->response[ DURABL_PLUGIN_BASENAME ] : null;
		$threat  = FirewallStatusService::threat_intel_times( FirewallStatusService::ip_blacklist_state() );

		$events = 0;
		foreach ( $cron as $event ) {
			if ( 0 === strpos( $event['hook'], DURABL_PREFIX ) ) {
				++$events;
			}
		}

		return array(
			'version'                      => DURABL_PLUGIN_VERSION,
			// Null when WordPress offers no newer version, or has not checked yet (`update_checked`).
			'latest_version'               => is_object( $offer ) && isset( $offer->new_version ) ? (string) $offer->new_version : null,
			'update_checked'               => is_object( $updates ) && isset( $updates->checked ),
			'threat_data_updated_at'       => $threat['threat_intel_updated_at'],
			'threat_data_next_update_at'   => $threat['threat_intel_next_update_at'],
			'cron_events'                  => $events,
			'settings_writable'            => self::settings_round_trip( 'probe' ),
			'serialized_settings_writable' => self::settings_round_trip( array( 'probe' => true ) ),
		);
	}

	/**
	 * Whether a value saved where Durabl keeps its settings comes back from the database.
	 * The probe is removed again; its name is random, so two visits never read each other's.
	 *
	 * @param mixed $value
	 */
	private static function settings_round_trip( $value ): bool {
		$key     = DURABL_PREFIX . 'site_info_probe_' . wp_generate_password( 8, false );
		$written = NetworkOptions::put( $key, $value, false );
		// Read the database, not the object cache.
		NetworkOptions::flush_cache( $key );
		$read = NetworkOptions::get( $key, null );
		NetworkOptions::delete( $key );

		return $written && $read === $value;
	}

	/**
	 * The web server, PHP and the clock.
	 *
	 * @return array<string, mixed>
	 */
	private function server(): array {
		$php_zone = self::php_timezone();
		$now      = new \DateTimeImmutable( 'now', $php_zone );
		$wp       = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );

		return array(
			'software'         => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'os'               => self::uname( 's', PHP_OS ),
			'os_bits'          => PHP_INT_SIZE * 8,
			'kernel'           => self::uname( 'r', '' ),
			'php_version'      => PHP_VERSION,
			'phpinfo_allowed'  => Scope::permitted( Scope::NETWORK ),
			'process_owner'    => self::process_owner(),
			'display_errors'   => filter_var( (string) ini_get( 'display_errors' ), FILTER_VALIDATE_BOOLEAN ),
			'memory_limit'     => self::memory_limit(),
			'memory_peak'      => memory_get_peak_usage(),
			'memory_now'       => memory_get_usage(),
			'time'             => $now->format( 'c' ),
			'utc_offset'       => $now->format( 'P' ),
			'timezone_matches' => $now->getOffset() === $wp,
			'wp_timezone'      => (string) get_option( 'timezone_string' ),
			'wp_gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
		);
	}

	/**
	 * The database server, and the database's size at the last measurement.
	 *
	 * @return array<string, mixed>
	 */
	private function database(): array {
		global $wpdb;

		$server   = $this->schema->server();
		$totals   = $this->storage->totals();
		$measured = null !== $totals ? strtotime( $totals['measured_at'] . ' UTC' ) : false;

		return array(
			'server'         => ( false !== stripos( $server['version'], 'mariadb' ) ? 'MariaDB ' : 'MySQL ' ) . preg_replace( '/-.*$/', '', $server['version'] ),
			'size'           => null !== $totals ? $totals['bytes'] : null,
			'tables'         => null !== $totals ? $totals['tables'] : null,
			'rows'           => null !== $totals ? $totals['rows'] : null,
			'table_list'     => $this->storage->tables(),
			// When those three were measured: the report is collected now, they are not.
			'measured_at'    => false !== $measured ? gmdate( 'c', $measured ) : null,
			'prefix'         => (string) $wpdb->base_prefix,
			'charset'        => (string) $wpdb->charset,
			'missing_tables' => $this->schema->missing_tables(),
			'privileges'     => $this->privileges(),
			'max_packet'     => $server['max_packet'],
			'sql_mode'       => array_values(
				array_filter(
					explode( ',', $server['sql_mode'] ),
					static function ( string $mode ): bool {
						return '' !== $mode && '0' !== $mode;
					}
				)
			),
		);
	}

	/**
	 * Which of {@see self::PRIVILEGES} the database account has. `missing` is null when
	 * some are not granted directly but a role could grant them.
	 *
	 * @return array{granted: string[], missing: string[]|null}|null Null when the grants could not be read.
	 */
	private function privileges(): ?array {
		$grants = $this->schema->privileges();
		if ( null === $grants ) {
			return null;
		}

		$all     = array_intersect( array( 'ALL', 'ALL PRIVILEGES' ), $grants['privileges'] );
		$granted = array() !== $all ? self::PRIVILEGES : array_values( array_intersect( self::PRIVILEGES, $grants['privileges'] ) );
		$missing = array_values( array_diff( self::PRIVILEGES, $granted ) );

		return array(
			'granted' => $granted,
			'missing' => array() !== $missing && $grants['roles'] ? null : $missing,
		);
	}

	/**
	 * The WordPress version, where WordPress keeps its files, and the backups Tools →
	 * Database holds.
	 *
	 * @return array<string, mixed>
	 */
	private function wordpress(): array {
		$bytes   = 0;
		$backups = $this->backups->all();
		foreach ( $backups as $backup ) {
			$bytes += (int) ( $backup['bytes'] ?? 0 );
		}

		return array(
			'version'       => get_bloginfo( 'version' ),
			'multisite'     => Scope::network_installation(),
			'site_url'      => Scope::network_installation() ? network_home_url() : home_url(),
			'abspath'       => ABSPATH,
			'content_dir'   => WP_CONTENT_DIR,
			'plugin_dir'    => WP_PLUGIN_DIR,
			'backups_size'  => $bytes,
			'backups_count' => count( $backups ),
			'constants'     => WpConfigConstants::collect(),
		);
	}

	/**
	 * The libraries backups, updates and secure connections rely on.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function extensions(): array {
		$curl = function_exists( 'curl_version' ) ? curl_version() : null;
		$ssl  = self::openssl();

		return array(
			array(
				'key'       => 'curl',
				'available' => is_array( $curl ),
				'version'   => is_array( $curl ) ? (string) $curl['version'] : null,
				'detail'    => is_array( $curl ) ? self::curl_detail( $curl ) : null,
				'protocols' => is_array( $curl ) ? array_values( array_map( 'strval', (array) ( $curl['protocols'] ?? array() ) ) ) : null,
			),
			array(
				'key'       => 'openssl',
				'available' => null !== $ssl,
				'version'   => null !== $ssl ? $ssl['version'] : null,
				'released'  => null !== $ssl ? $ssl['released'] : null,
			),
			array(
				'key'       => 'zip_archive',
				'available' => class_exists( 'ZipArchive' ),
				'version'   => class_exists( 'ZipArchive' ) && false !== phpversion( 'zip' ) ? phpversion( 'zip' ) : null,
			),
			array(
				'key'       => 'zip_command',
				'available' => self::zip_command(),
			),
			array(
				'key'       => 'mcrypt',
				'available' => extension_loaded( 'mcrypt' ),
			),
		);
	}

	/**
	 * The libraries, platform and feature flags of cURL: "OpenSSL 3.5.5 · zlib 1.3.1 ·
	 * x86_64-pc-linux-gnu · features 0x57bf479d".
	 *
	 * @param array<string, mixed> $curl {@see curl_version()}
	 */
	private static function curl_detail( array $curl ): string {
		$parts = array(
			// cURL names its TLS library "OpenSSL/3.5.5"; shown as "OpenSSL 3.5.5", like zlib beside it.
			str_replace( '/', ' ', (string) ( $curl['ssl_version'] ?? '' ) ),
			'' !== (string) ( $curl['libz_version'] ?? '' ) ? 'zlib ' . $curl['libz_version'] : '',
			(string) ( $curl['host'] ?? '' ),
			isset( $curl['features'] ) ? sprintf( 'features 0x%x', $curl['features'] ) : '',
		);

		return implode(
			' · ',
			array_filter(
				$parts,
				static function ( string $part ): bool {
					return '' !== $part && '0' !== $part;
				}
			)
		);
	}

	/**
	 * Every installed plugin. Active means active on the main site or on the whole network.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function plugins(): array {
		self::load_plugin_functions();

		$active  = (array) self::main_site_option( 'active_plugins' );
		$network = Scope::network_installation() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();

		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$file      = (string) $file;
			$plugins[] = array(
				'name'           => (string) $data['Name'],
				'slug'           => false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' ),
				'version'        => (string) $data['Version'],
				'active'         => isset( $network[ $file ] ) || in_array( $file, $active, true ),
				'network_active' => isset( $network[ $file ] ),
			);
		}

		return $plugins;
	}

	/**
	 * The must-use plugins, which are always active. One without a name shows its file.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function mu_plugins(): array {
		self::load_plugin_functions();

		$plugins = array();
		foreach ( get_mu_plugins() as $file => $data ) {
			$file      = (string) $file;
			$plugins[] = array(
				'name'    => '' !== (string) $data['Name'] ? (string) $data['Name'] : $file,
				'slug'    => basename( $file, '.php' ),
				'version' => (string) $data['Version'],
			);
		}

		return $plugins;
	}

	/**
	 * Every drop-in WordPress knows. `disabled` is a file WordPress skips because its
	 * constant is off, like `advanced-cache.php` without `WP_CACHE`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function dropins(): array {
		self::load_plugin_functions();

		$present = get_dropins();
		$dropins = array();
		foreach ( _get_dropins() as $file => $info ) {
			$status = 'inactive';
			if ( isset( $present[ $file ] ) ) {
				$status = true === $info[1] || ( defined( $info[1] ) && (bool) constant( $info[1] ) ) ? 'active' : 'disabled';
			}
			$dropins[] = array(
				'name'        => $file,
				'description' => (string) $info[0],
				'version'     => isset( $present[ $file ] ) ? (string) $present[ $file ]['Version'] : null,
				'status'      => $status,
			);
		}

		return $dropins;
	}

	/**
	 * Every installed theme. `parent` is the parent of the main site's active child theme.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function themes(): array {
		$stylesheet = (string) self::main_site_option( 'stylesheet' );
		$template   = (string) self::main_site_option( 'template' );

		$themes = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$status = 'inactive';
			if ( $slug === $stylesheet ) {
				$status = 'active';
			} elseif ( $slug === $template ) {
				$status = 'parent';
			}
			$themes[] = array(
				'name'    => (string) $theme->get( 'Name' ),
				'slug'    => (string) $slug,
				'version' => (string) $theme->get( 'Version' ),
				'status'  => $status,
			);
		}

		return $themes;
	}

	/**
	 * The main site's WP-Cron events, soonest first. Their arguments can carry data, so
	 * they are left out.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function cron(): array {
		$cron = self::main_site_option( 'cron' );
		if ( ! is_array( $cron ) ) {
			return array();
		}
		ksort( $cron );

		$events = array();
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $instances ) {
				foreach ( (array) $instances as $event ) {
					$events[] = array(
						'next_run' => gmdate( 'c', (int) $timestamp ),
						'hook'     => (string) $hook,
						'schedule' => is_array( $event ) && ! empty( $event['schedule'] ) ? (string) $event['schedule'] : null,
						'overdue'  => (int) $timestamp < time() - self::CRON_OVERDUE_SECONDS,
					);
				}
			}
		}

		return $events;
	}

	/**
	 * The address this request was resolved to, where it came from, and the headers a
	 * proxy carries it in. The address is the administrator's own, reading the page.
	 *
	 * @return array<string, mixed>
	 */
	private static function client_ip(): array {
		$request = Request::instance();
		$preset  = (string) NetworkOptions::get( IpResolver::OPTION_TRUSTED_PRESET, '' );

		$headers = array();
		foreach ( array_merge( IpResolver::FORWARDING_HEADERS, array( 'REMOTE_ADDR' ) ) as $key ) {
			$headers[ $key ] = isset( $_SERVER[ $key ] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ), 0, self::HEADER_CHARS ) : null;
		}

		return array(
			'detected' => $request->get_ip(),
			'source'   => $request->get_ip_source(),
			'provider' => isset( IpResolver::PRESETS[ $preset ] ) ? IpResolver::PRESETS[ $preset ]['label'] : null,
			'headers'  => $headers,
		);
	}

	/**
	 * The folders and files Durabl reads and writes, and whether it can write them. The
	 * data folder is named without its subfolders: the logs folder's name is random on purpose.
	 *
	 * @return array<int, array{key: string, path: string, status: string}>
	 */
	private static function file_access(): array {
		// Where WordPress looks for it too: in ABSPATH, or one folder up.
		$config = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $config ) && @file_exists( dirname( ABSPATH ) . '/wp-config.php' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can forbid the parent folder.
			$config = dirname( ABSPATH ) . '/wp-config.php';
		}
		$user_ini = (string) ini_get( 'user_ini.filename' );

		$paths = array(
			'plugin_dir' => untrailingslashit( DURABL_PLUGIN_DIR ),
			'data_dir'   => PrivateStorage::root(),
			'wp_config'  => $config,
			'user_ini'   => ABSPATH . ( '' !== $user_ini ? $user_ini : '.user.ini' ),
		);

		$files = array();
		foreach ( $paths as $key => $path ) {
			$status = 'missing';
			if ( file_exists( $path ) ) {
				$status = wp_is_writable( $path ) ? 'writable' : 'read_only';
			}
			$files[] = array(
				'key'    => $key,
				'path'   => $path,
				'status' => $status,
			);
		}

		return $files;
	}

	/**
	 * What runs when someone signs in: every callback on {@see self::SIGNIN_HOOKS}, in the
	 * order WordPress calls them. A plugin that adds one only on wp-login.php or in wp-admin
	 * is not seen from this REST request.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function signin_hooks(): array {
		global $wp_filter;

		$rows = array();
		foreach ( self::SIGNIN_HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			$callbacks = (array) $wp_filter[ $hook ]->callbacks;
			ksort( $callbacks );
			foreach ( $callbacks as $priority => $entries ) {
				foreach ( (array) $entries as $entry ) {
					$rows[] = array(
						'hook'     => $hook,
						'priority' => (int) $priority,
					) + self::describe_callback( $entry['function'] ?? null );
				}
			}
		}

		return $rows;
	}

	/**
	 * A callback's class, function and the plugin, theme or core file it is declared in.
	 *
	 * @param mixed $callback
	 * @return array{class: ?string, function: string, source: string}
	 */
	private static function describe_callback( $callback ): array {
		$class      = null;
		$function   = '';
		$reflection = null;
		try {
			if ( $callback instanceof \Closure ) {
				$function   = '{closure}';
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $function ) = explode( '::', $callback, 2 );
				$reflection               = new \ReflectionMethod( $class, $function );
			} elseif ( is_string( $callback ) ) {
				$function   = $callback;
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$class      = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$function   = (string) $callback[1];
				$reflection = new \ReflectionMethod( $class, $function );
			} elseif ( is_object( $callback ) ) {
				$class      = get_class( $callback );
				$function   = '__invoke';
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			}
		} catch ( \ReflectionException $e ) {
			$reflection = null;
		}

		return array(
			'class'    => $class,
			'function' => $function,
			'source'   => null !== $reflection ? self::source_of( (string) $reflection->getFileName() ) : 'other',
		);
	}

	/**
	 * Who a PHP file belongs to: `plugin:<slug>`, `mu-plugin:<slug>`, `theme:<slug>`,
	 * `core` or `other`. Never the path itself.
	 */
	private static function source_of( string $file ): string {
		if ( '' === $file ) {
			return 'other';
		}
		$file = wp_normalize_path( $file );

		$folders = array(
			'plugin'    => WP_PLUGIN_DIR,
			'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins',
			'theme'     => get_theme_root(),
		);
		foreach ( $folders as $kind => $folder ) {
			$folder = trailingslashit( wp_normalize_path( $folder ) );
			if ( 0 === strpos( $file, $folder ) ) {
				// substr() answers false on PHP 7 when nothing follows the folder.
				$parts = explode( '/', (string) substr( $file, strlen( $folder ) ) );

				return $kind . ':' . basename( $parts[0], '.php' );
			}
		}

		foreach ( array( ABSPATH . WPINC, ABSPATH . 'wp-admin' ) as $folder ) {
			if ( 0 === strpos( $file, trailingslashit( wp_normalize_path( $folder ) ) ) ) {
				return 'core';
			}
		}

		return 'other';
	}

	/**
	 * What can be told about this server's connections without making one: whether the
	 * plugin holds an installation token, and the address the web server listens on.
	 * The loopback, DNS and public address checks are requests, made by
	 * {@see ConnectionTest::connectivity()} on demand.
	 *
	 * @return array<string, mixed>
	 */
	private static function connectivity(): array {
		return array(
			'api_connected' => AccessGate::connected(),
			'internal_ip'   => isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_ADDR'] ) ) : null,
		);
	}

	/**
	 * How the firewall runs on this server: the OWASP mode it enforces (`disabled` while the
	 * emergency switch is on), whether the edge protects the sites instead, where it logs and
	 * the files PHP runs before it.
	 *
	 * @return array<string, mixed>
	 */
	private function firewall(): array {
		return array(
			'mode'         => null !== FirewallOverride::disabled_by() ? 'disabled' : $this->firewall->owasp_mode(),
			'protection'   => $this->firewall->protection()['protection'],
			// The layers run from the plugin, on plugins_loaded, with their rules in the database.
			'loads_with'   => 'plugins',
			'rule_storage' => 'database',
			// Null before anything was logged: looking must not create the folder.
			'log_folder'   => LogsDirectory::stored_root(),
			'auto_prepend' => self::auto_prepend(),
		);
	}

	/**
	 * The `auto_prepend_file` set in php.ini, and the one written in the `.htaccess` and
	 * `.user.ini` of the WordPress folder; null where none is.
	 *
	 * @return array<int, array{source: string, value: ?string}>
	 */
	private static function auto_prepend(): array {
		// ini_get() answers the value in force, which a .htaccess or .user.ini may have set.
		$ini = self::callable( 'ini_get_all' ) ? ini_get_all( null, true ) : false;
		$php = is_array( $ini ) && isset( $ini['auto_prepend_file']['global_value'] ) ? $ini['auto_prepend_file']['global_value'] : ini_get( 'auto_prepend_file' );

		$user_ini = (string) ini_get( 'user_ini.filename' );

		return array(
			array(
				'source' => 'php_ini',
				'value'  => '' !== (string) $php ? (string) $php : null,
			),
			array(
				'source' => 'htaccess',
				'value'  => self::prepend_in( ABSPATH . '.htaccess' ),
			),
			array(
				'source' => 'user_ini',
				'value'  => self::prepend_in( ABSPATH . ( '' !== $user_ini ? $user_ini : '.user.ini' ) ),
			),
		);
	}

	/**
	 * The `auto_prepend_file` a configuration file sets, the last one when it sets several.
	 */
	private static function prepend_in( string $file ): ?string {
		$text = PreloadedFiles::read_file( $file, PreloadedFiles::MAX_CARRIER_BYTES );
		if ( ! is_string( $text ) ) {
			return null;
		}

		$value = null;
		foreach ( (array) PreloadedFiles::directives( $text ) as $directive ) {
			if ( 'auto_prepend_file' === $directive['name'] ) {
				$value = $directive['value'];
			}
		}

		return $value;
	}

	/**
	 * An option of the main site, whose plugins, theme and cron the report shows.
	 *
	 * @return mixed
	 */
	private static function main_site_option( string $name ) {
		return Scope::network_installation() ? get_blog_option( Network::main_site_id(), $name ) : get_option( $name );
	}

	/**
	 * The plugin list functions live in wp-admin, which a REST request does not load.
	 */
	private static function load_plugin_functions(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/**
	 * PHP's own time zone. WordPress resets the default to UTC on every request, so the
	 * configured one is read from the ini setting.
	 */
	private static function php_timezone(): \DateTimeZone {
		$name = (string) ini_get( 'date.timezone' );
		try {
			return new \DateTimeZone( '' !== $name ? $name : 'UTC' );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	/**
	 * The memory limit in bytes, or -1 for none.
	 */
	private static function memory_limit(): int {
		$limit = trim( (string) ini_get( 'memory_limit' ) );

		return '-1' === $limit ? -1 : (int) wp_convert_hr_to_bytes( $limit );
	}

	/**
	 * The system user PHP runs as, or null when `posix` is not available.
	 */
	private static function process_owner(): ?string {
		if ( ! self::callable( 'posix_geteuid' ) || ! self::callable( 'posix_getpwuid' ) ) {
			return null;
		}
		$user = posix_getpwuid( posix_geteuid() );

		return is_array( $user ) && '' !== $user['name'] ? $user['name'] : null;
	}

	/**
	 * Whether a function exists and is not listed in `disable_functions`. Before PHP 8 a
	 * disabled function still exists.
	 */
	public static function callable( string $name ): bool {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		return function_exists( $name ) && ! in_array( $name, $disabled, true );
	}

	/**
	 * One field of `php_uname()`, which a host can disable.
	 */
	private static function uname( string $mode, string $fallback ): string {
		if ( ! self::callable( 'php_uname' ) ) {
			return $fallback;
		}
		$value = php_uname( $mode );

		return '' !== $value ? $value : $fallback;
	}

	/**
	 * The OpenSSL library's version and release date, read off `OPENSSL_VERSION_TEXT`
	 * ("OpenSSL 3.5.5 27 Jan 2026").
	 *
	 * @return array{version: string, released: ?string}|null
	 */
	private static function openssl(): ?array {
		if ( ! extension_loaded( 'openssl' ) || ! defined( 'OPENSSL_VERSION_TEXT' ) ) {
			return null;
		}
		$text = OPENSSL_VERSION_TEXT;
		if ( 1 !== preg_match( '/^\S+\s+(\S+)(?:\s+(\d{1,2} [A-Z][a-z]{2} \d{4}))?/', $text, $match ) ) {
			return array(
				'version'  => $text,
				'released' => null,
			);
		}
		$released = isset( $match[2] ) ? strtotime( $match[2] . ' UTC' ) : false;

		return array(
			'version'  => $match[1],
			'released' => false !== $released ? gmdate( 'Y-m-d', $released ) : null,
		);
	}

	/**
	 * Whether a `zip` program is on the server's PATH. Looked for, never run.
	 */
	private static function zip_command(): bool {
		$path = (string) getenv( 'PATH' );
		foreach ( '' !== $path ? explode( PATH_SEPARATOR, $path ) : array( '/usr/bin', '/usr/local/bin', '/bin' ) as $dir ) {
			// An open_basedir restriction answers a warning for a folder outside it.
			if ( '' !== $dir && @is_executable( rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . 'zip' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return true;
			}
		}

		return false;
	}
}
