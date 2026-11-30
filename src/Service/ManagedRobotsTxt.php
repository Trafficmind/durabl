<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;

defined( 'ABSPATH' ) || exit;

/**
 * The Managed robots.txt switch. Written locally on an unbound site and mirrored
 * from the panel on a bound one. Born network-scoped.
 *
 * Until the host is proxied the plugin serves it: blocked crawlers and the content
 * signal are appended to WordPress's virtual robots.txt, after other plugins.
 */
final class ManagedRobotsTxt {

	public const OPTION = DURABL_PREFIX . 'managed_robots';

	/**
	 * `{zone, enabled}`: the value the bound zone and this server last agreed on, so the
	 * WAF move pushes a switch changed here and leaves one changed on the panel. Born
	 * network-scoped, removed by name on uninstall.
	 */
	public const OPTION_SYNCED = DURABL_PREFIX . 'managed_robots_synced';

	public const CONTENT_SIGNAL = 'Content-Signal: search=yes, ai-train=no';

	public static function enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION, false );
	}

	/** Whether the switch was ever written here; before TM-3180 a bound site kept it on the panel only. */
	public static function stored(): bool {
		return null !== NetworkOptions::get( self::OPTION, null );
	}

	public static function save( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION, $enabled ? 1 : 0 );
	}

	/** Store a value the zone confirmed and record it as agreed with that zone. */
	public static function mirror( bool $enabled, string $zone ): void {
		if ( self::save( $enabled ) ) {
			self::record_synced( $zone, $enabled );
		}
	}

	/** The value this server and `$zone` last agreed on; null when none is recorded for it. */
	public static function synced( string $zone ): ?bool {
		$synced = NetworkOptions::get( self::OPTION_SYNCED, array() );
		if ( ! is_array( $synced ) || ( $synced['zone'] ?? null ) !== $zone || ! is_bool( $synced['enabled'] ?? null ) ) {
			return null;
		}
		return $synced['enabled'];
	}

	public static function record_synced( string $zone, bool $enabled ): void {
		$value = array(
			'zone'    => $zone,
			'enabled' => $enabled,
		);
		if ( NetworkOptions::get( self::OPTION_SYNCED, array() ) !== $value ) {
			NetworkOptions::update( self::OPTION_SYNCED, $value, false );
		}
	}

	/**
	 * Whether WordPress serves its virtual robots.txt here: only through its rewrite
	 * rules, so not with plain permalinks, and only for a home URL at the host root.
	 */
	public static function virtual_served(): bool {
		$path = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/?\#]*|[?\#].*$#is', '', (string) get_option( 'home', '' ) );
		return '' !== (string) get_option( 'permalink_structure', '' ) && '' === trim( $path, '/' );
	}

	/** A robots.txt file in the site root is served by the web server, past WordPress and this plugin. */
	public static function physical_file(): bool {
		return is_file( self::home_root( ABSPATH, (string) get_option( 'home', '' ), (string) get_option( 'siteurl', '' ) ) . 'robots.txt' );
	}

	/**
	 * The directory serving the home URL's root. Not `get_home_path()`: it reads the running
	 * script, which outside wp-admin is the root `index.php`, and then misses WordPress
	 * installed in its own directory.
	 */
	public static function home_root( string $abspath, string $home, string $siteurl ): string {
		$root    = rtrim( str_replace( '\\', '/', $abspath ), '/' ) . '/';
		$home    = rtrim( (string) preg_replace( '#^https?://#i', '', $home ), '/' );
		$siteurl = rtrim( (string) preg_replace( '#^https?://#i', '', $siteurl ), '/' );
		if ( '' === $home || 0 !== stripos( $siteurl . '/', $home . '/' ) ) {
			return $root;
		}

		$suffix = trim( (string) substr( $siteurl, strlen( $home ) ), '/' );
		if ( '' === $suffix ) {
			return $root;
		}
		$suffix = '/' . $suffix . '/';
		if ( strlen( $root ) > strlen( $suffix ) && strtolower( substr( $root, -strlen( $suffix ) ) ) === strtolower( $suffix ) ) {
			return (string) substr( $root, 0, 1 - strlen( $suffix ) );
		}
		return $root;
	}

	public static function register_hooks(): void {
		add_filter( 'robots_txt', array( __CLASS__, 'append' ), PHP_INT_MAX );
	}

	/**
	 * Append the managed lines to the `robots_txt` filter's output.
	 *
	 * @param mixed $output The robots.txt built by WordPress and other plugins.
	 * @return mixed
	 */
	public static function append( $output ) {
		if ( ! is_string( $output ) || ! self::enabled() || AccessGate::domain_proxied() ) {
			return $output;
		}

		// Only an Allow or Disallow line closes a group, so a blank line does not: after
		// a group holding none (a Crawl-delay, a Content-Signal) the crawlers' User-agent
		// lines would join it and hand its agents `Disallow: /`. An empty Disallow closes
		// it and forbids nothing. The signal group goes last for the same reason.
		$lines  = array();
		$agents = self::blocked_agents( ( new BlockedCrawlersService() )->blocked_codes() );
		if ( array() !== $agents ) {
			if ( self::needs_close( $output ) ) {
				$lines[] = 'Disallow:';
			}
			$lines[] = '';
			foreach ( $agents as $agent ) {
				$lines[] = 'User-agent: ' . $agent;
			}
			$lines[] = 'Disallow: /';
		}
		// A signal the site already declares is its own; a second one would contradict it.
		if ( true !== ( new RobotsPolicy( $output, 'text/plain' ) )->content_signal() ) {
			if ( array() === $agents && self::needs_close( $output ) ) {
				$lines[] = 'Disallow:';
			}
			array_push( $lines, '', 'User-agent: *', self::CONTENT_SIGNAL );
		}
		if ( array() === $lines ) {
			return $output;
		}

		return rtrim( $output, "\r\n" ) . "\n" . implode( "\n", $lines ) . "\n";
	}

	/** Whether the last record of `$output` leaves a group open: anything but Allow or Disallow. */
	private static function needs_close( string $output ): bool {
		$lines = preg_split( '/\r\n|\n|\r/', $output );
		if ( false === $lines ) {
			return true;
		}
		for ( $i = count( $lines ) - 1; $i >= 0; --$i ) {
			$line = trim( explode( '#', $lines[ $i ], 2 )[0] );
			if ( '' !== $line ) {
				return 1 !== preg_match( '/^(?:allow|disallow)\s*:/i', $line );
			}
		}
		return false;
	}

	/**
	 * The robots.txt product tokens of the blocked crawlers. A signature that is not a
	 * plain token ("slackbot 1.0", "mail.ru_bot"), a prefix ("curly-") or the
	 * "compatible;" of a browser string cannot be named there and is skipped.
	 *
	 * @param string[] $codes Listed codes from {@see BlockedCrawlersService::blocked_codes()}.
	 * @return string[]
	 */
	public static function blocked_agents( array $codes ): array {
		$codes = array_flip( $codes );
		if ( isset( $codes[ CrawlerSignatures::OTHER_CRAWLERS_CODE ] ) ) {
			$codes += array_flip( CrawlerSignatures::members_of( CrawlerSignatures::OTHER_CRAWLERS_CODE ) );
		}

		$agents = array();
		foreach ( CrawlerSignatures::ALL as $signature ) {
			if ( isset( $codes[ $signature['code'] ] ) && 1 === preg_match( '#^([a-z_-]*[a-z_])(?:[/;].*)?$#i', $signature['pattern'], $token ) && 'compatible' !== strtolower( $token[1] ) ) {
				$agents[ strtolower( $token[1] ) ] = $token[1];
			}
		}

		return array_values( $agents );
	}
}
