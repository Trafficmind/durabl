<?php
namespace Durabl\Plugin\Scanner\Checks;

defined( 'ABSPATH' ) || exit;

class CheckFinding implements \JsonSerializable {

	const SEVERITY_CRITICAL = 'critical';
	const SEVERITY_HIGH     = 'high';
	const SEVERITY_MEDIUM   = 'medium';
	const SEVERITY_LOW      = 'low';

	const TYPE_CORE_FILE            = 'core_file';
	const TYPE_PLUGIN_FILE          = 'plugin_file';
	const TYPE_THEME_FILE           = 'theme_file';
	const TYPE_MALWARE              = 'malware';
	const TYPE_SUSPICIOUS_CONTENT   = 'suspicious_content';
	const TYPE_BAD_POST_TITLE       = 'bad_post_title';
	const TYPE_PUBLIC_FILE          = 'public_file';
	const TYPE_WEAK_PASSWORD        = 'weak_password';
	const TYPE_SUSPICIOUS_USER      = 'suspicious_user';
	const TYPE_CONFIG_ISSUE         = 'config_issue';
	const TYPE_CORE_UPDATE          = 'core_update';
	const TYPE_PLUGIN_UPDATE        = 'plugin_update';
	const TYPE_THEME_UPDATE         = 'theme_update';
	const TYPE_INACTIVE_PLUGIN      = 'inactive_plugin';
	const TYPE_INACTIVE_THEME       = 'inactive_theme';
	const TYPE_PHP_OUTDATED         = 'php_outdated';
	const TYPE_VULNERABILITY        = 'vulnerability';
	const TYPE_SUSPECTED_FILE       = 'suspected_file';
	const TYPE_DISK_SPACE           = 'disk_space';
	const TYPE_WAF_STATUS           = 'waf_status';
	const TYPE_SKIPPED_PATHS        = 'skipped_paths';
	const TYPE_BLOCKLISTED_URL      = 'blocklisted_url';
	const TYPE_BLOCKLISTED_FILE_URL = 'blocklisted_file_url';
	const TYPE_DIRECTORY_LISTING    = 'directory_listing';
	const TYPE_VERSION_DISCLOSURE   = 'version_disclosure';
	const TYPE_SECURITY_HEADER      = 'security_header';
	/** One summary of a remote analysis preview: counts only, no file and no explanation. */
	const TYPE_REMOTE_ANALYSIS_PREVIEW = 'remote_analysis_preview';
	const TYPE_UNSCANNED_FILE          = 'unscanned_file';

	/** Context key naming the check that raised a stored finding, see {@see self::with_check()}. */
	const CONTEXT_CHECK = 'check_id';

	/**
	 * `data` key set on a finding that reports the check could not look (a skipped or
	 * unanswered lookup, unreachable loopback probes). It marks the run's verdict for
	 * that check as unverified ({@see CheckRunResult::is_unverified()}) where no ignore
	 * rule can hide it, since the engine reads it before the ignore filter.
	 */
	const DATA_COVERAGE_GAP = 'coverage_gap';

	/**
	 * Context key the core, plugin and theme file-hash checks set on a finding for
	 * a file the official release lists but the disk does not hold.
	 */
	const DATA_MISSING_FILE = 'missing';

	/**
	 * Context key the plugin and theme file-hash checks set on the low "could not verify"
	 * finding for a component that nothing official could be compared with. Holds a reason
	 * code (an AbstractIndexedFileHashCheck::UNVERIFIED_* value or
	 * ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH). The finding names the component, not a file.
	 */
	const DATA_UNVERIFIED_REASON = 'unverified_reason';

	/**
	 * Issue types whose identity is bound to a file on disk AND that support
	 * the "ignore until file changes" expiry mode. `context.real_file` is the
	 * authoritative natural key for hashing these types.
	 *
	 * TYPE_PUBLIC_FILE is intentionally excluded: its identity key is a URL
	 * (`context.url`), not a local file path, so file-expiry ignore does not
	 * apply. It gets its own case in compute_ignore_hash_raw() instead.
	 *
	 * Keys are TYPE_* constants; values are `true` so callers can do an
	 * O(1) `isset( self::FILE_BASED_TYPES[ $issue->type ] )` lookup.
	 *
	 * @var array<string,true>
	 */
	const FILE_BASED_TYPES = array(
		self::TYPE_CORE_FILE            => true,
		self::TYPE_PLUGIN_FILE          => true,
		self::TYPE_THEME_FILE           => true,
		self::TYPE_MALWARE              => true,
		self::TYPE_BLOCKLISTED_FILE_URL => true,
		self::TYPE_SUSPECTED_FILE       => true,
	);

	/**
	 * Helper: returns true when the given issue type is file-bound.
	 */
	public static function is_file_based( string $type ): bool {
		return isset( self::FILE_BASED_TYPES[ $type ] );
	}

	/**
	 * Whether a finding reports its file as missing from disk.
	 *
	 * @param array<string,mixed> $context The finding's data or a stored issue's context.
	 */
	public static function is_missing_file( string $type, array $context ): bool {
		return in_array( $type, array( self::TYPE_CORE_FILE, self::TYPE_PLUGIN_FILE, self::TYPE_THEME_FILE ), true )
			&& ! empty( $context[ self::DATA_MISSING_FILE ] )
			&& '' !== (string) ( $context['real_file'] ?? '' );
	}

