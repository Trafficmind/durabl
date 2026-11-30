<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Reports low available disk space on the volume hosting the site.
 *
 * Gated by the OPTION_DISK_SPACE general option (resolved by CheckRegistry);
 * no internal option guard is needed because the registry only runs this
 * check when that option is enabled.
 */
class DiskSpaceCheck extends AbstractCheck {

	public function id(): string {
		return ScanSettings::CHECK_DISK_SPACE;
	}

	public function label(): string {
		return __( 'Checking available disk space', 'durabl' );
	}

	/**
	 * Percentage thresholds only apply while absolute free space is also below
	 * this ceiling. Without the gate, a low percentage on a very large volume
	 * (e.g. 4% of a 1 TB disk = 40 GB free) would raise a false warning even
	 * though plenty of space remains. 5 GB.
	 */
	private const PERCENT_GATE_BYTES = 5 * 1024 * 1024 * 1024;

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		// ABSPATH (the volume WordPress lives on), not '.': the scan runs in a
		// loopback / WP-Cron process whose working directory is not guaranteed
		// to be the install root.
		$total = disk_total_space( ABSPATH );
		$free  = disk_free_space( ABSPATH );

		// disk_free_space() returns false when unreadable, but some hosts return
		// 0 even when space is available — treat both as "unknown" rather than a
		// false "disk full" critical.
		if ( ! (bool) $total || ! (bool) $free ) {
			return $this->complete(
				array(
					$this->medium(
						CheckFinding::TYPE_DISK_SPACE,
						__( 'Could not retrieve disk usage details', 'durabl' ),
						__( 'Could not read disk usage details. Check server permissions or contact your hosting provider.', 'durabl' )
					),
				)
			);
		}

		$percent   = ( $free / $total ) * 100;
		$pct_gated = $free < self::PERCENT_GATE_BYTES;

		// Hybrid thresholds: an absolute floor catches "about to fail writes" on
		// any disk size; a percentage arm (gated to small remaining space) catches
		// proportionally-full small/medium disks without crying wolf on huge ones.
		$is_critical = $free < 256 * 1024 * 1024 || ( $pct_gated && $percent < 2 );
		$is_high     = $free < 1024 * 1024 * 1024 || ( $pct_gated && $percent < 5 );

		if ( $is_critical ) {
			return $this->complete(
				array(
					$this->critical(
						CheckFinding::TYPE_DISK_SPACE,
						__( 'Critical low disk space', 'durabl' ),
						$this->describe( $free, $percent ),
						$this->data( $free, $total, $percent )
					),
				)
			);
		}

		if ( $is_high ) {
			return $this->complete(
				array(
					$this->high(
						CheckFinding::TYPE_DISK_SPACE,
						__( 'Low disk space warning', 'durabl' ),
						$this->describe( $free, $percent ),
						$this->data( $free, $total, $percent )
					),
				)
			);
		}

		return $this->complete( array() );
	}

	private function describe( float $free, float $percent ): string {
		return sprintf(
			/* translators: 1: human-readable free space (e.g. "1.2 GB"), 2: free space as a percentage */
			__( 'Available disk space: %1$s (%2$s%% of total). Consider freeing up space to ensure stable system operation.', 'durabl' ),
			// A float, as disk_free_space() answers it: an int cast overflows on 32-bit PHP.
			size_format( $free, 1 ),
			number_format( $percent, 1 )
		);
	}

	/**
	 * Structured payload attached to the finding for the UI.
	 *
	 * @return array{free_bytes:int,total_bytes:int,percent:float}
	 */
	private function data( float $free, float $total, float $percent ): array {
		return array(
			'free_bytes'  => (int) $free,
			'total_bytes' => (int) $total,
			'percent'     => round( $percent, 2 ),
		);
	}
}
