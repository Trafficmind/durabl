<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Core, PHP, plugin and theme versions, plus the inactive-component advisories.
 *
 * The inventory and the available updates are the installation's; which components are
 * *in use* is not — so "inactive" means no site runs it, network activations included.
 */
class OutdatedVersionsCheck extends AbstractCheck {

	/**
	 * The update feeds to warm, in order. Each name is also its site transient's suffix,
	 * so a feed WordPress already holds costs nothing to "warm".
	 *
	 * @var string[]
	 */
	private const WARM_STEPS = array( ScanStatus::UPDATE_FEED_CORE, ScanStatus::UPDATE_FEED_PLUGINS, ScanStatus::UPDATE_FEED_THEMES );

	/** Cursor value meaning every feed is warm and only the reads are left. */
	private const STEP_INSPECT = 'inspect';

	public function id(): string {
		return ScanSettings::CHECK_OUTDATED_VERSIONS;
	}

	public function label(): string {
		return __( 'Checking for outdated software versions', 'durabl' );
	}

	/**
	 * Warms the three update feeds, then reads them.
	 *
	 * The warm-up is the only part that can be slow — each feed is an HTTP call to
	 * api.wordpress.org — so a spent stage budget **pauses** between feeds with a cursor
	 * rather than completing the check. Returning `complete( array() )` there reported
	 * "no outdated software" whenever the request ran out of time, which made the whole
	 * check's coverage a function of host latency.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$resume = isset( $state['step'] ) ? (string) $state['step'] : self::WARM_STEPS[0];

		if ( self::STEP_INSPECT !== $resume ) {
			$from  = array_search( $resume, self::WARM_STEPS, true );
			$queue = array_slice( self::WARM_STEPS, false === $from ? 0 : (int) $from );

			foreach ( $queue as $position => $step ) {
				$this->warm( $step );

				// The reads themselves are cheap but not free (`get_plugins()`, the theme
				// list, one site walk), so the last feed hands over to them rather than
				// running them in a request that is already over budget.
				$next = $queue[ $position + 1 ] ?? self::STEP_INSPECT;
				if ( null !== $this->timer && $this->timer->exceeded() ) {
					return new CheckRunResult( array(), array( 'step' => $next ) );
				}
			}
		}

		$findings   = $this->inspect();
		$unanswered = $this->unanswered_feeds();
		if ( array() === $unanswered ) {
			return $this->complete( $findings );
		}

		$this->log_info(
			'outdated_versions_feeds_unanswered',
			__( 'Update check incomplete: WordPress.org did not answer every update request, so the missing updates are unknown', 'durabl' ),
			array( 'feeds' => $unanswered )
		);

		// Per feed: the PHP version and the answered feeds keep their verdict, and only the
		// update tasks reading an unanswered feed read unknown. Without a status to record
		// that in, the whole check has no verdict.
		if ( null === $this->status ) {
			return $this->complete_unverified( $findings );
		}
		$this->status->mark_update_feeds_unanswered( $unanswered );

		return $this->complete( $findings );
	}

	/**
	 * The feeds holding no answer from WordPress.org. A failed request leaves the transient
	 * with only `last_checked`: no `checked` list for plugins and themes, and an empty
	 * `updates` list for core, which an answer always fills.
	 *
	 * @return string[]
	 */
	private function unanswered_feeds(): array {
		$unanswered = array();

		foreach ( self::WARM_STEPS as $step ) {
			$feed     = get_site_transient( 'update_' . $step );
			$answered = 'core' === $step
				? is_object( $feed ) && isset( $feed->updates ) && is_array( $feed->updates ) && array() !== $feed->updates
				: is_object( $feed ) && isset( $feed->checked ) && is_array( $feed->checked );

			if ( ! $answered ) {
				$unanswered[] = $step;
			}
		}

		return $unanswered;
	}

	/**
	 * Refresh one update feed, unless WordPress already holds it. Site transients: the
	 * feeds describe one installation's core, plugins and themes.
	 */
	private function warm( string $step ): void {
		if ( false !== get_site_transient( 'update_' . $step ) ) {
			return;
		}

		switch ( $step ) {
			case 'core':
				wp_version_check();
				break;
			case 'plugins':
				wp_update_plugins();
				break;
			case 'themes':
				wp_update_themes();
				break;
		}
	}

