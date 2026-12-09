<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Scanner\MalwareFileScanPolicy;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\RemoteAnalysisTierService;

defined( 'ABSPATH' ) || exit;

/**
 * A single user-facing scan toggle that enables or disables a check sub-phase.
 * One check may be controlled by multiple options (many-to-one via check_id).
 *
 * An option naming a `capability` needs that capability (its check calls a
 * platform endpoint gated on it). The gate lives in one place —
 * {@see self::is_locked()} — and flows through {@see self::is_enabled()}, so
 * `CheckRegistry`, the checks, and the `domain_blocklist_confirm` auto-include
 * all inherit it. A site without the capability reads such an option as `false`
 * while its stored value is left untouched, so it reactivates once granted.
 */
class ScanGeneral {

	/** @var string */
	public $id;
	/** @var string */
	public $label;
	/** @var string */
	public $check_id;
	/** @var bool */
	public $enabled_by_default = true;

	use ScanOptionSection;

	const OPTION_PREFIX = DURABL_PREFIX . 'scan_gen_';

	// Option ids — the single source of truth referenced by checks and the registry.
	const OPTION_SPAM_CHECK              = 'spam_check';
	const OPTION_SERVER_STATE            = 'server_state';
	const OPTION_DISK_SPACE              = 'disk_space';
	const OPTION_WAF_STATUS              = 'waf_status';
	const OPTION_SCAN_OUTSIDE_WORDPRESS  = 'scan_outside_wordpress';
	const OPTION_CORE_FILE_HASH          = 'core_file_hash';
	const OPTION_PLUGIN_FILE_HASH        = 'plugin_file_hash';
	const OPTION_THEME_FILE_HASH         = 'theme_file_hash';
	const OPTION_FILE_CONTENT_MALWARE    = 'file_content_malware';
	const OPTION_SCAN_NON_CODE_FILES     = 'scan_non_code_files';
	const OPTION_REMOTE_MALWARE_ANALYSIS = 'remote_malware_analysis';
	const OPTION_SCAN_POSTS              = 'scan_posts';
	const OPTION_SCAN_COMMENTS           = 'scan_comments';
	const OPTION_SCAN_OPTIONS            = 'scan_options';
	const OPTION_DOMAIN_BLOCKLIST        = 'domain_blocklist';
	const OPTION_PUBLIC_CONFIG           = 'public_config';
	const OPTION_SUSPECTED_FILES         = 'suspected_files';
	const OPTION_WEAK_PASSWORDS          = 'weak_passwords';
	const OPTION_OUTDATED_VERSIONS       = 'outdated_versions';
	const OPTION_INACTIVE_PLUGINS        = 'inactive_plugins';
	const OPTION_SPAMVERTISING           = 'spamvertising';
	const OPTION_KNOWN_VULNERABILITIES   = 'known_vulnerabilities';
	const OPTION_SUSPICIOUS_ADMINS       = 'suspicious_admins';
	const OPTION_SUSPICIOUS_OPTIONS      = 'suspicious_options';
	const OPTION_DIRECTORY_LISTING       = 'directory_listing';
	const OPTION_VERSION_DISCLOSURE      = 'version_disclosure';
	const OPTION_SECURITY_HEADERS        = 'security_headers';

	/** The {@see ScanSettings::CHECK_SITE_HARDENING} options, seeded by {@see self::seed_hardening_options()}. */
	const HARDENING_OPTIONS = array(
		self::OPTION_DIRECTORY_LISTING,
		self::OPTION_VERSION_DISCLOSURE,
		self::OPTION_SECURITY_HEADERS,
	);

	/**
	 * The options whose check sends nothing until a Privacy and data consent is granted:
	 * option => agreement ({@see ConsentService}). While it is missing the settings row
	 * is held read-only on its stored intent and links to the consent
	 * ({@see self::all_states()}).
	 */
	const CONSENT_GATED = array(
		self::OPTION_REMOTE_MALWARE_ANALYSIS => ConsentService::AGREEMENT_FILE_AUDIT,
		self::OPTION_SPAM_CHECK              => ConsentService::AGREEMENT_SITE_REPUTATION,
		self::OPTION_SPAMVERTISING           => ConsentService::AGREEMENT_SITE_REPUTATION,
		self::OPTION_KNOWN_VULNERABILITIES   => ConsentService::AGREEMENT_VULNERABILITY_SCAN,
	);

