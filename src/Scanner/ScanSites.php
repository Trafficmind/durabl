<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Mb;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Scanner\Checks\CheckFinding;

defined( 'ABSPATH' ) || exit;

/**
 * Which sites a check visits, how it enters one, and the attribution its findings carry.
 *
 * The seam for the checks whose subject is a blog rather than the installation, so no
 * check body needs `get_sites()`/`switch_to_blog()` of its own. Single-site is the no-op
 * path throughout: one id, no switching, no attribution.
 *
 * Unlike `Lifecycle\NetworkSites` this exposes the *list*, because a check pauses between
 * sites and resumes in a later request with a cursor into it. See Scanner/CLAUDE.md →
 * Multisite scope.
 */
final class ScanSites {

	/**
	 * `data` key naming the site a finding came from. Absent on a finding about the
	 * installation itself, and absent throughout on single-site.
	 */
	public const CONTEXT_SITE_ID = 'blog_id';

	/** `data` key holding that site's display name. */
	public const CONTEXT_SITE_NAME = 'site_name';

	/** `data` key holding that site's home URL. */
	public const CONTEXT_SITE_URL = 'site_url';

	/**
	 * Longest installation name the panel accepts (`WPScanReportSummary.SiteName`,
	 * `max=200` — counted in characters).
	 */
	public const MAX_NAME_LENGTH = 200;

	/**
	 * Memoised site list — several checks ask for it in one step.
	 *
	 * @var int[]|null
	 */
	private static $ids;