	/**
	 * Everything this check reports, read from the warmed feeds and the installed sets.
	 *
	 * @return CheckFinding[]
	 */
	private function inspect(): array {
		$findings = array();

		$findings = array_merge( $findings, $this->check_php_version() );
		$findings = array_merge( $findings, $this->check_core() );
		$findings = array_merge( $findings, $this->check_plugins() );
		$findings = array_merge( $findings, $this->check_themes() );
		// One site walk answers both inactive-component passes.
		$in_use   = $this->components_in_use();
		$findings = array_merge( $findings, $this->check_inactive_plugins( $in_use['plugins'] ) );

		return array_merge( $findings, $this->check_inactive_themes( $in_use['themes'] ) );
	}

	/**
	 * Reports an available WordPress core update.
	 *
	 * @return CheckFinding[]
	 */
	private function check_core(): array {
		$updates = get_site_transient( 'update_core' );
		if ( ! (bool) $updates || empty( $updates->updates ) ) {
			return array();
		}

		$update = $updates->updates[0];
		if ( 'upgrade' !== $update->response ) {
			return array();
		}

		$current = get_bloginfo( 'version' );

		return array(
			$this->high(
				CheckFinding::TYPE_CORE_UPDATE,
				sprintf(
					/* translators: 1: current WP version, 2: available version */
					__( 'WordPress core update available (%1$s -> %2$s)', 'durabl' ),
					$current,
					$update->version
				),
				sprintf(
					/* translators: 1: current version, 2: available version */
					__( 'Running WordPress %1$s. Version %2$s is available and may include security fixes.', 'durabl' ),
					$current,
					$update->version
				),
				array(
					'available' => $update->version,
				)
			)->with_component( 'core', 'WordPress', $current ),
		);
	}

	/**
	 * Reports plugins with an available update.
	 *
	 * @return CheckFinding[]
	 */
	private function check_plugins(): array {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! (bool) $updates || empty( $updates->response ) ) {
			return array();
		}

		$installed = get_plugins();

		$findings = array();
		foreach ( $updates->response as $plugin_file => $data ) {
			$name            = isset( $installed[ $plugin_file ] ) ? CheckFinding::plain_text( (string) $installed[ $plugin_file ]['Name'] ) : $plugin_file;
			$current_version = isset( $installed[ $plugin_file ] ) ? $installed[ $plugin_file ]['Version'] : null;
			$ver_range       = ( null !== $current_version ? $current_version . ' -> ' : '' ) . $data->new_version;

			$findings[] = $this->medium(
				CheckFinding::TYPE_PLUGIN_UPDATE,
				sprintf(
					/* translators: 1: plugin name, 2: version range e.g. "1.3 -> 1.5" */
					__( 'Plugin update available: %1$s (%2$s)', 'durabl' ),
					$name,
					$ver_range
				),
				sprintf(
					/* translators: 1: plugin or theme name, 2: new version number */
					__( '%1$s has an update to version %2$s available', 'durabl' ),
					$name,
					$data->new_version
				),
				array(
					'c_key'     => $plugin_file,
					'available' => $data->new_version,
				)
			)->with_component( 'plugin', $name, $current_version );
		}

