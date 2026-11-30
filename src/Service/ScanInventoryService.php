<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * What is installed, read live — WordPress, PHP, every plugin and every theme, with the
 * update WordPress last found for each — and, for a run, the open findings each plugin
 * and theme carries.
 *
 * Live rather than recorded with the run, so an update made from the Scan page shows at
 * once. The findings therefore describe the version the run saw, which may differ from
 * `version` after an update until the next scan. Updates are read from the
 * `update_core`/`update_plugins`/`update_themes` site transients and never fetched here:
 * a scan's outdated-versions check refreshes them, and so does WordPress' own cron.
 *
 * The background-monitoring findings join each component's findings, as they join
 * the Scan Results list, so a plugin's or theme's row agrees with its area's count.
 */
class ScanInventoryService {

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var IncrementalFindingsService|null */
	private $incremental;

	public function __construct( ScanIssuesRepository $issues, ?IncrementalFindingsService $incremental = null ) {
		$this->issues      = $issues;
		$this->incremental = $incremental;
	}

	/**
	 * The installed components and their pending updates.
	 *
	 * @param int|null $run_id The run whose open findings to attach; null for none.
	 * @return array<string,mixed>
	 */
	public function inventory( ?int $run_id ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = $this->plugins();
		$themes  = $this->themes();

		if ( null !== $run_id || null !== $this->incremental ) {
			$monitoring = $this->monitoring_rows( $run_id );
			$plugins    = $this->attach_issues( $plugins, $this->open_findings( $run_id, ScanIssue::COMPONENT_PLUGIN, $monitoring ) );
			$themes     = $this->attach_issues( $themes, $this->open_findings( $run_id, ScanIssue::COMPONENT_THEME, $monitoring ) );
		}

		$core_update = $this->core_update_version();
		$updates     = array(
			'core'    => null !== $core_update ? 1 : 0,
			'plugins' => $this->count_updates( $plugins ),
			'themes'  => $this->count_updates( $themes ),
		);

		return array(
			'core'       => array(
				'version'        => (string) get_bloginfo( 'version' ),
				'update_version' => $core_update,
			),
			'php'        => array(
				'version' => PHP_VERSION,
			),
			'plugins'    => $this->without_aliases( $plugins ),
			'themes'     => $this->without_aliases( $themes ),
			'updates'    => $updates,
			'can_update' => $this->can_update(),
		);
	}

	/**
	 * The background-monitoring findings Scan Results lists beside `$run_id`, as list
	 * rows by area. A failed read is logged and attaches none.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function monitoring_rows( ?int $run_id ): array {
		if ( null === $this->incremental ) {
			return array();
		}
		try {
			$findings = $this->incremental->results( $run_id )['items'];
			$this->incremental->with_messages( $findings );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Scan inventory: background findings read failed.', array( 'exception' => get_class( $e ) ) );
			return array();
		}

		$rows = array();
		foreach ( $findings as $finding ) {
			$rows[ $finding->component() ][] = $finding->to_result_row();
		}

		return $rows;
	}

	/**
	 * One area's open findings — the monitoring rows, then the run's issues — ordered by
	 * severity alone, so the monitoring rows lead within a severity as in Scan Results.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $monitoring {@see monitoring_rows()}
	 * @return array<int,ScanIssue|array<string,mixed>>
	 */
	private function open_findings( ?int $run_id, string $component, array $monitoring ): array {
		$findings = array_merge(
			$monitoring[ $component ] ?? array(),
			null !== $run_id ? $this->issues->find_open_by_component( $run_id, $component ) : array()
		);
		$rank     = array_flip( ScanIssue::SEVERITIES );
		StableSort::usort(
			$findings,
			static function ( $a, $b ) use ( $rank ): int {
				$left  = is_array( $a ) ? $a['severity'] : $a->severity;
				$right = is_array( $b ) ? $b['severity'] : $b->severity;
				return ( $rank[ $left ] ?? count( $rank ) ) <=> ( $rank[ $right ] ?? count( $rank ) );
			}
		);

		return $findings;
	}

	/**
	 * Drops the matching keys the response does not carry.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<int,array<string,mixed>>
	 */
	private function without_aliases( array $items ): array {
		foreach ( $items as $i => $item ) {
			unset( $items[ $i ]['aliases'] );
		}

		return $items;
	}