	/**
	 * Memoised per-site attribution.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $attribution = array();

	/**
	 * Every site the scan inspects, ascending by id and scoped to the current network —
	 * `WP_Site_Query` reads an unstated `network_id` as *every* network.
	 *
	 * Unpaged: a cursor stored in a check's state has to mean the same thing next step.
	 *
	 * @return int[]
	 */
	public static function ids(): array {
		if ( null !== self::$ids ) {
			return self::$ids;
		}

		if ( ! is_multisite() ) {
			self::$ids = array( (int) get_current_blog_id() );

			return self::$ids;
		}

		$ids = array();

		foreach ( (array) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'number'     => 0,
				'orderby'    => 'id',
				'order'      => 'ASC',
				'fields'     => 'ids',
				// Spam and archived blogs still hold rows worth inspecting; a `deleted`
				// one has had its tables dropped, so its queries would fail.
				'deleted'    => 0,
			)
		) as $id ) {
			$ids[] = (int) $id;
		}

		// A network always has a site, so an empty answer is a failed query. Falling back
		// costs coverage; returning nothing would report the whole network clean.
		self::$ids = empty( $ids ) ? array( (int) get_current_blog_id() ) : $ids;

		return self::$ids;
	}

	/**
	 * Run `$body` with `$site_id` as the current blog, then restore the previous one.
	 *
	 * @template T
	 * @param  callable(): T $body
	 * @return T
	 */
	public static function within( int $site_id, callable $body ) {
		if ( ! is_multisite() || (int) get_current_blog_id() === $site_id ) {
			return $body();
		}

		switch_to_blog( $site_id );

		try {
			return $body();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The `data` keys naming a site, for a finding produced while inspecting it.
	 *
	 * Empty on single-site: an added key would change the stored shape of every finding
	 * and the ignore identity of the types hashed from `data`.
	 *
	 * @return array<string, mixed>
	 */
	public static function attribution( int $site_id ): array {
		if ( ! is_multisite() ) {
			return array();
		}

		if ( isset( self::$attribution[ $site_id ] ) ) {
			return self::$attribution[ $site_id ];
		}

		$attribution = self::within(
			$site_id,
			static function () use ( $site_id ): array {
				return array(
					self::CONTEXT_SITE_ID   => $site_id,
					self::CONTEXT_SITE_NAME => CheckFinding::plain_text( (string) get_bloginfo( 'name' ) ),
					self::CONTEXT_SITE_URL  => (string) home_url(),
				);
			}
		);

		self::$attribution[ $site_id ] = $attribution;

		return $attribution;
	}

	/**
	 * The installation's public identity — the main site's name and host, matching what
	 * `Service\InstallationMetadataService` reports to the panel.
	 *
	 * The name is what both scan-report emails carry, so it is held to the panel's
	 * `site_name` contract here, once: no control characters (a CR/LF is refused there and
	 * would be a header break in the `wp_mail()` subject), at most
	 * {@see self::MAX_NAME_LENGTH} characters, and never empty — an empty Site Title
	 * reports the host instead.
	 *
	 * @return array{name: string, host: string}
	 */
	public static function network_identity(): array {
		return self::within(
			self::main_site_id(),
			static function (): array {
				$host = (string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?? '' );
				$name = self::display_name( CheckFinding::plain_text( (string) get_bloginfo( 'name' ) ) );

				return array(
					'name' => '' === $name ? $host : $name,
					'host' => $host,
				);
			}
		);
	}

	/**
	 * The current blog's name and home URL, held to the same `site_name` contract as
	 * {@see self::network_identity()} (an empty Site Title reports the host): what an alert
	 * raised on a subsite names it by (spec D14).
	 *
	 * @return array{name: string, url: string}
	 */
	public static function current_identity(): array {
		$url  = (string) home_url( '/' );
		$name = self::display_name( CheckFinding::plain_text( (string) get_bloginfo( 'name' ) ) );

		return array(
			'name' => '' === $name ? (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?? '' ) : $name,
			'url'  => $url,
		);
	}

	/**
	 * A decoded title as one clean line: control characters become a space (so
	 * "Acme\nShop" stays readable), the ends are trimmed and the length is capped by
	 * characters, never mid-codepoint.
	 */
	private static function display_name( string $name ): string {
		$name = (string) preg_replace( '/\p{Cc}+/u', ' ', Mb::scrub( $name, 'UTF-8' ) );

		return trim( mb_substr( trim( $name ), 0, self::MAX_NAME_LENGTH, 'UTF-8' ) );
	}

	/**
	 * The installation's own site — the context for anything whose subject is the
	 * installation but whose storage is a blog's (report recipients, the identity above).
	 */
	public static function main_site_id(): int {
		return is_multisite() ? (int) Network::main_site_id() : (int) get_current_blog_id();
	}

	/**
	 * Whether anyone can create an account on this installation.
	 *
	 * On a network the blog's own `users_can_register` is dead: core never reads it,
	 * Settings → General does not offer it, and the answer lives in the network's
	 * `registration` setting — `all` (account plus a site) and `user` (account only) are
	 * open, `blog` only lets existing users add sites, `none` is closed. Reading the
	 * per-blog row there reported whatever a pre-conversion install happened to leave in
	 * it and never once reflected the network's actual policy.
	 *
	 * The default is `none`, so an unreadable setting fails towards "closed" — the
	 * finding this feeds is about the site being too open, and inventing that is worse
	 * than missing it.
	 */
	public static function registration_open(): bool {
		if ( ! is_multisite() ) {
			return (bool) get_option( 'users_can_register' );
		}

		return in_array( (string) get_site_option( 'registration', 'none' ), array( 'all', 'user' ), true );
	}

	/**
	 * `WP_User_Query` arguments widening a user query to the whole installation, since
	 * `get_users()` answers with the current blog's members only.
	 *
	 * Empty on single-site: `blog_id => 0` also drops the capability join, which would
	 * newly include accounts belonging to no blog at all.
	 *
	 * @return array<string, mixed>
	 */
	public static function user_query_reach(): array {
		return is_multisite() ? array( 'blog_id' => 0 ) : array();
	}

	/**
	 * Every role `$user_id` holds anywhere on this installation, read from the per-blog
	 * capability meta in one cached call — `WP_User::$roles` covers one blog only.
	 *
	 * @param  string[] $fallback Roles to return when no capability meta is readable.
	 * @return string[]
	 */
	public static function roles_anywhere( int $user_id, array $fallback = array() ): array {
		if ( ! is_multisite() ) {
			return $fallback;
		}

		global $wpdb;

		$meta = get_user_meta( $user_id );
		if ( ! is_array( $meta ) ) {
			return $fallback;
		}

		$pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?capabilities$/';
		$roles   = array();

		// A super admin administers every blog while holding a capability row for none,
		// so the role describing their reach is one core never stores.
		if ( is_super_admin( $user_id ) ) {
			$roles['administrator'] = true;
		}

		foreach ( $meta as $key => $values ) {
			if ( 1 !== preg_match( $pattern, (string) $key ) ) {
				continue;
			}

			$capabilities = maybe_unserialize( is_array( $values ) ? reset( $values ) : $values );
			if ( ! is_array( $capabilities ) ) {
				continue;
			}

			foreach ( $capabilities as $role => $granted ) {
				// The same map holds individually granted capabilities; core filters
				// them out of `$roles` the same way.
				if ( (bool) $granted && wp_roles()->is_role( (string) $role ) ) {
					$roles[ (string) $role ] = true;
				}
			}
		}

		return empty( $roles ) ? $fallback : array_keys( $roles );
	}

	/**
	 * The id after `$site_id`, or `null` at the end of the walk. Answers the next
	 * *higher* id, so a cursor on a site deleted between steps does not restart it.
	 */
	public static function next( int $site_id ): ?int {
		foreach ( self::ids() as $id ) {
			if ( $id > $site_id ) {
				return $id;
			}
		}

		return null;
	}

	/** The first site of the walk, i.e. where a check with no cursor starts. */
	public static function first(): int {
		return self::ids()[0];
	}

	/** Forget the memos. For tests: a PHPUnit process spans many simulated networks. */
	public static function reset(): void {
		self::$ids         = null;
		self::$attribution = array();
	}
}