		return $findings;
	}

	/**
	 * Reports an outdated PHP version.
	 *
	 * @return CheckFinding[]
	 */
	private function check_php_version(): array {
		// PHP versions past end-of-life. Update this list with each plugin release.
		// EOL dates: 8.0 → Nov 2023, 7.x and below → all EOL.
		if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
			return array(
				$this->critical(
					CheckFinding::TYPE_PHP_OUTDATED,
					sprintf(
						/* translators: PHP version string */
						__( 'PHP %s has reached end of life and no longer receives security updates', 'durabl' ),
						PHP_VERSION
					),
					__( 'Your server is running an unsupported PHP version that no longer receives security patches. Upgrade to PHP 8.2 or higher as soon as possible.', 'durabl' ),
					array( 'php_version' => PHP_VERSION )
				),
			);
		}

		// PHP 8.1 is in security-only maintenance (ends December 2025).
		if ( version_compare( PHP_VERSION, '8.2.0', '<' ) ) {
			return array(
				$this->high(
					CheckFinding::TYPE_PHP_OUTDATED,
					sprintf(
						/* translators: PHP version string */
						__( 'PHP %s receives security fixes only', 'durabl' ),
						PHP_VERSION
					),
					__( 'PHP 8.1 receives security fixes only until December 2025. Plan an upgrade to PHP 8.2 or higher.', 'durabl' ),
					array( 'php_version' => PHP_VERSION )
				),
			);
		}

		return array();
	}

	/**
	 * Installed plugins no site runs.
	 *
	 * @param array<string, true> $active Plugin files in use anywhere on the network.
	 *
	 * @return CheckFinding[]
	 */
	private function check_inactive_plugins( array $active ): array {
		if ( ! $this->is_general_option_enabled( ScanGeneral::OPTION_INACTIVE_PLUGINS ) ) {
			return array();
		}

		$all_plugins = get_plugins();
		$findings    = array();

		foreach ( $all_plugins as $plugin_file => $data ) {
			if ( ! isset( $active[ $plugin_file ] ) ) {
				$name       = CheckFinding::plain_text( (string) $data['Name'] );
				$findings[] = $this->low(
					CheckFinding::TYPE_INACTIVE_PLUGIN,
					sprintf(
						/* translators: plugin name */
						__( 'Inactive plugin installed: %s', 'durabl' ),
						$name
					),
					sprintf(
						/* translators: plugin name */
						__( '%s is installed but inactive. Remove unused plugins to reduce your site’s attack surface.', 'durabl' ),
						$name
					),
					array(
						'c_key' => $plugin_file,
					)
				)->with_component( 'plugin', $name, $data['Version'] );
			}
		}

		return $findings;
	}

	/**
	 * Installed themes no site runs.
	 *
	 * @param array<string, true> $active Theme slugs in use anywhere on the network.
	 *
	 * @return CheckFinding[]
	 */
	private function check_inactive_themes( array $active ): array {
		$findings = array();

		foreach ( wp_get_themes() as $slug => $theme ) {
			if ( isset( $active[ $slug ] ) ) {
				continue;
			}
			$name       = CheckFinding::plain_text( (string) $theme->get( 'Name' ) );
			$findings[] = $this->low(
				CheckFinding::TYPE_INACTIVE_THEME,
				sprintf(
					/* translators: theme name */
					__( 'Inactive theme installed: %s', 'durabl' ),
					$name
				),
				sprintf(
					/* translators: theme name */
					__( '%s is installed but inactive. Remove unused themes to reduce your site’s attack surface.', 'durabl' ),
					$name
				),
				array(
					'c_key' => $slug,
				)
			)->with_component( 'theme', $name, (string) $theme->get( 'Version' ) );
		}

		return $findings;
	}

	/**
	 * What is in use anywhere on the network: `{plugins, themes}`, each a `key => true`
	 * lookup. Counts network activations, and both the stylesheet and the template, so a
	 * child theme never marks its parent unused.
	 *
	 * One walk for both answers — entering a site rotates the whole object cache.
	 *
	 * @return array{plugins: array<string, true>, themes: array<string, true>}
	 */
	private function components_in_use(): array {
		$plugins = array();
		$themes  = array();

		foreach ( $this->site_ids() as $site_id ) {
			$in_use = ScanSites::within(
				$site_id,
				static function (): array {
					return array(
						'plugins' => (array) get_option( 'active_plugins', array() ),
						'themes'  => array( (string) get_option( 'stylesheet' ), (string) get_option( 'template' ) ),
					);
				}
			);

			foreach ( $in_use['plugins'] as $file ) {
				$plugins[ (string) $file ] = true;
			}
			foreach ( $in_use['themes'] as $slug ) {
				if ( '' !== $slug ) {
					$themes[ $slug ] = true;
				}
			}
		}

		foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $file ) {
			$plugins[ (string) $file ] = true;
		}

		return array(
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/**
	 * Reports themes with an available update.
	 *
	 * @return CheckFinding[]
	 */
	private function check_themes(): array {
		$updates = get_site_transient( 'update_themes' );
		if ( ! (bool) $updates || empty( $updates->response ) ) {
			return array();
		}

		$findings = array();
		foreach ( $updates->response as $theme_slug => $data ) {
			$theme           = wp_get_theme( $theme_slug );
			$name            = $theme->exists() ? CheckFinding::plain_text( (string) $theme->get( 'Name' ) ) : $theme_slug;
			$current_version = $theme->exists() ? $theme->get( 'Version' ) : null;
			$ver_range       = ( null !== $current_version ? $current_version . ' -> ' : '' ) . $data['new_version'];

			$findings[] = $this->low(
				CheckFinding::TYPE_THEME_UPDATE,
				sprintf(
					/* translators: 1: theme name, 2: version range e.g. "1.3 -> 1.5" */
					__( 'Theme update available: %1$s (%2$s)', 'durabl' ),
					$name,
					$ver_range
				),
				sprintf(
					/* translators: 1: plugin or theme name, 2: new version number */
					__( '%1$s has an update to version %2$s available', 'durabl' ),
					$name,
					$data['new_version']
				),
				array(
					'c_key'     => $theme_slug,
					'available' => $data['new_version'],
				)
			)->with_component( 'theme', $name, (bool) $current_version ? (string) $current_version : null );
		}

		return $findings;
	}
}
