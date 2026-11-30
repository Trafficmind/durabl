<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Scanner\MalwareFileScanPolicy;
use Durabl\Plugin\Scanner\ScanExclusionMatcher;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * A single advanced scan option.
 * Stored in wp_options under OPTION_PREFIX . $id.
 */
class ScanAdvanced {

	/** @var string */
	public $id;
	/** @var string */
	public $label;
	/** @var string */
	public $type;
	/**
	 * Value the option takes when none is stored.
	 *
	 * @var mixed
	 */
	public $default_value;
	/** @var string */
	public $hint = '';

	use ScanOptionSection;

	const OPTION_PREFIX               = DURABL_PREFIX . 'scan_adv_';
	const DEFAULT_MAX_RESUME_ATTEMPTS = 2;
	const MAX_RESUME_ATTEMPTS         = 5;
	const DEFAULT_ADMIN_COUNT_LIMIT   = 5;
	const MAX_ADMIN_COUNT_LIMIT       = 100;

	// The single source of default values: all() hands these to the descriptors, so
	// get() serves them and restore_defaults() writes them from the same table.
	const DEFAULTS = array(
		'exclude_patterns'            => array(),
		'signatures'                  => '',
		'force_ipv4_start'            => false,
		'max_resume_attempts'         => self::DEFAULT_MAX_RESUME_ATTEMPTS,
		'admin_count_alert_limit'     => self::DEFAULT_ADMIN_COUNT_LIMIT,
		// Off unless provisioned: a fresh install seeds `incremental_monitoring` on
		// (Activator), an upgraded one stays off until the operator opts in. The
		// remote half is a separate opt-in, off everywhere.
		'incremental_monitoring'      => false,
		'incremental_remote_analysis' => false,
	);

	/** `incremental_monitoring` on a fresh install ({@see \Durabl\Plugin\Lifecycle\Activator}). */
	const FRESH_INSTALL_INCREMENTAL_MONITORING = true;

	/** @var int */
	public $min = 0;
	/** @var int */
	public $max = PHP_INT_MAX;

	/**
	 * Create an advanced scan option descriptor.
	 *
	 * @param mixed $default_value
	 */
	public function __construct(
		string $id,
		string $label,
		string $type,
		$default_value,
		string $hint = '',
		int $min = 0,
		int $max = PHP_INT_MAX
	) {
		$this->id            = $id;
		$this->label         = $label;
		$this->type          = $type;
		$this->default_value = $default_value;
		$this->hint          = $hint;
		$this->min           = $min;
		$this->max           = $max;
	}