	/**
	 * Whether a finding reports a whole plugin or theme that could not be verified,
	 * rather than one of its files. Such a finding has no file to view, repair, delete
	 * or fingerprint.
	 *
	 * @param array<string,mixed> $context The finding's data or a stored issue's context.
	 */
	public static function is_unverified_component( string $type, array $context ): bool {
		$reason = $context[ self::DATA_UNVERIFIED_REASON ] ?? null;

		return in_array( $type, array( self::TYPE_PLUGIN_FILE, self::TYPE_THEME_FILE ), true )
			&& is_string( $reason )
			&& '' !== $reason;
	}

	/**
	 * A value WordPress keeps as HTML, read as the plain text a finding carries:
	 * kses and esc_html store `&` as `&amp;` in theme names, the site title and
	 * post titles, and core renders plugin headers as markup. Every surface escapes
	 * a finding on output, so this is the one decode — for values read from
	 * WordPress, never for text the gateway already publishes decoded.
	 */
	public static function plain_text( string $html ): string {
		return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * One of the TYPE_* constants defined on this class.
	 *
	 * @var string
	 */
	public $type;

	/**
	 * One of the SEVERITY_* constants.
	 *
	 * @var string
	 */
	public $severity;

	/**
	 * Short human-readable title shown in the issues list.
	 *
	 * @var string
	 */
	public $title;

	/**
	 * Full description with remediation guidance.
	 *
	 * @var string
	 */
	public $description;

	/**
	 * Structured context data for the frontend.
	 *
	 * All component, file, and issue-category information is stored here using
	 * snake_case keys. Common keys: c_type, c_name, c_version, c_key, c_bundled,
	 * c_component_version, unverified_reason, file, file_md5, file_stat, can_view, can_fix, can_delete, delete_reason, in_release, can_diff, url, http_code, user_id, user_login, roles,
	 * post_id, post_title, post_type, post_status, edit_url, comment_id,
	 * option_name, pattern, php_version, available, count, days_inactive,
	 * login_observed, admin_email, baseline_missing, remote_addr, missing, keys, default_role.
	 *
	 * @var array<string, mixed>
	 */
	public $data;

	/**
	 * Creates a new finding.
	 *
	 * @param string $type        One of the TYPE_* constants.
	 * @param string $severity    One of the SEVERITY_* constants.
	 * @param string $title       Short human-readable title.
	 * @param string $description Full description with remediation guidance.
	 * @param array<string, mixed> $data Structured context data (see property docblock).
	 */
	public function __construct(
		string $type,
		string $severity,
		string $title,
		string $description,
		array $data = array()
	) {
		$this->type        = $type;
		$this->severity    = $severity;
		$this->title       = $title;
		$this->description = $description;
		$this->data        = $data;
	}

	/**
	 * Merges component metadata into the context data array.
	 *
	 * @param string $c_type Component type: "core" | "plugin" | "theme".
	 * @param string $c_name Component display name or slug.
	 * @param string|null $c_version Installed version string, or null.
	 * @param string|null $absolute_path
	 * @return CheckFinding
	 */
	public function with_component( string $c_type, string $c_name, ?string $c_version = null, ?string $absolute_path = null ): self {
		$this->data['c_type']    = $c_type;
		$this->data['c_name']    = $c_name;
		$this->data['c_version'] = $c_version;
		if ( null !== $absolute_path ) {
			$this->data['real_file'] = $absolute_path;
			$this->data['file']      = ltrim( (string) substr( $absolute_path, strlen( ABSPATH ) ), '/' );
		}
		return $this;
	}

	/**
	 * Records the check that raised the finding (`check_id` in the stored context), so a
	 * recount can attribute a type several checks share (`config_issue`) to its stage.
	 * Not part of any ignore identity.
	 */
	public function with_check( string $check_id ): self {
		$this->data[ self::CONTEXT_CHECK ] = $check_id;
		return $this;
	}

	/**
	 * Records the md5 of the finding's file as it is now, for a finding that offers
	 * Repair or Delete, so those actions can refuse a file edited after the scan.
	 * Stored as `file_md5`: the hash, '' for a file too large or unreadable to hash
	 * (then `file_stat` stands in for it), or null when the file is absent (a
	 * deleted-file finding).
	 */
	public function with_file_md5(): self {
		if ( empty( $this->data['can_fix'] ) && empty( $this->data['can_delete'] ) ) {
			return $this;
		}

		$path     = ! empty( $this->data['real_file'] ) ? (string) $this->data['real_file'] : ABSPATH . ( $this->data['file'] ?? '' );
		$resolved = realpath( $path );
		if ( false === $resolved || ! is_file( $resolved ) ) {
			$this->data['file_md5'] = null;
			return $this;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file may vanish between is_file() and here; treat as unreadable.
		$size = @filesize( $resolved );
		$md5  = false !== $size && $size <= FileIndexCheck::MAX_FILE_SIZE && is_readable( $resolved ) ? md5_file( $resolved ) : false;

		$this->data['file_md5'] = false !== $md5 ? $md5 : '';
		if ( false === $md5 ) {
			$this->data['file_stat'] = self::file_stat( $resolved );
		}
		return $this;
	}

	/**
	 * Size and mtime of a file, the fingerprint of one too large or unreadable to
	 * hash; '' when the file cannot be stat'ed.
	 */
	public static function file_stat( string $path ): string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file may vanish or be unreadable; treat as no fingerprint.
		$size = @filesize( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$mtime = @filemtime( $path );

		return false === $size || false === $mtime ? '' : $size . ':' . $mtime;
	}

	/**
	 * Serialises the finding for JSON output.
	 *
	 * @return array{type: string, severity: string, title: string, description: string, data: array<string, mixed>}
	 */
	public function jsonSerialize(): array {
		return array(
			'type'        => $this->type,
			'severity'    => $this->severity,
			'title'       => $this->title,
			'description' => $this->description,
			'data'        => $this->data,
		);
	}
}
