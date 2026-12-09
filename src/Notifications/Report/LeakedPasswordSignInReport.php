<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Sign-in blocked for {username}": the `login.password_compromised` event's
 * data for the `breached-password` email template. {@see self::facts()} reads
 * the event's `data`, {@see self::template()} words it.
 */
final class LeakedPasswordSignInReport {

	/**
	 * The facts of the alert from the `login.password_compromised` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'user_id'                => max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			'username'               => (string) ( $data['user_login'] ?? '' ),
			'name'                   => (string) ( $data['name'] ?? '' ),
			'roles'                  => self::role_names( is_array( $data['roles'] ?? null ) ? $data['roles'] : array() ),
			'super_admin'            => ! empty( $data['super_admin'] ),
			'at'                     => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'ip'                     => (string) ( $data['ip'] ?? '' ),
			'country_code'           => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location'               => ReportFormat::location( (string) ( $data['country'] ?? '' ), (string) ( $data['city'] ?? '' ), (string) ( $data['region'] ?? '' ) ),
			'browser'                => (string) ( $data['browser'] ?? '' ),
			'os'                     => (string) ( $data['os'] ?? '' ),
			'credentials_changed_at' => ReportFacts::from_mysql( $data['credentials_changed_at'] ?? '' ),
			'failed_last_day'        => isset( $data['failed_last_day'] ) ? max( 0, (int) $data['failed_last_day'] ) : null,
		);
	}

	/**
	 * Builds the data of the `breached-password` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$login   = (string) ( $facts['username'] ?? '' );
		$at      = ReportFacts::timestamp( $facts['at'] ?? null );
		$changed = ReportFacts::timestamp( $facts['credentials_changed_at'] ?? null );
		$details = array( array( __( 'Username', 'durabl' ), $login ) );

		if ( '' !== (string) ( $facts['name'] ?? '' ) ) {
			$details[] = array( __( 'Name', 'durabl' ), (string) $facts['name'] );
		}
		if ( '' !== self::roles( $facts ) ) {
			$details[] = array( __( 'Role', 'durabl' ), self::roles( $facts ) );
		}
		if ( $at > 0 ) {
			$details[] = array( __( 'Time', 'durabl' ), ReportFormat::datetime( $at ) );
		}
		$details[] = array( __( 'IP address', 'durabl' ), (string) ( $facts['ip'] ?? '' ) );
		if ( '' !== (string) ( $facts['location'] ?? '' ) ) {
			$details[] = array(
				__( 'Location', 'durabl' ),
				array(
					'text' => (string) $facts['location'],
					'flag' => (string) ( $facts['country_code'] ?? '' ),
				),
			);
		}
		if ( '' !== self::device( $facts ) ) {
			$details[] = array( __( 'Device', 'durabl' ), self::device( $facts ) );
		}
		if ( $changed > 0 ) {
			$details[] = array( __( 'Last password change', 'durabl' ), ReportFormat::date( $changed ) );
		}
		if ( null !== ( $facts['failed_last_day'] ?? null ) ) {
			$details[] = array(
				/* translators: A table row label; the line break is kept. */
				array( 'lines' => explode( "\n", __( "Failed sign-ins\n(24 hours)", 'durabl' ) ) ),
				ReportFormat::number( (int) $facts['failed_last_day'] ),
			);
		}

		$user_id = (int) ( $facts['user_id'] ?? 0 );

		return array(
			'site'          => ReportLinks::host(),
			'username'      => $login,
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: the account's username. */
				__( '[%1$s] Sign-in blocked: breached password detected for %2$s', 'durabl' ),
				ReportLinks::host(),
				ReportFormat::subject_name( $login )
			),
			'heading'       => sprintf(
				/* translators: %s: the account's username. */
				__( 'Sign-in blocked for %s', 'durabl' ),
				$login
			),
			'intro'         => __( 'The password associated with this account was found in a known data breach. Sign-in has been blocked until the password is reset', 'durabl' ),
			'footer_reason' => ReportLinks::footer(),
			'details'       => $details,
			'policy_url'    => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'settings' ),
			'user_url'      => ReportLinks::admin( $user_id > 0 ? 'user-edit.php?user_id=' . $user_id : 'users.php' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * "Chrome on Windows", or the one family known: the facts are the families, the wording is here.
	 *
	 * @param array<string,mixed> $facts
	 */
	private static function device( array $facts ): string {
		$browser = (string) ( $facts['browser'] ?? '' );
		$os      = (string) ( $facts['os'] ?? '' );
		if ( '' !== $browser && '' !== $os ) {
			/* translators: 1: browser, 2: operating system. */
			return sprintf( __( '%1$s on %2$s', 'durabl' ), $browser, $os );
		}

		return '' !== $browser ? $browser : $os;
	}

	/**
	 * The names of the roles the event lists (the account's on the site signed in to),
	 * untranslated; a role the main site does not define keeps its slug.
	 *
	 * @param array<int,mixed> $roles Role slugs.
	 * @return string[]
	 */
	private static function role_names( array $roles ): array {
		$names = wp_roles()->get_names();

		return array_values(
			array_map(
				static function ( $role ) use ( $names ): string {
					return (string) ( $names[ (string) $role ] ?? $role );
				},
				$roles
			)
		);
	}

	/**
	 * "Super Admin, Administrator": the roles of the facts, translated.
	 *
	 * @param array<string,mixed> $facts
	 */
	private static function roles( array $facts ): string {
		$roles = array_map(
			static function ( $name ): string {
				return translate_user_role( (string) $name );
			},
			is_array( $facts['roles'] ?? null ) ? $facts['roles'] : array()
		);
		if ( ! empty( $facts['super_admin'] ) ) {
			array_unshift( $roles, __( 'Super Admin', 'durabl' ) );
		}

		return implode(
			', ',
			array_filter(
				$roles,
				static function ( string $role ): bool {
					return '' !== $role;
				}
			)
		);
	}
}
