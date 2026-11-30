<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "A new administrator account was created": the `login.new_admin` event's data for the `admin-created`
 * email template. {@see self::facts()} reads the event's `data`, {@see self::template()} words it.
 */
final class NewAdministratorReport {

	/** The role granted on a site. */
	public const KIND_ADMINISTRATOR = 'administrator';

	/** Super admin rights granted on a network. */
	public const KIND_SUPER_ADMIN = 'super_admin';

	/** A signed-in user made the change. */
	public const VIA_USER = 'user';

	/** WP-CLI made the change. */
	public const VIA_CLI = 'cli';

	/** Neither: a self-registration, a scheduled task. */
	public const VIA_SYSTEM = 'system';

	/**
	 * The facts of the alert from the `login.new_admin` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$login   = (string) ( $data['user_login'] ?? '' );
		$super   = self::KIND_SUPER_ADMIN === ( $data['role'] ?? '' );
		$creator = (string) ( $data['created_by'] ?? '' );
		$name    = (string) ( $data['created_by_name'] ?? '' );

		if ( ! empty( $data['cli'] ) ) {
			$via = self::VIA_CLI;
		} else {
			$via = '' !== $creator ? self::VIA_USER : self::VIA_SYSTEM;
		}

		return array(
			'user_id'     => max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			'username'    => $login,
			'address'     => (string) ( $data['masked_address'] ?? '' ),
			'role'        => $super ? self::KIND_SUPER_ADMIN : self::KIND_ADMINISTRATOR,
			'new_account' => ! empty( $data['new_account'] ),
			'site'        => $super ? '' : self::site( (string) ( $data['subsite_url'] ?? '' ) ),
			'at'          => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'actor'       => array(
				'via'   => $via,
				'login' => $creator,
				'name'  => $name !== $creator ? $name : '',
			),
			'ip'          => (string) ( $data['ip'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `admin-created` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host    = ReportLinks::host();
		$super   = self::KIND_SUPER_ADMIN === ( $facts['role'] ?? '' );
		$site    = (string) ( $facts['site'] ?? '' );
		$at      = ReportFacts::timestamp( $facts['at'] ?? null );
		$ip      = (string) ( $facts['ip'] ?? '' );
		$user_id = (int) ( $facts['user_id'] ?? 0 );

		$summary = array( array( __( 'Username', 'durabl' ), (string) ( $facts['username'] ?? '' ) ) );
		if ( '' !== (string) ( $facts['address'] ?? '' ) ) {
			$summary[] = array( __( 'Email', 'durabl' ), (string) $facts['address'] );
		}
		$summary[] = array( __( 'Role', 'durabl' ), $super ? __( 'Super Admin', 'durabl' ) : translate_user_role( 'Administrator' ) );
		if ( '' !== $site ) {
			$summary[] = array( __( 'Site', 'durabl' ), $site );
		}
		$summary[] = array(
			! empty( $facts['new_account'] ) ? __( 'Created by', 'durabl' ) : __( 'Changed by', 'durabl' ),
			self::actor( is_array( $facts['actor'] ?? null ) ? $facts['actor'] : array() ),
		);
		if ( $at > 0 ) {
			$summary[] = array( __( 'Time', 'durabl' ), ReportFormat::datetime( $at ) );
		}
		if ( '' !== $ip ) {
			$summary[] = array( __( 'IP address', 'durabl' ), $ip );
		}

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: the new administrator's username. */
				__( '[%1$s] New administrator account created: %2$s', 'durabl' ),
				$host,
				ReportFormat::subject_name( (string) ( $facts['username'] ?? '' ) )
			),
			'heading'       => __( 'A new administrator account was created', 'durabl' ),
			'intro'         => self::intro( $super, $site, $host ),
			'footer_reason' => ReportLinks::footer(),
			'summary'       => $summary,
			'user_url'      => ReportLinks::admin( $user_id > 0 ? 'user-edit.php?user_id=' . $user_id : 'users.php' ),
			'audit_url'     => ReportLinks::page( ReportLinks::TOOLS, 'audit-log' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * The intro: a super admin of the network, an administrator of the network's site
	 * the facts name, or an administrator of a single site.
	 */
	private static function intro( bool $super, string $site, string $host ): string {
		if ( $super ) {
			return sprintf(
				/* translators: %s: the network's host. */
				__( 'The account below is now a super admin of the %s network, with full control of every site, including installing plugins and changing other users', 'durabl' ),
				$host
			);
		}
		if ( '' !== $site ) {
			return sprintf(
				/* translators: %s: the site's address, such as example.com/shop. */
				__( 'The account below is now an administrator of %s and can change its content, users and settings', 'durabl' ),
				$site
			);
		}

		return sprintf(
			/* translators: %s: the site's host. */
			__( 'The account below now has full control of %s, including installing plugins and changing other users', 'durabl' ),
			$host
		);
	}

	/** The subsite the role was given on, as `host/path`; '' when the event names none. */
	private static function site( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		return untrailingslashit( (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url ) );
	}

	/**
	 * Who made the change: "login · display name", WP-CLI, or WordPress when there
	 * was neither a signed-in user nor WP-CLI (a self-registration, a scheduled task).
	 *
	 * @param array<string,mixed> $actor The `actor` of the facts.
	 */
	private static function actor( array $actor ): string {
		$login = (string) ( $actor['login'] ?? '' );
		$name  = (string) ( $actor['name'] ?? '' );
		$cli   = self::VIA_CLI === ( $actor['via'] ?? '' );

		if ( '' === $login ) {
			return $cli ? __( 'WP-CLI', 'durabl' ) : __( 'WordPress', 'durabl' );
		}

		$user = '' === $name || $name === $login ? $login : $login . ' · ' . $name;

		/* translators: %s: the user who ran the WP-CLI command, such as "admin · Jane Doe". */
		return $cli ? sprintf( __( '%s (WP-CLI)', 'durabl' ), $user ) : $user;
	}
}
