<?php
/**
 * Site information report: the design of the site information PDF, a technical
 * snapshot of the site for troubleshooting. Rendered as its own wide page
 * (`document`), not as an email. The PDF itself is drawn by
 * `Tools\SiteInformation\Report\ReportPdf`, which keeps the same sections,
 * labels and allowlists.
 *
 * Expects `$data` with `site`, `site_host`, `created_at` and one array per
 * section, all values already formatted: `summary`, `durabl`, `server`,
 * `time`, `database`, `wordpress`, `extensions`, `cron`, `file_access`,
 * `firewall`, `client_ip` (label/value sections, keys below), `dropins` (a
 * string), and the row lists `tables` (name, engine, rows, size, collation),
 * `constants` (name, value), `plugins` and `themes` (name, slug, version,
 * status), `mu_plugins` (file, status), `events` (next run, hook), `hooks`
 * (hook, priority, class, function) and `headers` (header, value).
 */

defined( 'ABSPATH' ) || exit;

/*
 * The report is a file anyone holding its link can read, so only these rows ever reach it,
 * whatever a producer passes: the non-secret wp-config.php constants (never DB_PASSWORD,
 * the keys and salts or a plugin's API key) and the client-IP headers (never Cookie or
 * Authorization).
 */
$durabl_constants = array(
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
$durabl_headers   = array( 'tm-client-ip', 'x-forwarded-for', 'x-real-ip', 'cf-connecting-ip', 'remote_addr' );
$durabl_allowed   = static function ( array $rows, array $names ): array {
	return array_values(
		array_filter(
			$rows,
			static function ( array $row ) use ( $names ): bool {
				return in_array( strtolower( (string) ( $row[0] ?? '' ) ), $names, true );
			}
		)
	);
};

/** Inner width of the report's tables: the 804px content column less its 1px borders. */
$durabl_width = 802;

// A two-column label/value table: the design's 280px label column, no head.
$durabl_details = static function ( array $rows ) use ( $durabl_width ): array {
	return array(
		'head'    => false,
		'width'   => $durabl_width,
		'columns' => array(
			array(
				'label' => '',
				'width' => 280,
			),
			array( 'label' => '' ),
		),
		'rows'    => $rows,
	);
};

// A table with a head row; the design centres every head label.
$durabl_list = static function ( array $columns, array $rows ) use ( $durabl_width ): array {
	return array(
		'width'      => $durabl_width,
		'head_align' => 'center',
		'columns'    => $columns,
		'rows'       => array_map( 'array_values', $rows ),
	);
};

$durabl_count = static function ( string $title, array $rows ): string {
	return sprintf( $title, number_format_i18n( count( $rows ) ) );
};

return array(
	'document' => true,
	'subject'  => sprintf(
		/* translators: 1: the site's name. */
		__( '[%1$s] Site information report', 'durabl' ),
		$data['site']
	),
	'heading'  => __( 'Site information report', 'durabl' ),
	'meta'     => sprintf(
		/* translators: 1: the site's host name, 2: when the report was created. */
		__( '%1$s · Created %2$s', 'durabl' ),
		$data['site_host'],
		$data['created_at']
	),
	'intro'    => __( 'This report contains technical information about this WordPress site for troubleshooting. It excludes visitor data and masks IP addresses, server paths and credential values it recognizes. Masking is heuristic and cannot remove every secret or sensitive value, so review the report before sharing it', 'durabl' ),
	'tables'   => array(
		'summary'     => $durabl_details(
			array(
				array( __( 'Checks', 'durabl' ), $data['summary']['checks'] ),
				array( __( 'Connectivity', 'durabl' ), $data['summary']['connectivity'] ),
				array( __( 'Firewall', 'durabl' ), $data['summary']['firewall'] ),
			)
		),
		'durabl'      => $durabl_details(
			array(
				array( __( 'Plugin version', 'durabl' ), $data['durabl']['version'] ),
				array( __( 'Threat data', 'durabl' ), $data['durabl']['threat_data'] ),
				array( __( 'Background tasks', 'durabl' ), $data['durabl']['background_tasks'] ),
				array( __( 'Settings storage', 'durabl' ), $data['durabl']['settings_storage'] ),
				array( __( 'Structured settings', 'durabl' ), $data['durabl']['structured_settings'] ),
			)
		),
		'server'      => $durabl_details(
			array(
				array( __( 'Web server', 'durabl' ), $data['server']['web_server'] ),
				array( __( 'Operating system', 'durabl' ), $data['server']['os'] ),
				array( __( 'Process owner', 'durabl' ), $data['server']['process_owner'] ),
				array( __( 'PHP version', 'durabl' ), $data['server']['php_version'] ),
				array( __( 'Error display', 'durabl' ), $data['server']['error_display'] ),
				array( __( 'Memory limit', 'durabl' ), $data['server']['memory_limit'] ),
				array( __( 'Memory usage', 'durabl' ), $data['server']['memory_usage'] ),
			)
		),
		'time'        => $durabl_details(
			array(
				array( __( 'Server time', 'durabl' ), $data['time']['server_time'] ),
				array( __( 'Trafficmind network time', 'durabl' ), $data['time']['network_time'] ),
				array( __( 'Network time offset', 'durabl' ), $data['time']['network_offset'] ),
				array( __( 'NTP offset', 'durabl' ), $data['time']['ntp_offset'] ),
				array( __( 'NTP sync', 'durabl' ), $data['time']['ntp_sync'] ),
				array( __( 'Two-factor time source', 'durabl' ), $data['time']['two_factor'] ),
				array( __( 'WordPress time zone', 'durabl' ), $data['time']['time_zone'] ),
			)
		),
		'database'    => $durabl_details(
			array(
				array( __( 'Database server', 'durabl' ), $data['database']['server'] ),
				array( __( 'Database size', 'durabl' ), $data['database']['size'] ),
				array( __( 'Durabl tables', 'durabl' ), $data['database']['durabl_tables'] ),
				array( __( 'Privileges', 'durabl' ), $data['database']['privileges'] ),
				array( __( 'Table prefix', 'durabl' ), $data['database']['prefix'] ),
				array( __( 'Character set', 'durabl' ), $data['database']['charset'] ),
				array( __( 'Max packet size', 'durabl' ), $data['database']['max_packet'] ),
				array( __( 'SQL mode', 'durabl' ), $data['database']['sql_mode'] ),
			)
		),
		'db_tables'   => $durabl_list(
			array(
				array( 'label' => __( 'Table', 'durabl' ) ),
				array(
					'label' => __( 'Engine', 'durabl' ),
					'width' => 107,
				),
				array(
					'label' => __( 'Rows', 'durabl' ),
					'width' => 93,
				),
				array(
					'label' => __( 'Size', 'durabl' ),
					'width' => 108,
				),
				array(
					'label' => __( 'Collation', 'durabl' ),
					'width' => 228,
				),
			),
			$data['tables']
		),
		'wordpress'   => $durabl_details(
			array(
				array( __( 'WordPress version', 'durabl' ), $data['wordpress']['version'] ),
				array( __( 'Installation', 'durabl' ), $data['wordpress']['installation'] ),
				array( __( 'Site address', 'durabl' ), $data['wordpress']['site_address'] ),
				array( __( 'Root folder', 'durabl' ), $data['wordpress']['root_folder'] ),
				array( __( 'Content folder', 'durabl' ), $data['wordpress']['content_folder'] ),
				array( __( 'Plugins folder', 'durabl' ), $data['wordpress']['plugins_folder'] ),
				array( __( 'Durabl backups', 'durabl' ), $data['wordpress']['backups'] ),
			)
		),
		'constants'   => $durabl_list(
			array(
				array(
					'label' => __( 'Constant', 'durabl' ),
					'width' => 430,
				),
				array( 'label' => __( 'Value', 'durabl' ) ),
			),
			$durabl_allowed( $data['constants'], array_map( 'strtolower', $durabl_constants ) )
		),
		'extensions'  => $durabl_details(
			array(
				array( __( 'cURL', 'durabl' ), $data['extensions']['curl'] ),
				array( __( 'cURL protocols', 'durabl' ), $data['extensions']['curl_protocols'] ),
				array( __( 'OpenSSL', 'durabl' ), $data['extensions']['openssl'] ),
				array( __( 'ZipArchive', 'durabl' ), $data['extensions']['zip_archive'] ),
				array( __( 'zip command', 'durabl' ), $data['extensions']['zip_command'] ),
				array( __( 'MCrypt', 'durabl' ), $data['extensions']['mcrypt'] ),
			)
		),
		'plugins'     => $durabl_list(
			array(
				array(
					'label' => __( 'Plugin', 'durabl' ),
					'width' => 281,
				),
				array( 'label' => __( 'Slug', 'durabl' ) ),
				array(
					'label' => __( 'Version', 'durabl' ),
					'width' => 102,
				),
				array(
					'label' => __( 'Status', 'durabl' ),
					'width' => 100,
				),
			),
			$data['plugins']
		),
		'mu_plugins'  => $durabl_list(
			array(
				array( 'label' => __( 'File', 'durabl' ) ),
				array(
					'label' => __( 'Status', 'durabl' ),
					'width' => 199,
				),
			),
			$data['mu_plugins']
		),
		'dropins'     => $durabl_details(
			array(
				array( __( 'Drop-ins', 'durabl' ), $data['dropins'] ),
			)
		),
		'themes'      => $durabl_list(
			array(
				array(
					'label' => __( 'Theme', 'durabl' ),
					'width' => 285,
				),
				array( 'label' => __( 'Slug', 'durabl' ) ),
				array(
					'label' => __( 'Version', 'durabl' ),
					'width' => 128,
				),
				array(
					'label' => __( 'Status', 'durabl' ),
					'width' => 135,
				),
			),
			$data['themes']
		),
		'cron'        => $durabl_details(
			array(
				array( __( 'WP-Cron', 'durabl' ), $data['cron']['wp_cron'] ),
				array( __( 'Scheduled events', 'durabl' ), $data['cron']['events'] ),
			)
		),
		'events'      => $durabl_list(
			array(
				array(
					'label' => __( 'Next run (UTC)', 'durabl' ),
					'width' => 276,
				),
				array( 'label' => __( 'Hook', 'durabl' ) ),
			),
			$data['events']
		),
		'hooks'       => $durabl_list(
			array(
				array(
					'label' => __( 'Hook', 'durabl' ),
					'width' => 162,
				),
				array(
					'label' => __( 'Priority', 'durabl' ),
					'width' => 88,
				),
				array( 'label' => __( 'Class', 'durabl' ) ),
				array( 'label' => __( 'Function', 'durabl' ) ),
			),
			$data['hooks']
		),
		'file_access' => $durabl_details(
			array(
				array( __( 'Plugin folder', 'durabl' ), $data['file_access']['plugin_folder'] ),
				array( __( 'Data folder', 'durabl' ), $data['file_access']['data_folder'] ),
				array( 'wp-config.php', $data['file_access']['wp_config'] ),
				array( '.user.ini', $data['file_access']['user_ini'] ),
			)
		),
		'firewall'    => $durabl_details(
			array(
				array( __( 'Status', 'durabl' ), $data['firewall']['status'] ),
				array( __( 'Loads', 'durabl' ), $data['firewall']['loads'] ),
				array( __( 'Rule storage', 'durabl' ), $data['firewall']['rule_storage'] ),
				array( __( 'Log folder', 'durabl' ), $data['firewall']['log_folder'] ),
				array( __( 'Config file permissions', 'durabl' ), $data['firewall']['config_permissions'] ),
				array( __( 'Recently removed log files', 'durabl' ), $data['firewall']['removed_logs'] ),
				array( __( '.htaccess auto_prepend_file', 'durabl' ), $data['firewall']['htaccess_prepend'] ),
				array( __( '.user.ini auto_prepend_file', 'durabl' ), $data['firewall']['user_ini_prepend'] ),
			)
		),
		'client_ip'   => $durabl_details(
			array(
				array( __( 'Detected IP', 'durabl' ), $data['client_ip']['detected'] ),
				array( __( 'Proxy or CDN provider', 'durabl' ), $data['client_ip']['provider'] ),
			)
		),
		'headers'     => $durabl_list(
			array(
				array(
					'label' => __( 'Header', 'durabl' ),
					'width' => 331,
				),
				array( 'label' => __( 'Value', 'durabl' ) ),
			),
			$durabl_allowed( $data['headers'], $durabl_headers )
		),
	),
	'data'     => array(
		'summary_title'     => __( 'Summary', 'durabl' ),
		'durabl_title'      => __( 'Durabl', 'durabl' ),
		'server_title'      => __( 'Server', 'durabl' ),
		'time_title'        => __( 'Time', 'durabl' ),
		'database_title'    => __( 'Database', 'durabl' ),
		/* translators: %s: number of database tables. */
		'db_tables_title'   => $durabl_count( __( 'Tables (%s)', 'durabl' ), $data['tables'] ),
		'wordpress_title'   => __( 'WordPress', 'durabl' ),
		/* translators: %s: number of wp-config.php constants. */
		'constants_title'   => $durabl_count( __( 'wp-config.php constants (%s)', 'durabl' ), $durabl_allowed( $data['constants'], array_map( 'strtolower', $durabl_constants ) ) ),
		'extensions_title'  => __( 'PHP extensions', 'durabl' ),
		'components_title'  => __( 'Plugins and themes', 'durabl' ),
		/* translators: %s: number of plugins. */
		'plugins_title'     => $durabl_count( __( 'Plugins (%s)', 'durabl' ), $data['plugins'] ),
		/* translators: %s: number of must-use plugins. */
		'mu_plugins_title'  => $durabl_count( __( 'Must-use plugins (%s)', 'durabl' ), $data['mu_plugins'] ),
		'dropins_title'     => __( 'Drop-ins', 'durabl' ),
		/* translators: %s: number of themes. */
		'themes_title'      => $durabl_count( __( 'Themes (%s)', 'durabl' ), $data['themes'] ),
		'cron_title'        => __( 'Scheduled tasks', 'durabl' ),
		/* translators: %s: number of scheduled events. */
		'events_title'      => $durabl_count( __( 'Events (%s)', 'durabl' ), $data['events'] ),
		'hooks_title'       => __( 'Sign-in hooks', 'durabl' ),
		'file_access_title' => __( 'File access', 'durabl' ),
		'firewall_title'    => __( 'Firewall', 'durabl' ),
		'client_ip_title'   => __( 'Client IP', 'durabl' ),
		'headers_title'     => __( 'Headers received', 'durabl' ),
	),
);
