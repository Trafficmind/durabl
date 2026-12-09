<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Password reset requested for {username}": the wording of the
 * `login.password_reset` event for the `password-reset-requested` email template.
 */
final class PasswordResetReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'username' => (string) ( $data['user_login'] ?? '' ),
			'role'     => self::role_name( (string) ( $data['role'] ?? '' ) ),
			'at'       => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'ip'       => (string) ( $data['ip'] ?? '' ),
			'country'  => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location' => ReportFormat::location( (string) ( $data['country'] ?? '' ), (string) ( $data['city'] ?? '' ), (string) ( $data['region'] ?? '' ) ),
		);
	}

	/**
	 * Builds the data of the `password-reset-requested` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$login = (string) ( $facts['username'] ?? '' );
		$at    = ReportFacts::timestamp( $facts['at'] ?? null );

		return array(
			/* translators: 1: the site's host, 2: the account's username. */
			'subject'       => sprintf( __( '[%1$s] Password reset requested for %2$s', 'durabl' ), ReportLinks::host(), ReportFormat::subject_name( $login ) ),
			/* translators: %s: the account's username. */
			'heading'       => sprintf( __( 'Password reset requested for %s', 'durabl' ), $login ),
			/* translators: %s: the account's username. */
			'intro'         => sprintf( __( 'A password reset request was submitted for the account %s', 'durabl' ), $login ),
			'footer_reason' => ReportLinks::footer(),
			'details'       => array(
				array( __( 'Username', 'durabl' ), $login ),
				array( __( 'Role', 'durabl' ), (string) ( $facts['role'] ?? '' ) ),
				array( __( 'Time', 'durabl' ), $at > 0 ? ReportFormat::datetime( $at ) : '' ),
				array( __( 'IP address', 'durabl' ), (string) ( $facts['ip'] ?? '' ) ),
				array( __( 'Location', 'durabl' ), (string) ( $facts['location'] ?? '' ), (string) ( $facts['country'] ?? '' ) ),
			),
			'audit_url'     => ReportLinks::page( ReportLinks::TOOLS, 'audit-log' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * The translated name of a role slug; a role the main site does not define keeps its slug.
	 */
	private static function role_name( string $role ): string {
		if ( '' === $role ) {
			return '';
		}
		$names = wp_roles()->get_names();

		return isset( $names[ $role ] ) ? translate_user_role( (string) $names[ $role ] ) : $role;
	}
}
