<?php
/**
 * Plugin Name: Durabl
 * Description: Security plugin that protects your site with firewall rules, malware scanning, login protection, and security monitoring.
 * Version:     1.0.2
 * Author:      Durabl
 * Author URI:  https://durabl.net/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.2
 * Requires PHP: 7.1
 * Network: true
 * Text Domain: durabl
 * Domain Path: /languages
 *
 * Copyright (C) 2026 Durabl
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, see <https://www.gnu.org/licenses/>.
 * A copy ships beside this file as license.txt, and the third-party work
 * Durabl bundles is credited in CREDITS.txt.
 *
 * @package Durabl
 */

defined( 'ABSPATH' ) || exit;

if ( version_compare( PHP_VERSION, '7.1', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Durabl requires PHP 7.1 or later. Upgrade PHP to continue.', 'durabl' )
				. '</p></div>';
		}
	);
	return;
}

global $wp_version;
if ( version_compare( $wp_version, '6.2', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Durabl requires WordPress 6.2 or later. Upgrade WordPress to continue.', 'durabl' )
				. '</p></div>';
		}
	);
	return;
}

define( 'DURABL_PLUGIN_VERSION', '1.0.2' );
define( 'DURABL_PLUGIN_BUILD', '' );
define( 'DURABL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DURABL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DURABL_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'DURABL_PREFIX', 'durabl_' );
define( 'DURABL_AJAX_RUN_CHECK', DURABL_PREFIX . 'run_check' );
define( 'DURABL_AJAX_PING', DURABL_PREFIX . 'ping' );
define( 'DURABL_AJAX_CDN_SCAN_STEP', DURABL_PREFIX . 'run_cdn_scan_step' );
// CDN push step, the same loopback transport as the CDN scan.
define( 'DURABL_AJAX_CDN_SYNC_STEP', DURABL_PREFIX . 'run_cdn_sync_step' );
// Server-side deletion of quarantined CDN objects, the same loopback transport.
define( 'DURABL_AJAX_CDN_PURGE_STEP', DURABL_PREFIX . 'run_cdn_purge_step' );
// Reading of the CDN storage's changes feed, the same transport.
define( 'DURABL_AJAX_CDN_REMOTE_PULL', DURABL_PREFIX . 'run_cdn_remote_pull' );
// Files on disk walk step (Tools → Database), same loopback transport as the CDN scan.
define( 'DURABL_AJAX_DISK_USAGE_STEP', DURABL_PREFIX . 'run_disk_usage_step' );
// Database storage step (Tools → Database), the same transport.
define( 'DURABL_AJAX_DB_STORAGE_STEP', DURABL_PREFIX . 'run_db_storage_step' );
// One step of the Tools → Database operation in progress (backup, restore), dispatched over the loopback.
define( 'DURABL_AJAX_DB_TOOLS_STEP', DURABL_PREFIX . 'run_db_tools_step' );
// One step of a network activation's per-blog pass, dispatched over the loopback.
define( 'DURABL_AJAX_ACTIVATION_STEP', DURABL_PREFIX . 'run_activation_step' );
define( 'DURABL_LAST_LOGIN_META_KEY', DURABL_PREFIX . 'last_login' );

// Header used to authenticate internal scan loopback requests.
// DURABL_SCAN_TOKEN_SERVER_KEY is the $_SERVER key PHP derives from the header name.
define( 'DURABL_SCAN_TOKEN_HEADER', 'X-TM-Scan-Token' );
define( 'DURABL_SCAN_TOKEN_SERVER_KEY', 'HTTP_X_TM_SCAN_TOKEN' );
// Proof that a request came from THIS site. Whatever travels these two headers
// exempts the request from all eight WAF layers, and both reach the public domain
// where an edge/CDN sees them — so the secret below is KEY MATERIAL ONLY, never a
// header value. See LoopbackDetector for the two derivations and their bounds.
define( 'DURABL_LOOPBACK_HEADER', 'X-TM-Loopback' );
define( 'DURABL_LOOPBACK_SERVER_KEY', 'HTTP_X_TM_LOOPBACK' );
define( 'DURABL_LOOPBACK_SECRET_OPTION', DURABL_PREFIX . 'loopback_secret' );
define( 'DURABL_CRON_HEADER', 'X-TM-Cron' );
define( 'DURABL_CRON_SERVER_KEY', 'HTTP_X_TM_CRON' );

require_once __DIR__ . '/vendor/autoload.php';

use Durabl\Plugin\Installer\IpBlacklistRegistration;
use Durabl\Plugin\Notifications\RecipientKeyRegistration;
use Durabl\Plugin\Plugin;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Waf\WafKernel;

// Route uncaught fatals to the plugin's log tree ({@see \Durabl\Plugin\Logging\LogsDirectory}).
// Registered before any plugin code runs so fatals during boot are captured too.
Logger::register_shutdown_handler();

// The WAF rule set is one table per network (Migration0010 dropped `blog_id`),
// so its object cache must be network-wide too. Without this, a persistent
// object cache prefixes the group's keys with the writing blog's id, and the
// wp_cache_delete() the repositories fire after a create/update/delete clears
// only that blog's copy — every other blog in the network keeps enforcing the
// stale rule set until the 300s TTL expires. Registered at file load, before
// any firewall touches the group.
wp_cache_add_global_groups( DURABL_PREFIX . 'waf' );

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

// Before the firewall layers: the IP blacklist layer's candidate check runs at
// `plugins_loaded` priority 1, and a 401 there hands the restricted key back to
// registration, which only these listeners book again.
IpBlacklistRegistration::register_key_listeners();
// The notification service's refusal of the key can come from any send, a cron one included.
RecipientKeyRegistration::register_key_listeners();

if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	WafKernel::register();
}
add_action( 'plugins_loaded', array( Plugin::class, 'on_plugins_loaded' ) );
