<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * The way past a failed check on sign-in: proof of the account's mailbox.
 *
 * A reCAPTCHA v3 check has no puzzle to fall back on, so a sign-in it does not pass is refused
 * and, when core accepted the credentials, that account's own `user_email` is sent a
 * one-time link after the response ({@see RecaptchaForms::send_queued_link()}). The link
 * lands on the form the attempt came from — `wp-login.php`, or My Account for a shop
 * sign-in ({@see \Durabl\Plugin\LoginSecurity\WooCommerce\ShopRecaptcha}); the next sign-in that core authenticates as **that** account
 * and that carries it skips the check. A bot holding stolen credentials does not hold the
 * mailbox.
 *
 * - **Single-use, bound to one account, short-lived.** A token is stored only as its
 *   `wp_hash()` in a site transient that expires after {@see self::EMAIL_LINK_TTL}; an
 *   account keeps at most {@see self::MAX_LIVE_TOKENS}, the oldest evicted first. It is
 *   spent once the credentials are accepted, never on validation, so a mistyped password
 *   does not burn the link. The spend is the check: a sign-in whose delete removes
 *   nothing lost the race to a concurrent one and is refused.
 * - **A mail budget per account** ({@see self::MAIL_BUDGET}, one more every
 *   {@see self::MAIL_REFILL_SECONDS}), taken together with the mint under one network
 *   lock: without it the login form is a way to flood someone's inbox. Past the budget
 *   nothing is sent and the visitor is told exactly what they are told otherwise.
 * - **Per-account mail stops at the transport** (`Notifications/CLAUDE.md`): the shared
 *   HTML template to one account holder, in their locale, through {@see AccountMail},
 *   never the resolver.
 */
class RecaptchaEmailVerification {

	/** Query argument of the link, and name of the field that carries it back. */
	public const QUERY_ARG = 'tm_rc_verify';

	public const EMAIL_LINK_TTL = 15 * MINUTE_IN_SECONDS;

	public const MAX_LIVE_TOKENS = 5;

	public const MAIL_BUDGET = 3;

	public const MAIL_REFILL_SECONDS = 15 * MINUTE_IN_SECONDS;

	/** User meta: the hashes of the account's live tokens, oldest first. */
	public const META_TOKENS = DURABL_PREFIX . 'recaptcha_tokens';

	public const TOKEN_TRANSIENT_PREFIX = DURABL_PREFIX . 'rc_verify_';

	public const BUDGET_TRANSIENT_PREFIX = DURABL_PREFIX . 'rc_mail_';

	/** Seconds to wait for the per-account mail lock before sending nothing. */
	private const LOCK_TIMEOUT = 2;

	/** @var AccountMail */
	private $mail;

	/** The token this request validated, spent once the sign-in is accepted.
	 *
	 * @var string|null */
	private static $pending;

	public function __construct( AccountMail $mail ) {
		$this->mail = $mail;
	}

