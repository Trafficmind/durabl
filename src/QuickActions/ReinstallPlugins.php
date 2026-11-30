<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Scanner\FileHash\PluginOrigin;
use Durabl\Plugin\Scanner\FileHash\PluginUpdateSource;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces every installed plugin with a clean copy of the same version from
 * wordpress.org. Settings live in the database and are kept; active plugins stay active.
 *
 * Skipped, and named in the report: a plugin wordpress.org does not host or no longer
 * offers in the installed version (premium and custom plugins), a single-file plugin
 * (its wordpress.org archive is a folder), and Durabl itself, which cannot replace
 * its own files in the middle of the request running it.
 *
 * wordpress.org is asked by the folder name, which another plugin can share. Since the
 * folder is cleared, a plugin is replaced only when it is that wordpress.org plugin:
 * its `Update URI` names no other host (the check core makes since 5.8), it is not
 * checked against a vendor's release ({@see PluginOrigin}), and the name wordpress.org
 * answers with is the plugin's own `Name`.
 *
 * Each plugin goes through `Plugin_Upgrader::run()` with `clear_destination`, the same
 * path core's update takes, so `upgrader_process_complete` fires as on an update — less
 * core's own update checks ({@see UpdateChecks}).
 */
class ReinstallPlugins implements QuickAction {

	public const KEY = 'reinstall_plugins';

	public const SKIP_SELF        = 'self';
	public const SKIP_SINGLE_FILE = 'single_file';
	public const SKIP_NOT_HOSTED  = 'not_on_wordpress_org';
	public const SKIP_NO_VERSION  = 'version_unavailable';

	/** @var PluginOrigin|null */
	private $plugin_origin;

	public function __construct( ?PluginOrigin $plugin_origin = null ) {
		$this->plugin_origin = $plugin_origin;
	}

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Reinstall what can be reinstalled and report the rest.
	 *
	 * @param array<string, mixed> $args  Unused.
	 * @param \WP_User             $actor The administrator running it.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$this->load_admin_includes();

		// What core's own updates ask: the site allows file changes, and this account may update plugins.
		if ( ! WpFilesystem::mods_allowed( 'capability_update_core' ) ) {
			return ApiError::precondition( 'quick_action_file_mods_disabled', __( 'Plugins cannot be reinstalled because this site does not allow its files to be changed', 'durabl' ) );
		}
		if ( ! user_can( $actor, 'update_plugins' ) ) {
			return ApiError::permission( 'quick_action_update_plugins_required', __( 'Reinstalling plugins requires permission to update plugins', 'durabl' ) );
		}

		if ( null === WpFilesystem::init() ) {
			return ApiError::precondition( 'quick_action_filesystem_unavailable', __( 'Plugins cannot be reinstalled because WordPress has no direct write access to the plugin files', 'durabl' ) );
		}

		$reinstalled = array();
		$skipped     = array();
		$failed      = array();

		foreach ( $this->plugins() as $file => $data ) {
			$entry = array(
				'plugin'  => $file,
				'name'    => (string) ( $data['Name'] ?? $file ),
				'version' => (string) ( $data['Version'] ?? '' ),
			);

			$skip    = $this->skip_reason( $file, $data );
			$package = null === $skip ? $this->package_url( dirname( $file ), $entry['version'], $entry['name'] ) : '';
			if ( is_array( $package ) ) {
				$skip = $package['reason'];
			}

			if ( null !== $skip ) {
				$skipped[] = $entry + array( 'reason' => $skip );
				continue;
			}

			$result = $this->install( $file, (string) $package );
			if ( true === $result ) {
				$reinstalled[] = $entry;
			} else {
				$failed[] = $entry + array( 'error' => $result );
			}
		}

		return array(
			'status' => array() === $failed ? ActionJournal::STATUS_SUCCESS : ActionJournal::STATUS_PARTIAL,
			'report' => array(
				'reinstalled' => $reinstalled,
				'skipped'     => $skipped,
				'failed'      => $failed,
			),
		);
	}

	/**
	 * Installed plugins, keyed by their basename.
	 *
	 * @return array<string, array<string, string>>
	 */
	protected function plugins(): array {
		return get_plugins();
	}

	/**
	 * The download URL of exactly this version, or why there is none.
	 *
	 * @param string $name The installed plugin's `Name`; another plugin under the same slug is not this one.
	 * @return string|array{reason: string}
	 */
	protected function package_url( string $slug, string $version, string $name ) {
		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'versions' => true,
					'sections' => false,
				),
			)
		);

		if ( is_wp_error( $info ) || ! is_object( $info ) || self::plain( (string) ( $info->name ?? '' ) ) !== self::plain( $name ) ) {
			return array( 'reason' => self::SKIP_NOT_HOSTED );
		}

		$versions = isset( $info->versions ) ? (array) $info->versions : array();
		if ( '' !== $version && isset( $versions[ $version ] ) && is_string( $versions[ $version ] ) ) {
			return $versions[ $version ];
		}

		// The current release is not always listed among the tagged versions.
		if ( isset( $info->version, $info->download_link ) && $version === (string) $info->version ) {
			return (string) $info->download_link;
		}

		return array( 'reason' => self::SKIP_NO_VERSION );
	}

	/**
	 * Replace the plugin's folder with the package.
	 *
	 * @return true|string True, or the error code.
	 */
	protected function install( string $file, string $package ) {
		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->init();
		$upgrader->upgrade_strings();

		$result = UpdateChecks::without(
			static function () use ( $upgrader, $file, $package ) {
				return $upgrader->run(
					array(
						'package'           => $package,
						'destination'       => WP_PLUGIN_DIR,
						'clear_destination' => true,
						'clear_working'     => true,
						'hook_extra'        => array(
							'plugin'      => $file,
							'type'        => 'plugin',
							'action'      => 'update',
							// Core restores the folder from this backup when the copy fails (6.3+;
							// older releases ignore it), as its own update does.
							'temp_backup' => array(
								'slug' => dirname( $file ),
								'src'  => WP_PLUGIN_DIR,
								'dir'  => 'plugins',
							),
						),
					)
				);
			}
		);

		if ( is_wp_error( $result ) ) {
			return (string) $result->get_error_code();
		}

		return false === $result || null === $result ? 'install_failed' : true;
	}

	/**
	 * Why a plugin is left alone before wordpress.org is asked, if it is.
	 *
	 * @param array<string, string> $data Its headers.
	 */
	private function skip_reason( string $file, array $data ): ?string {
		if ( DURABL_PLUGIN_BASENAME === $file ) {
			return self::SKIP_SELF;
		}
		if ( '.' === dirname( $file ) ) {
			return self::SKIP_SINGLE_FILE;
		}

		// Updated from somewhere else, so not a wordpress.org plugin (`Update URI: false` included),
		// whatever its files: a local fork can share most of them with the wordpress.org release.
		if ( PluginUpdateSource::update_uri_elsewhere( (string) ( $data['UpdateURI'] ?? '' ) ) ) {
			return self::SKIP_NOT_HOSTED;
		}

		// Another source's update entry, unless the files are wordpress.org's release.
		if ( null !== $this->plugin_origin ) {
			$slug = dirname( $file );
			if ( $this->plugin_origin->vendor_release( $slug, (string) ( $data['Version'] ?? '' ), PluginOrigin::plugin_dir( $slug ), true ) ) {
				return self::SKIP_NOT_HOSTED;
			}
		}

		return null;
	}

	/** A plugin name as compared: entities decoded, case and outer spaces ignored. */
	private static function plain( string $name ): string {
		return strtolower( trim( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );
	}

	protected function load_admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}
}
