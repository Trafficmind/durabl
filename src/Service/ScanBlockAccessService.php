<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\LoopbackProbe;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * "Block access" on a publicly downloadable file: denies it in the WordPress root
 * `.htaccess`, then requests it again to see whether the server now refuses it.
 *
 * The rules live between this plugin's own markers ({@see self::MARKER}, written with
 * core's `insert_with_markers()`), rebuilt each time from the list of blocked paths in
 * {@see self::OPTION_BLOCKED}, so no rule outside the block is ever changed and the
 * uninstaller removes it whole ({@see self::remove_rules()}). Every path is denied by a
 * mod_rewrite `[F]` rule, which needs only `AllowOverride FileInfo` — what WordPress' own
 * permalink rules need — and is written only where those rules already run, so the
 * server is known to accept it ({@see self::rewrite_proven()}). The block sits at the
 * top of the file, ahead of rules that stop at an existing file
 * ({@see self::place_block_first()}); the rest of the file is kept as it was.
 * `Require`/`Deny` need `AuthConfig`/`Limit`, and a server refusing them answers 500
 * for the whole site. A root
 * file is denied in every folder below too; a file inside a dot-directory (`.git/HEAD`)
 * denies the whole directory, since the rest of it is as readable as the file found.
 *
 * Only Apache-compatible servers read `.htaccess` (`$is_apache` covers LiteSpeed). On
 * nginx and anything else nothing is written: the answer carries what to add by hand —
 * an nginx block, or for an unrecognised server the `.htaccess` rule. A rule the server ignores (`AllowOverride None`) is caught by the
 * re-request — the file still answers — and reported as not verified, with the snippet.
 * A verified block resolves the finding, which is what "Mark as fixed" does.
 */
class ScanBlockAccessService {

	public const OPTION_BLOCKED = DURABL_PREFIX . 'scan_blocked_files';

	public const MARKER = 'Durabl blocked files';

	/** Serialises {@see self::write_rules()} across the network. */
	private const LOCK = 'scan_block_access';

	private const LOCK_TIMEOUT_SECONDS = 5;

	/** @var ScanIssuesRepository */
	private $issues;

	/** @var ScanRunRecount|null */
	private $recount;

	public function __construct( ScanIssuesRepository $issues, ?ScanRunRecount $recount = null ) {
		$this->issues  = $issues;
		$this->recount = $recount;
	}

