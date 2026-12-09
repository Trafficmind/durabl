<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\LoginSecurity\LoginMethod;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * "New sign-in for {role} {username}": the wording of the `login.sign_in` event, raised when an
 * account with a monitored role signs in ({@see \Durabl\Plugin\Notifications\Events\Login\SignInNotifier}).
 * {@see self::facts()} reads the event's `data`, {@see self::template()} words it for the `new-sign-in` email template.
 */
final class NewSignInReport {

	/**
	 * The facts of the email from the `login.sign_in` event's data, all of it filled by the
	 * producer so the panel's copy says the same (D2); only the role name is translated here.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'user_id'    => max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			'username'   => (string) ( $data['user_login'] ?? '' ),
			'name'       => (string) ( $data['name'] ?? '' ),
			'role'       => self::role_name( (string) ( $data['role'] ?? '' ) ),
			'role_slug'  => (string) ( $data['role'] ?? '' ),
			'at'         => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'ip'         => (string) ( $data['ip'] ?? '' ),
			'network'    => (string) ( $data['network'] ?? '' ),
			'country'    => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location'   => ReportFormat::location( (string) ( $data['country'] ?? '' ), (string) ( $data['city'] ?? '' ), (string) ( $data['region'] ?? '' ) ),
			'browser'    => (string) ( $data['browser'] ?? '' ),
			'os'         => (string) ( $data['os'] ?? '' ),
			'method'     => (string) ( $data['method'] ?? '' ),
			'new_device' => ! empty( $data['new_device'] ),
			'sessions'   => is_array( $data['sessions'] ?? null ) ? array_values( array_filter( $data['sessions'], 'is_array' ) ) : array(),
			'attempts'   => is_array( $data['attempts'] ?? null ) ? array_values( array_filter( $data['attempts'], 'is_array' ) ) : array(),
		);
	}

	/**
	 * The data of the `new-sign-in` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$login   = (string) ( $facts['username'] ?? '' );
		$role    = self::subject_role( (string) ( $facts['role_slug'] ?? '' ) );
		$at      = ReportFacts::timestamp( $facts['at'] ?? null );
		$user_id = (int) ( $facts['user_id'] ?? 0 );
		$prior   = self::previous_sign_in( $facts );

		return array(
			/* translators: 1: the site's host, 2: the account's role in lower case, such as "editor", 3: the account's username. */
			'subject'       => sprintf( __( '[%1$s] New %2$s sign-in: %3$s', 'durabl' ), ReportLinks::host(), $role, ReportFormat::subject_name( $login ) ),
			/* translators: 1: the account's role in lower case, such as "administrator", 2: the account's username. */
			'heading'       => sprintf( __( 'New sign-in for %1$s %2$s', 'durabl' ), $role, $login ),
			// The text before the bold date and place ends a sentence of its own; "\x01" keeps its closing space.
			'intro'         => '' !== $prior[1] ? str_replace( "\x01", '', Sentences::join( self::intro( $facts, $role, $login ), $prior[0] . "\x01" ) ) : self::intro( $facts, $role, $login ),
			'intro_strong'  => $prior[1],
			'intro_after'   => $prior[2],
			'footer_reason' => ReportLinks::footer(),
			'details'       => array(
				array( __( 'Name', 'durabl' ), (string) ( $facts['name'] ?? '' ) ),
				array( __( 'Time', 'durabl' ), $at > 0 ? ReportFormat::datetime( $at ) : '' ),
				array( __( 'IP address', 'durabl' ), (string) ( $facts['ip'] ?? '' ) ),
				array( __( 'Network', 'durabl' ), (string) ( $facts['network'] ?? '' ) ),
				array( __( 'Location', 'durabl' ), (string) ( $facts['location'] ?? '' ), (string) ( $facts['country'] ?? '' ) ),
				array( __( 'Device', 'durabl' ), self::device( (string) ( $facts['browser'] ?? '' ), (string) ( $facts['os'] ?? '' ) ) ),
				array( __( 'Sign-in method', 'durabl' ), self::method( (string) ( $facts['method'] ?? '' ) ) ),
			),
			'sessions'      => array_map(
				static function ( array $row ): array {
					$signed_in = ReportFacts::timestamp( $row['signed_in'] ?? null );
					$code      = strtoupper( (string) ( $row['country'] ?? '' ) );

					return array(
						'signed_in'    => $signed_in > 0 ? ReportFormat::short_datetime( $signed_in ) : '',
						'country_code' => $code,
						'location'     => ReportFormat::location( $code, (string) ( $row['city'] ?? '' ) ),
						'device'       => self::device( (string) ( $row['browser'] ?? '' ), (string) ( $row['os'] ?? '' ) ),
					);
				},
				is_array( $facts['sessions'] ?? null ) ? $facts['sessions'] : array()
			),
			'attempts'      => array_map(
				static function ( array $row ): array {
					$time = ReportFacts::timestamp( $row['at'] ?? null );
					$code = strtoupper( (string) ( $row['country'] ?? '' ) );

					return array(
						'time'         => $time > 0 ? ReportFormat::short_datetime( $time ) : '',
						'ip'           => (string) ( $row['ip'] ?? '' ),
						'country_code' => $code,
						'location'     => ReportFormat::location( $code, (string) ( $row['city'] ?? '' ) ),
						'success'      => ! empty( $row['success'] ),
					);
				},
				is_array( $facts['attempts'] ?? null ) ? $facts['attempts'] : array()
			),
			'sign_out_url'  => $user_id > 0 ? ReportLinks::admin( 'user-edit.php?user_id=' . $user_id ) : '',
			'review_url'    => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * The first line: what made the sign-in worth an email.
	 *
	 * @param array<string,mixed> $facts
	 * @param string              $role  The account's role in lower case, such as "administrator".
	 * @param string              $login The account's username.
	 */
	private static function intro( array $facts, string $role, string $login ): string {
		return ! empty( $facts['new_device'] )
			/* translators: 1: the account's role in lower case, such as "administrator", 2: the account's username. */
			? sprintf( __( 'A new sign-in to the %1$s account %2$s was detected from an unfamiliar browser and location', 'durabl' ), $role, $login )
			: __( 'An account with a monitored role signed in to the site', 'durabl' );
	}

