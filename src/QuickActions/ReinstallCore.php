<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the WordPress core files with a clean copy of the installed version and
 * locale — what Dashboard → Updates' "Re-install version" does. `wp-content`,
 * `wp-config.php` and the database are left alone; core's own update skips them.
 *
 * The package comes from the offer core already stored for this version, or — on a
 * site behind the latest release, which has no such offer — from the release URL of
 * the same version. This class asks api.wordpress.org for nothing, but core's upgrader
 * reports the finished update there itself (`wp_version_check()` at the end of
 * `Core_Upgrader::upgrade()`, as after any core update); readme.txt discloses it.
 */
class ReinstallCore implements QuickAction {

	public const KEY = 'reinstall_core';

	private const RELEASES = 'https://downloads.wordpress.org/release/';

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Reinstall core and report the version that went in.
	 *
	 * @param array<string, mixed> $args  Unused.
	 * @param \WP_User             $actor The administrator running it.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$this->load_admin_includes();

		// What core's own updates ask: the site allows file changes, and this account may update core.
		if ( ! WpFilesystem::mods_allowed( 'capability_update_core' ) ) {
			return ApiError::precondition( 'quick_action_file_mods_disabled', __( 'WordPress cannot be reinstalled because this site does not allow its files to be changed', 'durabl' ) );
		}
		if ( ! user_can( $actor, 'update_core' ) ) {
			return ApiError::permission( 'quick_action_update_core_required', __( 'Reinstalling WordPress requires permission to update WordPress', 'durabl' ) );
		}

		if ( null === WpFilesystem::init() ) {
			return ApiError::precondition( 'quick_action_filesystem_unavailable', __( 'WordPress cannot be reinstalled because it has no direct write access to its files', 'durabl' ) );
		}

		$version = $this->wp_version();
		$locale  = get_locale();
		$offer   = $this->offer( $version, $locale );

		$result = $this->upgrade( $offer );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'status' => ActionJournal::STATUS_SUCCESS,
			'report' => array(
				'version' => $version,
				'locale'  => $locale,
			),
		);
	}

	/**
	 * Core's stored offer for this version and locale, marked as a reinstall, or one
	 * built from the release URL when core holds none.
	 *
	 * @return object
	 */
	public function offer( string $version, string $locale ) {
		$stored = find_core_update( $version, $locale );
		// A locale without a translated release is offered the en_US one, as core's own
		// "Re-install version" form posts it.
		if ( ! is_object( $stored ) && 'en_US' !== $locale ) {
			$stored = find_core_update( $version, 'en_US' );
		}
		if ( $stored instanceof \stdClass ) {
			$offer           = clone $stored;
			$offer->response = 'reinstall';
			return $offer;
		}

		// The no-content build exists for the en_US release only; a translated
		// release ships as one full package under its locale.
		$english = 'en_US' === $locale;

		return (object) array(
			'response'        => 'reinstall',
			'version'         => $version,
			'current'         => $version,
			'locale'          => $locale,
			'partial_version' => '',
			'new_bundled'     => '',
			'packages'        => (object) array(
				'full'        => $english ? self::RELEASES . "wordpress-{$version}.zip" : self::RELEASES . "{$locale}/wordpress-{$version}.zip",
				'no_content'  => $english ? self::RELEASES . "wordpress-{$version}-no-content.zip" : '',
				'new_bundled' => '',
				'partial'     => '',
				'rollback'    => '',
			),
		);
	}

	/**
	 * Run core's upgrader over the offer.
	 *
	 * @param object $offer The reinstall offer.
	 * @return string|\WP_Error The installed version, or why it failed.
	 */
	protected function upgrade( $offer ) {
		$upgrader = new \Core_Upgrader( new \Automatic_Upgrader_Skin() );
		$result   = UpdateChecks::without(
			static function () use ( $upgrader, $offer ) {
				return $upgrader->upgrade( $offer );
			}
		);

		if ( is_wp_error( $result ) || false === $result || null === $result ) {
			// The upgrader's message is core's technical text: logged, never answered with.
			$reason = is_wp_error( $result ) ? (string) $result->get_error_code() : 'no_result';
			Logger::log_error(
				'[quick_actions] WordPress core reinstall failed.',
				array( 'reason' => $reason . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) )
			);

			// A fixed sentence the administrator can act on, never core's own text.
			$data = array( 'reason' => $reason );
			if ( in_array( $reason, array( 'download_failed', 'no_package', 'incompatible_archive' ), true ) ) {
				return ApiError::internal(
					'quick_action_core_reinstall_failed',
					sprintf(
						/* translators: 1: the WordPress.org download host. */
						__( 'WordPress could not download its core files from %1$s. Check that this server can reach %1$s and try again.', 'durabl' ),
						'wordpress.org'
					),
					$data
				);
			}
			if ( 'locked' === $reason ) {
				return ApiError::internal( 'quick_action_core_reinstall_failed', __( 'Another WordPress update is running. Try again in a few minutes.', 'durabl' ), $data );
			}

			return ApiError::internal( 'quick_action_core_reinstall_failed', __( 'WordPress could not replace its core files. The plugin log has the details.', 'durabl' ), $data );
		}

		return (string) $result;
	}

	protected function wp_version(): string {
		return (string) get_bloginfo( 'version' );
	}

	protected function load_admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}
}
