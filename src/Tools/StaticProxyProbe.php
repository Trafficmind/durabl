<?php
namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\RequestLog\StaticAssetProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Answers over the network what the proxy cannot answer from the inside: **can a
 * prefixed URL be served on this server, and in which shape?**
 *
 * The failure it looks for happens before any plugin code runs — an nginx location
 * matching by extension with neither `try_files` nor `fastcgi_pass` serves
 * `/tm-assets/…/a.jpg` off disk, does not find it and 404s on its own, so the feature
 * looks switched on and silently logs nothing.
 *
 * Try the plain URL first and then the compatibility suffix. A successful response
 * must echo the one-time challenge from the signed loopback request. A server or cache
 * can otherwise return 200 without the proxy handling the request.
 *
 * **The handler must already be registered when this runs**: `WafKernel::register()`
 * hooks {@see StaticAssetProxy::inspect()} only while a surface is on, so the caller
 * persists the switch first and rolls it back on a negative verdict.
 */
class StaticProxyProbe {

	/**
	 * File requested through the prefix: ships with the plugin, and `.js` is in every
	 * stock static-extension rule — a fair sample of what the server does to real assets.
	 */
	private const PROBE_FILE = 'assets/js/altcha.js';

	/** Long enough for a local round trip, short enough not to hang the screen. */
	private const TIMEOUT = 5;

	/**
	 * Tries both URL shapes, keeps the one that works, and says whether either did.
	 *
	 * The local access policy is asked first: when a `.htaccess` above the test asset
	 * keeps it off the proxy, both shapes would 404 inside the handler, and the only
	 * actionable answer is which file did it. That answer is the one diagnosis the
	 * screen gets; any other failure stays a plain "could not serve".
	 *
	 * Plain first, always, so a site that stops needing the suffix gets its clean URLs
	 * back. A run where nothing answered leaves the option where it was: the caller
	 * refuses the switch anyway, and a blocked loopback must not drag the shape around.
	 *
	 * @return array{ok:bool,compat_suffix:bool,access_refused:bool,access_config:string|null}
	 */
	public function calibrate(): array {
		$refusal = $this->access_refusal();
		if ( null !== $refusal ) {
			$this->log_access_refusal( $refusal );

			return $this->result( false, $refusal );
		}

		$plain = $this->probe( false );

		if ( $plain['verified'] ) {
			StaticAssetProxy::set_compat_suffix_enabled( false );

			return $this->result( true );
		}

		$suffixed = $this->probe( true );

		if ( $suffixed['verified'] ) {
			StaticAssetProxy::set_compat_suffix_enabled( true );

			return $this->result( true );
		}

		$this->log_failure( $plain['status'], $suffixed['status'] );

		return $this->result( false );
	}

	/**
	 * The one place the two statuses are kept. The screen is told only "not possible on
	 * this server", but a support case is decided by which status came back: a 403 from a
	 * security plugin, a redirect, a server or proxy 404, or 0 for a blocked loopback.
	 */
	protected function log_failure( int $plain_status, int $suffixed_status ): void {
		Logger::log_warning(
			'Static asset proxy could not serve the test asset with either URL shape.',
			array(
				'plain_status'    => $plain_status,
				'suffixed_status' => $suffixed_status,
				'url'             => $this->probe_url( false ),
			)
		);
	}

	/**
	 * The local access configuration that refuses the test asset, or null when none does.
	 * '' means no single file is responsible. Protected as the seam the unit tests replace.
	 */
	protected function access_refusal(): ?string {
		return StaticAssetProxy::access_refusal_for_url_path( $this->probe_path() );
	}

	/** The refusing file goes to the log as the screen shows it, relative to the web root. */
	protected function log_access_refusal( string $access_config ): void {
		Logger::log_warning(
			'Static asset proxy refused its test asset because of the local access policy.',
			array(
				'access_config' => '' === $access_config ? null : $access_config,
				'url'           => $this->probe_url( false ),
			)
		);
	}

	/**
	 * Verify a fresh reply to one prefixed request. Status 0 means transport failure.
	 *
	 * @return array{status:int,verified:bool}
	 */
	protected function probe( bool $suffixed ): array {
		$loopback  = LoopbackDetector::for_url( $this->probe_url( $suffixed ) );
		$challenge = wp_generate_uuid4();

		// WordPress refuses requests to private and loopback addresses; the target
		// here is this very site, and the request carries the loopback token the WAF
		// layers exempt, so the block is lifted for this one call.
		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );

		$response = wp_remote_get(
			$loopback['url'],
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => false,
				'limit_response_size' => 1024,
				'headers'             => array_merge(
					$loopback['headers'],
					LoopbackDetector::loopback_header( $loopback['url'] ),
					array(
						StaticAssetProxy::PROBE_HEADER => $challenge,
						'Cache-Control'                => 'no-cache',
					)
				),
			)
		);

		remove_filter( 'http_request_host_is_external', $allow );

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		return array(
			'status'   => $status,
			'verified' => 200 === $status && wp_remote_retrieve_header( $response, StaticAssetProxy::PROBE_HEADER ) === $challenge,
		);
	}

	/**
	 * The plugin's own file addressed through the prefix, **assembled the way the
	 * rewriter assembles one** — a probe of a URL the site never emits proves nothing.
	 *
	 * Use the same routing prefix and original path as the asset emitters.
	 * `DURABL_PLUGIN_URL` gives the canonical URL before any URL filters register.
	 *
	 * The suffix is a parameter, never read from the option: which shape is being asked
	 * about is {@see self::calibrate()}'s decision.
	 */
	private function probe_url( bool $suffixed ): string {
		return StaticAssetProxy::site_origin()
			. StaticAssetProxy::url_prefix()
			. ltrim( $this->probe_path(), '/' )
			. ( $suffixed ? StaticAssetProxy::COMPAT_SUFFIX : '' );
	}

	/** The test asset's original URL path, before any proxy prefix. */
	private function probe_path(): string {
		return (string) wp_parse_url( DURABL_PLUGIN_URL . self::PROBE_FILE, PHP_URL_PATH );
	}

	/**
	 * The verdict the settings screen reads: whether the feature can run here, and — read
	 * back rather than assumed — the URL shape it will use. `access_refused` says the
	 * local access policy, not the routing, turned the test asset away, and
	 * `access_config` names the file responsible when there is one.
	 *
	 * @param string|null $access_refusal What {@see self::access_refusal()} answered.
	 * @return array{ok:bool,compat_suffix:bool,access_refused:bool,access_config:string|null}
	 */
	private function result( bool $ok, ?string $access_refusal = null ): array {
		return array(
			'ok'             => $ok,
			'compat_suffix'  => StaticAssetProxy::is_compat_suffix_enabled(),
			'access_refused' => null !== $access_refusal,
			'access_config'  => null === $access_refusal || '' === $access_refusal ? null : $access_refusal,
		);
	}
}