	/**
	 * "The previous recorded sign-in was on Nov 7, 2026, from United States", cut around its date and
	 * place so the layout sets them at weight 500: the text before them, the date and place, and the
	 * text after them, all from one translated sentence. It names the newest successful attempt
	 * before this sign-in among the recent attempts; three empty strings when they hold none.
	 *
	 * @param array<string,mixed> $facts
	 * @return array{0:string,1:string,2:string}
	 */
	private static function previous_sign_in( array $facts ): array {
		$none    = array( '', '', '' );
		$current = ReportFacts::timestamp( $facts['at'] ?? null );
		$seen    = false;
		foreach ( is_array( $facts['attempts'] ?? null ) ? $facts['attempts'] : array() as $row ) {
			if ( empty( $row['success'] ) ) {
				continue;
			}
			$time = ReportFacts::timestamp( $row['at'] ?? null );
			// The newest success within a minute of this sign-in is this sign-in itself.
			if ( ! $seen && ( $current <= 0 || $time >= $current - MINUTE_IN_SECONDS ) ) {
				$seen = true;
				continue;
			}
			if ( $time <= 0 ) {
				return $none;
			}
			$location = ReportFormat::location( (string) ( $row['country'] ?? '' ), (string) ( $row['city'] ?? '' ) );
			$strong   = '' !== $location
				/* translators: 1: a date, such as "Nov 7, 2026", 2: the place, such as "Chicago, United States" or "United States". */
				? sprintf( __( '%1$s, from %2$s', 'durabl' ), ReportFormat::date( $time ), $location )
				: ReportFormat::date( $time );
			$parts = explode(
				"\x01",
				/* translators: %s: the date and place of the previous sign-in, such as "Nov 7, 2026, from United States". */
				sprintf( __( 'The previous recorded sign-in was on %s', 'durabl' ), "\x01" ),
				2
			) + array( '', '' );

			return array( $parts[0], $strong, $parts[1] );
		}

		return $none;
	}

	/**
	 * "Chrome on Windows", or the one family known.
	 */
	private static function device( string $browser, string $os ): string {
		if ( '' !== $browser && '' !== $os ) {
			/* translators: 1: browser, 2: operating system. */
			return sprintf( __( '%1$s on %2$s', 'durabl' ), $browser, $os );
		}

		return '' !== $browser ? $browser : $os;
	}

	private static function method( string $method ): string {
		switch ( $method ) {
			case LoginMethod::PASSWORD:
				return __( 'Password', 'durabl' );
			case LoginMethod::PASSWORD_2FA:
				return __( 'Password and second factor', 'durabl' );
			case LoginMethod::PASSKEY:
				return __( 'Passkey', 'durabl' );
			default:
				return '';
		}
	}

	/**
	 * The role as the subject and the heading name it: a core role as a lower-case word, another role by the
	 * site's name for it, a role the site does not define by its slug in words, and a role with
	 * no word at all as "user".
	 */
	private static function subject_role( string $slug ): string {
		switch ( $slug ) {
			case 'administrator':
				return _x( 'administrator', 'role in an email subject', 'durabl' );
			case 'editor':
				return _x( 'editor', 'role in an email subject', 'durabl' );
			case 'author':
				return _x( 'author', 'role in an email subject', 'durabl' );
			case 'contributor':
				return _x( 'contributor', 'role in an email subject', 'durabl' );
			case 'subscriber':
				return _x( 'subscriber', 'role in an email subject', 'durabl' );
		}

		$names = wp_roles()->get_names();
		$name  = isset( $names[ $slug ] )
			? translate_user_role( (string) $names[ $slug ] )
			: trim( str_replace( array( '_', '-' ), ' ', $slug ) );

		// A slug with nothing to say (empty, or separators only) never leaves a gap in the subject.
		return '' !== trim( $name ) ? $name : _x( 'user', 'role in an email subject', 'durabl' );
	}

	/**
	 * The translated name of a role slug; a role the main site does not define keeps its slug.
	 */
	private static function role_name( string $role ): string {
		$names = wp_roles()->get_names();

		return isset( $names[ $role ] ) ? translate_user_role( (string) $names[ $role ] ) : $role;
	}
}
