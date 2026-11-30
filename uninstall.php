<?php
// This file runs only when the user deletes the plugin from the WordPress admin.
// WP_UNINSTALL_PLUGIN is defined by WordPress before calling this file.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'DURABL_PLUGIN_DIR' ) ) {
	define( 'DURABL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'DURABL_PREFIX' ) ) {
	define( 'DURABL_PREFIX', 'durabl_' );
}

// The plugin is inactive here, so durabl.php has not loaded the autoloader.
require_once __DIR__ . '/vendor/autoload.php';

use Durabl\Plugin\Container;
use Durabl\Plugin\Lifecycle\Uninstaller;

// Core includes this file inside the `delete-plugin` AJAX request, whose body must be
// pure JSON: with WP_DEBUG_DISPLAY on single-site, `wpdb` printf()s any database error
// ahead of `wp_send_json_success()` and the Plugins screen reports "Deletion failed"
// for a deletion that succeeded (TM-2813). hide_errors(), not suppress_errors(): the
// error still reaches the PHP error log. Restored for core's own queries after us.
global $wpdb;
$durabl_show_errors = $wpdb->hide_errors();
try {
	( new Container() )->make( Uninstaller::class )->run();
} catch ( \Throwable $durabl_uninstall_error ) {
	// `delete_plugins()` calls `uninstall_plugin()` before removing the directory and
	// neither has a `try`, so a throw here is a fatal inside the AJAX body: the files
	// stay, the plugin stays listed, and the teardown that already ran stays done.
	// Rows nobody reads are inert; an undeletable plugin is not. Logged with
	// error_log() and not `Logger`, which would `wp_mkdir_p()` the private tree
	// {@see \Durabl\Plugin\Tools\Filesystem\PrivateStorage::purge()} just
	// deleted — the likeliest thrower is that purge itself.
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( 'Durabl: uninstall failed: ' . $durabl_uninstall_error->getMessage() );
} finally {
	$wpdb->show_errors( $durabl_show_errors );
}
