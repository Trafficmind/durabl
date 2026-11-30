<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * "Sign-ins blocked after failed attempts": the `login.ip_locked_out` event's
 * data for the `ip-blocked` email template. {@see self::facts()} reads the
 * event's `data`, {@see self::template()} words it.
 */
final class SignInLockoutReport {

	/**
	 * The facts of the alert from the `login.ip_locked_out` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$ip = (string) ( $data['ip'] ?? '' );

		return array(
			'ip'           => $ip,
			'network'      => (string) ( $data['network'] ?? '' ),
			'country_code' => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location'     => ReportFormat::country( (string) ( $data['country'] ?? '' ) ),
			'reason'       => (string) ( $data['reason'] ?? '' ),
			'limit'        => max( 0, (int) ( $data['limit'] ?? 0 ) ),
			'window'       => max( 0, (int) ( $data['window_seconds'] ?? 0 ) ),
			'duration'     => max( 0, (int) ( $data['duration_minutes'] ?? 0 ) ) * MINUTE_IN_SECONDS,
			'username'     => (string) ( $data['username'] ?? '' ),
			'attempts'     => ReportFacts::rows( $data, 'attempts' ),
		);
	}

	/**
	 * Builds the data of the `ip-blocked` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$ip       = (string) ( $facts['ip'] ?? '' );
		$reason   = (string) ( $facts['reason'] ?? '' );
		$duration = (int) ( $facts['duration'] ?? 0 );
		$details  = array( array( __( 'IP address', 'durabl' ), $ip ) );

		if ( '' !== (string) ( $facts['username'] ?? '' ) ) {
			$details[] = array( __( 'Username', 'durabl' ), (string) $facts['username'] );
		}
		if ( '' !== (string) ( $facts['network'] ?? '' ) ) {
			$details[] = array( __( 'Network', 'durabl' ), (string) $facts['network'] );
		}
		if ( '' !== (string) ( $facts['location'] ?? '' ) ) {
			$details[] = array(
				__( 'Location', 'durabl' ),
				array(
					'text' => (string) $facts['location'],
					'flag' => (string) ( $facts['country_code'] ?? '' ),
				),
			);
		}
		$details[] = array( __( 'Reason', 'durabl' ), self::reason( $reason, (int) ( $facts['limit'] ?? 0 ), (int) ( $facts['window'] ?? 0 ) ) );
		if ( $duration > 0 ) {
			$details[] = array( __( 'Duration', 'durabl' ), ReportFormat::duration( $duration ) );
		}

		return array(
			'site'          => ReportLinks::host(),
			'ip'            => $ip,
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: the blocked IP address. */
				__( '[%1$s] Sign-in attempts blocked from %2$s', 'durabl' ),
				ReportLinks::host(),
				$ip
			),
			'heading'       => __( 'Sign-ins blocked after failed attempts', 'durabl' ),
			'intro'         => self::intro( $reason ),
			'footer_reason' => ReportLinks::footer(),
			'details'       => $details,
			'sign_ins'      => array_map(
				static function ( array $row ): array {
					$last = ReportFacts::timestamp( $row['last_attempt'] ?? null );

					return array(
						'' !== (string) ( $row['username'] ?? '' ) ? (string) $row['username'] : __( 'Other names', 'durabl' ),
						ReportFormat::number( (int) ( $row['attempts'] ?? 0 ) ),
						! empty( $row['user_exists'] ) ? __( 'Yes', 'durabl' ) : __( 'No', 'durabl' ),
						$last > 0 ? ReportFormat::short_datetime( $last ) : '',
					);
				},
				ReportFacts::rows( $facts, 'attempts' )
			),
			'release_url'   => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'lockouts_url'  => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'sign_ins_url'  => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function intro( string $reason ): string {
		switch ( $reason ) {
			case LoginLimiter::REASON_RESETS:
				return __( 'Durabl stopped sign-ins from this IP address because it reached the password reset request limit', 'durabl' );
			case LoginLimiter::REASON_UNKNOWN_USERNAME:
				return __( 'Durabl stopped sign-ins from this IP address because it tried to sign in with an unknown or blocked username', 'durabl' );
			case LoginLimiter::REASON_SHARED_BRUTEFORCE:
				return __( 'Durabl stopped sign-ins from this IP address because other sites reported password attacks from it', 'durabl' );
			default:
				return __( 'Durabl stopped sign-ins from this IP address because it reached the failed sign-in limit', 'durabl' );
		}
	}

	/**
	 * Why the address was locked out, with the limit in force for a counted lockout:
	 * "20 failed sign-ins in 4 hours".
	 */
	private static function reason( string $reason, int $limit, int $window ): string {
		$counted = $limit > 0 && $window > 0;

		switch ( $reason ) {
			case LoginLimiter::REASON_FAILURES:
				return $counted
					? sprintf(
						/* translators: 1: number of failed sign-ins, 2: a time span, such as "4 hours". */
						_n( '%1$s failed sign-in in %2$s', '%1$s failed sign-ins in %2$s', $limit, 'durabl' ),
						ReportFormat::number( $limit ),
						ReportFormat::duration( $window )
					)
					: __( 'Too many failed sign-ins', 'durabl' );
			case LoginLimiter::REASON_RESETS:
				return $counted
					? sprintf(
						/* translators: 1: number of password reset requests, 2: a time span, such as "4 hours". */
						_n( '%1$s password reset request in %2$s', '%1$s password reset requests in %2$s', $limit, 'durabl' ),
						ReportFormat::number( $limit ),
						ReportFormat::duration( $window )
					)
					: __( 'Too many password reset requests', 'durabl' );
			case LoginLimiter::REASON_UNKNOWN_USERNAME:
				return __( 'Unknown or blocked username', 'durabl' );
			case LoginLimiter::REASON_SHARED_BRUTEFORCE:
				return __( 'Shared brute-force intelligence', 'durabl' );
			default:
				return __( 'Other sign-in protection', 'durabl' );
		}
	}
}
