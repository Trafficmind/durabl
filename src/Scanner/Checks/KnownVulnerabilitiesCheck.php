<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces known CVEs for installed plugins, themes, WordPress core, and PHP.
 *
 * The plugin's only job is to POST the installed-component manifest to the
 * Trafficmind api-gateway in one or more batched HTTP calls, then turn the raw upstream
 * vulnerability records the gateway returns into CheckFinding objects.
 * All upstream cache / cron / persistence lives on the gateway.
 *
 * **The manifest is sent only under an explicit grant** —
 * {@see ConsentService::AGREEMENT_VULNERABILITY_SCAN}, the "Vulnerability
 * database lookup" checkbox on Settings → General → Privacy and data, off
 * until an administrator turns it on. The manifest is the one scan payload
 * describing the site's installed software rather than the service being
 * consumed, and the daily scan is on by default, so ungated it left before its
 * owner had registered anything. The grant is the consent, deliberately **not**
 * the installation token: the check is meant to work on an unconnected site,
 * so this gate must never grow a credentials condition.
 *
 * The gate lives here rather than in `CheckRegistry::enabled()` on purpose — a
 * grant toggled between two HTTP steps of one run would otherwise shift every
 * later checkpoint index, the hazard the remote-malware pair is arranged around.
 *
 * The three free-text fields the gateway returns — the component name, and each
 * CVE's name and description — arrive **HTML-encoded**, the way the upstream
 * database serves them: `/plugin/v1/wordpress/vulnerability-scan` republishes the
 * cached payload verbatim, and the panel's own decoding sits on its materialiser,
 * not on this route. A finding is plain text that every surface escapes on output,
 * so they are decoded once here via `CheckFinding::plain_text()`.
 *
 * Skipping is **not** silent: it raises a low `TYPE_CONFIG_ISSUE` naming the
 * checkbox. The check's own scan option is enabled by default and the Scan screen
 * renders that toggle from `ScanGeneral::all_states()`, which knows nothing about
 * the consent — so an ungated skip showed the switch on, reported no
 * vulnerability issues, and presented an unchecked site as clean. A failed gateway
 * call raises the same finding with the HTTP status, for the same reason.
 *
 * The manifest goes out in batches of at most {@see self::MAX_ITEMS_PER_REQUEST}
 * components, core and PHP in the first — the gateway refuses a larger request
 * whole — and a spent stage budget pauses between batches with the rest of the
 * manifest in the checkpoint, so every batch is cut from the inventory read at
 * the start of the check.
 *
 * @phpstan-type VulnerabilityBatch array{core?:string,php?:string,plugins:array<string,string>,themes:array<string,string>}
 */
class KnownVulnerabilitiesCheck extends AbstractCheck {

	private const RESOURCE_KINDS = array( 'core', 'php', 'plugin', 'theme' );

	/**
	 * Components per gateway request: the panel's `MaxTotalItems`, which answers a
	 * larger request with a 400 for all of it.
	 */
	public const MAX_ITEMS_PER_REQUEST = 100;

	/**
	 * How many of the components the gateway did not look up the log line names.
	 */
	private const UNCHECKED_LOG_LIMIT = 20;

	private const CVSS_KEYS = array( 'cvss3', 'cvss4', 'cvss2' );

	private const VALID_SEVERITIES = array(
		'critical' => CheckFinding::SEVERITY_CRITICAL,
		'high'     => CheckFinding::SEVERITY_HIGH,
		'medium'   => CheckFinding::SEVERITY_MEDIUM,
		'low'      => CheckFinding::SEVERITY_LOW,
	);

	private const SEVERITY_RANK = array(
		CheckFinding::SEVERITY_LOW      => 1,
		CheckFinding::SEVERITY_MEDIUM   => 2,
		CheckFinding::SEVERITY_HIGH     => 3,
		CheckFinding::SEVERITY_CRITICAL => 4,
	);

	/** @var ScannerConnection */
	private $connection;

	public function __construct( ScannerConnection $connection ) {
		$this->connection = $connection;
	}

