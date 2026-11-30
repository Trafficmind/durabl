<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Repository\MalwareAnalysisCacheRepository;
use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Scanner\Checks\CheckInterface;
use Durabl\Plugin\Scanner\Checks\CoreFileHashCheck;
use Durabl\Plugin\Scanner\Checks\DatabaseContentCheck;
use Durabl\Plugin\Scanner\Checks\DiskSpaceCheck;
use Durabl\Plugin\Scanner\Checks\DomainBlocklistConfirmCheck;
use Durabl\Plugin\Scanner\Checks\FileContentMalwareCheck;
use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Scanner\Checks\RemoteMalwareAnalysisCheck;
use Durabl\Plugin\Scanner\Checks\KnownVulnerabilitiesCheck;
use Durabl\Plugin\Scanner\Checks\OutdatedVersionsCheck;
use Durabl\Plugin\Scanner\Checks\PluginFileHashCheck;
use Durabl\Plugin\Scanner\Checks\PublicConfigCheck;
use Durabl\Plugin\Scanner\Checks\ServerStateCheck;
use Durabl\Plugin\Scanner\Checks\SiteHardeningCheck;
use Durabl\Plugin\Scanner\Checks\SpamCheck;
use Durabl\Plugin\Scanner\Checks\SpamvertisingCheck;
use Durabl\Plugin\Scanner\Checks\SuspectedFilesCheck;
use Durabl\Plugin\Scanner\Checks\SuspiciousAdminUsersCheck;
use Durabl\Plugin\Scanner\Checks\SuspiciousOptionsCheck;
use Durabl\Plugin\Scanner\Checks\ThemeFileHashCheck;
use Durabl\Plugin\Scanner\Checks\WafStatusCheck;
use Durabl\Plugin\Scanner\Checks\WeakPasswordsCheck;
use Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher;
use Durabl\Plugin\Scanner\FileHash\PluginOrigin;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\FirewallStatusService;

defined( 'ABSPATH' ) || exit;

/**
 * Instantiates all checks and resolves which ones run for a given settings state.
 *
 * Execution order (significant — do not reorder):
 *  1. spamvertising              — network (internal API).
 *  2. spam_check                 — network (Trafficmind API).
 *  3. server_state               — fast local, no I/O.
 *  3a. disk_space                — fast local, no I/O.
 *  3b. waf_status                — fast local, no I/O.
 *  4. file_index                 — disk walk; must precede all file-based checks.
 *  5. core/plugin/theme          — disk I/O + network (WP.org checksums).
 *  6. file_content_malware       — disk I/O + regex content matching + local
 *                                  domain-blocklist lookup.
 *  7. remote_malware_analysis    — disk I/O + remote API (modified files).
 *  8. database_content           — lightweight DB reads + local domain-blocklist lookup.
 *  9. domain_blocklist_confirm   — network: confirms 6+8's local-prefix domain
 *                                  candidates against the platform (silent,
 *                                  auto-included with OPTION_DOMAIN_BLOCKLIST).
 * 10. public_config              — network (HTTP loopback).
 * 11. suspected_files            — DB reads.
 * 12. weak_passwords             — CPU-intensive (bcrypt).
 * 13. outdated_versions          — network (WP.org API).
 * 14. known_vulnerabilities      — network (internal API).
 * 15. suspicious_admins          — lightweight DB reads.
 * 16. suspicious_options         — lightweight DB reads.
 */
class CheckRegistry {

	/** @var ChecksumsFetcher */
	private $fetcher;
	/** @var ScanFileEntriesRepository */
	private $file_index;
	/** @var ScannerConnection */
	private $scanner_connection;
	/** @var MalwareAnalysisCacheRepository */
	private $remote_cache;
	/** @var FirewallStatusService */
	private $firewall_status;
	/** @var MalwareSignaturesProvider */
	private $signature_provider;
	/** @var DetectProxyService */
	private $detect_proxy;
	/** @var BlocklistedUrlFinder */
	private $blocklist_finder;
	/** @var ApiClient */
	private $api_client;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var BlocklistConnection */
	private $blocklist;
	/** @var MalwareScanProgress */
	private $malware_progress;

	/** @var PluginOrigin|null */
	private $plugin_origin;

	public function __construct(
		ChecksumsFetcher $fetcher,
		ScanFileEntriesRepository $file_index,
		ScannerConnection $scanner_connection,
		MalwareAnalysisCacheRepository $remote_cache,
		FirewallStatusService $firewall_status,
		MalwareSignaturesProvider $signature_provider,
		DetectProxyService $detect_proxy,
		BlocklistedUrlFinder $blocklist_finder,
		ApiClient $api_client,
		ScanIssuesRepository $issues,
		BlocklistConnection $blocklist,
		MalwareScanProgress $malware_progress,
		?PluginOrigin $plugin_origin = null
	) {
		$this->fetcher            = $fetcher;
		$this->file_index         = $file_index;
		$this->scanner_connection = $scanner_connection;
		$this->remote_cache       = $remote_cache;
		$this->firewall_status    = $firewall_status;
		$this->signature_provider = $signature_provider;
		$this->detect_proxy       = $detect_proxy;
		$this->blocklist_finder   = $blocklist_finder;
		$this->api_client         = $api_client;
		$this->issues             = $issues;
		$this->blocklist          = $blocklist;
		$this->malware_progress   = $malware_progress;
		$this->plugin_origin      = $plugin_origin;
	}

