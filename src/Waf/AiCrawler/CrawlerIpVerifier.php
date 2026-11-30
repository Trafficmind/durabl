<?php
namespace Durabl\Plugin\Waf\AiCrawler;

use Durabl\Plugin\Vendor\MaxMind\Db\Reader;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Installer\CrawlerIpDatabaseInstaller;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a request claiming to be a crawler comes from that crawler's published
 * IP ranges (TM-2942) — the edge's `VerifyCrawlerIP`, answered from the database
 * {@see CrawlerIpDatabaseInstaller} keeps, with the same four verdicts:
 *
 *  - MATCHED     — the request's IP is in the code's ranges;
 *  - MISMATCHED  — it is not, while the code has ranges and the data is current;
 *  - UNLISTED    — the code has no ranges to check against;
 *  - UNAVAILABLE — nothing trustworthy to answer with: no database or no codes,
 *    a database whose build epoch is not the one the codes were listed for or is
 *    older than {@see self::MAX_AGE}, a reader failure, an unparseable IP, or an
 *    IP that is not the client's own ({@see Request::is_ip_shared()}; a private
 *    or reserved address: a proxy in front that forwards no client IP; or the
 *    connection address of a request that carries a forwarding header,
 *    {@see Request::is_ip_forwarding_peer()}: a public proxy no preset names, whose
 *    visitors all resolve to its own address).
 *
 * Only MISMATCHED changes anything ({@see CrawlerIdentity}); every other verdict
 * keeps the User-Agent's code, so missing or stale data never tightens a rule.
 * Freshness is the build epoch, not the file's mtime, which a 304 refreshes.
 */
final class CrawlerIpVerifier {

	public const MATCHED     = 'matched';
	public const MISMATCHED  = 'mismatched';
	public const UNLISTED    = 'unlisted';
	public const UNAVAILABLE = 'unavailable';

	/** The edge's `CrawlerIpsMaxAge`. */
	public const MAX_AGE = 7 * DAY_IN_SECONDS;

	/** @var Reader|null */
	private static $reader;

	/** @var string|null */
	private static $reader_path;

	/**
	 * The verdict for one request claiming one crawler code.
	 *
	 * @param string   $code The crawler code the User-Agent claims.
	 * @param int|null $now  Unix time the data's age is measured at; now by default.
	 */
	public static function verdict( string $code, Request $request, ?int $now = null ): string {
		$listed = NetworkOptions::get( CrawlerIpDatabaseInstaller::OPTION_CODES, array() );
		if ( ! is_array( $listed ) || ! isset( $listed['build_epoch'], $listed['codes'] ) || ! is_array( $listed['codes'] ) ) {
			return self::UNAVAILABLE;
		}
		if ( ! in_array( $code, $listed['codes'], true ) ) {
			return self::UNLISTED;
		}

		$ip = $request->get_ip();
		if ( ! IpUtil::is_valid( $ip ) || IpUtil::is_private( $ip ) || $request->is_ip_shared() || $request->is_ip_forwarding_peer() ) {
			return self::UNAVAILABLE;
		}

		try {
			$reader = self::reader( CrawlerIpDatabaseInstaller::database_path() );
			if ( null === $reader ) {
				return self::UNAVAILABLE;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MaxMind's own metadata property.
			$epoch = (int) $reader->metadata()->buildEpoch;
			if ( (int) $listed['build_epoch'] !== $epoch || ( $now ?? time() ) - $epoch > self::MAX_AGE ) {
				return self::UNAVAILABLE;
			}
			$record = $reader->get( $ip );
		} catch ( \Throwable $e ) {
			return self::UNAVAILABLE;
		}

		return is_array( $record ) && ! empty( $record[ $code ] ) ? self::MATCHED : self::MISMATCHED;
	}

	/** Drop the cached reader, so the next verdict reopens the file and is not answered from memory. */
	public static function reset(): void {
		self::$reader      = null;
		self::$reader_path = null;
		CrawlerIdentity::reset();
	}

	/** Process-wide reader for $path; null when the file is missing. */
	private static function reader( string $path ): ?Reader {
		if ( null !== self::$reader && self::$reader_path === $path ) {
			return self::$reader;
		}
		if ( ! is_file( $path ) ) {
			return null;
		}
		self::$reader      = new Reader( $path );
		self::$reader_path = $path;

		return self::$reader;
	}
}
