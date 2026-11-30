<?php

namespace Durabl\Plugin\Tools\SiteInformation\Report;

use Durabl\Plugin\Admin\PhpInfoHandler;
use Durabl\Plugin\Compat\Mb;
use Durabl\Plugin\Logging\RecentLogs;
use Durabl\Plugin\QuickActions\Diagnostics;
use Durabl\Plugin\QuickActions\SettingsTransfer;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Service\InstallationMetadataService;
use Durabl\Plugin\Service\ScanResultsService;
use Durabl\Plugin\Tools\SiteInformation\SiteInformation;

defined( 'ABSPATH' ) || exit;

/**
 * The content of the site information PDF report, as the plain document
 * {@see ReportPdf::render()} prints: sections of key/value rows, tables and text.
 *
 * Every value is read locally; building the document calls no remote service. The
 * report is collected once and passes through {@see SiteInformation::masked()} before
 * anything reads it, so the unmasked array never leaves {@see self::document()}. The log
 * files and the connection targets are not part of the document. The free text that
 * masking does not cover (finding messages, file paths and phpinfo() cells) passes through
 * {@see self::scrub()}. The WordPress folder both use is ABSPATH unless the constructor is
 * given another one.
 *
 * @phpstan-type Section array{title: string, blocks: array<int, array<string, mixed>>}
 * @phpstan-type Document array{title: string, meta: string, intro: string, footer: string, page_label: string, sections: array<int, Section>}
 */
class SiteReport {

	/** Most findings listed; the rest is counted. */
	private const MAX_FINDINGS = 500;

	/** Most characters of one phpinfo() cell kept. */
	private const MAX_CELL_CHARS = 600;

	/** First path components of system trees, which hold no hosting account and are never masked above the WordPress folder's parent. */
	private const SYSTEM_TREES = array( 'usr', 'opt', 'etc', 'lib', 'lib64', 'bin', 'sbin', 'nix', 'snap', 'proc', 'sys', 'dev', 'run' );

	/** Separator of the parts of one line: a middle dot. */
	private const SEP = " \u{00B7} ";

	/** Placeholder of an empty value: an em dash. */
	private const DASH = "\u{2014}";

	/**
	 * The wp-config.php constants the report lists, and the only ones. It mirrors
	 * `$durabl_constants` of the site information report document template: never a database
	 * password, the keys and salts or a plugin's API key.
	 */
	private const CONSTANTS = array(
		'ABSPATH',
		'WP_DEBUG',
		'WP_DEBUG_LOG',
		'WP_DEBUG_DISPLAY',
		'SCRIPT_DEBUG',
		'SAVEQUERIES',
		'DB_CHARSET',
		'DB_COLLATE',
		'WP_SITEURL',
		'WP_HOME',
		'WP_CONTENT_DIR',
		'WP_CONTENT_URL',
		'WP_PLUGIN_DIR',
		'WP_LANG_DIR',
		'WPLANG',
		'UPLOADS',
		'TEMPLATEPATH',
		'STYLESHEETPATH',
		'AUTOSAVE_INTERVAL',
		'WP_POST_REVISIONS',
		'COOKIE_DOMAIN',
		'COOKIEPATH',
		'SITECOOKIEPATH',
		'ADMIN_COOKIE_PATH',
		'PLUGINS_COOKIE_PATH',
		'NOBLOGREDIRECT',
		'CONCATENATE_SCRIPTS',
		'WP_MEMORY_LIMIT',
		'WP_MAX_MEMORY_LIMIT',
		'WP_CACHE',
		'CUSTOM_USER_TABLE',
		'CUSTOM_USER_META_TABLE',
		'FS_CHMOD_DIR',
		'FS_CHMOD_FILE',
		'ALTERNATE_WP_CRON',
		'DISABLE_WP_CRON',
		'WP_CRON_LOCK_TIMEOUT',
		'EMPTY_TRASH_DAYS',
		'WP_ALLOW_REPAIR',
		'DO_NOT_UPGRADE_GLOBAL_TABLES',
		'DISALLOW_FILE_EDIT',
		'DISALLOW_FILE_MODS',
		'IMAGE_EDIT_OVERWRITE',
		'FORCE_SSL_ADMIN',
		'WP_HTTP_BLOCK_EXTERNAL',
		'WP_ACCESSIBLE_HOSTS',
		'WP_AUTO_UPDATE_CORE',
		'WP_PROXY_HOST',
		'WP_PROXY_PORT',
		'MULTISITE',
		'WP_ALLOW_MULTISITE',
		'SUNRISE',
		'SUBDOMAIN_INSTALL',
		'VHOST',
		'DOMAIN_CURRENT_SITE',
		'PATH_CURRENT_SITE',
		'BLOG_ID_CURRENT_SITE',
		'WP_DISABLE_FATAL_ERROR_HANDLER',
		'AUTOMATIC_UPDATER_DISABLED',
	);

	/**
	 * The client IP headers the report lists, and the only ones (never Cookie or
	 * Authorization). It mirrors `$durabl_headers` of the document template.
	 */
	private const HEADERS = array( 'tm-client-ip', 'x-forwarded-for', 'x-real-ip', 'cf-connecting-ip', 'remote_addr' );