	/**
	 * Every installed plugin with its pending update.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function plugins(): array {
		$updates = get_site_transient( 'update_plugins' );
		$pending = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();

		// The details screens are install screens: core refuses them without these.
		$can_details = current_user_can( 'install_plugins' );

		$items = array();
		foreach ( get_plugins() as $file => $data ) {
			$file   = (string) $file;
			$slash  = strpos( $file, '/' );
			$slug   = false !== $slash ? (string) substr( $file, 0, $slash ) : basename( $file, '.php' );
			$domain = trim( (string) ( $data['TextDomain'] ?? '' ) );
			$offer  = isset( $pending[ $file ] ) && is_object( $pending[ $file ] ) ? $pending[ $file ] : null;
			$update = null !== $offer ? (string) ( $offer->new_version ?? '' ) : '';
			// The directory slug the offer names, which is what the details screen looks up.
			$offer_slug = null !== $offer ? (string) ( $offer->slug ?? '' ) : '';
			$wp_slug    = '' !== $offer_slug ? $offer_slug : $slug;

			$items[] = array(
				'file'           => $file,
				'slug'           => $slug,
				'name'           => CheckFinding::plain_text( (string) ( $data['Name'] ?? $file ) ),
				'version'        => (string) ( $data['Version'] ?? '' ),
				'active'         => is_plugin_active( $file ),
				'installed'      => true,
				'update_version' => '' !== $update ? $update : null,
				// Durabl is updated from Dashboard → Updates only; {@see ScanUpdateService} refuses it.
				'updatable'      => DURABL_PLUGIN_BASENAME !== $file,
				'details_url'    => '' !== $update && $can_details ? Scope::admin_url( Scope::NETWORK, 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $wp_slug ) . '&section=changelog' ) : null,
				// A single-file plugin is keyed by its file name by some checks and by its
				// text domain by others (the file classifier follows the checksum feed).
				'aliases'        => false === $slash && '' !== $domain && $domain !== $slug ? array( $domain ) : array(),
			);
		}

		return $this->sorted( $items );
	}

	/**
	 * Every installed theme with its pending update.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function themes(): array {
		$updates = get_site_transient( 'update_themes' );
		$pending = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
		$current = wp_get_theme();
		$active  = array( (string) $current->get_stylesheet(), (string) $current->get_template() );

		$can_details = current_user_can( 'install_themes' );

		$items = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$stylesheet = (string) $stylesheet;
			$update     = isset( $pending[ $stylesheet ] ) && is_array( $pending[ $stylesheet ] ) ? (string) ( $pending[ $stylesheet ]['new_version'] ?? '' ) : '';

			$items[] = array(
				'slug'           => $stylesheet,
				'name'           => CheckFinding::plain_text( (string) $theme->get( 'Name' ) ),
				'version'        => (string) $theme->get( 'Version' ),
				'active'         => in_array( $stylesheet, $active, true ),
				'installed'      => true,
				'update_version' => '' !== $update ? $update : null,
				'details_url'    => '' !== $update && $can_details ? Scope::admin_url( Scope::NETWORK, 'theme-install.php?theme=' . rawurlencode( $stylesheet ) ) : null,
				'aliases'        => array(),
			);
		}

		return $this->sorted( $items );
	}

	/**
	 * Hands each component the findings that name it. A finding naming nothing installed
	 * any more (a plugin deleted after the scan) keeps a row of its own, so no finding
	 * disappears from the list.
	 *
	 * @param array<int,array<string,mixed>>                    $items
	 * @param array<int,ScanIssue|array<string,mixed>>          $issues A ScanIssue, or a monitoring row.
	 * @return array<int,array<string,mixed>>
	 */
	private function attach_issues( array $items, array $issues ): array {
		$index = array();
		foreach ( $items as $i => $item ) {
			$items[ $i ]['issues'] = array();
			foreach ( array_merge( array( $item['slug'] ), $item['aliases'] ) as $key ) {
				if ( ! isset( $index[ $key ] ) ) {
					$index[ $key ] = $i;
				}
			}
		}

		$orphans = array();
		foreach ( $issues as $issue ) {
			$slug = is_array( $issue ) ? (string) $issue['component_slug'] : $issue->component_slug;
			if ( isset( $index[ $slug ] ) ) {
				$items[ $index[ $slug ] ]['issues'][] = $issue;
				continue;
			}

			if ( ! isset( $orphans[ $slug ] ) ) {
				$context          = is_array( $issue ) ? $issue['context'] : $issue->context;
				$context          = is_array( $context ) ? $context : array();
				$orphans[ $slug ] = array(
					'slug'           => $slug,
					'name'           => (string) ( $context['c_name'] ?? $slug ),
					'version'        => (string) ( $context['c_version'] ?? '' ),
					'active'         => false,
					'installed'      => false,
					'update_version' => null,
					'details_url'    => null,
					'aliases'        => array(),
					'issues'         => array(),
				);
			}
			$orphans[ $slug ]['issues'][] = $issue;
		}

		return array_merge( $items, array_values( $orphans ) );
	}

	/**
	 * Orders components by name.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<int,array<string,mixed>>
	 */
	private function sorted( array $items ): array {
		usort(
			$items,
			function ( array $a, array $b ): int {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		return $items;
	}

	/**
	 * How many components have an update on offer.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	private function count_updates( array $items ): int {
		$count = 0;
		foreach ( $items as $item ) {
			if ( null !== $item['update_version'] ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Which update types this account may install here — none while file changes are
	 * disallowed (`DISALLOW_FILE_MODS` takes the capabilities away).
	 *
	 * @return array<string,bool>
	 */
	private function can_update(): array {
		$allowed = array();
		foreach ( ScanUpdateService::CAPABILITIES as $type => $capability ) {
			$allowed[ $type ] = current_user_can( $capability );
		}

		return $allowed;
	}

	/**
	 * The newest WordPress release on offer, or null when this one is current. Only an
	 * `upgrade` offer counts: `latest` is the running release and `development` a
	 * nightly. A release dismissed on Dashboard → Updates is not offered, as
	 * {@see ScanUpdateService} would refuse it.
	 */
	private function core_update_version(): ?string {
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$current = (string) get_bloginfo( 'version' );
		foreach ( (array) get_core_updates() as $offer ) {
			$version = is_object( $offer ) ? (string) ( $offer->current ?? '' ) : '';
			if ( is_object( $offer ) && 'upgrade' === ( $offer->response ?? '' ) && version_compare( $version, $current, '>' ) ) {
				return $version;
			}
		}

		return null;
	}
}
