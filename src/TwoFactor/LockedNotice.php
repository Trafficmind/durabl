<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * The account holder's own email when wrong sign-in codes paused their sign-ins (spec #18, the personal half;
 * `login.two_factor_failed` is the site's alert, {@see \Durabl\Plugin\Notifications\Events\Login\TwoFactorNotifier}).
 *
 * A personal email (D3): only through WordPress ({@see AccountMail}), in the account's locale, to the account's own
 * address, outside the recipient list, the alert limit and the panel, and without a switch. The same source as the
 * alert, {@see TwoFactorService::LOCKED_HOOK} for a **sign-in** code: once per exhausted window, never for a code
 * typed into the owner's own 2FA settings. Sent after the response ({@see DeferredDispatch::after_response()}).
 *
 * The email is built in the request that ran the budget out, which is the guesser's own. A wp-config.php that builds
 * `WP_HOME`/`WP_SITEURL` from the Host the client sent would put the guesser's host into the email's links, so every
 * link is checked the way {@see \Durabl\Plugin\Waf\LoginLimit\LockoutUnlock::deliver()} checks its own: a URL is kept
 * only when its host, normalised by {@see OriginAuth::normalize_host()} (letter case, a port and a trailing dot do not
 * count), is one of {@see OriginAuth::site_hosts()} — the connected site host, the hosts of the saved `home` and
 * `siteurl` options, the `www.` twin of each, and the hosts the filter adds. The scheme is not compared. A URL that
 * holds an `@` or a backslash anywhere is ambiguous, whatever its host: a user name before the host
 * (`attacker.example@example.com`), an `@` in the query or fragment (`example.com#@attacker.example`) or a backslash
 * (`attacker.example\@example.com`) lets the host PHP reads, the host a browser reads and the host the "Site" row
 * appears to name differ. WordPress builds neither link with either character, so such a URL is never kept. A URL
 * on any other host, an ambiguous one, or one with no host is left out with a warning: the button and the "Site" row
 * are dropped and the email still goes, since its message (someone holds the password) does not depend on a link. A
 * profile on another site of a network is outside the current site's saved hosts, so that button is dropped too.
 */
class LockedNotice {

	/**
	 * Builds a service through the container.
	 *
	 * @var (callable(class-string): object)|null
	 */
	private static $resolve;

	/** @var AccountMail */
	private $mail;

	public function __construct( AccountMail $mail ) {
		$this->mail = $mail;
	}

	/**
	 * Hook the source.
	 *
	 * @param callable(class-string): object $resolve Builds a service through the container.
	 */
	public static function register( callable $resolve ): void {
		self::$resolve = $resolve;
		add_action( TwoFactorService::LOCKED_HOOK, array( self::class, 'on_locked' ), 10, 2 );
	}

	/**
	 * `LOCKED_HOOK`: keep the email for the end of the request.
	 *
	 * @param mixed $user_id The account whose budget ran out.
	 * @param mixed $purpose The purpose of the code that ran it out (`EmailCode::PURPOSE_*`).
	 */
	public static function on_locked( $user_id = 0, $purpose = EmailCode::PURPOSE_SIGN_IN ): void {
		if ( EmailCode::PURPOSE_SIGN_IN !== $purpose || null === self::$resolve || (int) $user_id <= 0 ) {
			return;
		}

		$resolve = self::$resolve;
		$user_id = (int) $user_id;
		$ip      = LoginEventFacts::request_ip();
		$at      = time();
		DeferredDispatch::after_response(
			static function () use ( $resolve, $user_id, $ip, $at ): void {
				$notice = $resolve( self::class );
				if ( $notice instanceof self ) {
					$notice->send( $user_id, $ip, $at );
				}
			}
		);
	}

	/**
	 * Mail the account holder; an account deleted since, or one without a valid address, is skipped.
	 */
	public function send( int $user_id, string $ip, int $at ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! (bool) is_email( (string) $user->user_email ) ) {
			return false;
		}

		return $this->mail->send_template(
			$user,
			(string) $user->user_email,
			'two-factor-locked',
			static function () use ( $user, $ip, $at ): array {
				return array(
					'site'        => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					'time'        => ReportFormat::datetime( $at ),
					'ip'          => $ip,
					'site_url'    => self::on_saved_host( 'site_url', (string) home_url( '/' ) ),
					'profile_url' => self::on_saved_host( 'profile_url', (string) get_dashboard_url( $user->ID, 'profile.php' ) ),
				);
			},
			'two_factor_locked'
		);
	}

	/**
	 * The URL when its host is one of the site's saved hosts and it is not ambiguous, otherwise '' and a warning (the
	 * model is in the class comment).
	 *
	 * @param string $link Which link of the email the URL is, for the log.
	 */
	private static function on_saved_host( string $link, string $url ): string {
		$host = OriginAuth::normalize_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' !== $host && in_array( $host, OriginAuth::site_hosts(), true )
			&& false === strpos( $url, '@' ) && false === strpos( $url, '\\' ) ) {
			return $url;
		}

		Logger::log_warning(
			'[two-factor] locked notice: a link was left out, its host is not a saved host or the URL is ambiguous',
			array(
				'kind'   => $link,
				'domain' => $host,
			)
		);

		return '';
	}
}
