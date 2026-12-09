<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * The links a report carries: the network's wp-admin screens and its home.
 *
 * Every link is on the installation's own site — the platform refuses a report
 * with a link anywhere else — so they are built from `network_home_url()` and
 * the network admin, as {@see \Durabl\Plugin\Scanner\Notifications\ScanReportLink} is.
 */
final class ReportLinks {

	/** Web Firewall. */
	public const WAF = 'durabl-waf';

	/** HTTP Traffic. */
	public const ANALYTICS = 'durabl-analytics';

	/** Tools (Live Traffic, Audit log). */
	public const TOOLS = 'durabl-tools';

	/** Login Security. */
	public const LOGIN_SECURITY = 'durabl-login-security';

	/** Settings. */
	public const SETTINGS = 'durabl-settings';

	/** Security scan. */
	public const SCAN = 'durabl-scan';

	/** SSL/TLS. */
	public const SSL_TLS = 'durabl-ssl-tls';

	/**
	 * A Durabl admin page, optionally on one of its tabs.
	 */
	public static function page( string $page, string $subpage = '' ): string {
		$path = 'admin.php?page=' . rawurlencode( $page );
		if ( '' !== $subpage ) {
			$path .= '&subpage=' . rawurlencode( $subpage );
		}

		return self::saved_host_url( Scope::admin_url( Scope::NETWORK, $path ) );
	}

	/**
	 * A network-admin URL, kept only on an unambiguous saved host.
	 */
	public static function admin( string $path = '' ): string {
		return self::saved_host_url( Scope::admin_url( Scope::NETWORK, $path ) );
	}

	/**
	 * The canonical admin page for an event. Producers with a more specific link keep it.
	 */
	public static function event( string $id ): string {
		switch ( $id ) {
			case 'scan.new_issues':
			case 'scan.core_files':
			case 'scan.failed':
			case 'scan.ip_blocklisted':
				return self::page( self::SCAN );
			case 'report.firewall':
				return self::page( self::WAF );
			case 'report.traffic':
				return self::page( self::ANALYTICS );
			case 'firewall.attack_threshold':
				return self::page( self::WAF, 'events' );
			case 'firewall.disabled':
				return self::page( self::WAF, 'waf-rules' );
			case 'firewall.ip_blocked':
				return self::page( self::WAF, 'advanced' );
			case 'login.sign_in':
			case 'login.ip_locked_out':
			case 'login.two_factor_failed':
				return self::page( self::LOGIN_SECURITY, 'activity' );
			case 'login.password_compromised':
				return self::page( self::LOGIN_SECURITY, 'settings' );
			case 'login.password_reset':
			case 'login.new_admin':
				return self::page( self::TOOLS, 'audit-log' );
			case 'site.backup_failed':
				return self::page( self::TOOLS, 'database' );
			case 'site.ssl_expiring':
				return self::page( self::SSL_TLS );
			case 'site.plugin_deactivated':
			case 'site.plugin_updated':
				return self::saved_host_url( Scope::admin_url( Scope::NETWORK, 'plugins.php' ) );
			default:
				return self::notifications();
		}
	}

	/**
	 * Settings → Email notifications, where the reports are switched.
	 */
	public static function notifications(): string {
		return self::page( self::SETTINGS, 'notifications' );
	}

	/** The shared public unsubscribe form, with no recipient data in its URL. */
	public static function unsubscribe(): string {
		$url = add_query_arg(
			\Durabl\Plugin\Notifications\NotificationUnsubscribePage::QUERY_ARG,
			'1',
			(string) network_home_url( '/' )
		);
		return self::saved_host_url( $url );
	}

	/**
	 * WordPress → Updates.
	 */
	public static function updates(): string {
		return self::saved_host_url( Scope::admin_url( Scope::NETWORK, 'update-core.php' ) );
	}

	/**
	 * The network's home, the footer link of every report.
	 */
	public static function site(): string {
		return self::saved_host_url( (string) network_home_url( '/' ) );
	}

	/**
	 * The network's host, for the texts that name the site. When the served home is not on a saved host,
	 * the saved `home` option names the site instead, so a subject never reads `[] …`.
	 */
	public static function host(): string {
		$host = (string) wp_parse_url( self::site(), PHP_URL_HOST );
		if ( '' !== $host ) {
			return $host;
		}

		$saved = wp_load_alloptions();
		$home  = isset( $saved['home'] ) && is_string( $saved['home'] ) ? $saved['home'] : '';

		return OriginAuth::normalize_host( (string) wp_parse_url( $home, PHP_URL_HOST ) );
	}

	private static function saved_host_url( string $url ): string {
		return OriginAuth::url_has_saved_host( $url ) ? $url : '';
	}

	/**
	 * The footer of every alert: "You are receiving this alert because you are an administrator of {host}". The
	 * renderer adds the closing period ({@see EmailTemplateRenderer::footer_text()}).
	 * Additional recipients get no footer sentence: their public Unsubscribe link takes its place.
	 */
	public static function footer(): string {
		return sprintf(
			/* translators: %s: the site's host. */
			__( 'You are receiving this alert because you are an administrator of %s', 'durabl' ),
			self::host_or_site()
		);
	}

	/**
	 * The footer of a scheduled report and of the hourly alert limit email.
	 */
	public static function report_footer(): string {
		return sprintf(
			/* translators: %s: the site's host. */
			__( 'You are receiving this report because you are an administrator of %s', 'durabl' ),
			self::host_or_site()
		);
	}

	/**
	 * The footer of an administrator email that is not an alert (Durabl was updated).
	 */
	public static function email_footer(): string {
		return sprintf(
			/* translators: %s: the site's host. */
			__( 'You are receiving this email because you are an administrator of %s', 'durabl' ),
			self::host_or_site()
		);
	}

	/**
	 * The footer of the test email.
	 */
	public static function test_footer(): string {
		return sprintf(
			/* translators: %s: the site's host. */
			__( 'You are receiving this email because a test notification was requested for %s', 'durabl' ),
			self::host_or_site()
		);
	}

	/**
	 * The network's host, or "this site" when none is saved, so a footer never reads "of .".
	 */
	private static function host_or_site(): string {
		$host = self::host();

		return '' !== $host ? $host : __( 'this site', 'durabl' );
	}
}
