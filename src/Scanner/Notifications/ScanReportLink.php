<?php

namespace Durabl\Plugin\Scanner\Notifications;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical wp-admin link to the scan report (the Scan results page).
 *
 * The full report is gated to network administrators: the page is registered at
 * {@see Scope::NETWORK} in {@see \Durabl\Plugin\Admin\Admin} and every
 * `Api\ScannerController` route demands the same reach, so an unauthenticated visit
 * falls through to the standard WordPress login screen and never exposes the
 * report. This helper only builds the URL; it does not relax that gate.
 *
 * Goes through {@see Scope::admin_url()} rather than `admin_url()`/`self_admin_url()`:
 * the page is registered in the network admin only, so a site-admin URL is a slug
 * WordPress resolves as a plugin file path and `wp_die()`s on — and both callers build
 * the link where no admin context exists (the report email, a REST-served prompt).
 */
final class ScanReportLink {

	/**
	 * The wp-admin menu slug of the scan results page.
	 * Must match the slug registered in {@see \Durabl\Plugin\Admin\Admin}.
	 */
	public const PAGE = 'durabl-scan';

	/**
	 * Canonical wp-admin URL of the scan report page.
	 */
	public static function url(): string {
		return Scope::admin_url( Scope::NETWORK, 'admin.php?page=' . self::PAGE );
	}

	/**
	 * The report URL for an email: {@see self::url()} on an unambiguous saved host, '' otherwise, since
	 * wp-config.php may build the admin URL from the Host header of the request that raised the event.
	 */
	public static function mail_url(): string {
		$url = self::url();

		return OriginAuth::url_has_saved_host( $url ) ? $url : '';
	}
}