	public function id(): string {
		return ScanSettings::CHECK_KNOWN_VULNERABILITIES;
	}

	public function label(): string {
		return __( 'Checking for known vulnerabilities', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_VULNERABILITY_SCAN ) ) {
			$this->log_info(
				'known_vulnerabilities_no_consent',
				__( 'Vulnerability check skipped: the vulnerability database lookup has not been turned on, so no component inventory was sent', 'durabl' ),
				array( 'reason' => 'consent_not_granted' )
			);

			// A skipped check is not a clean one. This check's own scan option is
			// enabled by default and the Scan screen renders it from
			// ScanGeneral::all_states(), which knows nothing about the consent —
			// so without this the toggle reads "on", the run reports zero
			// vulnerability issues, and a security plugin presents an unchecked
			// site as clean. The one control that fixes it is a checkbox on a
			// different, network-admin-only screen, so the finding names it.
			// Same shape as the loopback-degradation finding in
			// PublicConfigCheck/SuspectedFilesCheck: a coverage signal, not a
			// security fact — which is why it is low and TYPE_CONFIG_ISSUE.
			return $this->complete(
				array(
					$this->low(
						CheckFinding::TYPE_CONFIG_ISSUE,
						__( 'Known-vulnerability check could not be completed', 'durabl' ),
						__( 'This check matches your WordPress, PHP, plugin and theme versions against the known-vulnerability database, which needs those versions to be sent to Trafficmind. That is off until you turn it on: enable "Vulnerability database lookup" under Settings → General → Privacy and data. Until then this scan reports no vulnerability issues because none were looked for, not because none exist.', 'durabl' ),
						array(
							'reason' => 'consent_not_granted',
							CheckFinding::DATA_COVERAGE_GAP => true,
						)
					),
				)
			);
		}

		$batches    = $this->resume_batches( $state ) ?? $this->batches( $this->build_manifest() );
		$vulnerable = (int) ( $state['vulnerable'] ?? 0 );
		$unchecked  = isset( $state['unchecked'] ) && is_array( $state['unchecked'] ) ? $state['unchecked'] : array();
		$findings   = array();

		while ( ! empty( $batches ) ) {
			$batch = array_shift( $batches );

			try {
				$payload = $this->connection->vulnerabilities( $batch );
			} catch ( ApiException $e ) {
				$this->log_api_error(
					'known_vulnerabilities_unavailable',
					__( 'Vulnerability scan could not be completed', 'durabl' ),
					$e
				);

				// The batches answered before this one keep their findings; the rest of
				// the inventory was not looked up, so the run must not read as clean.
				$this->log_unchecked( $unchecked );
				$findings[] = $this->incomplete_finding( $e );
				return $this->complete( $findings );
			}

			foreach ( $this->iterate_resources( $payload ) as $entry ) {
				$finding = $this->map_component( $entry );
				if ( null !== $finding ) {
					$findings[] = $finding;
					++$vulnerable;
				}
				$reason = $this->unchecked_reason( $entry );
				if ( null !== $reason ) {
					$unchecked[] = $reason;
				}
			}

			if ( ! empty( $batches ) && null !== $this->timer && $this->timer->exceeded() ) {
				return new CheckRunResult(
					$findings,
					array(
						'batches'    => $batches,
						'vulnerable' => $vulnerable,
						'unchecked'  => $unchecked,
					)
				);
			}
		}

		$this->log_unchecked( $unchecked );

		$this->log_info(
			'vuln_check_complete',
			sprintf(
				/* translators: %d: number of vulnerable components found */
				__( 'Vulnerability check finished (%d vulnerable component(s))', 'durabl' ),
				$vulnerable
			),
			array( 'components' => $vulnerable )
		);

