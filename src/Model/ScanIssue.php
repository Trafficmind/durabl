<?php

namespace Durabl\Plugin\Model;

use Durabl\Plugin\Scanner\SignatureDetailsGate;

defined( 'ABSPATH' ) || exit;

class ScanIssue extends Model {

	public const SEVERITY_CRITICAL = 'critical';
	public const SEVERITY_HIGH     = 'high';
	public const SEVERITY_MEDIUM   = 'medium';
	public const SEVERITY_LOW      = 'low';

	/** Every severity, most severe first — the order the lists sort by. */
	public const SEVERITIES = array(
		self::SEVERITY_CRITICAL,
		self::SEVERITY_HIGH,
		self::SEVERITY_MEDIUM,
		self::SEVERITY_LOW,
	);

	/**
	 * `scan_run_id` of an ignore rule recorded from a background-monitoring finding:
	 * no run raised it, so restoring it lifts the rule instead of re-attaching a run.
	 */
	public const RUN_NONE = 0;

	public const STATUS_NEW     = 'new';
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_FIXED   = 'fixed';

	/**
	 * API-input only — never stored in the DB. Signals that the caller
	 * wants a file-expire ignore; the service converts it to STATUS_IGNORED
	 * and populates ignore_file_sha256 instead.
	 */
	public const STATUS_IGNORED_UNTIL = 'ignored_until';

	public const COMPONENT_CORE   = 'core';
	public const COMPONENT_PHP    = 'php';
	public const COMPONENT_PLUGIN = 'plugin';
	public const COMPONENT_THEME  = 'theme';

	/**
	 * The areas a finding is listed under on the Scan page ({@see component_of()}).
	 * `core` is WordPress itself: core files and versions, and every finding about the
	 * site rather than about PHP, a plugin or a theme.
	 */
	public const COMPONENTS = array(
		self::COMPONENT_CORE,
		self::COMPONENT_PHP,
		self::COMPONENT_PLUGIN,
		self::COMPONENT_THEME,
	);

	/** @var int */
	public $id;
	/** @var int */
	public $scan_run_id;
	/** @var string */
	public $type;
	/** @var string */
	public $component;
	/** @var string */
	public $component_slug;
	/** @var string */
	public $severity;
	/** @var string */
	public $status;
	/** @var string */
	public $short_message;
	/** @var string|null */
	public $long_message;
	/** @var mixed[]|null */
	public $context;
	/** @var string|null */
	public $ignore_hash;
	/** @var string|null */
	public $ignore_file_sha256;
	/** @var string */
	public $rel_path_hash;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;

	/**
	 * Build a scan issue from typed values.
	 *
	 * @param mixed[]|null $context
	 */
	public function __construct(
		int $id,
		int $scan_run_id,
		string $type,
		string $severity,
		string $status,
		string $short_message,
		?string $long_message,
		?array $context,
		?string $ignore_hash,
		?string $ignore_file_sha256,
		string $rel_path_hash,
		string $created_at,
		string $updated_at,
		string $component = '',
		string $component_slug = ''
	) {
		$this->id                 = $id;
		$this->scan_run_id        = $scan_run_id;
		$this->type               = $type;
		$this->severity           = $severity;
		$this->status             = $status;
		$this->short_message      = $short_message;
		$this->long_message       = $long_message;
		$this->context            = $context;
		$this->ignore_hash        = $ignore_hash;
		$this->ignore_file_sha256 = $ignore_file_sha256;
		$this->rel_path_hash      = $rel_path_hash;
		$this->created_at         = $created_at;
		$this->updated_at         = $updated_at;
		$this->component          = $component;
		$this->component_slug     = $component_slug;
	}

