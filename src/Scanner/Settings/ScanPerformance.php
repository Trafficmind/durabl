<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * A single performance tuning option.
 * Stored in wp_options under OPTION_PREFIX . $id.
 */
class ScanPerformance {

	/** @var string */
	public $id;
	/** @var string */
	public $label;
	/** @var string */
	public $type;
	/**
	 * Value the option takes when none is stored.
	 *
	 * @var int|bool
	 */
	public $default_value;
	/** @var string */
	public $hint = '';

	use ScanOptionSection;

	const OPTION_PREFIX = DURABL_PREFIX . 'scan_perf_';

	// The single source of default values: all() hands these to the descriptors, so
	// get() serves them and restore_defaults() writes them from the same table.
	const DEFAULTS = array(
		'low_resource'       => false,
		'max_duration_sec'   => 0,
		'memory_mb'          => 256,
		'stage_max_exec_sec' => 0,
	);

	/** @var int */
	public $min = 0;
	/** @var int */
	public $max = PHP_INT_MAX;

	/**
	 * Create a performance tuning option descriptor.
	 *
	 * @param int|bool $default_value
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
	 * Returns all performance option descriptors.
	 *
	 * @return self[]
	 */
	public static function all(): array {
		return array(
			new self(
				'low_resource',
				__( 'Use low resource scanning (reduces server load by lengthening the scan duration)', 'durabl' ),
				'bool',
				self::DEFAULTS['low_resource']
			),
			new self(
				'max_duration_sec',
				__( 'Time limit that a scan can run in seconds', 'durabl' ),
				'int',
				self::DEFAULTS['max_duration_sec'],
				__( '0 means the default of 3 hours will be used', 'durabl' ),
				0,
				86400
			),
			new self(
				'memory_mb',
				__( 'How much memory should Durabl request when scanning', 'durabl' ),
				'int',
				self::DEFAULTS['memory_mb'],
				__( 'Raises the PHP memory limit if it is below this value; 0 leaves the limit unchanged', 'durabl' ),
				0,
				4096
			),
			new self(
				'stage_max_exec_sec',
				__( 'Maximum execution time for each scan stage in seconds', 'durabl' ),
				'int',
				self::DEFAULTS['stage_max_exec_sec'],
				__( '0 uses the default per-stage timeout', 'durabl' ),
				0,
				3600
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
	 * The saved performance options, keyed by option id.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$p   = self::OPTION_PREFIX;
		$out = array();
		foreach ( self::all() as $opt ) {
			$out[ $opt->id ] = 'bool' === $opt->type
				? (bool) NetworkOptions::get( $p . $opt->id, (bool) $opt->default_value ? 1 : 0 )
				: (int) NetworkOptions::get( $p . $opt->id, $opt->default_value );
		}
		return $out;
	}

	/**
	 * Persist performance options. Missing keys are left untouched.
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
			NetworkOptions::update( $p . $key, 'bool' === $opts[ $key ]->type ? ( (bool) $value ? 1 : 0 ) : (int) $value, false );
		}
	}

	/**
	 * Strip and cast incoming data against the registry constraints.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $data ): array {
		$out = array();
		foreach ( self::all() as $opt ) {
			if ( ! array_key_exists( $opt->id, $data ) ) {
				continue;
			}
			$out[ $opt->id ] = 'bool' === $opt->type
				? (bool) $data[ $opt->id ]
				: max( $opt->min, min( $opt->max, (int) $data[ $opt->id ] ) );
		}
		return $out;
	}

	/**
	 * Reset every option to its default. Delegates to update() so the
	 * type → stored-format mapping exists in one place instead of two.
	 */
	public static function restore_defaults(): void {
		self::update( array_column( self::all(), 'default_value', 'id' ) );
	}
}