	/**
	 * The link token this request carries, `''` when there is none.
	 */
	public static function posted_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the token is its own proof; wp-login.php's form carries no nonce.
		$token = isset( $_POST[ self::QUERY_ARG ] ) && is_string( $_POST[ self::QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::QUERY_ARG ] ) ) : '';

		return self::well_formed( $token ) ? $token : '';
	}

	/**
	 * Whether `$token` is a live link token minted for `$user_id`. A match is remembered
	 * so the sign-in it lets through spends it.
	 */
	public static function accepts( string $token, int $user_id ): bool {
		$state = self::state( $token );
		if ( null === $state || $state['user_id'] !== $user_id || $user_id < 1 ) {
			return false;
		}

		self::$pending = $token;

		return true;
	}

	/**
	 * `wp_login`: spend the token this request validated. The action callback; the result
	 * of {@see self::consume_pending()} matters only to {@see self::consume_on_success()}.
	 */
	public static function on_login(): void {
		self::consume_pending();
	}

	/**
	 * Spend the token this request validated.
	 *
	 * @return bool Whether no token was pending or this request spent it.
	 */
	public static function consume_pending(): bool {
		if ( null === self::$pending ) {
			return true;
		}

		$token         = self::$pending;
		self::$pending = null;

		return self::consume( $token );
	}

	/**
	 * `authenticate`, late: spend it as soon as the credentials are accepted, so an account
	 * with a second factor spends it before the code step, whose `wp_login` fires in a
	 * later request. A link a concurrent sign-in spent first refuses this one.
	 *
	 * @param mixed $user
	 * @return mixed The same value, or the refusal when the link was already spent.
	 */
	public static function consume_on_success( $user ) {
		if ( $user instanceof \WP_User && ! self::consume_pending() ) {
			return RecaptchaForms::verify_error();
		}

		return $user;
	}

	/**
	 * Spend `$token`.
	 *
	 * @return bool Whether this call removed it; `false` when it was malformed, unknown,
	 *              expired or already spent.
	 */
	public static function consume( string $token ): bool {
		if ( ! self::well_formed( $token ) ) {
			return false;
		}

		$hash    = self::hash( $token );
		$state   = self::state( $token );
		$removed = delete_site_transient( self::TOKEN_TRANSIENT_PREFIX . $hash );

		if ( null !== $state ) {
			$hashes = array_values( array_diff( self::hashes( $state['user_id'] ), array( $hash ) ) );
			self::store_hashes( $state['user_id'], $hashes );
		}

		return $removed && null !== $state;
	}

	/**
	 * Mail `$user` a link, when the account's budget allows one.
	 *
	 * @param string $landing_url The sign-in form the link opens; `''` is `wp_login_url()`.
	 * @return bool Whether a mail was handed to the transport.
	 */
	public function send_link( \WP_User $user, string $landing_url = '' ): bool {
		$address = (string) $user->user_email;
		if ( '' === $address || ! (bool) is_email( $address ) ) {
			return false;
		}

		// wp-config.php may build the login URL from the request's Host: a token is mailed only on a saved host.
		$landing_url = '' !== $landing_url ? $landing_url : wp_login_url();
		if ( ! OriginAuth::url_has_saved_host( $landing_url ) ) {
			Logger::log_warning( '[recaptcha] confirmation email not sent: the sign-in URL is not on a saved host', array( 'domain' => OriginAuth::normalize_host( (string) wp_parse_url( $landing_url, PHP_URL_HOST ) ) ) );
			return false;
		}

		$user_id = (int) $user->ID;

		// The budget and the token list are rewritten under one lock. No lock, no mail:
		// contention on one account's mail is what a flood looks like.
		$token = NamedLock::with_network(
			'rc_mail_' . $user_id,
			self::LOCK_TIMEOUT,
			static function () use ( $user_id ): ?string {
				return self::take_from_budget( $user_id ) ? self::mint( $user_id ) : null;
			}
		);
		if ( ! is_string( $token ) ) {
			return false;
		}

		$link = add_query_arg( self::QUERY_ARG, $token, $landing_url );

		return $this->mail->send_template(
			$user,
			$address,
			'recaptcha-confirmation',
			function () use ( $user, $link ): array {
				return $this->message( $user, $link );
			},
			'recaptcha_link'
		);
	}

	/**
	 * `wp_login_errors`: say what became of the link the visitor arrived with.
	 *
	 * @param mixed $errors
	 * @return mixed
	 */
	public static function landing_notice( $errors ) {
		$live = $errors instanceof \WP_Error ? self::landing_link_live() : null;
		if ( null === $live ) {
			return $errors;
		}

		if ( $live ) {
			$errors->add( 'durabl_recaptcha_verified', self::verified_message(), 'message' );
		} else {
			$errors->add( 'durabl_recaptcha_link_invalid', self::invalid_link_message() );
		}

		return $errors;
	}

	/**
	 * Whether the link the visitor arrived with is live: `null` when the request carries
	 * none or is a form submission, otherwise whether its token is still valid. Read-only.
	 */
	public static function landing_link_live(): ?bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only check of the link's own token.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) || ! is_string( $_GET[ self::QUERY_ARG ] ) || 'POST' === RecaptchaForms::request_method() ) {
			return null;
		}

		$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) );
		// phpcs:enable

		return null !== self::state( $token );
	}

	/** The landing's message for a live link. */
	public static function verified_message(): string {
		return __( 'Email verified. Sign in to continue.', 'durabl' );
	}

	/** The landing's message for a link that is malformed, spent or expired. */
	public static function invalid_link_message(): string {
		return __( 'This verification link is invalid or has expired. Sign in again to get a new one.', 'durabl' );
	}

	/**
	 * The link token for the form's hidden field: the landing URL's, else the one posted
	 * with the sign-in the form is shown again for; `''` when neither is well formed.
	 */
	public static function landing_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- echoed back into the form only after a format check.
		$token = isset( $_GET[ self::QUERY_ARG ] ) && is_string( $_GET[ self::QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) : '';

		return self::well_formed( $token ) ? $token : self::posted_token();
	}

	/**
	 * Drop every token and the mail budget of an account: on its deletion, and with its
	 * personal data.
	 *
	 * @return bool Whether anything was stored for the account.
	 */
	public static function forget_user( int $user_id ): bool {
		if ( $user_id < 1 ) {
			return false;
		}

		$removed = false;
		foreach ( self::hashes( $user_id ) as $hash ) {
			$removed = delete_site_transient( self::TOKEN_TRANSIENT_PREFIX . $hash ) || $removed;
		}
		$removed = delete_user_meta( $user_id, self::META_TOKENS ) || $removed;

		return delete_site_transient( self::BUDGET_TRANSIENT_PREFIX . $user_id ) || $removed;
	}

	/**
	 * Store a new token for `$user_id`. Called under the account's mail lock.
	 */
	private static function mint( int $user_id ): string {
		$token = bin2hex( random_bytes( 32 ) );
		$hash  = self::hash( $token );

		set_site_transient(
			self::TOKEN_TRANSIENT_PREFIX . $hash,
			array(
				'user_id'    => $user_id,
				'created_at' => time(),
			),
			self::EMAIL_LINK_TTL
		);

		// Another request may have rewritten the list since this one cached it.
		wp_cache_delete( $user_id, 'user_meta' );
		$hashes   = self::hashes( $user_id );
		$hashes[] = $hash;
		foreach ( array_splice( $hashes, 0, max( 0, count( $hashes ) - self::MAX_LIVE_TOKENS ) ) as $evicted ) {
			delete_site_transient( self::TOKEN_TRANSIENT_PREFIX . $evicted );
		}
		self::store_hashes( $user_id, $hashes );

		return $token;
	}

	/**
	 * Spend one mail from the account's budget, refilled continuously. Called under the
	 * account's mail lock.
	 */
	private static function take_from_budget( int $user_id ): bool {
		$key = self::BUDGET_TRANSIENT_PREFIX . $user_id;

		NetworkOptions::forget_site_transient( $key );
		$state  = get_site_transient( $key );
		$now    = time();
		$tokens = is_array( $state ) && isset( $state['tokens'], $state['at'] ) ? (float) $state['tokens'] : (float) self::MAIL_BUDGET;
		$since  = is_array( $state ) && isset( $state['at'] ) ? max( 0, $now - (int) $state['at'] ) : 0;
		$tokens = min( (float) self::MAIL_BUDGET, $tokens + $since / self::MAIL_REFILL_SECONDS );

		if ( $tokens < 1.0 ) {
			return false;
		}

		set_site_transient(
			$key,
			array(
				'tokens' => $tokens - 1.0,
				'at'     => $now,
			),
			self::MAIL_BUDGET * self::MAIL_REFILL_SECONDS
		);

		return true;
	}

	/**
	 * Data for the recaptcha-confirmation template, built in the account's locale.
	 *
	 * @return array<string,string>
	 */
	private function message( \WP_User $user, string $link ): array {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$ip   = Request::instance()->get_ip();

		return array(
			'site'             => $site,
			'time'             => ReportFormat::datetime( time() ),
			'ip'               => '' !== $ip ? $ip : __( 'unknown', 'durabl' ),
			'confirmation_url' => $link,
			'expires'          => sprintf(
				/* translators: %d: minutes the link stays valid. */
				__( 'The link expires in %d minutes and works only once.', 'durabl' ),
				intdiv( self::EMAIL_LINK_TTL, MINUTE_IN_SECONDS )
			),
		);
	}

	/**
	 * The live state of a token, `null` when it is malformed, unknown or expired.
	 *
	 * @return array{user_id: int, created_at: int}|null
	 */
	private static function state( string $token ): ?array {
		if ( ! self::well_formed( $token ) ) {
			return null;
		}

		$state = get_site_transient( self::TOKEN_TRANSIENT_PREFIX . self::hash( $token ) );
		if ( ! is_array( $state ) || ! isset( $state['user_id'], $state['created_at'] ) ) {
			return null;
		}

		if ( (int) $state['created_at'] + self::EMAIL_LINK_TTL < time() ) {
			return null;
		}

		return array(
			'user_id'    => (int) $state['user_id'],
			'created_at' => (int) $state['created_at'],
		);
	}

	/**
	 * The hashes of the account's live tokens, oldest first.
	 *
	 * @return string[]
	 */
	private static function hashes( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_TOKENS, true );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();
	}

	/**
	 * Store the account's token hashes; an empty list removes the meta row.
	 *
	 * @param string[] $hashes
	 */
	private static function store_hashes( int $user_id, array $hashes ): void {
		if ( array() === $hashes ) {
			delete_user_meta( $user_id, self::META_TOKENS );
			return;
		}

		update_user_meta( $user_id, self::META_TOKENS, $hashes );
	}

	private static function hash( string $token ): string {
		return wp_hash( $token );
	}

	private static function well_formed( string $token ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}$/', $token );
	}
}