	/**
	 * The options whose check runs without a consent but covers less on a site without an
	 * account: option => agreement. Without the account and the agreement the official
	 * checksums come from WordPress.org alone ({@see \Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher::platform_lookup_permitted()}),
	 * so plugins updated from outside WordPress.org and themes other than the default ones
	 * are not compared. The row stays editable and says so ({@see self::all_states()}).
	 */
	const CONSENT_WIDENED = array(
		self::OPTION_PLUGIN_FILE_HASH => ConsentService::AGREEMENT_VULNERABILITY_SCAN,
		self::OPTION_THEME_FILE_HASH  => ConsentService::AGREEMENT_VULNERABILITY_SCAN,
	);

	/**
	 * The capability ({@see FeaturesState}) the option needs, or null when it is free.
	 *
	 * @var string|null
	 */
	public $capability;

	public function __construct(
		string $id,
		string $label,
		string $check_id,
		bool $enabled_by_default = true,
		?string $capability = null
	) {
		$this->id                 = $id;
		$this->label              = $label;
		$this->check_id           = $check_id;
		$this->enabled_by_default = $enabled_by_default;
		$this->capability         = $capability;
	}

	/**
	 * Returns all user-facing scan option descriptors in display order.
	 *
	 * @return self[]
	 */
	public static function all(): array {
		return array(
			// Spam-list lookup (external Trafficmind API) — free, like the reputation pair below
			new self( self::OPTION_SPAM_CHECK, __( 'Check your site reputation with external blocklists', 'durabl' ), ScanSettings::CHECK_SPAM_CHECK ),
			// Server State
			new self( self::OPTION_SERVER_STATE, __( 'Check WordPress and server settings for security issues', 'durabl' ), ScanSettings::CHECK_SERVER_STATE ),
			new self( self::OPTION_DISK_SPACE, __( 'Monitor disk space', 'durabl' ), ScanSettings::CHECK_DISK_SPACE ),
			new self( self::OPTION_WAF_STATUS, __( 'Check whether the OWASP firewall rules are enabled', 'durabl' ), ScanSettings::CHECK_WAF_STATUS ),
			new self( self::OPTION_DIRECTORY_LISTING, __( 'Check whether directory listing is enabled', 'durabl' ), ScanSettings::CHECK_SITE_HARDENING ),
			new self( self::OPTION_VERSION_DISCLOSURE, __( 'Check whether WordPress, PHP or server versions are exposed', 'durabl' ), ScanSettings::CHECK_SITE_HARDENING ),
			new self( self::OPTION_SECURITY_HEADERS, __( 'Check for recommended HTTP security headers', 'durabl' ), ScanSettings::CHECK_SITE_HARDENING ),
			// File Changes
			new self( self::OPTION_CORE_FILE_HASH, __( 'Compare WordPress core files with official releases', 'durabl' ), ScanSettings::CHECK_CORE_FILE_HASH ),
			new self( self::OPTION_PLUGIN_FILE_HASH, __( 'Compare plugin files with official releases', 'durabl' ), ScanSettings::CHECK_PLUGIN_FILE_HASH ),
			new self( self::OPTION_THEME_FILE_HASH, __( 'Compare theme files with official releases', 'durabl' ), ScanSettings::CHECK_THEME_FILE_HASH ),
			// Malware Scan
			new self( self::OPTION_FILE_CONTENT_MALWARE, __( 'Scan files for backdoors, trojans and suspicious code', 'durabl' ), ScanSettings::CHECK_FILE_CONTENT_MALWARE ),
			// A single toggle for the whole domain-blocklist engine
			// (files AND database content). Mapped to file_content_malware so the
			// registry pulls the file check in even when the signature options are
			// off; DatabaseContentCheck re-checks it per phase as a pure modulator —
			// its sources stay gated by scan_posts/scan_comments/scan_options.
			// Paid (domain_blocklist); gating it off still runs the free local
			// signature scan — only the domain engine + domain_blocklist_confirm go dark.
			new self( self::OPTION_DOMAIN_BLOCKLIST, __( 'Check file and database URLs against the local domain blocklist', 'durabl' ), ScanSettings::CHECK_FILE_CONTENT_MALWARE, true, FeaturesState::DOMAIN_BLOCKLIST ),
			new self( self::OPTION_SCAN_NON_CODE_FILES, __( 'Inspect images, binaries and other files for executable code', 'durabl' ), ScanSettings::CHECK_FILE_CONTENT_MALWARE, false ),
			// Remote malware analysis
			new self( self::OPTION_REMOTE_MALWARE_ANALYSIS, __( 'Send unrecognized suspicious files for remote malware analysis', 'durabl' ), ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS, false ),
			// Content Safety
			new self( self::OPTION_SCAN_POSTS, __( 'Check posts for malicious URLs and suspicious content', 'durabl' ), ScanSettings::CHECK_DATABASE_CONTENT ),
			new self( self::OPTION_SCAN_COMMENTS, __( 'Check comments for malicious URLs and suspicious content', 'durabl' ), ScanSettings::CHECK_DATABASE_CONTENT ),
			new self( self::OPTION_SCAN_OPTIONS, __( 'Check WordPress, plugin and theme settings for malicious URLs and suspicious content', 'durabl' ), ScanSettings::CHECK_DATABASE_CONTENT ),
			// Public Files
			new self( self::OPTION_PUBLIC_CONFIG, __( 'Check for publicly accessible configuration, backup and log files', 'durabl' ), ScanSettings::CHECK_PUBLIC_CONFIG ),
			new self( self::OPTION_SUSPECTED_FILES, __( 'Check whether quarantined files are publicly accessible', 'durabl' ), ScanSettings::CHECK_SUSPECTED_FILES ),
			// Password Strength
			new self( self::OPTION_WEAK_PASSWORDS, __( 'Check passwords for weak or predictable values', 'durabl' ), ScanSettings::CHECK_WEAK_PASSWORDS ),
			// Vulnerability Scan
			new self( self::OPTION_OUTDATED_VERSIONS, __( 'Find outdated, abandoned or vulnerable WordPress components', 'durabl' ), ScanSettings::CHECK_OUTDATED_VERSIONS ),
			new self( self::OPTION_INACTIVE_PLUGINS, __( 'Find installed but inactive plugins and themes', 'durabl' ), ScanSettings::CHECK_OUTDATED_VERSIONS ),
			// Reputation — free: the domain and IP reputation assessment runs on every site, connected or not
			new self( self::OPTION_SPAMVERTISING, __( 'Check whether the site appears on spam, malware or abuse blocklists', 'durabl' ), ScanSettings::CHECK_SPAMVERTISING ),
			new self( self::OPTION_KNOWN_VULNERABILITIES, __( 'Compare installed WordPress components with the vulnerability database', 'durabl' ), ScanSettings::CHECK_KNOWN_VULNERABILITIES ),
			// User & Option Audit
			new self( self::OPTION_SUSPICIOUS_ADMINS, __( 'Check for suspicious administrator accounts created outside the normal WordPress workflow', 'durabl' ), ScanSettings::CHECK_SUSPICIOUS_ADMINS ),
			new self( self::OPTION_SUSPICIOUS_OPTIONS, __( 'Check for unexpected changes to WordPress settings', 'durabl' ), ScanSettings::CHECK_SUSPICIOUS_OPTIONS ),
			// Modulates FileIndexCheck: when off (default) the walker only indexes the canonical
			// WordPress entries at the install root and FileIndexCheck surfaces anything else sitting
			// next to them as a TYPE_SKIPPED_PATHS coverage warning. When on, the walker indexes everything.
			new self( self::OPTION_SCAN_OUTSIDE_WORDPRESS, __( 'Include files outside the WordPress installation', 'durabl' ), ScanSettings::CHECK_FILE_INDEX, false ),
		);
	}

