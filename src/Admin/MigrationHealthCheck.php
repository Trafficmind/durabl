<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Migration\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test: did the last database update of the plugin fail
 * ({@see Migrator::failure()})? The same record the admin notice of
 * {@see \Durabl\Plugin\Plugin::upgrade_schema()} reports, kept on the screen an
 * operator opens when something seems off.
 *
 * A **direct** test: it reads one option and makes no request. No Scope gate on the
 * registration, for the reason {@see PrivateStorageHealthCheck} has none: Site Health
 * is a site-admin screen with no Network Admin counterpart.
 */
class MigrationHealthCheck {

	/** Key of the test in core's `site_status_tests` list. */
	public const TEST = 'durabl_database_update';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * List the test with core's direct tests.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Durabl database update', 'durabl' ),
			'test'  => array( $this, 'run' ),
		);

		return $tests;
	}

	/**
	 * The result: `critical` while a failed update is on record, `good` otherwise.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function run(): array {
		$failure = Migrator::failure();
		$badge   = array(
			'label' => __( 'Performance', 'durabl' ),
			'color' => 'blue',
		);

		if ( null === $failure ) {
			return array(
				'label'       => __( 'Durabl database tables are up to date', 'durabl' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'The last update of the Durabl database tables completed', 'durabl' )
				),
				'actions'     => '',
				'test'        => self::TEST,
			);
		}

		$badge['color'] = 'red';

		return array(
			'label'       => __( 'Durabl could not update its database tables', 'durabl' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => sprintf( '<p>%s</p>', esc_html( self::message( $failure ) ) ),
			'actions'     => '',
			'test'        => self::TEST,
		);
	}

	/**
	 * The text this test shows for a failure on record, with the database's own error.
	 * That error can name the database user, host and table prefix, so only this screen
	 * shows it: core opens Site Health to `view_site_health_checks`, which it grants with
	 * `install_plugins` and, on multisite, only to super admins. The admin notice shows
	 * {@see self::notice_message()} instead.
	 *
	 * @param array{version: int, class: string, message: string, at: int} $failure
	 */
	public static function message( array $failure ): string {
		return sprintf(
			/* translators: 1: database update step number, 2: error message from the database */
			__( 'Durabl could not update its database tables (step %1$d): %2$s. Features that require the new tables may not work. The update will be retried on page load. Check that the database user can create and alter tables, or contact support.', 'durabl' ),
			$failure['version'],
			rtrim( $failure['message'], '.' )
		);
	}

	/**
	 * The text the admin notice shows for a failure on record: the step and a generic
	 * reason, without the database error {@see self::message()} carries.
	 *
	 * On multisite the notice also reaches site administrators and the Network Admin,
	 * neither of which can open Site Health: only a super admin can, and only in a
	 * site's own admin. The pointer names who can follow it there.
	 *
	 * @param array{version: int, class: string, message: string, at: int} $failure
	 */
	public static function notice_message( array $failure ): string {
		if ( is_multisite() ) {
			return sprintf(
				/* translators: %d: database update step number */
				__( 'Durabl could not update its database tables (step %d). Features that require the new tables may not work. The update will be retried on page load. A network administrator can see the details in Tools → Site Health of any site.', 'durabl' ),
				$failure['version']
			);
		}

		return sprintf(
			/* translators: %d: database update step number */
			__( 'Durabl could not update its database tables (step %d). Features that require the new tables may not work. The update will be retried on page load. The details are in Tools → Site Health.', 'durabl' ),
			$failure['version']
		);
	}
}
