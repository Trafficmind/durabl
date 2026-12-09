<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Who may export a configuration file, and over which connection.
 *
 * One policy for the export handler and for the screen's unavailability reason, so the
 * button is offered exactly when the request would pass. It is asked before any file is resolved
 * or probed. The installation-level reach ({@see Scope::NETWORK}) is checked by the
 * caller or by {@see self::unavailable_reason()}; this class adds the file authority, the single
 * network rule and the transport rule.
 */
final class ConfigFileExportPolicy {

	public const FORBIDDEN      = 'config_file_forbidden';
	public const HTTPS_REQUIRED = 'config_file_https_required';

	public const REASON_SCOPE     = 'scope';
	public const REASON_FILE_EDIT = 'file_edit';
	public const REASON_NETWORK   = 'network';
	public const REASON_HTTPS     = 'https';

	/**
	 * Why the UI must not offer the export, as one fixed token, or '' when it may.
	 *
	 * The tokens are the checks of {@see self::denial()} that do not depend on a request
	 * header, in this order, preceded by the installation-level reach:
	 * {@see self::REASON_SCOPE}, {@see self::REASON_FILE_EDIT}, {@see self::REASON_NETWORK},
	 * {@see self::REASON_HTTPS}. The screen translates each token.
	 */
	public static function unavailable_reason(): string {
		if ( ! Scope::manages_network_here() ) {
			return self::REASON_SCOPE;
		}

		return (string) self::blocker();
	}

	/**
	 * The error code that refuses the export, or null when it is allowed.
	 *
	 * - The account holds `edit_files`, which core withholds under `DISALLOW_FILE_EDIT` and
	 *   `DISALLOW_FILE_MODS` and grants to super administrators only on a network.
	 * - A network has exactly one network: a bounded lookup must return the current one. An
	 *   empty or longer answer refuses, because the files are shared by every network.
	 * - The request is HTTPS as WordPress reports it (`is_ssl()`). Behind a TLS-terminating
	 *   proxy the site must be configured, for example in `wp-config.php`, to report HTTPS;
	 *   forwarded headers are deliberately not read here, so a plain-HTTP connection to
	 *   the origin is refused. When the request carries an `Origin` header, that origin must
	 *   be the admin's own. A foreign origin is a {@see self::FORBIDDEN}, not a transport
	 *   problem.
	 *
	 * @param bool $check_origin Whether to compare the request's `Origin` header.
	 */
	public static function denial( bool $check_origin ): ?string {
		$blocker = self::blocker();
		if ( self::REASON_HTTPS === $blocker ) {
			return self::HTTPS_REQUIRED;
		}
		if ( null !== $blocker ) {
			return self::FORBIDDEN;
		}

		if ( $check_origin && ! self::origin_matches() ) {
			return self::FORBIDDEN;
		}

		return null;
	}

	/** The first failing check that does not depend on a request header, as a reason token, or null. */
	private static function blocker(): ?string {
		if ( ! current_user_can( 'edit_files' ) ) {
			return self::REASON_FILE_EDIT;
		}

		if ( is_multisite() ) {
			$networks = get_networks(
				array(
					'number' => 2,
					'fields' => 'ids',
				)
			);
			if ( ! is_array( $networks ) || 1 !== count( $networks ) || (int) reset( $networks ) !== (int) get_current_network_id() ) {
				return self::REASON_NETWORK;
			}
		}

		if ( ! is_ssl() ) {
			return self::REASON_HTTPS;
		}

		return null;
	}

	/**
	 * Whether the request's `Origin` header is absent, the opaque `null`, or equals the admin
	 * URL's origin. The screen submits a `rel="noreferrer"` form, for which browsers send
	 * `Origin: null`; the body nonce is what stops a forged request, this check only refuses
	 * a request that names another origin.
	 */
	private static function origin_matches(): bool {
		if ( ! isset( $_SERVER['HTTP_ORIGIN'] ) ) {
			return true;
		}
		if ( ! is_string( $_SERVER['HTTP_ORIGIN'] ) ) {
			return false;
		}

		// Compared exactly: the opaque `null`, or the admin URL's origin.
		return 'null' === $_SERVER['HTTP_ORIGIN'] || self::origin_of( admin_url() ) === $_SERVER['HTTP_ORIGIN'];
	}

	/** The `scheme://host[:port]` of a URL, lowercased, without its default port; '' when it has none. */
	private static function origin_of( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		$origin = $scheme . '://' . strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( 0 !== $port && ! ( 443 === $port && 'https' === $scheme ) && ! ( 80 === $port && 'http' === $scheme ) ) {
			$origin .= ':' . $port;
		}

		return $origin;
	}
}
