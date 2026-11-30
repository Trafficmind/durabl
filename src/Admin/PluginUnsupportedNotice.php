<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\PluginBuild;

defined( 'ABSPATH' ) || exit;

/**
 * The wp-admin notice for a plugin version older than the minimum the panel
 * supports ({@see InstallationState::min_version()}, delivered by the heartbeat).
 *
 * Network admin only and not dismissible. The comparison is local, so the notice
 * goes away as soon as the plugin is updated. Shown only on the plugin's own pages
 * and on Plugins, where the plugin is updated, not on every admin screen.
 */
class PluginUnsupportedNotice {

	public function register(): void {
		// Exactly one of these fires per request; render() agrees with the context.
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		if ( ! Admin::is_plugin_screen() && 'plugins.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}

		$min = InstallationState::min_version();
		if ( '' === $min || ! PluginBuild::older_than( $min ) ) {
			return;
		}

		$message = sprintf(
			/* translators: %s: minimum supported plugin version, e.g. 1.2.0 */
			__( 'This version of Durabl is no longer supported by Trafficmind. Update the plugin to version %s or later to keep every feature working.', 'durabl' ),
			$min
		);
		printf(
			'<div class="notice notice-error"><p>%1$s</p><p><a href="%2$s">%3$s</a></p></div>',
			esc_html( $message ),
			esc_url( self_admin_url( 'plugins.php' ) ),
			esc_html__( 'Go to Plugins', 'durabl' )
		);
	}
}
