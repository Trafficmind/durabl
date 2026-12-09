<?php

namespace Durabl\Plugin\VisitorLockout;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\RobotsSnapshotRequest;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Serves visitors a 503 page while Tools → Visitor Lockout is on.
 *
 * It answers on `template_redirect`, so it covers what WordPress renders as a page
 * — posts, archives, the home page, feeds, sitemaps, robots.txt, 404s — and nothing
 * that answers before it: `wp-login.php` and wp-admin (so an administrator can sign
 * in and switch it off), admin-ajax, WP-Cron, the REST API and requests a plugin
 * answers on `parse_request` (WooCommerce's `?wc-api=` payment callbacks). The REST
 * API is left open on purpose: integrations and webhooks live there, and a
 * maintenance window must not break a payment or a delivery.
 *
 * Not behind `WafKernel`'s edge short-circuit: a proxied site is closed too.
 */
final class VisitorLockout {

	/** How long a client or crawler is told to wait before asking again. */
	public const RETRY_AFTER_SECONDS = 3600;

	/** The page's stylesheet handle. */
	public const STYLE = 'durabl-visitor-lockout';

	/** The Tools tab, for the admin bar's notice. */
	private const TAB_PATH = 'admin.php?page=durabl-tools&subpage=visitor-lockout';

	public static function register_hooks(): void {
		if ( ! LockoutSettings::enabled() ) {
			return;
		}
		// Early, so no theme or plugin renders a byte of the page first.
		add_action( 'template_redirect', array( self::class, 'enforce' ), -1000 );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar_notice' ), 100 );
	}

	/**
	 * Whether this request passes: a signed-in administrator, the plugin's own signed
	 * self-request (the scanner's page probes), or its signed robots.txt snapshot —
	 * Crawl Control evaluates crawlers against the real policy, not the 503.
	 */
	public static function exempt(): bool {
		return WafExemptions::is_admin_request()
			|| WafExemptions::is_self_request()
			|| self::is_robots_snapshot( Request::instance() );
	}

	/**
	 * The signed snapshot passes on `/robots.txt` alone; the proof opens no other path.
	 */
	public static function is_robots_snapshot( Request $request ): bool {
		return '/robots.txt' === $request->get_uri_path() && RobotsSnapshotRequest::matches( $request );
	}

	public static function enforce(): void {
		if ( self::exempt() ) {
			return;
		}

		self::send_headers();
		self::print_page( LockoutSettings::message() );
		exit;
	}

	/**
	 * A 503 nobody may keep: the page caches WordPress sites run honour either the
	 * `DONOTCACHEPAGE` constant or the no-cache headers, and LiteSpeed its own header.
	 */
	private static function send_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared signal.
		}
		if ( headers_sent() ) {
			return;
		}
		status_header( 503 );
		nocache_headers();
		header( 'Retry-After: ' . self::RETRY_AFTER_SECONDS );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/**
	 * The page visitors are served, as a string: what {@see self::print_page()} prints.
	 */
	public static function page( string $message ): string {
		ob_start();
		try {
			self::print_page( $message );
		} finally {
			$page = (string) ob_get_clean();
		}

		return $page;
	}

	/**
	 * Print the page visitors are served: the message alone, centred on a blank page —
	 * the same document the admin screen's preview draws (`lockoutPreviewDocument()`).
	 *
	 * Every part is escaped where it is printed. The message is HTML the administrator
	 * wrote in the editor, so it goes through kses with the editor's own tags and
	 * protocols ({@see LockoutSettings::allowed_html()}), after
	 * {@see LockoutSettings::clean()} has removed script and style contents and every
	 * inline style but an alignment. The page has no wp_head(), so its one stylesheet is
	 * printed by WordPress's style registry, which escapes the tag's attributes.
	 */
	public static function print_page( string $message ): void {
		echo '<!doctype html><html><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex">'
			. '<title>' . esc_html__( 'Service unavailable', 'durabl' ) . '</title>';
		wp_register_style( self::STYLE, DURABL_PLUGIN_URL . 'assets/visitor-lockout.css', array(), DURABL_PLUGIN_VERSION );
		wp_print_styles( array( self::STYLE ) );
		echo '</head><body><main>';
		echo wp_kses( LockoutSettings::clean( $message ), LockoutSettings::allowed_html(), LockoutSettings::ALLOWED_PROTOCOLS );
		echo '</main></body></html>';
	}

	/**
	 * Tells an administrator browsing the open site that visitors see the lockout.
	 *
	 * @param \WP_Admin_Bar $bar
	 */
	public static function admin_bar_notice( $bar ): void {
		if ( ! WafExemptions::is_admin_request() ) {
			return;
		}
		$node = array(
			'id'    => 'durabl-visitor-lockout',
			'title' => esc_html__( 'Visitor lockout is on', 'durabl' ),
		);
		// The tab is the network administrator's; a blog administrator is told, not linked
		// (a node without `href` is plain text, as WP_Admin_Bar's default `false` makes it).
		if ( Scope::permitted( Scope::NETWORK ) ) {
			$node['href'] = Scope::admin_url( Scope::NETWORK, self::TAB_PATH );
		}
		$bar->add_node( $node );
	}
}