	/**
	 * Returns all advanced option descriptors.
	 *
	 * @return self[]
	 */
	public static function all(): array {
		return array(
			new self(
				'exclude_patterns',
				__( 'Exclude files from scan that match these wildcard patterns (one per line)', 'durabl' ),
				'array',
				self::DEFAULTS['exclude_patterns']
			),
			new self(
				'signatures',
				__( 'Additional scan signatures (one per line)', 'durabl' ),
				'string',
				self::DEFAULTS['signatures']
			),
			new self(
				'force_ipv4_start',
				__( 'Use only IPv4 to start scans', 'durabl' ),
				'bool',
				self::DEFAULTS['force_ipv4_start']
			),
			new self(
				'max_resume_attempts',
				__( 'Maximum number of attempts to resume each scan stage', 'durabl' ),
				'int',
				self::DEFAULTS['max_resume_attempts'],
				'',
				0,
				self::MAX_RESUME_ATTEMPTS
			),
			new self(
				'admin_count_alert_limit',
				__( 'Alert when administrator accounts exceed this number', 'durabl' ),
				'int',
				self::DEFAULTS['admin_count_alert_limit'],
				'',
				1,
				self::MAX_ADMIN_COUNT_LIMIT
			),
			new self(
				'incremental_monitoring',
				__( 'Monitor changes to files between scans', 'durabl' ),
				'bool',
				self::DEFAULTS['incremental_monitoring'],
				__( 'Checks new and changed files locally as they appear — uploads, updates and files written over FTP or by other plugins.', 'durabl' )
			),
			new self(
				'incremental_remote_analysis',
				__( 'Send changed files for remote malware analysis', 'durabl' ),
				'bool',
				self::DEFAULTS['incremental_remote_analysis'],
				__( 'Requires background monitoring, the "Remote malware analysis" agreement and a plan that includes remote file analysis. Only component files that differ from the official release are sent.', 'durabl' )
			),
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
	 * The saved advanced options, keyed by option id.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$p   = self::OPTION_PREFIX;
		$out = array();
		foreach ( self::all() as $opt ) {
			switch ( $opt->type ) {
				case 'bool':
					$out[ $opt->id ] = (bool) NetworkOptions::get( $p . $opt->id, (bool) $opt->default_value ? 1 : 0 );
					break;
				case 'int':
					$out[ $opt->id ] = (int) NetworkOptions::get( $p . $opt->id, $opt->default_value );
					break;
				case 'array':
					$value = NetworkOptions::get( $p . $opt->id, wp_json_encode( $opt->default_value ) );
					if ( is_array( $value ) ) {
						$out[ $opt->id ] = array_values(
							array_filter(
								array_map( 'strval', $value ),
								static function ( string $value ): bool {
									return '' !== $value && '0' !== $value;
								}
							)
						);
						break;
					}
					$decoded         = is_string( $value ) ? json_decode( $value, true ) : null;
					$out[ $opt->id ] = is_array( $decoded ) ? $decoded : $opt->default_value;
					break;
				default:
					$out[ $opt->id ] = (string) NetworkOptions::get( $p . $opt->id, $opt->default_value );
			}
		}
		return $out;
	}

	public static function force_ipv4_start(): bool {
		return (bool) NetworkOptions::get( self::OPTION_PREFIX . 'force_ipv4_start', (int) self::DEFAULTS['force_ipv4_start'] );
	}

	/** Whether background file monitoring is on. One option read. */
	public static function incremental_monitoring(): bool {
		return (bool) NetworkOptions::get( self::OPTION_PREFIX . 'incremental_monitoring', (int) self::DEFAULTS['incremental_monitoring'] );
	}

	/**
	 * Whether the background pipeline may contact the platform. The operator's
	 * opt-in only — callers AND it with MalwareFileScanPolicy::full_analysis_available()
	 * and with incremental_monitoring().
	 */
	public static function incremental_remote_analysis(): bool {
		return (bool) NetworkOptions::get( self::OPTION_PREFIX . 'incremental_remote_analysis', (int) self::DEFAULTS['incremental_remote_analysis'] );
	}

	/**
	 * Switches the background analysis of changed files on once both halves of
	 * its precondition hold: Deep File Inspection and the `file_audit` consent.
	 * Called on each transition into either; the option stays an
	 * ordinary setting the operator can switch off afterwards.
	 */
	public static function enable_background_analysis_when_ready(): void {
		if ( MalwareFileScanPolicy::full_analysis_entitled() && ConsentService::granted( ConsentService::AGREEMENT_FILE_AUDIT ) ) {
			NetworkOptions::update( self::OPTION_PREFIX . 'incremental_remote_analysis', 1, false );
		}
	}

	public static function max_resume_attempts(): int {
		$value = (int) NetworkOptions::get( self::OPTION_PREFIX . 'max_resume_attempts', self::DEFAULT_MAX_RESUME_ATTEMPTS );
		return self::clamp_resume_attempts( $value );
	}

	public static function admin_count_alert_limit(): int {
		$value = (int) NetworkOptions::get( self::OPTION_PREFIX . 'admin_count_alert_limit', self::DEFAULT_ADMIN_COUNT_LIMIT );
		return max( 1, min( self::MAX_ADMIN_COUNT_LIMIT, $value ) );
	}

	/**
	 * Bounds a resume-attempt counter to the hard limit advertised by the UI.
	 * Single source of truth for the [0, MAX_RESUME_ATTEMPTS] clamp; callers
	 * outside this class must use this helper instead of referencing the
	 * upper-bound constant directly.
	 */
	public static function clamp_resume_attempts( int $value ): int {
		return max( 0, min( self::MAX_RESUME_ATTEMPTS, $value ) );
	}

	/**
	 * Persist advanced options. Missing keys are left untouched.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function update( array $data ): void {
		$p    = self::OPTION_PREFIX;
		$opts = array_column( self::all(), null, 'id' );
		foreach ( $data as $key => $value ) {
			if ( ! isset( $opts[ $key ] ) ) {
				continue;
			}
			switch ( $opts[ $key ]->type ) {
				case 'bool':
					NetworkOptions::update( $p . $key, (bool) $value ? 1 : 0, false );
					break;
				case 'int':
					NetworkOptions::update( $p . $key, (int) $value, false );
					break;
				case 'array':
					NetworkOptions::update( $p . $key, wp_json_encode( (array) $value ), false );
					break;
				default:
					NetworkOptions::update( $p . $key, (string) $value, false );
			}
		}
	}

	/**
	 * Strip and cast incoming data against the registry constraints.
	 *
	 * Returns a WP_Error when any sub-sanitizer rejects its input (e.g. an
	 * invalid PCRE pattern in the signatures option). Callers must check
	 * is_wp_error() before persisting.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function sanitize( array $data ) {
		$out = array();
		foreach ( self::all() as $opt ) {
			if ( ! array_key_exists( $opt->id, $data ) ) {
				continue;
			}
			$value = $data[ $opt->id ];
			switch ( $opt->type ) {
				case 'bool':
					$out[ $opt->id ] = (bool) $value;
					break;
				case 'int':
					$out[ $opt->id ] = max( $opt->min, min( $opt->max, (int) $value ) );
					break;
				case 'array':
					if ( 'exclude_patterns' === $opt->id ) {
						$error = ScanExclusionMatcher::validate_patterns( (array) $value );
						if ( null !== $error ) {
							return $error;
						}
						$out[ $opt->id ] = ScanExclusionMatcher::sanitize_patterns( (array) $value );
						break;
					}
					$out[ $opt->id ] = array_values(
						array_filter(
							array_map( 'strval', (array) $value ),
							static function ( string $value ): bool {
								return '' !== $value && '0' !== $value;
							}
						)
					);
					break;
				default:
					if ( 'signatures' === $opt->id ) {
						$sanitized = self::sanitize_signatures( (string) $value );
						if ( is_wp_error( $sanitized ) ) {
							return $sanitized;
						}
						$out[ $opt->id ] = $sanitized;
					} else {
						$out[ $opt->id ] = wp_strip_all_tags( (string) $value );
					}
					break;
			}
		}
		return $out;
	}

	/**
	 * Normalises and validates the additional-signatures option.
	 *
	 * Each non-empty line must be a valid PCRE body — the runtime wraps the
	 * line in delimiters before matching, so the line itself must NOT include
	 * them. Invalid patterns short-circuit the save with a WP_Error so the
	 * user sees the failure instead of silently losing rules.
	 *
	 * @return string|\WP_Error
	 */
	private static function sanitize_signatures( string $value ) {
		$value = str_replace( "\0", '', $value );
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		$value = trim( $value );

		if ( '' === $value ) {
			return '';
		}

		$errors = array();
		foreach ( explode( "\n", $value ) as $index => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- preg_match emits a warning on invalid patterns; we surface the failure as WP_Error instead.
			if ( false === @preg_match( '/(' . $line . ')/iS', '' ) ) {
				$errors[] = sprintf(
					/* translators: 1: line number, 2: invalid pattern */
					__( 'Line %1$d: "%2$s" is not a valid regular expression.', 'durabl' ),
					$index + 1,
					$line
				);
			}
		}

		if ( ! empty( $errors ) ) {
			return ApiError::validation(
				'durabl_invalid_signature',
				__( 'One or more scan signatures are invalid', 'durabl' ),
				array(
					'errors' => $errors,
				)
			);
		}

		return $value;
	}

	/**
	 * Reset every option to its default. Delegates to update() so the
	 * type → stored-format mapping exists in one place instead of two — this used
	 * to re-derive it by sniffing the value's PHP type.
	 */
	public static function restore_defaults(): void {
		self::update( array_column( self::all(), 'default_value', 'id' ) );
	}
}