	/**
	 * Option ids, from the descriptor list this class also reads by.
	 *
	 * @return string[]
	 */
	public static function option_ids(): array {
		return array_column( self::all(), 'id' );
	}

	/**
	 * Whether this option is unusable for lack of its capability — the one place
	 * the gate is decided.
	 */
	public function is_locked(): bool {
		return null !== $this->capability && ! AccessGate::feature( $this->capability );
	}

	/**
	 * Stored (user-intent) value, ignoring the gate. Feeds effective_enabled().
	 */
	public function stored_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_PREFIX . $this->id, $this->enabled_by_default ? 1 : 0 );
	}

	/**
	 * The value checks actually run on: stored intent minus the subscription gate.
	 */
	public function effective_enabled(): bool {
		return ! $this->is_locked() && $this->stored_enabled();
	}

	/**
	 * Effective enabled state for an option id — the choke point checks and the
	 * registry read. Unknown id falls back to the raw option (default on).
	 */
	public static function is_enabled( string $id ): bool {
		$opt = self::descriptor( $id );
		return null === $opt
			? (bool) NetworkOptions::get( self::OPTION_PREFIX . $id, 1 )
			: $opt->effective_enabled();
	}

	/**
	 * Writes stored intent without the subscription gate, which
	 * {@see ScanSettings::update()} applies.
	 */
	public static function set_enabled( string $id, bool $enabled ): void {
		NetworkOptions::update( self::OPTION_PREFIX . $id, $enabled ? 1 : 0, false );
	}

	/**
	 * Stores each site-hardening option not stored yet with the stored intent of
	 * `public_config`, the loopback probe they extend, so a site configured to run no
	 * such probes (the Limited preset) is not switched to them by an update. Nothing is
	 * written while `public_config` was never stored: the defaults apply there.
	 */
	public static function seed_hardening_options(): void {
		$public_config = NetworkOptions::get( self::OPTION_PREFIX . self::OPTION_PUBLIC_CONFIG, null );
		if ( null === $public_config ) {
			return;
		}

		foreach ( self::HARDENING_OPTIONS as $id ) {
			// Read first: claim() takes a network lock, and the row is usually there.
			if ( null === NetworkOptions::get( self::OPTION_PREFIX . $id, null ) ) {
				NetworkOptions::claim( self::OPTION_PREFIX . $id, (bool) $public_config ? 1 : 0, false );
			}
		}
	}

	/**
	 * Keep the remote malware analysis option in step with the consent it depends on.
	 *
	 * The upload runs only while the option and the Remote malware analysis consent
	 * both hold ({@see \Durabl\Plugin\Scanner\MalwareFileScanPolicy::remote_analysis_available()}),
	 * so a consent granted on Privacy and data with the option left at its default
	 * (off) sent nothing, and the scan
	 * settings page still showed the check unticked. Both consent transitions
	 * therefore write the option's stored intent. Revoking clears it, so the page
	 * does not show a check that no longer runs.
	 */
	public static function register_hooks(): void {
		add_action( ConsentService::CONSENT_GRANTED_HOOK, array( self::class, 'follow_consent_granted' ), 10, 1 );
		add_action( ConsentService::CONSENT_REVOKED_HOOK, array( self::class, 'follow_consent_revoked' ), 10, 1 );
	}

	public static function follow_consent_granted( string $agreement ): void {
		if ( ConsentService::AGREEMENT_FILE_AUDIT === $agreement ) {
			self::set_enabled( self::OPTION_REMOTE_MALWARE_ANALYSIS, true );
			// Deep File Inspection gained while the consent was off could not fetch
			// the full results of the retained preview; it can now.
			if ( MalwareFileScanPolicy::full_analysis_entitled() ) {
				RemoteAnalysisTierService::book( RemoteAnalysisTierService::UPGRADE_HOOK );
			}
			ScanAdvanced::enable_background_analysis_when_ready();
		}
	}

	public static function follow_consent_revoked( string $agreement ): void {
		if ( ConsentService::AGREEMENT_FILE_AUDIT === $agreement ) {
			self::set_enabled( self::OPTION_REMOTE_MALWARE_ANALYSIS, false );
		}
	}

	/**
	 * Each option's state. `enabled` is the effective value the checks run on;
	 * `intent` is the stored value, ignoring the gate. `locked` means the
	 * capability gate is holding the option off, so its `enabled` is that
	 * gate's mask and only `intent` says what the administrator chose. The two
	 * can differ only while `locked` is true, and the mask is never written
	 * back as intent ({@see ScanSettings::update()}). `capability` names what
	 * unlocks it (null for a free option), so the screen can name the add-on.
	 * `limited_without_consent` marks a {@see self::CONSENT_WIDENED} option whose check
	 * runs with less coverage until the site connects or the consent is granted.
	 *
	 * @return array<string, array{enabled: bool, intent: bool, label: string, check_id: string, default: bool, locked: bool, capability: string|null, needs_consent?: bool, consent?: string, limited_without_consent?: bool}>
	 */
	public static function all_states(): array {
		$result = array();
		foreach ( self::all() as $opt ) {
			$result[ $opt->id ] = array(
				'enabled'    => $opt->effective_enabled(),
				'intent'     => $opt->stored_enabled(),
				'label'      => $opt->label,
				'check_id'   => $opt->check_id,
				'default'    => $opt->enabled_by_default,
				'locked'     => $opt->is_locked(),
				'capability' => $opt->capability,
			);
		}
		foreach ( self::CONSENT_GATED as $id => $agreement ) {
			if ( isset( $result[ $id ] ) ) {
				$result[ $id ]['needs_consent'] = ! ConsentService::granted( $agreement );
				$result[ $id ]['consent']       = $agreement;
			}
		}
		$connected = AccessGate::connected();
		foreach ( self::CONSENT_WIDENED as $id => $agreement ) {
			if ( isset( $result[ $id ] ) ) {
				$result[ $id ]['limited_without_consent'] = ! $connected && ! ConsentService::granted( $agreement );
			}
		}
		return $result;
	}

	public static function restore_defaults(): void {
		foreach ( self::all() as $opt ) {
			NetworkOptions::update( self::OPTION_PREFIX . $opt->id, $opt->enabled_by_default ? 1 : 0, false );
		}
	}

	/**
	 * The descriptor for an option id, or null if the id is unknown.
	 */
	private static function descriptor( string $id ): ?self {
		foreach ( self::all() as $opt ) {
			if ( $opt->id === $id ) {
				return $opt;
			}
		}
		return null;
	}
}
