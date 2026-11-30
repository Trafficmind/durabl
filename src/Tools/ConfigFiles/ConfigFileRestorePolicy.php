<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Who may replace a configuration file with an uploaded one, and where.
 *
 * It is the export policy ({@see ConfigFileExportPolicy}: file authority, single network,
 * HTTPS, same origin) plus two conditions that only writing needs:
 *
 * - The site lets files be changed (`DISALLOW_FILE_MODS` and core's `file_mod_allowed`).
 * - PHP does not run as root. A root process would write through links an attacker may
 *   control and would ignore the file permissions that protect the target. The restore runs
 *   in web requests only, and a web server running as root is a misconfiguration to refuse,
 *   not to work around.
 *
 * One policy for the handlers and for the screen's reason, so the button is offered exactly
 * when the request would pass.
 */
final class ConfigFileRestorePolicy {

	public const REASON_FILE_MODS     = 'file_mods';
	public const REASON_PROCESS_OWNER = 'process_owner';
	public const REASON_SERVER        = 'server';

	/** The context core's `file_mod_allowed` filter receives. */
	private const CONTEXT = 'config_file_restore';

	/**
	 * The error code that refuses the restore, or null when it is allowed.
	 *
	 * @param bool $check_origin Whether to compare the request's `Origin` header.
	 */
	public static function denial( bool $check_origin ): ?string {
		$denial = ConfigFileExportPolicy::denial( $check_origin );
		if ( null !== $denial ) {
			return $denial;
		}

		return null === self::blocker() ? null : ConfigFileExportPolicy::FORBIDDEN;
	}

	/**
	 * Why the UI must not offer the restore, as one fixed token, or '' when it may: the
	 * export's reason first, then {@see self::REASON_FILE_MODS}, then
	 * {@see self::REASON_PROCESS_OWNER}.
	 */
	public static function unavailable_reason(): string {
		$reason = ConfigFileExportPolicy::unavailable_reason();
		if ( '' !== $reason ) {
			return $reason;
		}

		return (string) self::blocker();
	}

	/**
	 * The reason the restore of one kind is unavailable: the shared {@see self::unavailable_reason()},
	 * else {@see self::REASON_SERVER} for an `.htaccess` on a server that never reads it, else ''.
	 *
	 * @param string $kind A {@see ConfigFileKind} identifier.
	 */
	public static function unavailable_reason_for( string $kind ): string {
		$reason = self::unavailable_reason();
		if ( '' !== $reason ) {
			return $reason;
		}

		return ConfigFileKind::HTACCESS === $kind && ! self::server_reads_htaccess() ? self::REASON_SERVER : '';
	}

	/** Whether the web server reads `.htaccess` files: the test of {@see FolderProtection::supported()}. */
	public static function server_reads_htaccess(): bool {
		return FolderProtection::supported();
	}

	/** The first failing write-only check as a reason token, or null. */
	private static function blocker(): ?string {
		if ( ! WpFilesystem::mods_allowed( self::CONTEXT ) ) {
			return self::REASON_FILE_MODS;
		}

		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			return self::REASON_PROCESS_OWNER;
		}

		return null;
	}
}
