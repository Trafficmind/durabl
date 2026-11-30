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
			'location'     => ReportFormat::country( (string) ( $data['country'] ?? '' ) ),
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
				'location'     => ReportFormat::country( $code ),
			);
		}

		return array(
			/* translators: 1: the site's host, 2: the account's username. */
			'subject'       => sprintf( __( '[%1$s] Multiple invalid verification codes entered for %2$s', 'durabl' ), ReportLinks::host(), ReportFormat::subject_name( $login ) ),
			/* translators: %s: the account's username. */
			'heading'       => sprintf( __( 'Repeated wrong verification codes for %s', 'durabl' ), $login ),
			'intro'         => self::intro( count( $attempts ), $minutes ),
			'footer_reason' => ReportLinks::footer(),
			'details'       => array(
				array( __( 'Username', 'durabl' ), $login ),
				array( __( 'IP address', 'durabl' ), (string) ( $facts['ip'] ?? '' ) ),
				array( __( 'Location', 'durabl' ), (string) ( $facts['location'] ?? '' ), (string) ( $facts['country'] ?? '' ) ),
				array( __( 'Sign-ins paused until', 'durabl' ), $paused > 0 ? ReportFormat::datetime( $paused ) : '' ),
			),
			'attempts'      => $attempts,
			'review_url'    => $user_id > 0 ? ReportLinks::admin( 'user-edit.php?user_id=' . $user_id ) : '',
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function intro( int $count, int $minutes ): string {
		if ( $minutes > 0 ) {
			return sprintf(
				/* translators: 1: number of wrong codes, 2: minutes sign-ins are paused for. */
				_n(
					'Someone entered the correct password for this account but then entered a wrong verification code %1$s time. Sign-ins for the account are paused for %2$s minutes. If these attempts were not made by the account owner, change the password and review the account activity',
					'Someone entered the correct password for this account but then entered a wrong verification code %1$s times. Sign-ins for the account are paused for %2$s minutes. If these attempts were not made by the account owner, change the password and review the account activity',
					$count,
					'durabl'
				),
				number_format_i18n( $count ),
				number_format_i18n( $minutes )
			);
		}

		return sprintf(
			/* translators: %s: number of wrong codes. */
			_n(
				'Someone entered the correct password for this account but then entered a wrong verification code %s time. If these attempts were not made by the account owner, change the password and review the account activity',
				'Someone entered the correct password for this account but then entered a wrong verification code %s times. If these attempts were not made by the account owner, change the password and review the account activity',
				$count,
				'durabl'
			),
			number_format_i18n( $count )
		);
	}
}