		return $this->complete( $findings );
	}

	/**
	 * The batches a paused run left in its checkpoint, or null on a fresh run.
	 *
	 * An entry that is not an array is skipped. An array that is not a batch as
	 * batches() builds it makes the whole checkpoint unusable: null, so the run
	 * starts again from the inventory instead of sending a malformed request.
	 *
	 * @param array<string, mixed>|null $state
	 * @return list<VulnerabilityBatch>|null
	 */
	private function resume_batches( ?array $state ): ?array {
		if ( ! isset( $state['batches'] ) || ! is_array( $state['batches'] ) ) {
			return null;
		}

		$batches = array();
		foreach ( $state['batches'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$batch = self::resumed_batch( $entry );
			if ( null === $batch ) {
				return null;
			}
			$batches[] = $batch;
		}

		return $batches;
	}

	/**
	 * One checkpointed batch in the shape batches() builds, or null when it is not one.
	 *
	 * @param array<mixed> $entry
	 * @return VulnerabilityBatch|null
	 */
	private static function resumed_batch( array $entry ): ?array {
		$batch = array();
		if ( array_key_exists( 'core', $entry ) ) {
			if ( ! is_string( $entry['core'] ) ) {
				return null;
			}
			$batch['core'] = $entry['core'];
		}
		if ( array_key_exists( 'php', $entry ) ) {
			if ( ! is_string( $entry['php'] ) ) {
				return null;
			}
			$batch['php'] = $entry['php'];
		}

		$plugins = isset( $entry['plugins'] ) && is_array( $entry['plugins'] ) ? self::component_versions( $entry['plugins'] ) : null;
		$themes  = isset( $entry['themes'] ) && is_array( $entry['themes'] ) ? self::component_versions( $entry['themes'] ) : null;
		if ( null === $plugins || null === $themes ) {
			return null;
		}
		$batch['plugins'] = $plugins;
		$batch['themes']  = $themes;

		return $batch;
	}

	/**
	 * A checkpointed slug => version map, or null when a version is not a string.
	 *
	 * @param array<mixed> $versions
	 * @return array<string, string>|null
	 */
	private static function component_versions( array $versions ): ?array {
		$checked = array();
		foreach ( $versions as $slug => $version ) {
			if ( ! is_string( $version ) ) {
				return null;
			}
			$checked[ (string) $slug ] = $version;
		}

		return $checked;
	}

	/**
	 * Split the manifest into gateway requests of at most MAX_ITEMS_PER_REQUEST
	 * components each. Core and PHP travel in the first request and count towards
	 * its limit when present, the way the gateway counts them.
	 *
	 * @param array{core:string,php:string,plugins:array<string,string>,themes:array<string,string>} $manifest
	 * @return list<VulnerabilityBatch>
	 */
	private function batches( array $manifest ): array {
		$first   = true;
		$plugins = array();
		$themes  = array();
		$size    = ( '' !== $manifest['core'] ? 1 : 0 ) + ( '' !== $manifest['php'] ? 1 : 0 );

		$batches = array();
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			foreach ( $manifest[ $group ] as $slug => $version ) {
				if ( $size >= self::MAX_ITEMS_PER_REQUEST ) {
					$batches[] = self::batch( $first ? $manifest : null, $plugins, $themes );
					$first     = false;
					$plugins   = array();
					$themes    = array();
					$size      = 0;
				}
				if ( 'plugins' === $group ) {
					$plugins[ (string) $slug ] = $version;
				} else {
					$themes[ (string) $slug ] = $version;
				}
				++$size;
			}
		}
		$batches[] = self::batch( $first ? $manifest : null, $plugins, $themes );

		return $batches;
	}

	/**
	 * One gateway request: core and PHP from `$manifest` when it is given (the first
	 * request only), then the plugins and themes.
	 *
	 * @param array{core:string,php:string,plugins:array<string,string>,themes:array<string,string>}|null $manifest
	 * @param array<string, string>                                                                        $plugins
	 * @param array<string, string>                                                                        $themes
	 * @return VulnerabilityBatch
	 */
	private static function batch( ?array $manifest, array $plugins, array $themes ): array {
		if ( null === $manifest ) {
			return array(
				'plugins' => $plugins,
				'themes'  => $themes,
			);
		}

		return array(
			'core'    => $manifest['core'],
			'php'     => $manifest['php'],
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/**
	 * Log the entries the gateway answered with an `error`. Such an entry was not
	 * looked up — an unusable slug or version, typically a plugin without a Version
	 * header. No lookup can answer it, so it is logged rather than raised as a
	 * finding.
	 *
	 * @param array<int, string> $unchecked
	 */
	private function log_unchecked( array $unchecked ): void {
		if ( empty( $unchecked ) ) {
			return;
		}
		$this->log_info(
			'known_vulnerabilities_unchecked',
			sprintf(
				/* translators: %d: number of components the vulnerability database lookup skipped */
				__( 'Vulnerability check skipped %d component(s) whose slug or version could not be looked up', 'durabl' ),
				count( $unchecked )
			),
			array(
				'count'      => count( $unchecked ),
				'components' => array_slice( $unchecked, 0, self::UNCHECKED_LOG_LIMIT ),
			)
		);
	}

	/**
	 * The low coverage finding raised when a gateway call failed, carrying its HTTP
	 * status (0 when no response arrived) — the shape of the consent_not_granted
	 * finding in run().
	 */
	private function incomplete_finding( ApiException $e ): CheckFinding {
		$cause = 0 === $e->status
			? __( 'Trafficmind could not be reached. Check outbound connectivity from this server to the Trafficmind API', 'durabl' )
			: sprintf(
				/* translators: %d: HTTP status code */
				__( 'Trafficmind returned an error (HTTP %d)', 'durabl' ),
				$e->status
			);

		return $this->low(
			CheckFinding::TYPE_CONFIG_ISSUE,
			__( 'Known-vulnerability check could not be completed', 'durabl' ),
			sprintf(
				/* translators: %s: why the lookup failed, e.g. "Trafficmind returned an error (HTTP 500)" */
				__( 'Your WordPress, PHP, plugin and theme versions could not all be matched against the known-vulnerability database: %s. Components that were not looked up show no vulnerability issues because none were looked for, not because none exist. The next scan retries the lookup.', 'durabl' ),
				$cause
			),
			array(
				'reason'                        => 'api_error',
				'status'                        => $e->status,
				CheckFinding::DATA_COVERAGE_GAP => true,
			)
		);
	}

	/**
	 * "kind slug: reason" for an entry the gateway answered without looking it up,
	 * or null for one it looked up.
	 *
	 * @param array<string, mixed> $entry
	 */
	private function unchecked_reason( array $entry ): ?string {
		$error = isset( $entry['error'] ) ? (string) $entry['error'] : '';
		if ( '' === $error ) {
			return null;
		}
		return sprintf(
			'%s %s: %s',
			isset( $entry['kind'] ) ? (string) $entry['kind'] : '',
			isset( $entry['slug'] ) ? (string) $entry['slug'] : '',
			$error
		);
	}

	/**
	 * Collect installed component versions to send to the api-gateway.
	 *
	 * @return array{core:string,php:string,plugins:array<string,string>,themes:array<string,string>}
	 */
	private function build_manifest(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = array();
		foreach ( get_plugins() as $plugin_file => $data ) {
			$slug = $this->plugin_slug( (string) $plugin_file );
			if ( '' !== $slug ) {
				$plugins[ $slug ] = isset( $data['Version'] ) ? (string) $data['Version'] : '';
			}
		}

		$themes = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$themes[ (string) $stylesheet ] = (string) $theme->get( 'Version' );
		}

		return array(
			'core'    => (string) get_bloginfo( 'version' ),
			'php'     => PHP_VERSION,
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	private function plugin_slug( string $plugin_file ): string {
		if ( 1 === preg_match( '/^([^\/]+)\//', $plugin_file, $matches ) ) {
			return $matches[1];
		}
		if ( 1 === preg_match( '/^([^\/.]+)\.php$/', $plugin_file, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/**
	 * Flatten the gateway's resource object into a single list of component entries.
	 *
	 * @param array<string, mixed> $payload
	 * @return iterable<array<string, mixed>>
	 */
	private function iterate_resources( array $payload ): iterable {
		foreach ( array( 'core', 'php' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				yield $payload[ $key ];
			}
		}
		foreach ( array( 'plugins', 'themes' ) as $key ) {
			foreach ( (array) ( $payload[ $key ] ?? array() ) as $entry ) {
				if ( is_array( $entry ) ) {
					yield $entry;
				}
			}
		}
	}

	/**
	 * Build one rolled-up finding for a resource entry (core / php / plugin / theme).
	 *
	 * Returns null when the entry is malformed or has no vulnerabilities.
	 * data['vulnerabilities'] carries one dict per CVE for the expanded UI row; the
	 * component and each advisory's `uuid` (or `cve`) are the finding's ignore
	 * identity ({@see \Durabl\Plugin\Service\ScanIgnoreRuleService}).
	 *
	 * @param array<string, mixed> $entry Resource entry from the gateway payload.
	 */
	private function map_component( array $entry ): ?CheckFinding {
		$kind = isset( $entry['kind'] ) ? (string) $entry['kind'] : '';
		$slug = isset( $entry['slug'] ) ? (string) $entry['slug'] : '';
		if ( ! in_array( $kind, self::RESOURCE_KINDS, true ) || '' === $slug ) {
			return null;
		}

		$raw_vulns = (array) ( $entry['vulnerabilities'] ?? array() );
		if ( empty( $raw_vulns ) ) {
			return null;
		}

		$installed_version = isset( $entry['installed_version'] ) ? (string) $entry['installed_version'] : null;
		$display_name      = isset( $entry['name'] ) && '' !== $entry['name'] ? CheckFinding::plain_text( (string) $entry['name'] ) : $slug;

		$vulns   = array();
		$worst   = CheckFinding::SEVERITY_LOW;
		$has_kev = false;
		$has_fix = false;
		foreach ( $raw_vulns as $vuln ) {
			$summary = $this->summarize_vulnerability( (array) $vuln );
			$vulns[] = $summary;

			if ( self::SEVERITY_RANK[ $summary['severity'] ] > self::SEVERITY_RANK[ $worst ] ) {
				$worst = $summary['severity'];
			}
			if ( true === $summary['kev'] ) {
				$has_kev = true;
			}
			if ( true !== $summary['unfixed'] ) {
				$has_fix = true;
			}
		}

		$title       = $this->compose_component_title( $kind, $display_name, $installed_version, count( $vulns ) );
		$description = $this->compose_component_description( count( $vulns ), $has_fix, $has_kev );

		$finding = new CheckFinding(
			CheckFinding::TYPE_VULNERABILITY,
			$worst,
			$title,
			$description,
			array(
				'kind'                => $kind,
				'vulnerability_count' => count( $vulns ),
				'vulnerabilities'     => $vulns,
			)
		);

		// Normalise the WP component type ('core', 'plugin', 'theme' — keep 'php' as-is).
		$component_type = 'php' === $kind ? 'php' : $kind;
		return $finding->with_component( $component_type, $slug, $installed_version );
	}

	/**
	 * Reduce one raw vulnerability object to the fields the frontend renders.
	 *
	 * @param array<string, mixed> $vuln
	 * @return array{uuid: mixed, name: string, severity: key-of<self::SEVERITY_RANK>, cve: string|null, cvss_score: float|null, cvss_vector: mixed, fixed_in: string|null, unfixed: bool, kev: bool, kev_date: string|null, cwe: array<int, string>, source_link: string|null, description: string}
	 */
	private function summarize_vulnerability( array $vuln ): array {
		$impact   = (array) ( $vuln['impact'] ?? array() );
		$ssvc     = (array) ( $impact['ssvc'] ?? array() );
		$cvss     = $this->pick_cvss( $impact );
		$kev      = $this->flag_enabled( $ssvc['kev'] ?? null );
		$kev_date = isset( $ssvc['kev_date'] ) && '' !== $ssvc['kev_date'] ? (string) $ssvc['kev_date'] : null;
		$severity = $this->resolve_severity( $cvss, $kev );

		$source      = $this->first_source( $vuln );
		$cve_id      = isset( $source['id'] ) ? (string) $source['id'] : null;
		$source_link = isset( $source['link'] ) ? (string) $source['link'] : null;
		$source_desc = isset( $source['description'] ) ? CheckFinding::plain_text( (string) $source['description'] ) : '';
		$operator    = (array) ( $vuln['operator'] ?? array() );
		$fixed_in    = $this->fixed_in( $operator );
		$unfixed     = $this->is_unfixed( $operator, $fixed_in );
		$cwe_ids     = $this->cwe_ids( $impact );

		return array(
			'uuid'        => $vuln['uuid'] ?? null,
			'name'        => isset( $vuln['name'] ) ? CheckFinding::plain_text( (string) $vuln['name'] ) : '',
			'severity'    => $severity,
			'cve'         => $cve_id,
			'cvss_score'  => isset( $cvss['score'] ) ? (float) $cvss['score'] : null,
			'cvss_vector' => $cvss['vector'] ?? null,
			'fixed_in'    => $fixed_in,
			'unfixed'     => $unfixed,
			'kev'         => $kev,
			'kev_date'    => $kev_date,
			'cwe'         => $cwe_ids,
			'source_link' => $source_link,
			'description' => $this->clean_source_description( $source_desc ),
		);
	}

	/**
	 * Choose the highest-priority CVSS block present on the vuln (3 → 4 → 2).
	 *
	 * @param array<string, mixed> $impact
	 * @return array<string, mixed>
	 */
	private function pick_cvss( array $impact ): array {
		foreach ( self::CVSS_KEYS as $key ) {
			if ( isset( $impact[ $key ] ) && is_array( $impact[ $key ] ) && ! empty( $impact[ $key ] ) ) {
				return $impact[ $key ];
			}
		}
		return array();
	}

	/**
	 * The finding severity: critical for a known-exploited vulnerability, otherwise
	 * the CVSS block's severity label, or low when it has none.
	 *
	 * @param array<string, mixed> $cvss CVSS block chosen by pick_cvss().
	 * @return key-of<self::SEVERITY_RANK>
	 */
	private function resolve_severity( array $cvss, bool $kev ): string {
		if ( $kev ) {
			return CheckFinding::SEVERITY_CRITICAL;
		}

		$label = strtolower( (string) ( $cvss['severity'] ?? '' ) );
		if ( isset( self::VALID_SEVERITIES[ $label ] ) ) {
			return self::VALID_SEVERITIES[ $label ];
		}

		return CheckFinding::SEVERITY_LOW;
	}

	/**
	 * Return the first entry of the vuln's `source` array, or an empty array.
	 *
	 * @param array<string, mixed> $vuln
	 * @return array<string, mixed>
	 */
	private function first_source( array $vuln ): array {
		$sources = $vuln['source'] ?? array();
		if ( ! is_array( $sources ) || empty( $sources ) ) {
			return array();
		}
		$first = reset( $sources );
		return is_array( $first ) ? $first : array();
	}

	/**
	 * Derive the first safe version from the operator block.
	 *
	 * `max_operator = lt` means `max_version` is the fixed release (everything
	 * less than it is affected). For `le`, the user must upgrade past it but we
	 * don't know to which version, so we return null — which says nothing about
	 * whether a patch exists, see is_unfixed().
	 *
	 * @param array<string, mixed> $operator
	 */
	private function fixed_in( array $operator ): ?string {
		if ( 'lt' !== ( $operator['max_operator'] ?? null ) ) {
			return null;
		}
		$max = $operator['max_version'] ?? null;
		return ( null === $max || '' === $max ) ? null : (string) $max;
	}

	/**
	 * Whether the vulnerability is still unpatched upstream.
	 *
	 * Upstream states it outright in `operator.unfixed` (a "0" / "1" string), so
	 * the version we could derive is irrelevant: a patched entry whose range is
	 * expressed with `le` has a fix we cannot name, not a missing fix. Only when
	 * the flag is absent do we fall back to the shape of the range.
	 *
	 * @param array<string, mixed> $operator
	 */
	private function is_unfixed( array $operator, ?string $fixed_in ): bool {
		$flag = $operator['unfixed'] ?? null;
		if ( null === $flag || '' === $flag ) {
			return null === $fixed_in;
		}
		return $this->flag_enabled( $flag );
	}

	/**
	 * Read a boolean upstream flag that may arrive as a bool, an int or a string.
	 *
	 * @param mixed $value
	 */
	private function flag_enabled( $value ): bool {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			return '' !== $value && '0' !== $value && 0 !== strcasecmp( $value, 'false' );
		}
		return (bool) $value;
	}

	/**
	 * Extract CWE identifiers as a flat list.
	 *
	 * @param array<string, mixed> $impact
	 * @return array<int, string>
	 */
	private function cwe_ids( array $impact ): array {
		$out = array();
		foreach ( (array) ( $impact['cwe'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry['cwe'] ) && '' !== $entry['cwe'] ) {
				$out[] = (string) $entry['cwe'];
			}
		}
		return $out;
	}

	private function compose_component_title(
		string $kind,
		string $display_name,
		?string $installed_version,
		int $count
	): string {
		$version_suffix = ( null !== $installed_version && '' !== $installed_version ) ? ' ' . $installed_version : '';
		$kind_label     = $this->kind_label( $kind );

		$suffix = 1 === $count
			? __( '1 known vulnerability', 'durabl' )
			: sprintf(
				/* translators: vulnerability count */
				__( '%d known vulnerabilities', 'durabl' ),
				$count
			);

		// Core and PHP are named by the kind label alone. The gateway sends no name
		// for core, so the name falls back to the slug, which is the version; for PHP
		// it sends "PHP 8.2". Either would repeat what the label and the installed
		// version already say.
		if ( 'core' === $kind || 'php' === $kind ) {
			return sprintf(
				/* translators: 1: component label (WordPress core or PHP), 2: installed version, 3: vulnerability count suffix */
				__( '%1$s%2$s — %3$s', 'durabl' ),
				$kind_label,
				$version_suffix,
				$suffix
			);
		}

		return sprintf(
			/* translators: 1: kind label (e.g. Plugin), 2: component name, 3: installed version, 4: vulnerability count suffix */
			__( '%1$s %2$s%3$s — %4$s', 'durabl' ),
			$kind_label,
			$display_name,
			$version_suffix,
			$suffix
		);
	}

	private function compose_component_description( int $count, bool $has_fix, bool $has_kev ): string {
		$parts = array();

		$parts[] = 1 === $count
			? __( 'This component has a known vulnerability', 'durabl' )
			: sprintf(
				/* translators: vulnerability count */
				__( 'This component has %d known vulnerabilities', 'durabl' ),
				$count
			);

		if ( $has_fix ) {
			$parts[] = __( 'Update to the latest version to remediate', 'durabl' );
		}
		if ( $has_kev ) {
			$parts[] = __( 'At least one entry is listed in the CISA Known Exploited Vulnerabilities catalog', 'durabl' );
		}

		return Sentences::join( ...$parts );
	}

	private function clean_source_description( string $source_desc ): string {
		if ( '' === $source_desc ) {
			return '';
		}
		return (string) preg_replace( '/^\[[a-z]{2,3}]\s*/i', '', $source_desc );
	}

	private function kind_label( string $kind ): string {
		switch ( $kind ) {
			case 'core':
				return __( 'WordPress core', 'durabl' );
			case 'php':
				return __( 'PHP', 'durabl' );
			case 'plugin':
				return __( 'Plugin', 'durabl' );
			case 'theme':
				return __( 'Theme', 'durabl' );
			default:
				return ucfirst( $kind );
		}
	}
}
