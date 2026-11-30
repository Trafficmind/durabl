<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\QuickActions\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * A Durabl section in Tools → Site Health → Info, so the plugin's state travels with
 * core's "Copy site info to clipboard". It shows the diagnostics report's own sections
 * that core does not already cover (WordPress, server, database, theme and plugins are
 * core's). Built on that screen only, and not journaled — it is not a download.
 *
 * No Scope gate, for the reason {@see PrivateStorageHealthCheck} has none: Site Health
 * is a site-admin screen with no Network Admin counterpart.
 */
class DiagnosticsSiteHealth {

	/** @var Diagnostics */
	private $diagnostics;

	public function __construct( Diagnostics $diagnostics ) {
		$this->diagnostics = $diagnostics;
	}

	/**
	 * Add the section to core's list.
	 *
	 * @param array<string, mixed> $info Core's sections.
	 * @return array<string, mixed>
	 */
	public function add_section( $info ): array {
		$info = is_array( $info ) ? $info : array();

		$info['durabl'] = array(
			'label'  => __( 'Durabl', 'durabl' ),
			'fields' => $this->fields( $this->diagnostics->collect() ),
		);

		return $info;
	}

	/**
	 * The report as core's label/value rows. `debug` is what the clipboard copy reads.
	 *
	 * @param array<string, mixed> $report The diagnostics report.
	 * @return array<string, array{label: string, value: string, debug: mixed}>
	 */
	private function fields( array $report ): array {
		$plugin     = $report['plugin'];
		$connection = $report['connection'];
		$protection = $report['protection'];
		$files      = $report['filesystem'];
		$ip         = $report['ip_detection'];

		/** @var array<string, bool> $headers_present Whether each forwarding header was sent (Diagnostics::ip_detection()). */
		$headers_present = $ip['headers_present'];
		$headers         = array_keys(
			array_filter(
				$headers_present,
				static function ( bool $present ): bool {
					return $present;
				}
			)
		);
		$logs            = $report['recent_logs'];
		$scan            = $report['scan']['last_run'];

		$storage_problems = array();
		foreach ( $files['private_storage_folders'] as $name => $folder ) {
			if ( null === $folder ) {
				continue;
			}
			$missing  = ! (bool) $folder['exists'] && empty( $folder['can_create'] );
			$readonly = (bool) $folder['exists'] && ! (bool) $folder['writable'];
			if ( $missing || $readonly ) {
				$storage_problems[] = $name . ': ' . $this->folder( $folder );
			}
		}
		/** @var array<string, array{next_run: string, overdue: bool}> $cron The plugin's cron events (Diagnostics::cron()). */
		$cron    = $report['cron'];
		$overdue = array_keys(
			array_filter(
				$cron,
				static function ( array $event ): bool {
					return $event['overdue'];
				}
			)
		);

		$rows = array(
			'version'         => array( __( 'Version', 'durabl' ), $plugin['version'] ),
			'schema_version'  => array( __( 'Database schema', 'durabl' ), $plugin['schema_version'] ),
			'missing_tables'  => array( __( 'Missing tables', 'durabl' ), $plugin['missing_tables'] ?? __( 'Could not be checked', 'durabl' ) ),
			'table_size'      => array( __( 'Database size', 'durabl' ), $this->tables( $plugin['tables'] ) ),
			'connection'      => array( __( 'Trafficmind connection', 'durabl' ), $connection['state'] ),
			'last_sync'       => array( __( 'Last sync', 'durabl' ), $connection['last_sync'] ),
			'domain_binding'  => array( __( 'Domain link', 'durabl' ), $connection['domain_binding'] ),
			'domain_status'   => array( __( 'Domain status', 'durabl' ), $connection['domain_assignment_status'] ),
			'subscription'    => array( __( 'Subscription', 'durabl' ), $connection['subscription_status'] ),
			'features'        => array( __( 'Features', 'durabl' ), $connection['features'] ),
			'protection'      => array( __( 'Protection runs', 'durabl' ), $protection['protection'] ),
			'live_traffic'    => array( __( 'Live Traffic logging', 'durabl' ), $protection['live_traffic_logging'] ),
			'private_storage' => array( __( 'Private storage folder', 'durabl' ), $this->folder( $files['private_storage'] ) ),
			'wp_content'      => array( __( 'wp-content folder', 'durabl' ), $this->folder( $files['wp_content'] ) ),
			'uploads'         => array( __( 'Uploads folder', 'durabl' ), $this->folder( $files['uploads'] ) ),
			'plugins_folder'  => array( __( 'Plugins folder', 'durabl' ), $this->folder( $files['plugins'] ) ),
			'storage_folders' => array( __( 'Private storage problems', 'durabl' ), $storage_problems ),
			'direct_access'   => array( __( 'Direct file access', 'durabl' ), $files['direct_access'] ),
			'geoip_country'   => array( __( 'Country database', 'durabl' ), $this->data_file( $report['data_files']['geoip_country'] ) ),
			'geoip_asn'       => array( __( 'Network (ASN) database', 'durabl' ), $this->data_file( $report['data_files']['geoip_asn'] ) ),
			'ip_blacklist'    => array( __( 'IP blacklist', 'durabl' ), $this->data_file( $report['data_files']['ip_blacklist_v4'] ) ),
			'domain_list'     => array( __( 'Domain blocklist', 'durabl' ), $this->data_file( $report['data_files']['domain_blocklist'] ) ),
			'heartbeat'       => array( __( 'Last heartbeat', 'durabl' ), $this->heartbeat( $report['heartbeat'] ) ),
			'scan_running'    => array( __( 'Scan running', 'durabl' ), $report['scan']['running'] ),
			'last_scan'       => array( __( 'Last scan', 'durabl' ), null === $scan ? __( 'Never', 'durabl' ) : $scan['status'] . ', ' . $scan['finished_at'] ),
			'log_counts'      => array(
				__( 'Logged in the last 24 hours', 'durabl' ),
				/* translators: 1: warnings, 2: errors, 3: fatal errors. */
				sprintf( __( '%1$d warnings, %2$d errors, %3$d fatal', 'durabl' ), $logs['counts']['warning'] ?? 0, $logs['counts']['error'] ?? 0, $logs['counts']['fatal'] ?? 0 ),
			),
			'log_top'         => array( __( 'Most frequent log message', 'durabl' ), isset( $logs['top'][0] ) ? $logs['top'][0]['count'] . ' × ' . $logs['top'][0]['message'] : null ),
			'ip_method'       => array( __( 'Visitor IP source', 'durabl' ), '' === $ip['method'] ? __( 'Automatic', 'durabl' ) : $ip['method'] ),
			'ip_recommended'  => array( __( 'Recommended IP source', 'durabl' ), $ip['recommended'] ),
			'trusted_preset'  => array( __( 'Trusted proxy preset', 'durabl' ), $ip['trusted_preset'] ),
			'trusted_proxies' => array( __( 'Trusted proxies', 'durabl' ), $ip['trusted_proxies'] ),
			'proxy_headers'   => array( __( 'Proxy headers on this request', 'durabl' ), $headers ),
			'cron_events'     => array( __( 'Scheduled events', 'durabl' ), count( $report['cron'] ) ),
			'cron_overdue'    => array( __( 'Overdue events', 'durabl' ), $overdue ),
		);

		$fields = array();
		foreach ( $rows as $key => $row ) {
			$fields[ $key ] = array(
				'label' => $row[0],
				'value' => $this->text( $row[1] ),
				'debug' => $row[1],
			);
		}

		return $fields;
	}

	/**
	 * A folder's state in words.
	 *
	 * @param array<string, bool|null> $folder
	 */
	private function folder( array $folder ): string {
		if ( true !== $folder['exists'] ) {
			return empty( $folder['can_create'] ) ? __( 'Missing, cannot be created', 'durabl' ) : __( 'Not created yet', 'durabl' );
		}
		if ( true === $folder['writable'] ) {
			return __( 'Writable', 'durabl' );
		}

		return false === $folder['owner_matches'] ? __( 'Not writable, owned by another user', 'durabl' ) : __( 'Not writable', 'durabl' );
	}

	/**
	 * The plugin's tables' size in words, naming the largest.
	 *
	 * @param array<string, array{rows: int, bytes: int}>|null $tables
	 */
	private function tables( ?array $tables ): string {
		if ( null === $tables ) {
			return __( 'Could not be checked', 'durabl' );
		}

		$bytes = array_sum( array_column( $tables, 'bytes' ) );
		uasort(
			$tables,
			static function ( array $a, array $b ): int {
				return $b['bytes'] <=> $a['bytes'];
			}
		);
		$largest = (string) key( $tables );

		return '' === $largest
			? (string) size_format( $bytes )
			/* translators: 1: total size, 2: table name, 3: its size. */
			: sprintf( __( '%1$s (largest: %2$s, %3$s)', 'durabl' ), size_format( $bytes ), $largest, size_format( $tables[ $largest ]['bytes'] ) );
	}

	/**
	 * A downloaded data file's age in words.
	 *
	 * @param array<string, mixed>|null $file
	 */
	private function data_file( ?array $file ): string {
		if ( null === $file ) {
			return __( 'Not downloaded', 'durabl' );
		}

		/* translators: %d: number of days. */
		return sprintf( _n( 'Updated %d day ago', 'Updated %d days ago', $file['age_days'], 'durabl' ), $file['age_days'] );
	}

	/**
	 * The last heartbeat attempt in words.
	 *
	 * @param array{at: int, outcome: string, status: int}|null $attempt
	 */
	private function heartbeat( ?array $attempt ): string {
		if ( null === $attempt ) {
			return __( 'Not sent yet', 'durabl' );
		}

		$when = gmdate( 'Y-m-d H:i', (int) $attempt['at'] ) . ' UTC';
		if ( $attempt['status'] > 0 ) {
			return $attempt['outcome'] . ' (HTTP ' . $attempt['status'] . '), ' . $when;
		}

		return $attempt['outcome'] . ', ' . $when;
	}

	/**
	 * A value as the screen shows it.
	 *
	 * @param mixed $value The value.
	 */
	private function text( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'durabl' ) : __( 'No', 'durabl' );
		}
		if ( is_array( $value ) ) {
			return array() === $value ? __( 'None', 'durabl' ) : implode( ', ', array_map( 'strval', $value ) );
		}
		if ( null === $value || '' === $value ) {
			return '—';
		}

		return (string) $value;
	}
}
