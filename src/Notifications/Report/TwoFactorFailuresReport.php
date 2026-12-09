<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Repeated wrong verification codes for {username}": the wording of the
 * `login.two_factor_failed` event for the `two-factor-failures` email template.
 */
final class TwoFactorFailuresReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'user_id'      => max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			'username'     => (string) ( $data['user_login'] ?? '' ),
			'at'           => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'ip'           => (string) ( $data['ip'] ?? '' ),
			'country'      => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location'     => ReportFormat::location( (string) ( $data['country'] ?? '' ), (string) ( $data['city'] ?? '' ), (string) ( $data['region'] ?? '' ) ),
			'paused_until' => ReportFacts::from_mysql( $data['paused_until'] ?? '' ),
			'attempts'     => ReportFacts::rows( $data, 'attempts' ),
		);
	}

	/**
	 * Builds the data of the `two-factor-failures` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$login    = (string) ( $facts['username'] ?? '' );
		$user_id  = (int) ( $facts['user_id'] ?? 0 );
		$at       = ReportFacts::timestamp( $facts['at'] ?? null );
		$paused   = ReportFacts::timestamp( $facts['paused_until'] ?? null );
		$minutes  = $at > 0 && $paused > $at ? (int) ceil( ( $paused - $at ) / MINUTE_IN_SECONDS ) : 0;
		$attempts = array();

		foreach ( ReportFacts::rows( $facts, 'attempts' ) as $row ) {
			$time = ReportFacts::timestamp( $row['at'] ?? null );
			$ip   = (string) ( $row['ip'] ?? '' );
			if ( $time <= 0 || '' === $ip ) {
				continue;
			}
			$code       = strtoupper( (string) ( $row['country'] ?? '' ) );
			$attempts[] = array(
				'time'         => ReportFormat::short_datetime( $time ),
				'ip'           => $ip,
				'country_code' => $code,
				'location'     => ReportFormat::location( $code, (string) ( $row['city'] ?? '' ) ),
			);
		}

		return array(
			/* translators: 1: the site's host, 2: the account's username. */
			'subject'       => sprintf( __( '[%1$s] Multiple invalid verification codes entered for %2$s', 'durabl' ), ReportLinks::host(), ReportFormat::subject_name( $login ) ),
			/* translators: %s: the account's username. */
			'heading'       => sprintf( __( 'Repeated wrong verification codes for %s', 'durabl' ), $login ),
			'intro'         => self::intro( $login, $minutes ),
			'footer_reason' => ReportLinks::footer(),
			'details'       => array(
				array( __( 'Username', 'durabl' ), $login ),
				array( __( 'IP address', 'durabl' ), (string) ( $facts['ip'] ?? '' ) ),
				array( __( 'Location', 'durabl' ), (string) ( $facts['location'] ?? '' ), (string) ( $facts['country'] ?? '' ) ),
				array( __( 'Sign-ins paused until', 'durabl' ), $paused > 0 ? ReportFormat::datetime( $paused ) : '' ),
			),
			'attempts'      => $attempts,
			'review_url'    => $user_id > 0 ? ReportLinks::admin( 'user-edit.php?user_id=' . $user_id ) : '',
			// The account's profile, where "Log Out Everywhere" ends its sessions; without a
			// known account, the sign-in activity, where the administrator finds it.
			'terminate_url' => $user_id > 0 ? ReportLinks::admin( 'user-edit.php?user_id=' . $user_id ) : ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function intro( string $login, int $minutes ): string {
		if ( $minutes > 0 ) {
			return sprintf(
				/* translators: 1: the account's username, 2: minutes sign-in is paused for. */
				_n(
					'Multiple invalid verification codes were entered for %1$s. Sign-in has been temporarily suspended for %2$s minute',
					'Multiple invalid verification codes were entered for %1$s. Sign-in has been temporarily suspended for %2$s minutes',
					$minutes,
					'durabl'
				),
				$login,
				number_format_i18n( $minutes )
			);
		}

		/* translators: %s: the account's username. */
		return sprintf( __( 'Multiple invalid verification codes were entered for %s', 'durabl' ), $login );
	}
}
