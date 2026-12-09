<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * "Your SSL certificate expires soon": the `site.ssl_expiring` event's data for the
 * `ssl-expiring` email template. The certificate is the one the edge serves (S3).
 */
final class SslExpiringReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'domain'     => (string) ( $data['domain'] ?? '' ),
			'issuer'     => (string) ( $data['issuer'] ?? '' ),
			'expires_at' => ReportFacts::from_mysql( $data['expires_at'] ?? '' ),
			'days_left'  => (int) ( $data['days_left'] ?? 0 ),
			'renewal'    => is_bool( $data['auto_renewal'] ?? null ) ? $data['auto_renewal'] : null,
		);
	}

	/**
	 * Builds the data of the `ssl-expiring` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host    = ReportLinks::host();
		$domain  = (string) ( $facts['domain'] ?? '' );
		$issuer  = (string) ( $facts['issuer'] ?? '' );
		$expires = ReportFacts::timestamp( $facts['expires_at'] ?? null );
		$days    = (int) ( $facts['days_left'] ?? 0 );
		$named   = '' !== $domain ? $domain : $host;

		if ( $days > 0 ) {
			$heading = sprintf(
				/* translators: %s: number of days until the certificate expires. */
				_n( 'Your SSL certificate expires in %s day', 'Your SSL certificate expires in %s days', $days, 'durabl' ),
				ReportFormat::number( $days )
			);
			$intro = Sentences::join(
				$expires > 0
					? sprintf(
						/* translators: %s: the expiry date, such as "Nov 18, 2026". */
						__( 'Your SSL certificate expires on %s', 'durabl' ),
						ReportFormat::date( $expires )
					)
					: __( 'Your SSL certificate expires soon', 'durabl' ),
				false === ( $facts['renewal'] ?? null ) ? __( 'Automatic renewal is disabled', 'durabl' ) : '',
				__( 'Renew your certificate before the expiration date to avoid service interruption', 'durabl' )
			);
			$left = sprintf(
				/* translators: %s: number of days left until the certificate expires. */
				_n( '%s day left', '%s days left', $days, 'durabl' ),
				ReportFormat::number( $days )
			);
		} else {
			$heading = __( 'Your SSL certificate has expired', 'durabl' );
			$intro   = sprintf(
				/* translators: %s: the site's host name. */
				__( 'The SSL certificate for %s has expired. Visitors may see browser security warnings until the certificate is renewed', 'durabl' ),
				$named
			);
			$left = __( 'expired', 'durabl' );
		}

		$details = array();
		if ( '' !== $domain ) {
			$details[] = array( __( 'Domains', 'durabl' ), $domain );
		}
		if ( '' !== $issuer ) {
			$details[] = array( __( 'Issuer', 'durabl' ), $issuer );
		}
		if ( $expires > 0 ) {
			$details[] = array(
				__( 'Expires', 'durabl' ),
				array(
					/* translators: 1: the expiry date, 2: days left until it, such as "3 days left". */
					'text' => sprintf( __( '%1$s · %2$s', 'durabl' ), ReportFormat::date( $expires ), $left ),
					'tone' => $days <= 3 ? 'critical' : '',
				),
			);
		}
		if ( is_bool( $facts['renewal'] ?? null ) ) {
			// The design draws "Off" red, as it draws an expiry within three days.
			$details[] = array(
				__( 'Automatic renewal', 'durabl' ),
				array(
					'text' => $facts['renewal'] ? __( 'On', 'durabl' ) : __( 'Off', 'durabl' ),
					'tone' => $facts['renewal'] ? '' : 'critical',
				),
			);
		}

		return array(
			'subject'         => $days > 0
				? sprintf(
					/* translators: 1: the site's host, 2: number of days until the certificate expires. */
					_n( '[%1$s] SSL certificate expires in %2$s day', '[%1$s] SSL certificate expires in %2$s days', $days, 'durabl' ),
					$host,
					ReportFormat::number( $days )
				)
				/* translators: %s: the site's host. */
				: sprintf( __( '[%s] SSL certificate has expired', 'durabl' ), $host ),
			'heading'         => $heading,
			'intro'           => $intro,
			'footer_reason'   => ReportLinks::footer(),
			'details'         => $details,
			'certificate_url' => ReportLinks::page( ReportLinks::SSL_TLS ),
			'manage_url'      => ReportLinks::notifications(),
		);
	}
}