	/**
	 * Blocks the file a public-file finding names.
	 *
	 * @return array{blocked:bool,verified:bool,server:string,snippet:?string}|\WP_Error
	 */
	public function block( int $id ) {
		$issue = $this->issues->find( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		$ctx = is_array( $issue->context ) ? $issue->context : array();
		if ( CheckFinding::TYPE_PUBLIC_FILE !== $issue->type || empty( $ctx['can_block'] ) ) {
			return ApiError::validation( 'not_blockable', __( 'Access to this finding cannot be blocked', 'durabl' ) );
		}
		if ( ScanIssue::STATUS_NEW !== $issue->status && ScanIssue::STATUS_IGNORED !== $issue->status ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$home     = trailingslashit( wp_normalize_path( get_home_path() ) );
		$relative = $this->relative_path( $ctx, $home );
		if ( null === $relative ) {
			return ApiError::validation( 'not_blockable', __( 'Access to this finding cannot be blocked', 'durabl' ) );
		}

		$url_path = (string) wp_parse_url( (string) ( $ctx['url'] ?? '' ), PHP_URL_PATH );
		$server   = $this->server();
		if ( 'apache' !== $server ) {
			// nginx gets its own block; an unrecognised server the .htaccess rule, in
			// case it reads one after all.
			return array(
				'blocked'  => false,
				'verified' => false,
				'server'   => $server,
				'snippet'  => 'nginx' === $server
					? $this->nginx_snippet( '' !== $url_path ? $url_path : '/' . $relative )
					: implode( "\n", self::rules( array( $relative ) ) ),
			);
		}

		if ( ! $this->rewrite_proven( $home . '.htaccess' ) ) {
			return ApiError::precondition(
				'htaccess_rewrite_unproven',
				__( 'The .htaccess file in the WordPress root carries no working WordPress rewrite rules, so this server may refuse the rule and stop serving the site. Add the rule below to it by hand and check the site still loads.', 'durabl' ),
				array( 'snippet' => implode( "\n", self::rules( array( $relative ) ) ) )
			);
		}

		$written = NamedLock::with_network(
			self::LOCK,
			self::LOCK_TIMEOUT_SECONDS,
			function () use ( $home, $relative ): bool {
				return $this->write_rules( $home . '.htaccess', $relative );
			}
		);
		if ( null === $written ) {
			if ( NamedLock::held_network( self::LOCK ) ) {
				return ApiError::precondition( 'block_in_progress', __( 'Another file is being blocked. Try again in a moment.', 'durabl' ) );
			}
			// The server cannot take advisory locks at all: write unserialised rather than never.
			$written = $this->write_rules( $home . '.htaccess', $relative );
		}
		if ( ! $written ) {
			return ApiError::precondition(
				'htaccess_not_writable',
				__( 'The .htaccess file in the WordPress root could not be written. Add the rules below to it by hand.', 'durabl' ),
				array( 'snippet' => implode( "\n", self::rules( array( $relative ) ) ) )
			);
		}

		$verified = $this->refused( (string) ( $ctx['url'] ?? '' ) );
		if ( $verified ) {
			$this->issues->delete( $id );
			if ( null !== $this->recount ) {
				$this->recount->recount_run( $issue->scan_run_id );
			}
		}

		Logger::log_info(
			'Scanner: blocked public access to a file.',
			array(
				'path'  => $relative,
				'found' => ! $verified,
			)
		);

		return array(
			'blocked'  => true,
			'verified' => $verified,
			'server'   => $server,
			'snippet'  => $verified ? null : implode( "\n", self::rules( array( $relative ) ) ),
		);
	}

	/**
	 * Adds a path to the stored list and rebuilds the block from it. Callers hold
	 * {@see self::LOCK}: the list and the file are one read-modify-write, and two
	 * overlapping ones would drop each other's path.
	 */
	private function write_rules( string $file, string $relative ): bool {
		NetworkOptions::unprime( self::OPTION_BLOCKED );
		$blocked = array_values( array_unique( array_merge( $this->blocked_paths(), array( $relative ) ) ) );
		if ( ! $this->place_block_first( $file ) || ! insert_with_markers( $file, self::MARKER, self::rules( $blocked ) ) ) {
			return false;
		}

		NetworkOptions::update( self::OPTION_BLOCKED, $blocked, false );
		return true;
	}

	/**
	 * Removes this plugin's block from the root `.htaccess`, leaving everything around it.
	 * Best-effort: an unreadable or unwritable file keeps its rules.
	 */
	public static function remove_rules(): void {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$file = trailingslashit( get_home_path() ) . '.htaccess';
		if ( ! is_file( $file ) || ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- core's insert_with_markers() writes this file the same way.
			return;
		}

		$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$stripped = self::without_block( $contents );
		if ( $stripped !== $contents ) {
			file_put_contents( $file, $stripped ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- core's insert_with_markers() writes this file the same way.
		}
	}

	/**
	 * The `.htaccess` contents without this plugin's block.
	 */
	private static function without_block( string $contents ): string {
		$marker   = preg_quote( self::MARKER, '/' );
		$stripped = preg_replace( '/\n?# BEGIN ' . $marker . '\R.*?# END ' . $marker . '\R?/s', "\n", $contents );

		return null !== $stripped ? $stripped : $contents;
	}

	/**
	 * Moves this plugin's (empty) markers to the top of the file, where
	 * `insert_with_markers()` then fills them in place. A rule written below the others
	 * may never be reached: the multisite rules, and many a plugin's, end the rewrite
	 * pass for every existing file (`RewriteCond %{REQUEST_FILENAME} -f … [L]`) — the very
	 * files a block is for.
	 */
	private function place_block_first( string $file ): bool {
		$contents = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$begin    = '# BEGIN ' . self::MARKER;
		if ( 0 === strpos( ltrim( $contents ), $begin ) ) {
			return true;
		}

		$moved = $begin . "\n# END " . self::MARKER . "\n\n" . ltrim( self::without_block( $contents ) );

		return false !== file_put_contents( $file, $moved ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- core's insert_with_markers() writes this file the same way.
	}

	/**
	 * The `.htaccess` lines denying every blocked path.
	 *
	 * The static asset proxy recognises exactly this shape as deny-only
	 * ({@see \Durabl\Plugin\RequestLog\StaticAssets\HtaccessRewriteRules}); any other
	 * rewrite rule switches proxy delivery off for the directory.
	 *
	 * @param string[] $paths Paths relative to the WordPress root.
	 * @return string[]
	 */
	public static function rules( array $paths ): array {
		$patterns = array();
		foreach ( $paths as $path ) {
			list( $target, $directory ) = self::denied_target( $path );

			$prefix     = false === strpos( $target, '/' ) ? '(^|/)' : '^';
			$suffix     = $directory ? '(/|$)' : '$';
			$patterns[] = $prefix . preg_quote( $target, '/' ) . $suffix;
		}

		$lines = array();
		foreach ( array_unique( $patterns ) as $pattern ) {
			$lines[] = '<IfModule mod_rewrite.c>';
			$lines[] = '	RewriteEngine On';
			$lines[] = '	RewriteRule ' . $pattern . ' - [F]';
			$lines[] = '</IfModule>';
		}

		return $lines;
	}

	/**
	 * What a path's rule denies: the dot-directory it lies in, or the file itself.
	 *
	 * @return array{0:string,1:bool} The path to deny, and whether it is a directory.
	 */
	private static function denied_target( string $path ): array {
		$segments = explode( '/', $path );
		$last     = count( $segments ) - 1;
		foreach ( $segments as $i => $segment ) {
			if ( $i < $last && '' !== $segment && '.' === $segment[0] ) {
				return array( implode( '/', array_slice( $segments, 0, $i + 1 ) ), true );
			}
		}

		return array( $path, false );
	}

	/**
	 * The paths blocked so far, relative to the WordPress root.
	 *
	 * @return string[]
	 */
	private function blocked_paths(): array {
		$stored = NetworkOptions::get( self::OPTION_BLOCKED, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'strval', $stored ),
				static function ( string $value ): bool {
					return '' !== $value && '0' !== $value;
				}
			)
		);
	}

	/**
	 * The finding's file relative to the directory holding the root `.htaccess`, or null
	 * for a file outside it or a name a rule could not carry verbatim.
	 *
	 * @param array<string,mixed> $ctx
	 */
	private function relative_path( array $ctx, string $home ): ?string {
		$real     = wp_normalize_path( (string) ( $ctx['real_file'] ?? '' ) );
		$relative = '' !== $real && 0 === strpos( $real, $home )
			? (string) substr( $real, strlen( $home ) )
			: ltrim( (string) ( $ctx['file'] ?? '' ), '/' );

		if ( '' === $relative || false !== strpos( $relative, '..' ) || 1 !== preg_match( '/^[A-Za-z0-9._~#\/-]+$/', $relative ) ) {
			return null;
		}

		return $relative;
	}

	/**
	 * Whether the root `.htaccess` already runs rewrite rules — WordPress' own, on a
	 * network the ones Network Setup hands out. The deny rule uses the same directives,
	 * so a site served through them proves the server allows them there; without them a first `RewriteEngine` may answer 500 or 403
	 * for every request (no `AllowOverride FileInfo`, no `FollowSymLinks`).
	 */
	private function rewrite_proven( string $file ): bool {
		if ( ! got_url_rewrite() || ! is_readable( $file ) ) {
			return false;
		}

		// Anywhere outside this plugin's own block: core writes its markers on a single
		// site only, and a network's rules are pasted in by hand without them.
		$contents = self::without_block( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.

		return 1 === preg_match( '/^\s*RewriteEngine\s+On\b/im', $contents );
	}

	private function server(): string {
		if ( ! empty( $GLOBALS['is_apache'] ) ) {
			return 'apache';
		}
		return ! empty( $GLOBALS['is_nginx'] ) ? 'nginx' : 'other';
	}

	/**
	 * The nginx block denying a URL path. nginx matches the decoded URI, so the path is
	 * decoded first (`/%23wp-config.php%23` is requested as `/#wp-config.php#`).
	 */
	private function nginx_snippet( string $url_path ): string {
		list( $target, $directory ) = self::denied_target( ltrim( rawurldecode( $url_path ), '/' ) );

		return $directory
			? 'location ^~ /' . $target . "/ {\n	deny all;\n}"
			: 'location = /' . $target . " {\n	deny all;\n}";
	}

	/**
	 * Whether the server now refuses the URL. A request that got no answer proves
	 * nothing either way and counts as not refused.
	 */
	private function refused( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}

		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );
		$response = LoopbackProbe::get( $url );
		remove_filter( 'http_request_host_is_external', $allow );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		// Only a refusal counts: a 5xx may be the rule breaking the site, and a redirect
		// (the probe follows none) says nothing about the file.
		return in_array( $code, array( 401, 403, 404, 410 ), true );
	}
}