	/** Constants that read On/Off, and a 0 or 1 written for them reads as a boolean. */
	private const SWITCHES = array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'SAVEQUERIES', 'WP_ALLOW_REPAIR', 'WP_CACHE', 'ALTERNATE_WP_CRON' );

	/** Constants that read Yes/No, and a 0 or 1 written for them reads as a boolean. */
	private const FLAGS = array( 'WP_DISABLE_FATAL_ERROR_HANDLER', 'DO_NOT_UPGRADE_GLOBAL_TABLES', 'CONCATENATE_SCRIPTS', 'AUTOMATIC_UPDATER_DISABLED', 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'IMAGE_EDIT_OVERWRITE', 'FORCE_SSL_ADMIN', 'WP_HTTP_BLOCK_EXTERNAL', 'DISABLE_WP_CRON', 'MULTISITE', 'WP_ALLOW_MULTISITE', 'SUBDOMAIN_INSTALL' );

	/** Width of the design's tables, in pixels: the unit of the column widths. */
	private const TABLE_WIDTH = 802;

	/** @var SiteInformation */
	private $info;

	/** @var SettingsTransfer */
	private $settings;

	/** @var ScanRunsRepository */
	private $scan_runs;

	/** @var ScanResultsService */
	private $results;

	/** @var string */
	private $wordpress_folder;

	/** @var array<int, string>|null The server's host names, read once; null before the first read. */
	private $host_names = null;

	/**
	 * Builds the report over the local readers.
	 *
	 * @param string|null $wordpress_folder The WordPress folder that masking treats as the site's root; null means ABSPATH.
	 */
	public function __construct( SiteInformation $info, SettingsTransfer $settings, ScanRunsRepository $scan_runs, ScanResultsService $results, ?string $wordpress_folder = null ) {
		$this->info             = $info;
		$this->settings         = $settings;
		$this->scan_runs        = $scan_runs;
		$this->results          = $results;
		$this->wordpress_folder = null !== $wordpress_folder ? $wordpress_folder : ABSPATH;
	}

	/**
	 * The report's file name: `durabl-site-report-<host>-<YYYYMMDD-HHMM>.pdf`, with the
	 * host reduced to letters, digits, dots and dashes.
	 */
	public static function file_name( string $site_url, int $time ): string {
		$host = (string) preg_replace( '/[^a-z0-9.-]/', '', strtolower( (string) wp_parse_url( $site_url, PHP_URL_HOST ) ) );

		return 'durabl-site-report-' . ( '' !== $host ? $host : 'site' ) . '-' . gmdate( 'Ymd-Hi', $time ) . '.pdf';
	}

	/**
	 * The document for {@see ReportPdf::render()}.
	 *
	 * @return Document
	 */
	public function document(): array {
		$report = SiteInformation::masked( $this->info->collect(), $this->wordpress_folder );
		$now    = time();
		$site   = InstallationMetadataService::installation_site_url();
		$host   = (string) wp_parse_url( $site, PHP_URL_HOST );

		$sections = array(
			$this->summary( $report ),
			$this->connectivity( $report ),
			$this->durabl( $report ),
			$this->server( $report ),
			$this->time( $report ),
			$this->database( $report ),
			$this->wordpress( $report ),
			$this->extensions( $report ),
			$this->components( $report ),
			$this->cron( $report ),
			$this->signin_hooks( $report ),
			$this->file_access( $report ),
			$this->firewall( $report ),
			$this->client_ip( $report ),
			$this->settings(),
			$this->findings(),
			$this->phpinfo(),
		);

		return array(
			'title'      => __( 'Site information report', 'durabl' ),
			/* translators: 1: the site's host name, 2: when the report was created. */
			'meta'       => sprintf( __( '%1$s · Created %2$s', 'durabl' ), $host, self::stamp( $now, 'M j, Y, H:i' ) ),
			'intro'      => __( 'This report contains technical information about this WordPress site for troubleshooting. It excludes visitor data and masks IP addresses, server paths and credential values it recognizes. Masking is heuristic and cannot remove every secret or sensitive value, so review the report before sharing it', 'durabl' ) . '.',
			'footer'     => 'Durabl ' . DURABL_PLUGIN_VERSION . self::SEP . $host,
			/* translators: 1: the current page number, 2: the number of pages. */
			'page_label' => sprintf( __( 'Page %1$s of %2$s', 'durabl' ), '{page}', '{nb}' ),
			'sections'   => $sections,
		);
	}

	/**
	 * The summary section: what the local reads can say. The design's "Checks" row is
	 * computed by the admin screen and has no local source, so it is not listed.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function summary( array $r ): array {
		return $this->section(
			__( 'Summary', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Connectivity', 'durabl' ), ! empty( $r['connectivity']['api_connected'] ) ? __( 'Connected', 'durabl' ) : __( 'Not connected', 'durabl' ) ),
						array( __( 'Firewall', 'durabl' ), $this->firewall_mode( $r['firewall']['mode'] ) ),
					)
				),
			)
		);
	}

	/**
	 * The Durabl section.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function durabl( array $r ): array {
		$d       = $r['durabl'];
		$version = (string) $d['version'];
		if ( ! empty( $d['latest_version'] ) ) {
			/* translators: %s: the newest Durabl version. */
			$version .= ' (' . sprintf( __( 'Update available (%s)', 'durabl' ), $d['latest_version'] ) . ')';
		} elseif ( ! empty( $d['update_checked'] ) ) {
			$version .= ' (' . __( 'Up to date', 'durabl' ) . ')';
		}
		$threat = empty( $d['threat_data_updated_at'] )
			? __( 'Not downloaded yet', 'durabl' )
			/* translators: %s: a UTC date and time. */
			: sprintf( __( 'Updated %s', 'durabl' ), self::stamp( (string) $d['threat_data_updated_at'], 'M j, Y, H:i' ) );

		return $this->section(
			__( 'Durabl', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Plugin version', 'durabl' ), $version ),
						array( __( 'Threat data', 'durabl' ), $threat ),
						/* translators: %s: a number of scheduled tasks. */
						array( __( 'Background tasks', 'durabl' ), sprintf( __( '%s scheduled', 'durabl' ), number_format( (int) $d['cron_events'] ) ) ),
						array( __( 'Settings storage', 'durabl' ), ! empty( $d['settings_writable'] ) ? __( 'Writable', 'durabl' ) : __( 'Not writable', 'durabl' ) ),
						array( __( 'Structured settings', 'durabl' ), ! empty( $d['serialized_settings_writable'] ) ? __( 'Writable', 'durabl' ) : __( 'Not writable', 'durabl' ) ),
					)
				),
			)
		);
	}

	/**
	 * The server section.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function server( array $r ): array {
		$s     = $r['server'];
		$limit = (int) $s['memory_limit'];
		$peak  = (int) $s['memory_peak'];
		$usage = self::bytes( $peak );
		if ( $limit > 0 ) {
			/* translators: 1: memory used, 2: the memory limit, 3: the share used, in percent. */
			$usage = sprintf( __( '%1$s of %2$s (%3$d%%)', 'durabl' ), $usage, self::bytes( $limit ), (int) round( 100 * $peak / $limit ) );
		}
		$os = trim( $s['os'] . ( ! empty( $s['os_bits'] ) ? ' ' . $s['os_bits'] . '-bit' : '' ) . ( ! empty( $s['kernel'] ) ? ', ' . $s['kernel'] : '' ) );

		return $this->section(
			__( 'Server', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Web server', 'durabl' ), $s['software'] ),
						array( __( 'Operating system', 'durabl' ), $os ),
						array( __( 'Process owner', 'durabl' ), $s['process_owner'] ),
						array( __( 'PHP version', 'durabl' ), $s['php_version'] ),
						array( __( 'Error display', 'durabl' ), ! empty( $s['display_errors'] ) ? __( 'On', 'durabl' ) : __( 'Off', 'durabl' ) ),
						array( __( 'Memory limit', 'durabl' ), $limit < 0 ? __( 'Unlimited', 'durabl' ) : self::bytes( $limit ) ),
						array( __( 'Memory usage', 'durabl' ), $usage ),
					)
				),
			)
		);
	}

	/**
	 * The time section. The design's network time, network offset, NTP and two-factor time
	 * source rows are not listed: the first two need a remote request and the others have
	 * no local source.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function time( array $r ): array {
		$s    = $r['server'];
		$zone = (string) $s['wp_timezone'];
		if ( '' === $zone ) {
			$offset = (float) $s['wp_gmt_offset'];
			$zone   = 'UTC' . ( 0.0 === $offset ? '+0' : ( $offset > 0 ? '+' : '-' ) . rtrim( rtrim( number_format( abs( $offset ), 2, '.', '' ), '0' ), '.' ) );
		}

		return $this->section(
			__( 'Time', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Server time', 'durabl' ), self::stamp( (string) $s['time'], 'M j, Y, H:i:s' ) ),
						array( __( 'WordPress time zone', 'durabl' ), $zone ),
					)
				),
			)
		);
	}

	/**
	 * The database section and its table list.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function database( array $r ): array {
		$d        = $r['database'];
		$measured = null !== $d['measured_at'];
		$not_yet  = __( 'Not measured yet', 'durabl' );
		$grants   = $d['privileges'];
		$list     = (array) $d['sql_mode'];

		$tables = __( 'Unknown', 'durabl' );
		if ( is_array( $d['missing_tables'] ) ) {
			$tables = array() === $d['missing_tables'] ? __( 'All present', 'durabl' ) : $this->missing( $d['missing_tables'] );
		}
		$privileges = __( 'Unknown', 'durabl' );
		if ( is_array( $grants ) && is_array( $grants['missing'] ) ) {
			$privileges = array() === $grants['missing'] ? __( 'All granted', 'durabl' ) : $this->missing( $grants['missing'] );
		}
		$size = $not_yet;
		if ( $measured ) {
			/* translators: 1: the database size, 2: the number of tables, 3: the number of rows. */
			$size = sprintf( __( '%1$s, %2$s tables, %3$s rows', 'durabl' ), self::bytes( (int) $d['size'] ), number_format( (int) $d['tables'] ), number_format( (int) $d['rows'] ) );
		}

		$rows = array();
		foreach ( $measured ? (array) $d['table_list'] : array() as $table ) {
			$rows[] = array( $table['name'], $table['engine'], number_format( (int) $table['rows'] ), self::bytes( (int) $table['bytes'] ), $table['collation'] );
		}

		return $this->section(
			__( 'Database', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Database server', 'durabl' ), $d['server'] ),
						array( __( 'Database size', 'durabl' ), $size ),
						array( __( 'Durabl tables', 'durabl' ), $tables ),
						array( __( 'Privileges', 'durabl' ), $privileges ),
						array( __( 'Table prefix', 'durabl' ), $d['prefix'] ),
						array( __( 'Character set', 'durabl' ), $d['charset'] ),
						array( __( 'Max packet size', 'durabl' ), self::bytes( (int) $d['max_packet'] ) ),
						array( __( 'SQL mode', 'durabl' ), $list ),
					)
				),
				/* translators: %s: number of database tables. */
				$this->subtitle( sprintf( __( 'Tables (%s)', 'durabl' ), number_format( count( $rows ) ) ) ),
				$this->table(
					array(
						array( __( 'Table', 'durabl' ), null ),
						array( __( 'Engine', 'durabl' ), 107 ),
						array( __( 'Rows', 'durabl' ), 93 ),
						array( __( 'Size', 'durabl' ), 108 ),
						array( __( 'Collation', 'durabl' ), 228 ),
					),
					$rows,
					$not_yet
				),
			)
		);
	}

	/**
	 * The WordPress section and its wp-config.php constants.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function wordpress( array $r ): array {
		$w = $r['wordpress'];

		$rows = array();
		foreach ( $w['constants']['groups'] as $group ) {
			foreach ( $group['constants'] as $constant ) {
				if ( self::listed( (string) $constant['name'], self::CONSTANTS ) ) {
					$rows[] = array( $constant['name'], $this->constant_value( $constant ) );
				}
			}
		}

		return $this->section(
			__( 'WordPress', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'WordPress version', 'durabl' ), $w['version'] ),
						array( __( 'Installation', 'durabl' ), ! empty( $w['multisite'] ) ? __( 'Multisite', 'durabl' ) : __( 'Single site', 'durabl' ) ),
						array( __( 'Site address', 'durabl' ), $w['site_url'] ),
						array( __( 'Root folder', 'durabl' ), $w['abspath'] ),
						array( __( 'Content folder', 'durabl' ), $w['content_dir'] ),
						array( __( 'Plugins folder', 'durabl' ), $w['plugin_dir'] ),
						/* translators: 1: the number of backups, 2: their total size. */
						array( __( 'Durabl backups', 'durabl' ), sprintf( _n( '%1$s backup, %2$s', '%1$s backups, %2$s', (int) $w['backups_count'], 'durabl' ), number_format( (int) $w['backups_count'] ), self::bytes( (int) $w['backups_size'] ) ) ),
					)
				),
				/* translators: %s: number of wp-config.php constants. */
				$this->subtitle( sprintf( __( 'wp-config.php constants (%s)', 'durabl' ), number_format( count( $rows ) ) ) ),
				$this->table(
					array(
						array( __( 'Constant', 'durabl' ), 430 ),
						array( __( 'Value', 'durabl' ), null ),
					),
					$rows
				),
			)
		);
	}

	/**
	 * A wp-config.php constant's value as the admin screen words it.
	 *
	 * @param array<string, mixed> $constant
	 * @return mixed
	 */
	private function constant_value( array $constant ) {
		if ( 'not_set' === $constant['state'] ) {
			return __( 'Not set', 'durabl' );
		}
		if ( 'default' === $constant['state'] ) {
			return __( 'Default', 'durabl' );
		}
		$name  = (string) $constant['name'];
		$value = $constant['value'];
		if ( ( in_array( $name, self::SWITCHES, true ) || in_array( $name, self::FLAGS, true ) ) && ( 0 === $value || 1 === $value ) ) {
			$value = (bool) $value;
		}
		if ( is_bool( $value ) ) {
			if ( 'WP_POST_REVISIONS' === $name ) {
				return $value ? __( 'Unlimited', 'durabl' ) : __( 'No', 'durabl' );
			}
			if ( in_array( $name, self::SWITCHES, true ) ) {
				return $value ? __( 'On', 'durabl' ) : __( 'Off', 'durabl' );
			}
		}
		if ( is_string( $value ) && 1 === preg_match( '/^(\d+)\s*([KMG])$/i', $value, $m ) ) {
			return $m[1] . ' ' . strtoupper( $m[2] ) . 'B';
		}

		return $value;
	}

	/**
	 * The extensions section, one row per extension.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function extensions( array $r ): array {
		$by_key = array();
		foreach ( $r['extensions'] as $extension ) {
			$by_key[ $extension['key'] ] = $extension;
		}
		$installed = __( 'Installed', 'durabl' );
		$missing   = __( 'Not installed', 'durabl' );
		$row       = static function ( string $key, string $label, callable $value ) use ( $by_key, $missing ): array {
			$e = $by_key[ $key ] ?? null;

			return array( $label, null !== $e && ! empty( $e['available'] ) ? $value( $e ) : $missing );
		};
		$joined    = static function ( array $parts, string $fallback ): string {
			$text = implode(
				self::SEP,
				array_filter(
					array_map( 'strval', $parts ),
					static function ( string $part ): bool {
						return '' !== $part;
					}
				)
			);

			return '' !== $text ? $text : $fallback;
		};

		return $this->section(
			__( 'PHP extensions', 'durabl' ),
			array(
				$this->pairs(
					array(
						$row(
							'curl',
							'cURL',
							static function ( array $e ) use ( $joined, $installed ): string {
								return $joined( array( $e['version'] ?? '', $e['detail'] ?? '' ), $installed );
							}
						),
						$row(
							'curl',
							__( 'cURL protocols', 'durabl' ),
							static function ( array $e ): string {
								return implode( ', ', (array) ( $e['protocols'] ?? array() ) );
							}
						),
						$row(
							'openssl',
							'OpenSSL',
							static function ( array $e ) use ( $joined, $installed ): string {
								return $joined( array( $e['version'] ?? '' ), $installed );
							}
						),
						$row(
							'zip_archive',
							'ZipArchive',
							static function ( array $e ) use ( $joined, $installed ): string {
								return $joined( array( $e['version'] ?? '' ), $installed );
							}
						),
						$row(
							'zip_command',
							__( 'zip command', 'durabl' ),
							static function () use ( $installed ): string {
								return $installed;
							}
						),
						$row(
							'mcrypt',
							'MCrypt',
							static function () use ( $installed ): string {
								return $installed;
							}
						),
					)
				),
			)
		);
	}

	/**
	 * The plugins and themes section: plugins, must-use plugins, drop-ins and themes.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function components( array $r ): array {
		$plugins = array();
		foreach ( $r['plugins'] as $plugin ) {
			$status = __( 'Inactive', 'durabl' );
			if ( ! empty( $plugin['network_active'] ) ) {
				$status = __( 'Network active', 'durabl' );
			} elseif ( ! empty( $plugin['active'] ) ) {
				$status = __( 'Active', 'durabl' );
			}
			$plugins[] = array( $plugin['name'], $plugin['slug'], $plugin['version'], $status );
		}

		$mu = array();
		foreach ( $r['mu_plugins'] as $plugin ) {
			$mu[] = array( $plugin['slug'] . '.php', __( 'Active', 'durabl' ) );
		}

		$dropin_status = array(
			'active'   => __( 'Active', 'durabl' ),
			'disabled' => __( 'Disabled', 'durabl' ),
		);
		$dropins       = array();
		foreach ( $r['dropins'] as $dropin ) {
			if ( isset( $dropin_status[ $dropin['status'] ] ) ) {
				$dropins[] = $dropin['name'] . ' (' . $dropin_status[ $dropin['status'] ] . ')';
			}
		}

		$theme_status = array(
			'active'   => __( 'Active', 'durabl' ),
			'parent'   => __( 'Parent theme', 'durabl' ),
			'inactive' => __( 'Inactive', 'durabl' ),
		);
		$themes       = array();
		foreach ( $r['themes'] as $theme ) {
			$themes[] = array( $theme['name'], $theme['slug'], $theme['version'], $theme_status[ $theme['status'] ] ?? $theme['status'] );
		}
		$none = __( 'None installed.', 'durabl' );

		return $this->section(
			__( 'Plugins and themes', 'durabl' ),
			array(
				/* translators: %s: number of plugins. */
				$this->subtitle( sprintf( __( 'Plugins (%s)', 'durabl' ), number_format( count( $plugins ) ) ) ),
				$this->table(
					array(
						array( __( 'Plugin', 'durabl' ), 281 ),
						array( __( 'Slug', 'durabl' ), null ),
						array( __( 'Version', 'durabl' ), 102 ),
						array( __( 'Status', 'durabl' ), 100 ),
					),
					$plugins,
					$none
				),
				/* translators: %s: number of must-use plugins. */
				$this->subtitle( sprintf( __( 'Must-use plugins (%s)', 'durabl' ), number_format( count( $mu ) ) ) ),
				$this->table(
					array(
						array( __( 'File', 'durabl' ), null ),
						array( __( 'Status', 'durabl' ), 199 ),
					),
					$mu,
					$none
				),
				$this->subtitle( __( 'Drop-ins', 'durabl' ) ),
				$this->pairs( array( array( __( 'Drop-ins', 'durabl' ), array() === $dropins ? __( 'None', 'durabl' ) : implode( ', ', $dropins ) ) ) ),
				/* translators: %s: number of themes. */
				$this->subtitle( sprintf( __( 'Themes (%s)', 'durabl' ), number_format( count( $themes ) ) ) ),
				$this->table(
					array(
						array( __( 'Theme', 'durabl' ), 285 ),
						array( __( 'Slug', 'durabl' ), null ),
						array( __( 'Version', 'durabl' ), 128 ),
						array( __( 'Status', 'durabl' ), 135 ),
					),
					$themes,
					$none
				),
			)
		);
	}

	/**
	 * The scheduled tasks section and the event list.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function cron( array $r ): array {
		$rows = array();
		foreach ( $r['cron'] as $event ) {
			$rows[] = array( self::stamp( (string) $event['next_run'], 'M j, H:i' ), $event['hook'] );
		}

		return $this->section(
			__( 'Scheduled tasks', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'WP-Cron', 'durabl' ), defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'Disabled', 'durabl' ) : __( 'Enabled', 'durabl' ) ),
						array( __( 'Scheduled events', 'durabl' ), number_format( count( $rows ) ) ),
					)
				),
				/* translators: %s: number of scheduled events. */
				$this->subtitle( sprintf( __( 'Events (%s)', 'durabl' ), number_format( count( $rows ) ) ) ),
				$this->table(
					array(
						array( __( 'Next run (UTC)', 'durabl' ), 276 ),
						array( __( 'Hook', 'durabl' ), null ),
					),
					$rows,
					__( 'No scheduled tasks.', 'durabl' )
				),
			)
		);
	}

	/**
	 * The signin hooks section.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function signin_hooks( array $r ): array {
		$rows = array();
		foreach ( $r['signin_hooks'] as $hook ) {
			$rows[] = array( $hook['hook'], $hook['priority'], $hook['class'], $hook['function'] );
		}

		return $this->section(
			__( 'Sign-in hooks', 'durabl' ),
			array(
				$this->table(
					array(
						array( __( 'Hook', 'durabl' ), 162 ),
						array( __( 'Priority', 'durabl' ), 88 ),
						array( __( 'Class', 'durabl' ), null ),
						array( __( 'Function', 'durabl' ), null ),
					),
					$rows,
					__( 'No callbacks are registered.', 'durabl' )
				),
			)
		);
	}

	/**
	 * The file access section: each file's status and its (masked) path.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function file_access( array $r ): array {
		$labels = array(
			'plugin_dir' => __( 'Plugin folder', 'durabl' ),
			'data_dir'   => __( 'Data folder', 'durabl' ),
			'wp_config'  => 'wp-config.php',
			'user_ini'   => '.user.ini',
		);
		$status = array(
			'writable'  => __( 'Writable', 'durabl' ),
			'read_only' => __( 'Read only', 'durabl' ),
			'missing'   => __( 'Missing', 'durabl' ),
		);
		$rows   = array();
		foreach ( $r['file_access'] as $file ) {
			$rows[] = array( $labels[ $file['key'] ] ?? $file['key'], ( $status[ $file['status'] ] ?? $file['status'] ) . self::SEP . $file['path'] );
		}

		return $this->section( __( 'File access', 'durabl' ), array( $this->pairs( $rows ) ) );
	}

	/**
	 * The firewall section. The design's config file permissions and recently removed log
	 * files rows are not listed: the collected report has no data for them.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function firewall( array $r ): array {
		$f      = $r['firewall'];
		$loads  = array(
			'plugins' => __( 'With WordPress plugins', 'durabl' ),
			'prepend' => __( 'Before WordPress', 'durabl' ),
		);
		$store  = array(
			'database' => __( 'Database', 'durabl' ),
			'files'    => __( 'Files', 'durabl' ),
		);
		$labels = array(
			'php_ini'  => __( 'php.ini auto_prepend_file', 'durabl' ),
			'htaccess' => __( '.htaccess auto_prepend_file', 'durabl' ),
			'user_ini' => __( '.user.ini auto_prepend_file', 'durabl' ),
		);
		$rows   = array(
			array( __( 'Status', 'durabl' ), $this->firewall_mode( $f['mode'] ) ),
			array( __( 'Loads', 'durabl' ), $loads[ $f['loads_with'] ] ?? $f['loads_with'] ),
			array( __( 'Rule storage', 'durabl' ), $store[ $f['rule_storage'] ] ?? $f['rule_storage'] ),
			array( __( 'Log folder', 'durabl' ), null === $f['log_folder'] ? __( 'Not created yet', 'durabl' ) : $f['log_folder'] ),
		);
		foreach ( $f['auto_prepend'] as $prepend ) {
			$rows[] = array( $labels[ $prepend['source'] ] ?? $prepend['source'], null === $prepend['value'] ? __( 'Not set', 'durabl' ) : $prepend['value'] );
		}

		return $this->section( __( 'Firewall', 'durabl' ), array( $this->pairs( $rows ) ) );
	}

	/** The firewall mode as the admin screen words it. */
	private function firewall_mode( string $mode ): string {
		$modes = array(
			'block'    => __( 'Blocking', 'durabl' ),
			'log'      => __( 'Log only', 'durabl' ),
			'off'      => __( 'Off', 'durabl' ),
			'disabled' => __( 'Turned off by the emergency switch', 'durabl' ),
		);

		return $modes[ $mode ] ?? $mode;
	}

	/**
	 * The client IP section and the forwarding headers received.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function client_ip( array $r ): array {
		$c    = $r['client_ip'];
		$rows = array();
		foreach ( $c['headers'] as $name => $value ) {
			if ( self::listed( (string) $name, self::HEADERS ) ) {
				$rows[] = array( (string) $name, null === $value ? __( 'Not sent', 'durabl' ) : $value );
			}
		}

		return $this->section(
			__( 'Client IP', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Detected IP', 'durabl' ), $c['detected'] ),
						array( __( 'Proxy or CDN provider', 'durabl' ), $c['provider'] ),
					)
				),
				$this->subtitle( __( 'Headers received', 'durabl' ) ),
				$this->table(
					array(
						array( __( 'Header', 'durabl' ), 331 ),
						array( __( 'Value', 'durabl' ), null ),
					),
					$rows
				),
			)
		);
	}

	/**
	 * The connectivity section: what needs no request. It is not in the design.
	 *
	 * @param array<string, mixed> $r Masked report.
	 * @return Section
	 */
	private function connectivity( array $r ): array {
		return $this->section(
			__( 'Connectivity', 'durabl' ),
			array(
				$this->pairs(
					array(
						array( __( 'Account connected', 'durabl' ), $r['connectivity']['api_connected'] ),
						array( __( 'Internal IP address', 'durabl' ), $r['connectivity']['internal_ip'] ),
					)
				),
			)
		);
	}

	/**
	 * The plugin's settings as the settings file carries them, free-text fields reduced to
	 * a fact, flattened to "group › key" rows.
	 *
	 * @return Section
	 */
	private function settings(): array {
		$rows = array();
		foreach ( Diagnostics::without_free_text( $this->settings->snapshot() ) as $group => $values ) {
			if ( ! is_array( $values ) || array() === $values ) {
				$rows[] = array( (string) $group, $values );
				continue;
			}
			foreach ( $values as $key => $value ) {
				$rows[] = array( $group . " \u{203A} " . $key, $value );
			}
		}

		return $this->section(
			__( 'Durabl settings', 'durabl' ),
			array(
				array(
					'type'    => 'table',
					'columns' => array(
						array( __( 'Setting', 'durabl' ), 4 ),
						array( __( 'Value', 'durabl' ), 6 ),
					),
					'rows'    => $this->cells( $rows ),
				),
			)
		);
	}

	/**
	 * The open findings of the latest scan, background monitoring included, most severe
	 * first. Only the short message and the relative file are listed. When a finding's
	 * context carries a non-empty `user_login` or `user_email`, that value is replaced with
	 * {@see SiteInformation::MASK} inside the message (case-insensitive, whole value only: not
	 * inside a longer word, name, address or file name), whatever the finding's type, so an
	 * account never reaches the report.
	 *
	 * @return Section
	 */
	private function findings(): array {
		$title = __( 'Scanner findings', 'durabl' );
		$run   = $this->scan_runs->latest_closed();
		$list  = $this->results->get_results( null === $run ? null : (int) $run->id, array( 'status' => 'new' ), 1, self::MAX_FINDINGS );
		$total = (int) $list['total'];

		if ( null === $run && 0 === $total ) {
			return $this->section( $title, array( $this->text( __( 'No scan has run yet.', 'durabl' ) ) ) );
		}

		$rows = array();
		foreach ( array_slice( (array) $list['data'], 0, self::MAX_FINDINGS ) as $finding ) {
			$f       = is_object( $finding ) ? get_object_vars( $finding ) : (array) $finding;
			$context = isset( $f['context'] ) && is_array( $f['context'] ) ? $f['context'] : array();
			$rows[]  = array(
				$f['severity'] ?? null,
				$f['type'] ?? null,
				trim( ( $f['component'] ?? '' ) . ( ! empty( $f['component_slug'] ) ? ': ' . $f['component_slug'] : '' ) ),
				$this->scrub( $this->without_accounts( (string) ( $f['short_message'] ?? '' ), $context ) ),
				isset( $context['file'] ) && is_string( $context['file'] ) ? $this->scrub( $context['file'] ) : null,
			);
		}

		$blocks = array(
			$this->table(
				array(
					array( __( 'Severity', 'durabl' ), 1.4 ),
					array( __( 'Type', 'durabl' ), 2 ),
					array( __( 'Component', 'durabl' ), 2 ),
					array( __( 'Message', 'durabl' ), 5 ),
					array( __( 'File', 'durabl' ), 3 ),
				),
				$rows,
				__( 'No open findings.', 'durabl' )
			),
		);
		$more   = $total - count( $rows );
		if ( $more > 0 ) {
			/* translators: %d: the number of findings left out of the list. */
			$blocks[] = $this->text( sprintf( _n( '%d more finding is not listed.', '%d more findings are not listed.', $more, 'durabl' ), $more ) );
		}

		return $this->section( $title, $blocks );
	}

	/**
	 * The page `phpinfo()` serves to the network administrator, one table per section.
	 *
	 * @return Section
	 */
	private function phpinfo(): array {
		$title = 'phpinfo()';
		$omit  = false;
		$page  = PhpInfoHandler::sanitized_page( $omit );
		if ( '' === trim( $page ) ) {
			return $this->section( $title, array( $this->text( __( 'phpinfo() is disabled on this server.', 'durabl' ) ) ) );
		}

		$blocks = array();
		// The part before the first heading holds the general table.
		$parts = preg_split( '#(<h2[^>]*>.*?</h2>)#s', $page, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = is_array( $parts ) ? $parts : array();
		$name  = __( 'General', 'durabl' );
		foreach ( $parts as $index => $part ) {
			if ( 1 === $index % 2 ) {
				$name = $this->clean_cell( $part );
				continue;
			}
			$block = $this->phpinfo_table( $name, $part );
			if ( null !== $block ) {
				$blocks[] = $this->subtitle( $name );
				$blocks[] = $block;
			}
		}

		if ( array() === $blocks ) {
			return $this->section( $title, array( $this->text( __( 'phpinfo() is disabled on this server.', 'durabl' ) ) ) );
		}
		if ( true === $omit ) {
			$blocks[] = $this->warning( __( 'Module details were omitted because the page held a value of this request.', 'durabl' ) );
		}

		return $this->section( $title, $blocks );
	}

	/**
	 * The directive rows of one phpinfo() section as a table block; null when it has none.
	 *
	 * @return array<string, mixed>|null
	 */
	private function phpinfo_table( string $name, string $html ): ?array {
		$found = preg_match_all( '#<tr>\s*<td class="e">(.*?)</td>\s*((?:<td class="v">.*?</td>\s*)+)</tr>#s', $html, $matches, PREG_SET_ORDER );
		if ( ! is_int( $found ) || 0 === $found ) {
			return null;
		}

		$rows  = array();
		$width = 2;
		foreach ( $matches as $match ) {
			preg_match_all( '#<td class="v">(.*?)</td>#s', $match[2], $values );
			$row = array_merge( array( $match[1] ), $values[1] );
			if ( 'System' === $this->clean_cell( $match[1] ) ) {
				// The "System" row is php_uname( 'a' ): "<OS> <node name> <release> …". The node name is masked
				// here, so it stays masked when php_uname() and gethostname() are disabled and scrub() knows no host.
				$row = array_merge( array( $match[1] ), array_map( array( $this, 'without_node_name' ), $values[1] ) );
			}
			$width  = max( $width, count( $row ) );
			$rows[] = $row;
		}

		$columns = array( array( __( 'Directive', 'durabl' ), 4 ), array( __( 'Value', 'durabl' ), 6 ) );
		if ( $width >= 3 ) {
			$columns = array( array( __( 'Directive', 'durabl' ), 4 ), array( __( 'Local value', 'durabl' ), 4 ), array( __( 'Master value', 'durabl' ), 4 ) );
		}
		foreach ( $rows as $index => $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cells[] = $this->cut( $this->scrub( $this->clean_cell( $cell ) ) );
			}
			$rows[ $index ] = array_slice( array_pad( $cells, count( $columns ), '' ), 0, count( $columns ) );
		}

		return array(
			'type'    => 'table',
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/** The "System" value of phpinfo() without its second token, the node name; a value of fewer than two tokens is kept. */
	private function without_node_name( string $html ): string {
		$parts = preg_split( '/\s+/u', $this->clean_cell( $html ), 3 );
		if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
			return $html;
		}
		$parts[1] = SiteInformation::MASK;

		return implode( ' ', $parts );
	}

	/** One phpinfo() cell as plain text: no tags, entities decoded, whitespace collapsed. */
	private function clean_cell( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( (string) preg_replace( '#<br\s*/?>#i', ' ', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** A cell cut to {@see self::MAX_CELL_CHARS}; it runs after {@see self::scrub()}, so a cut never splits a path, host name or address before it is masked. */
	private function cut( string $text ): string {
		return mb_strlen( $text ) > self::MAX_CELL_CHARS ? mb_substr( $text, 0, self::MAX_CELL_CHARS ) . "\u{2026}" : $text;
	}

	/**
	 * Free text without the server's folders, host name and addresses: the WordPress,
	 * content and plugin folders become `~/` (or `.../name/` when outside the WordPress
	 * folder, as in {@see SiteInformation::masked()}), every ancestor of the WordPress folder becomes
	 * `.../` when it has at least two path components (a system tree such as `/usr/` is skipped above
	 * the direct parent; each folder is also masked without its trailing slash before a separator), the host name `***` as a whole word, then every IP address is masked.
	 */
	private function scrub( string $text ): string {
		$roots = array();
		// A site installed at the file system root has no folder to cut: replacing `/` would
		// rewrite every slash and leave nothing readable.
		foreach ( array( $this->wordpress_folder, (string) realpath( $this->wordpress_folder ) ) as $root ) {
			if ( '' !== $root && '/' !== $this->folder( $root ) ) {
				$roots[ $this->folder( $root ) ] = '~/';
			}
		}
		foreach ( array( WP_CONTENT_DIR, WP_PLUGIN_DIR ) as $root ) {
			$folder = $this->folder( $root );
			if ( '/' !== $folder && ! isset( $roots[ $folder ] ) ) {
				$roots[ $folder ] = '.../' . basename( $folder ) . '/';
			}
		}

		// phpinfo() also lists folders next to the WordPress one or above it (upload_tmp_dir, error_log,
		// include_path), which name the hosting account. Every ancestor of the WordPress folder is masked
		// when it is deep enough to be one (`/var/www/`, `/home/account/`), never `/home/` or `/`. The
		// direct parent is always masked; a higher one is skipped inside a system tree (`/usr/`, `/opt/`),
		// where PHP's own folders live.
		foreach ( array( $this->wordpress_folder, (string) realpath( $this->wordpress_folder ) ) as $root ) {
			if ( '' === $root ) {
				continue;
			}
			$path   = rtrim( str_replace( '\\', '/', $root ), '/' );
			$direct = true;
			while ( true ) {
				$parent = dirname( $path );
				if ( $parent === $path || '.' === $parent ) {
					break;
				}
				$path       = $parent;
				$ancestor   = $this->folder( $path );
				$components = explode( '/', trim( $ancestor, '/' ) );
				if (
					count( $components ) >= 2
					&& ( $direct || ! in_array( $components[0], self::SYSTEM_TREES, true ) )
					&& ! isset( $roots[ $ancestor ] )
				) {
					$roots[ $ancestor ] = '.../';
				}
				$direct = false;
			}
		}

		// A value equal to a masked folder has no trailing slash (`open_basedir=/home/acct:/tmp`):
		// mask it when a separator or the end of the text follows. Longest folder first, and before
		// the slash forms, which would otherwise cut into the folder's parent.
		// A Windows server prints these folders with backslashes; mask that spelling too.
		foreach ( $roots as $folder => $mask ) {
			$roots[ str_replace( '/', '\\', $folder ) ] = $mask;
		}
		uksort(
			$roots,
			static function ( string $a, string $b ): int {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $roots as $folder => $mask ) {
			$text = (string) preg_replace( '/' . preg_quote( rtrim( $folder, '/' ), '/' ) . '(?=[:;,\s"\']|$)/', addcslashes( rtrim( $mask, '/' ), '\\$' ), $text );
		}

		// strtr() tries the longest folder first, so `/var/www/wp-content/` wins over `/var/www/`.
		$text = strtr( $text, $roots );

		// The server's host name (phpinfo()'s System row) names a machine on the host's network;
		// the report names the site, not the server. It is matched as a whole word, so a short
		// name does not cut into longer words.
		foreach ( $this->host_names() as $host ) {
			if ( strlen( $host ) > 1 ) {
				$text = (string) preg_replace( '/(?<![A-Za-z0-9-])' . preg_quote( $host, '/' ) . '(?![A-Za-z0-9-])/i', SiteInformation::MASK, $text );
			}
		}

		return RecentLogs::clean_line( $text, SiteInformation::MASK );
	}

	/**
	 * The message without the account values of the finding's context (`user_login`,
	 * `user_email`), each as a whole value: a letter, digit, `_`, `.`, `-` or `@` next to it
	 * means it is part of a longer word.
	 *
	 * @param array<string, mixed> $context
	 */
	private function without_accounts( string $message, array $context ): string {
		// An invalid byte would make the /u pattern fail and blank the whole message.
		if ( 1 !== preg_match( '//u', $message ) ) {
			$message = (string) Mb::scrub( $message, 'UTF-8' );
		}
		foreach ( array( 'user_login', 'user_email' ) as $key ) {
			if ( ! isset( $context[ $key ] ) || ! is_string( $context[ $key ] ) || '' === $context[ $key ] ) {
				continue;
			}
			$account = $context[ $key ];
			if ( 1 !== preg_match( '//u', $account ) ) {
				$account = (string) Mb::scrub( $account, 'UTF-8' );
			}
			// Fail closed: a failed pattern gives an empty message, never the unmasked one.
			$message = (string) preg_replace(
				'/(?<![\p{L}\p{N}_.@-])' . preg_quote( $account, '/' ) . '(?![\p{L}\p{N}_.@-])/iu',
				SiteInformation::MASK,
				$message
			);
		}

		return $message;
	}

	/**
	 * The server's host names, read once per report and only where the server allows
	 * `php_uname()` and `gethostname()`.
	 *
	 * @return array<int, string>
	 */
	private function host_names(): array {
		if ( null === $this->host_names ) {
			$this->host_names = array();
			if ( $this->function_available( 'php_uname' ) ) {
				$this->host_names[] = php_uname( 'n' );
			}
			if ( $this->function_available( 'gethostname' ) ) {
				$this->host_names[] = (string) gethostname();
			}
		}

		return $this->host_names;
	}

	/**
	 * Whether a function can be called on this server. A seam for tests.
	 */
	protected function function_available( string $name ): bool {
		return SiteInformation::callable( $name );
	}

	/** A folder with forward slashes and one trailing slash. */
	private function folder( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' ) . '/';
	}

	/**
	 * The cells section.
	 *
	 * @param array<int, array<int, mixed>> $rows
	 * @return array<int, array<int, string>>
	 */
	private function cells( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array_map( array( $this, 'text_of' ), $row );
		}

		return $out;
	}

	/**
	 * A value as text: booleans Yes/No, null a dash, a list of scalars comma separated,
	 * any other array compact JSON.
	 *
	 * @param mixed $value
	 */
	private function text_of( $value ): string {
		if ( null === $value || '' === $value ) {
			return self::DASH;
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'durabl' ) : __( 'No', 'durabl' );
		}
		if ( is_array( $value ) ) {
			if ( array() === $value ) {
				return self::DASH;
			}
			if ( array_values( $value ) === $value && array() === array_filter( $value, 'is_array' ) ) {
				return implode( ', ', array_map( array( $this, 'text_of' ), $value ) );
			}

			return (string) wp_json_encode( $value );
		}

		return is_scalar( $value ) ? (string) $value : self::DASH;
	}

	/** A byte count as "12.3 MB". */
	private static function bytes( int $bytes ): string {
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$value = (float) max( 0, $bytes );
		$unit  = 0;
		$last  = count( $units ) - 1;
		while ( $value >= 1024 && $unit < $last ) {
			$value /= 1024;
			++$unit;
		}

		return ( 0 === $unit ? (string) (int) $value : number_format( $value, 1, '.', '' ) ) . ' ' . $units[ $unit ];
	}

	/**
	 * The section section.
	 *
	 * @param array<int, array<string, mixed>> $blocks
	 * @return Section
	 */
	private function section( string $title, array $blocks ): array {
		return array(
			'title'  => $title,
			'blocks' => array() === $blocks ? array( $this->text( __( 'Not available.', 'durabl' ) ) ) : $blocks,
		);
	}

	/**
	 * The pairs section.
	 *
	 * @param array<int, array<int, mixed>> $rows Label and value pairs.
	 * @return array<string, mixed>
	 */
	private function pairs( array $rows ): array {
		return array(
			'type' => 'pairs',
			'rows' => $this->cells( $rows ),
		);
	}

	/**
	 * A table, or the `$none` text when there is no row. A column's width is its pixels in the
	 * design's 802 px table; a column without one (`null`) shares what the others leave.
	 *
	 * @param array<int, array{0: string, 1: float|int|null}> $columns
	 * @param array<int, array<int, mixed>>                   $rows
	 * @return array<string, mixed>
	 */
	private function table( array $columns, array $rows, string $none = '' ): array {
		if ( array() === $rows ) {
			return $this->text( '' !== $none ? $none : __( 'Not available.', 'durabl' ) );
		}

		$fixed = 0.0;
		$open  = 0;
		foreach ( $columns as $column ) {
			null === $column[1] ? ++$open : $fixed += (float) $column[1];
		}
		$rest = $open > 0 ? max( 1.0, ( self::TABLE_WIDTH - $fixed ) / $open ) : 0.0;
		foreach ( $columns as $index => $column ) {
			$columns[ $index ][1] = null === $column[1] ? $rest : $column[1];
		}

		return array(
			'type'    => 'table',
			'columns' => $columns,
			'rows'    => $this->cells( $rows ),
		);
	}

	/**
	 * A subtitle above a table.
	 *
	 * @return array<string, mixed>
	 */
	private function subtitle( string $text ): array {
		return array(
			'type' => 'subtitle',
			'text' => $text,
		);
	}

	/**
	 * Whether `$name` is on an allowlist, whatever its letter case.
	 *
	 * @param array<int, string> $allowed
	 */
	private static function listed( string $name, array $allowed ): bool {
		return in_array( strtolower( $name ), array_map( 'strtolower', $allowed ), true );
	}

	/**
	 * What is missing, as one text: "Some missing (a, b)".
	 *
	 * @param array<int, string> $names
	 */
	private function missing( array $names ): string {
		/* translators: %s: a list of names. */
		return sprintf( __( 'Some missing (%s)', 'durabl' ), implode( ', ', $names ) );
	}

	/**
	 * A Unix time or an ISO date as a UTC text in `$format`, with " UTC" after it; a dash when it is no date.
	 *
	 * @param int|string $time
	 */
	private static function stamp( $time, string $format ): string {
		$at = is_int( $time ) ? $time : strtotime( (string) $time );
		if ( false === $at ) {
			return self::DASH;
		}

		/* translators: %s: a date and time. */
		return sprintf( __( '%s UTC', 'durabl' ), gmdate( $format, $at ) );
	}

	/**
	 * A paragraph of text.
	 *
	 * @return array<string, mixed>
	 */
	private function text( string $text ): array {
		return array(
			'type' => 'text',
			'text' => $text,
		);
	}

	/**
	 * A highlighted note.
	 *
	 * @return array<string, mixed>
	 */
	private function warning( string $text ): array {
		return array(
			'type' => 'warning',
			'text' => $text,
		);
	}
}