	/**
	 * The area a finding is listed under: its `context.c_type` when that names one, `php`
	 * for `php_outdated` (which carries the PHP version and no `c_type`), otherwise `core`.
	 * A plugin or theme shipped with WordPress (Akismet, the default themes) is checked
	 * against the core feed, so its `c_type` is `core` and `c_bundled` names what it is.
	 *
	 * @param array<string,mixed>|null $context
	 */
	public static function component_of( string $type, ?array $context ): string {
		$c_bundled = is_array( $context ) && isset( $context['c_bundled'] ) ? (string) $context['c_bundled'] : '';
		if ( in_array( $c_bundled, array( self::COMPONENT_PLUGIN, self::COMPONENT_THEME ), true ) ) {
			return $c_bundled;
		}

		$c_type = is_array( $context ) && isset( $context['c_type'] ) ? (string) $context['c_type'] : '';
		if ( in_array( $c_type, self::COMPONENTS, true ) ) {
			return $c_type;
		}

		return 'php_outdated' === $type ? self::COMPONENT_PHP : self::COMPONENT_CORE;
	}

	/**
	 * The plugin or theme a finding names, as the directory it is installed in: a theme's
	 * stylesheet, a plugin's folder — or, for a single-file plugin, its file name without
	 * `.php`. Read from `c_key`, which holds either the slug or the plugin file depending
	 * on the check, and from `c_name` where a check keys nothing else (the vulnerability
	 * lookup stores the slug there). `''` for every other area.
	 *
	 * @param array<string,mixed>|null $context
	 */
	public static function component_slug_of( string $type, string $component, ?array $context ): string {
		if ( ! in_array( $component, array( self::COMPONENT_PLUGIN, self::COMPONENT_THEME ), true ) || ! is_array( $context ) ) {
			return '';
		}

		$key = (string) ( $context['c_key'] ?? '' );
		if ( '' === $key && 'vulnerability' === $type ) {
			$key = (string) ( $context['c_name'] ?? '' );
		}
		if ( self::COMPONENT_THEME === $component ) {
			return $key;
		}

		$slash = strpos( $key, '/' );
		if ( false !== $slash ) {
			return (string) substr( $key, 0, $slash );
		}

		return '.php' === substr( $key, -4 ) ? (string) substr( $key, 0, -4 ) : $key;
	}

	/**
	 * Per-area counts with nothing counted: every area, a total and every severity at 0.
	 *
	 * @return array<string,array{total:int,critical:int,high:int,medium:int,low:int}>
	 */
	public static function empty_component_counts(): array {
		$row = array_fill_keys( array_merge( array( 'total' ), self::SEVERITIES ), 0 );
		return array_fill_keys( self::COMPONENTS, $row );
	}

	public static function table_suffix(): string {
		return 'scan_issues';
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'status'     => '%s',
			'updated_at' => '%s',
		);
	}

	/**
	 * Hydrate a scan issue from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$context = null;
		if ( ! empty( $row['context'] ) ) {
			$decoded = json_decode( (string) $row['context'], true );
			if ( is_array( $decoded ) ) {
				$context = $decoded;
			}
		}

		return new self(
			(int) $row['id'],
			(int) $row['scan_run_id'],
			$row['type'],
			$row['severity'],
			$row['status'],
			$row['short_message'],
			$row['long_message'] ?? null,
			$context,
			$row['ignore_hash'] ?? null,
			$row['ignore_file_sha256'] ?? null,
			(string) ( $row['rel_path_hash'] ?? '' ),
			$row['created_at'],
			$row['updated_at'],
			(string) ( $row['component'] ?? '' ),
			(string) ( $row['component_slug'] ?? '' )
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		// On output: the signature description is rebuilt here, never read from the stored row.
		[ $long_message, $context ] = SignatureDetailsGate::apply( $this->long_message, $this->context );

		return array(
			'id'             => $this->id,
			'scan_run_id'    => $this->scan_run_id,
			'type'           => $this->type,
			'component'      => $this->component,
			'component_slug' => $this->component_slug,
			'severity'       => $this->severity,
			'status'         => $this->status,
			'short_message'  => $this->short_message,
			'long_message'   => $long_message,
			'context'        => $context,
			'created_at'     => $this->created_at,
			'updated_at'     => $this->updated_at,
		);
	}
}