	/**
	 * All registered checks in execution order.
	 *
	 * @return CheckInterface[]
	 */
	public function all(): array {
		// One policy instance shared by the local/remote check pair created for
		// this registry resolution, so both use the same eligibility predicates.
		return $this->all_with_malware_policy( new MalwareFileScanPolicy( $this->api_client, $this->blocklist_finder ) );
	}

	/**
	 * Builds the ordered registry with a policy also used for fallback selection.
	 *
	 * @return CheckInterface[]
	 */
	private function all_with_malware_policy( MalwareFileScanPolicy $malware_policy ): array {
		return array(
			new SpamvertisingCheck( $this->scanner_connection ),
			new SpamCheck( $this->scanner_connection ),
			new ServerStateCheck( $this->detect_proxy ),
			new DiskSpaceCheck(),
			new WafStatusCheck( $this->firewall_status ),
			new SiteHardeningCheck(),
			new FileIndexCheck( $this->file_index ),
			new CoreFileHashCheck( $this->fetcher, $this->file_index ),
			new PluginFileHashCheck( $this->fetcher, $this->file_index, $this->plugin_origin ),
			new ThemeFileHashCheck( $this->fetcher, $this->file_index ),
			new FileContentMalwareCheck( $this->file_index, $this->signature_provider, $this->blocklist_finder, $this->api_client, $malware_policy, $this->malware_progress, $this->plugin_origin, $this->fetcher ),
			new RemoteMalwareAnalysisCheck( $this->file_index, $this->remote_cache, $this->scanner_connection, $malware_policy, $this->malware_progress, $this->signature_provider, $this->plugin_origin, $this->fetcher ),
			new DatabaseContentCheck( $this->signature_provider, $this->blocklist_finder, $this->api_client ),
			new DomainBlocklistConfirmCheck( $this->issues, $this->blocklist, $this->api_client ),
			new PublicConfigCheck(),
			new SuspectedFilesCheck( $this->file_index ),
			new WeakPasswordsCheck(),
			new OutdatedVersionsCheck(),
			new KnownVulnerabilitiesCheck( $this->scanner_connection ),
			new SuspiciousAdminUsersCheck(),
			new SuspiciousOptionsCheck(),
		);
	}

	/**
	 * Returns only checks that have at least one enabled option, preserving execution order.
	 *
	 * Auto-inclusion rules (applied before filtering):
	 *  - Requested remote malware analysis always includes its stable local no-op/fallback pair.
	 *  - Any check returning requires_hash_checks() = true forces core/plugin/theme hash checks on.
	 *  - Any check returning requires_file_index() = true forces FileIndexCheck on.
	 *
	 * Both passes run even when the dependency check was already enabled by the user,
	 * so the auto-include logic is additive and never removes user selections.
	 *
	 * @return CheckInterface[]
	 */
	public function enabled(): array {
		$enabled_check_ids = array();
		$domain_blocklist  = false;
		// effective_enabled() on the descriptor in hand, not is_enabled( $option->id ):
		// the static lookup re-scans the whole descriptor list to find this very
		// option. Same gated value — is_enabled() only differs for an unknown id.
		foreach ( ScanGeneral::all() as $option ) {
			if ( ! $option->effective_enabled() ) {
				continue;
			}
			$enabled_check_ids[ $option->check_id ] = true;
			$domain_blocklist                       = $domain_blocklist || ScanGeneral::OPTION_DOMAIN_BLOCKLIST === $option->id;
		}

		$malware_policy = new MalwareFileScanPolicy( $this->api_client, $this->blocklist_finder );
		$all            = $this->all_with_malware_policy( $malware_policy );

		// Keep the resumable check array stable for the whole run. Runtime consent
		// or credentials may change between HTTP steps; conditionally inserting
		// the local fallback would shift every later checkpoint index. The local
		// check is therefore always paired with a requested remote check and exits
		// without file work when the remote engine owns all candidates.
		if ( isset( $enabled_check_ids[ ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ] ) ) {
			$enabled_check_ids[ ScanSettings::CHECK_FILE_CONTENT_MALWARE ] = true;
		}

		// Auto-include all three hash checks when any active check requires hash verification.
		// Must run before the requires_file_index() pass so the newly added hash checks
		// are also considered there (hash checks themselves require the file index).
		foreach ( $all as $check ) {
			if ( isset( $enabled_check_ids[ $check->id() ] ) && $check->requires_hash_checks() ) {
				$enabled_check_ids[ ScanSettings::CHECK_CORE_FILE_HASH ]   = true;
				$enabled_check_ids[ ScanSettings::CHECK_PLUGIN_FILE_HASH ] = true;
				$enabled_check_ids[ ScanSettings::CHECK_THEME_FILE_HASH ]  = true;
				break;
			}
		}

		// Auto-include FileIndexCheck when any active check declares requires_file_index().
		foreach ( $all as $check ) {
			if ( isset( $enabled_check_ids[ $check->id() ] ) && $check->requires_file_index() ) {
				$enabled_check_ids[ ScanSettings::CHECK_FILE_INDEX ] = true;
				break;
			}
		}

		// Auto-include the silent domain-blocklist confirmation check whenever the
		// domain-blocklist option is on. It has no toggle of its own (the option
		// maps to file_content_malware to arm the file engine); it runs after the
		// content checks to confirm their local-prefix candidates upstream.
		if ( $domain_blocklist ) {
			$enabled_check_ids[ ScanSettings::CHECK_DOMAIN_BLOCKLIST_CONFIRM ] = true;
		}

		return array_values(
			array_filter(
				$all,
				function ( $check ) use ( $enabled_check_ids ) {
					return isset( $enabled_check_ids[ $check->id() ] );
				}
			)
		);
	}
}
