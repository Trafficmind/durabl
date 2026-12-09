<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test that verifies the web server refuses requests for the plugin's
 * private tree.
 *
 * {@see PrivateStorage} guards `{wp-content}/durabl/` with an `.htaccess`, which
 * only a server that applies it honours: nginx never reads it, and neither do Caddy,
 * lighttpd or an nginx static-file front end in front of Apache, while OpenLiteSpeed,
 * which WordPress reports as Apache, reads only its rewrite rules. The log tree no
 * longer sits at a guessable path ({@see \Durabl\Plugin\Logging\LogsDirectory}),
 * but the rest of the tree still does. So the test is listed on every server, and a
 * loopback request for the tree's `index.html` decides its status: a 200 means it is
 * served, a 403 means it is refused — provided the same client is served the plugin's
 * own control file, so a proxy refusing the loopback client is not mistaken for the
 * origin — and anything else is reported as unverified rather than as a pass. On nginx the
 * description carries the exact `location` block; elsewhere it names the URL path to
 * deny, since the protection may come from the `.htaccess` or from the server
 * configuration and the test cannot tell which.
 *
 * An **async** test, because it makes a loopback request: core runs every direct test
 * while it renders the Site Health screen, so a host that drops loopback traffic rather
 * than refusing it would hold that page for the whole timeout. Core's own loopback
 * tests are async for the same reason. The screen's script fetches the result from
 * `admin-ajax.php` after the page has loaded ({@see self::ajax_run()}), and
 * `async_direct_test` lets core's weekly scheduled check call {@see self::run()} in
 * process, where there is no browser to ask (not before the first-run setup is
 * accepted). admin-ajax rather than a REST route: the
 * plugin's REST surface demands `manage_options` and is filtered by the subsite access
 * policy, while this answer belongs to whoever core lets open Site Health
 * (`view_site_health_checks`), which is the check core's own former admin-ajax
 * handlers made.
 *
 * No {@see \Durabl\Plugin\Access\Scope} gate, for the reason the privacy pair has
 * none: Site Health is a site-admin screen with no Network Admin counterpart.
 */
class PrivateStorageHealthCheck {

	/** Key of the test in core's `site_status_tests` list. */
	public const TEST = 'durabl_private_storage';

	/**
	 * Core's script posts an async test to `admin-ajax.php` as action
	 * `health-check-<test>`, after replacing only the *first* underscore with a hyphen —
	 * so the slug carries none, and the action is exactly the one registered here.
	 */
	public const AJAX_SLUG = 'durabl-private-storage';

	/**
	 * A file of the plugin's own that the server must serve, requested whenever the
	 * tree answers 403 to tell the origin's refusal from an intermediary's.
	 * `.html` like the tree's guard file, because a proxy's bot challenge may exempt
	 * static assets by extension, so a script or stylesheet would pass where the
	 * guard file was challenged.
	 */
	public const CONTROL_FILE = 'assets/site-health-control.html';

	/** Nonce action of core's `SiteHealth.nonce.site_status`, which the script sends. */
	private const NONCE_ACTION = 'health-check-site-status';

