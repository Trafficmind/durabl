<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * "The firewall was turned off": the OWASP engine's mode moved from Blocking or Log
 * only to Off, or `wp durabl firewall disable` switched every firewall layer off.
 *
 * The `firewall.disabled` event's data for the `firewall-off` email template:
 * {@see self::facts()} reads the event's `data`, {@see self::template()} words it.
 */
final class FirewallTurnedOffReport {

	/** The OWASP engine's mode was set to Off. */
	public const CAUSE_MODE = 'mode';

	/** Every firewall layer was switched off with WP-CLI. */
	public const CAUSE_CLI = 'cli';

	/** A signed-in user made the change in a web request. */
	public const VIA_USER = 'user';

	/** WP-CLI made the change, with or without a user. */
	public const VIA_CLI = 'cli';

	/** Neither: a change saved in Durabl's settings without a signed-in user. */
	public const VIA_DASHBOARD = 'dashboard';

	/**
	 * The facts of the alert from the `firewall.disabled` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$cli   = 'cli' === ( $data['source'] ?? '' );
		$login = (string) ( $data['actor'] ?? '' );
		$name  = (string) ( $data['actor_name'] ?? '' );

		if ( $cli ) {
			$via = self::VIA_CLI;
		} else {
			$via = '' !== $login ? self::VIA_USER : self::VIA_DASHBOARD;
		}

		return array(
			'cause'      => $cli ? self::CAUSE_CLI : self::CAUSE_MODE,
			'changed_at' => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'actor'      => array(
				'via'   => $via,
				'login' => $login,
				'name'  => $name !== $login ? $name : '',
			),
			'ip'         => (string) ( $data['ip'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `firewall-off` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host = ReportLinks::host();
		$cli  = self::CAUSE_CLI === ( $facts['cause'] ?? '' );
		$at   = ReportFacts::timestamp( $facts['changed_at'] ?? null );
		$ip   = (string) ( $facts['ip'] ?? '' );

		$summary = array( array( __( 'Changed by', 'durabl' ), self::actor( is_array( $facts['actor'] ?? null ) ? $facts['actor'] : array() ) ) );
		if ( $at > 0 ) {
			$summary[] = array( __( 'Time', 'durabl' ), ReportFormat::datetime( $at ) );
		}
		if ( '' !== $ip ) {
			$summary[] = array( __( 'IP address', 'durabl' ), $ip );
		}

		return array(
			'subject'        => self::subject( $host, (string) ( $facts['actor']['login'] ?? '' ), $cli ),
			'heading'        => __( 'The firewall was turned off', 'durabl' ),
			'intro'          => __( 'Web Firewall protection has been disabled. Firewall inspection and blocking rules are no longer enforced', 'durabl' ),
			'footer_reason'  => ReportLinks::footer(),
			'summary'        => $summary,
			'note'           => $cli ? FirewallOverride::explanation( FirewallOverride::SOURCE_CLI ) : '',
			'firewall_label' => $cli ? __( 'Open the Web Firewall', 'durabl' ) : __( 'Enable Web Firewall', 'durabl' ),
			'firewall_url'   => ReportLinks::page( ReportLinks::WAF, 'waf-rules' ),
			'audit_url'      => ReportLinks::page( ReportLinks::TOOLS, 'audit-log' ),
			'manage_url'     => ReportLinks::notifications(),
		);
	}

	/**
	 * Who made the change: the signed-in user, WP-CLI, or Durabl's settings when neither.
	 *
	 * @param array<string,mixed> $actor The `actor` of the facts.
	 */
	private static function actor( array $actor ): string {
		$login = (string) ( $actor['login'] ?? '' );
		$name  = (string) ( $actor['name'] ?? '' );
		$cli   = self::VIA_CLI === ( $actor['via'] ?? '' );

		if ( '' === $login ) {
			return $cli ? __( 'WP-CLI', 'durabl' ) : __( 'Durabl settings', 'durabl' );
		}

		$user = '' === $name || $name === $login ? $login : $login . ' · ' . $name;

		/* translators: %s: the user who ran the WP-CLI command, such as "admin · Jane Doe". */
		return $cli ? sprintf( __( '%s (WP-CLI)', 'durabl' ), $user ) : $user;
	}

	/** The subject: who turned the firewall off, or that WP-CLI did when no user is known. */
	private static function subject( string $host, string $login, bool $cli ): string {
		if ( '' !== $login ) {
			/* translators: 1: the site's host, 2: the username of who turned the firewall off. */
			return sprintf( __( '[%1$s] Firewall disabled by %2$s', 'durabl' ), $host, ReportFormat::subject_name( $login ) );
		}
		if ( $cli ) {
			/* translators: %s: the site's host. */
			return sprintf( __( '[%s] Firewall disabled from the command line', 'durabl' ), $host );
		}

		/* translators: %s: the site's host. */
		return sprintf( __( '[%s] Firewall disabled', 'durabl' ), $host );
	}
}