	/** Core's own loopback timeout. The test is async, so no page waits on it. */
	private const PROBE_TIMEOUT_SECONDS = 10;

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
		add_action( 'wp_ajax_health-check-' . self::AJAX_SLUG, array( $this, 'ajax_run' ) );
	}

	/**
	 * List the test on every server: whether the `.htaccess` is applied is what the
	 * probe finds out, not something the server's name can promise.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['async'][ self::TEST ] = array(
			'label'             => __( 'Durabl private files', 'durabl' ),
			'test'              => self::AJAX_SLUG,
			'has_rest'          => false,
			'async_direct_test' => array( $this, 'run' ),
		);

		// Core's weekly scheduled check runs this test with nobody asking. Before the
		// first-run setup is accepted it must skip it (SetupConsent), and only `skip_cron`
		// does that: without `async_direct_test` core would post to admin-ajax instead. The
		// Site Health screen ignores `skip_cron` and still runs the test.
		if ( SetupConsent::pending() ) {
			$tests['async'][ self::TEST ]['skip_cron'] = true;
		}

		return $tests;
	}

	/**
	 * The admin-ajax answer core's Site Health script asks for: the result of
	 * {@see self::run()} under `data`, which is where the script reads it.
	 */
	public function ajax_run(): void {
		check_ajax_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error( null, 403 );
		}

		wp_send_json_success( $this->run() );
	}

	/**
	 * Probe the tree and report the result, with what to deny in every state: the
	 * nginx `location` block on nginx, the URL path on any other server.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function run(): array {
		$target = $this->target();
		$nginx  = ! empty( $GLOBALS['is_nginx'] );

		switch ( $this->probe( $target['probe'], $target['control'] ) ) {
			case 'denied':
				$status  = 'good';
				$label   = __( 'Durabl private files are not served by the web server', 'durabl' );
				$summary = $nginx
					? __( 'The web server refuses requests for the directory where Durabl keeps its logs, downloaded databases and scan data. nginx does not read the .htaccess file Durabl places there, so this protection comes from a rule in the server configuration, such as:', 'durabl' )
					: __( 'The web server refuses requests for the directory where Durabl keeps its logs, downloaded databases and scan data, at this path:', 'durabl' );
				break;
			case 'served':
				$status  = 'recommended';
				$label   = __( 'Durabl private files can be downloaded from the web', 'durabl' );
				$summary = $nginx
					? __( 'The web server serves files from the directory where Durabl keeps its logs, downloaded databases and scan data. nginx does not read the .htaccess file Durabl places there, so the directory needs a rule in the server configuration. Add this rule to the server block of this site and reload nginx:', 'durabl' )
					: __( 'The web server serves files from the directory where Durabl keeps its logs, downloaded databases and scan data, although Durabl places an .htaccess file there that denies access. This web server does not apply that file, so deny every request under this path in the server configuration:', 'durabl' );
				break;
			default:
				$status  = 'recommended';
				$label   = __( 'Durabl could not verify that its private files are protected', 'durabl' );
				$summary = $nginx
					? __( 'The request that checks whether the web server serves the directory where Durabl keeps its logs, downloaded databases and scan data did not return a clear answer. nginx does not read the .htaccess file Durabl places there, so the directory needs a rule in the server configuration. Make sure the server block of this site contains this rule:', 'durabl' )
					: __( 'The request that checks whether the web server serves the directory where Durabl keeps its logs, downloaded databases and scan data did not return a clear answer. Make sure the web server refuses every request under this path, through the .htaccess file Durabl places there or through a rule in the server configuration:', 'durabl' );
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'durabl' ),
				'color' => 'blue',
			),
			'description' => sprintf(
				'<p>%s</p><p><code>%s</code></p>',
				esc_html( $summary ),
				esc_html( $nginx ? self::rule( $target['location'] ) : $target['location'] )
			),
			'actions'     => '',
			'test'        => self::TEST,
		);
	}

	/** The nginx rule that denies every request under $location. */
	public static function rule( string $location ): string {
		return sprintf( 'location ^~ %s { deny all; }', $location );
	}

	/**
	 * The tree's URL path, the guard file's URL to probe, and the control file's URL.
	 *
	 * Built from the filesystem, not from `content_url()`: on a subdirectory network a
	 * subsite's content URL carries the blog's path (`/blog2/wp-content/…`), which the
	 * server rewrites before it matches a `location`, so a rule written for it would
	 * never apply. The tree's position under `ABSPATH`, appended to the path of the
	 * network's root URL, is the path the server actually matches. The scheme, host and
	 * port are the current blog's own (`site_url()`), so a subsite mapped to a domain of
	 * its own is probed on that domain rather than on the main host, which may be served
	 * by a different configuration. A directory outside `ABSPATH` (Bedrock-style
	 * layouts) has no such relation, so its own URL is used. The control file is located
	 * the same way, so both requests reach the same host through the same front end.
	 *
	 * @return array{location: string, probe: string, control: string}
	 */
	private function target(): array {
		[ $root, $abspath, $plugin ] = $this->roots();

		$base = self::url_of( $root, $abspath, content_url( basename( $root ) ) );
		$path = wp_parse_url( $base, PHP_URL_PATH );

		return array(
			'location' => is_string( $path ) && '' !== $path ? $path : '/',
			'probe'    => $base . PrivateStorage::GUARD_INDEX,
			'control'  => self::url_of( $plugin, $abspath, DURABL_PLUGIN_URL ) . self::CONTROL_FILE,
		);
	}

	/**
	 * URL of directory $dir, with a trailing slash: its position under `ABSPATH` on the
	 * blog's origin, or $fallback when it lies outside `ABSPATH`.
	 */
	private static function url_of( string $dir, string $abspath, string $fallback ): string {
		$dir     = trailingslashit( wp_normalize_path( $dir ) );
		$abspath = trailingslashit( wp_normalize_path( $abspath ) );

		return Str::starts_with( $dir, $abspath )
			? trailingslashit( self::on_blog_origin( network_site_url( '/' ) ) ) . substr( $dir, strlen( $abspath ) )
			: trailingslashit( $fallback );
	}

	/**
	 * $url with its scheme, host and port replaced by the current blog's, path kept.
	 * Left as it is when the blog's URL has no host to take.
	 */
	private static function on_blog_origin( string $url ): string {
		$blog = wp_parse_url( site_url( '/' ) );
		if ( ! is_array( $blog ) || empty( $blog['host'] ) ) {
			return $url;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );

		return ( $blog['scheme'] ?? 'http' ) . '://' . $blog['host']
			. ( isset( $blog['port'] ) ? ':' . $blog['port'] : '' )
			. ( is_string( $path ) ? $path : '/' );
	}

	/**
	 * The private tree, the WordPress root and the plugin's directory on disk.
	 * Protected so a test can place them inside or outside `ABSPATH`, which the
	 * constants fix for the process.
	 *
	 * @return array{0: string, 1: string, 2: string}
	 */
	protected function roots(): array {
		return array( PrivateStorage::root(), ABSPATH, DURABL_PLUGIN_DIR );
	}

	/**
	 * Request the tree's guard file over loopback, and confirm a refusal with a control.
	 *
	 * Only a 403 counts as a refusal. Every other 4xx is no evidence of a deny rule: a
	 * 401 is HTTP authentication in front of the whole site (a staging password), a 429
	 * a rate limiter, and a 404 is as likely a probe URL that does not reach the file
	 * (a document root that is not `ABSPATH`, a front end without the tree) as an nginx
	 * `return 404;` — each would otherwise pass the test with nothing denying the tree.
	 *
	 * Nor is a 403 proof on its own: a bot-mitigating proxy in front of the site (a
	 * managed challenge answering the loopback user agent, edge bot detection) refuses
	 * the probe while the origin behind it still serves the tree to any browser that
	 * passes. So a 403 is accepted only when the same client is served the plugin's
	 * control file ({@see self::CONTROL_FILE}) with a 200 — a front end refusing this
	 * client refuses both — and a response carrying Cloudflare's `cf-mitigated` marker
	 * is no answer from the origin at all.
	 *
	 * @return string `denied` for a 403 with the control served, `served` for a 200,
	 *                `unknown` otherwise.
	 */
	private function probe( string $url, string $control ): string {
		// Make sure there is a file to ask for: before anything was written the tree
		// does not exist, and a server that would serve it could not show that. A tree
		// the web server's user cannot write to may still lack it, which is no answer.
		if ( ! is_file( trailingslashit( PrivateStorage::ensure_dir( '' ) ) . PrivateStorage::GUARD_INDEX ) ) {
			return 'unknown';
		}

		$code = $this->status_of( $url );
		if ( 200 === $code ) {
			return 'served';
		}
		if ( 403 !== $code ) {
			return 'unknown';
		}

		return 200 === $this->status_of( $control ) ? 'denied' : 'unknown';
	}

	/**
	 * The status of a loopback GET for $url; 0 for a transport error or an answer an
	 * intermediary marked as its own challenge.
	 */
	private function status_of( string $url ): int {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => self::PROBE_TIMEOUT_SECONDS,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			)
		);

		if ( is_wp_error( $response ) ) {
			return 0;
		}

		// A string, or an array when the header repeats.
		$mitigated = wp_remote_retrieve_header( $response, 'cf-mitigated' );
		if ( '' !== $mitigated && array() !== $mitigated ) {
			return 0;
		}

		return (int) wp_remote_retrieve_response_code( $response );
	}
}
