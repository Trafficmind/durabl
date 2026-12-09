<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\MessageQueue;
use Durabl\Plugin\Notifications\QueuedMessage;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Service\IpLocationService;
use Durabl\Plugin\Service\LoginLockoutsService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * "Unlock your access": a locked-out administrator lifts the {@see LoginLimiter} lockout
 * on their own address through a link mailed to them, on `wp-login.php?action=durabl_unlock`.
 *
 * - **Administrators only** (`Scope::capability( Scope::NETWORK )`: `manage_options` on a
 *   single site, a super administrator on a network, where the lockout is network-wide).
 *   The lockout is per address, not per account, so proof of any mailbox would lift it
 *   for every account: an attacker with an account of their own would unlock their address
 *   and guess on. An administrator's mailbox already resets that administrator's password.
 *   Unlocking every address or pausing the protection is left to the admin screen.
 * - **Bound to the lock it was requested for.** The token records the lock's subject
 *   ({@see LoginLimiter::subject_hash()}), and only a request whose own subject matches it
 *   lifts it — the same address (an IPv6 /64), and behind a shared IP the same account.
 *   A link opened elsewhere is refused and not spent, so an administrator opening a link an
 *   attacker requested in their name unlocks nothing.
 * - **Single-use, 30 minutes**, stored only as `wp_hash()` in a site transient, at most
 *   {@see self::MAX_LIVE_TOKENS} per account. Opening the link spends nothing — mail
 *   scanners fetch links — the Unlock button posts it, and the spend is the check: a
 *   delete that removed nothing lost to a concurrent one.
 * - **One answer to every request**, account or not, administrator or not, locked or not:
 *   the request only queues the email ({@see MessageQueue}, at most {@see self::MAIL_LIMIT}
 *   per account in {@see self::MAIL_WINDOW}), and the background sender mints the token and
 *   mails the link through {@see AccountMail} in the account's locale. Mailing from the
 *   request, even after the response, would let a locked-out client time which logins are
 *   administrators wherever the server cannot complete a response early (mod_php, CGI).
 *   The time is not equal, and that is accepted: a locked-out administrator's request also
 *   takes the mail lock, writes the budget and the queue row and wakes the sender, which
 *   any other request skips — a few storage writes, like the reset form's key write. So is
 *   the sender's own time: woken for now, it runs inside the next request to `wp-cron.php`
 *   (with `ALTERNATE_WP_CRON`, any request), and where that response cannot be completed
 *   early the SMTP time still tells a client asking for it right after which logins are
 *   administrators, each probe spending one of that administrator's emails.
 */
class LockoutUnlock {

	public const ACTION = 'durabl_unlock';

	public const FIELD_LOGIN = 'user_login';

	/** Not `key`: `wp-login.php` turns any request carrying `?key=` into a password reset. */
	public const FIELD_KEY = 'unlock_key';

	public const LINK_TTL = 30 * MINUTE_IN_SECONDS;

	public const MAIL_LIMIT = 3;

	public const MAIL_WINDOW = 15 * MINUTE_IN_SECONDS;

	public const MAX_LIVE_TOKENS = 5;

	/** User meta: the hashes of the account's live tokens, oldest first. */
	public const META_TOKENS = DURABL_PREFIX . 'lockout_unlock_tokens';

	public const TOKEN_TRANSIENT_PREFIX = DURABL_PREFIX . 'unlock_key_';

	public const BUDGET_TRANSIENT_PREFIX = DURABL_PREFIX . 'unlock_mail_';

	/** Seconds to wait for the per-account mail lock before queueing nothing. */
	private const LOCK_TIMEOUT = 2;

	/** @var MessageQueue */
	private $queue;

	/** @var LoginLockoutsService */
	private $lockouts;

	public function __construct( MessageQueue $queue, LoginLockoutsService $lockouts ) {
		$this->queue    = $queue;
		$this->lockouts = $lockouts;
	}

	/**
	 * Hook the `wp-login.php` action; the instance is resolved only when it is requested.
	 *
	 * @param callable(): self $resolve
	 */
	public static function register_hooks( callable $resolve ): void {
		add_action(
			'login_form_' . self::ACTION,
			static function () use ( $resolve ): void {
				$resolve()->handle();
			}
		);
	}

	/** The request form, where the lockout message links to. */
	public static function request_url(): string {
		return add_query_arg( 'action', self::ACTION, wp_login_url() );
	}

	/**
	 * `login_form_durabl_unlock`: the request form, the request, the page the link opens
	 * and its Unlock button. Always ends the request.
	 */
	public function handle(): void {
		if ( ! LoginLimiter::is_enabled() ) {
			wp_safe_redirect( wp_login_url() );
			exit;
		}

		nocache_headers();
		if ( ! headers_sent() ) {
			// The page the link opens carries the token in its URL.
			header( 'Referrer-Policy: no-referrer' );
		}

		$post = 'POST' === strtoupper( Request::instance()->get_method() );

		// phpcs:disable WordPress.Security.NonceVerification -- signed out by definition; the token is its own proof, and a request only ever mails an administrator.
		if ( $post && isset( $_POST[ self::FIELD_KEY ] ) ) {
			$this->redeem( self::token_from( is_string( $_POST[ self::FIELD_KEY ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_KEY ] ) ) : '' ) );
		} elseif ( isset( $_GET[ self::FIELD_KEY ] ) ) {
			$this->confirm( self::token_from( is_string( $_GET[ self::FIELD_KEY ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::FIELD_KEY ] ) ) : '' ) );
		} elseif ( $post ) {
			$login = isset( $_POST[ self::FIELD_LOGIN ] ) && is_string( $_POST[ self::FIELD_LOGIN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_LOGIN ] ) ) : '';
			$this->request( $login );
			wp_safe_redirect( add_query_arg( 'sent', '1', self::request_url() ) );
			exit;
		} else {
			$this->request_form( isset( $_GET['sent'] ) );
		}
		// phpcs:enable

		exit;
	}

	/**
	 * Mail the link a queued request asked for, from the background sender. The token is
	 * minted only now, so no queued row ever holds a link. The city of the requesting address is
	 * looked up here too, never in the request that asked.
	 *
	 * @param array<string, mixed> $payload
	 * @return string One of the {@see QueuedMessage} results.
	 */
	public static function deliver( int $user_id, array $payload, AccountMail $mail, ?IpLocationService $locations = null ): string {
		$request = self::queued_request( $payload );
		$user    = get_userdata( $user_id );
		if ( null === $request || ! $user instanceof \WP_User ) {
			return QueuedMessage::OBSOLETE;
		}

		if ( ! self::administers( $user ) ) {
			Logger::log_warning( '[login-limit] unlock email not sent: the account no longer administers the site', array( 'user_id' => $user_id ) );
			return QueuedMessage::OBSOLETE;
		}

		$email = (string) $user->user_email;
		if ( ! (bool) is_email( $email ) ) {
			return QueuedMessage::OBSOLETE;
		}

		// However late the sender runs, the link lives LINK_TTL from mint(): only an ended
		// lock makes the request moot. A lock is never extended, so a subject locked past the
		// request's `until` holds a later lock, which gets a request of its own.
		if ( $request['until'] <= time() || LoginLimiter::remaining_for_subject( $request['subject'] ) < 1 ) {
			Logger::log_warning( '[login-limit] unlock email not sent: the lockout has ended', array( 'user_id' => $user_id ) );
			return QueuedMessage::OBSOLETE;
		}

		// wp-config.php often builds WP_SITEURL from the Host a client sent, and the login URL
		// follows it: a link is mailed only on a host the site has saved.
		$login_url = wp_login_url();
		$site_host = (string) wp_parse_url( $login_url, PHP_URL_HOST );
		$host      = OriginAuth::normalize_host( $site_host );
		if ( ! OriginAuth::url_has_saved_host( $login_url ) ) {
			Logger::log_warning( '[login-limit] unlock email not sent: the login URL is not on a saved host', array( 'domain' => $host ) );
			return QueuedMessage::OBSOLETE;
		}

		$link = add_query_arg(
			array(
				'action'        => self::ACTION,
				self::FIELD_KEY => self::mint( $user_id, $request['subject'] ),
			),
			$login_url
		);

		$place = self::place( $request, $locations );
		$sent  = $mail->send_template(
			$user,
			$email,
			'unlock-access',
			static function () use ( $request, $link, $site_host, $place ): array {
				return self::message( $request, $link, $site_host, $place );
			},
			'lockout_unlock'
		);

		return $sent ? QueuedMessage::SENT : QueuedMessage::FAILED;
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
	 * Queue the link when `$login` names an administrator whose sign-in from this request's
	 * address is locked. Says nothing either way: the visitor gets one answer.
	 */
	private function request( string $login ): void {
		$user = self::account( $login );
		if ( null === $user || ! self::administers( $user ) ) {
			return;
		}

		$email = (string) $user->user_email;
		if ( ! (bool) is_email( $email ) ) {
			return;
		}

		$lock = LoginLimiter::current_lock( (string) $user->user_login );
		if ( null === $lock ) {
			return;
		}

		$user_id = (int) $user->ID;
		$request = Request::instance();
		$payload = array(
			'subject' => $lock['subject'],
			'reason'  => $lock['reason'],
			'until'   => $lock['until'],
			'ip'      => $request->get_ip(),
			'country' => $request->get_country(),
			'at'      => time(),
		);

		$enqueue = function () use ( $user_id, $payload ): bool {
			return self::take_from_budget( $user_id ) && $this->queue->enqueue( LockoutUnlockMessage::KIND, $user_id, $payload );
		};

		// Held for the whole wait is what a flood on one account looks like: nothing is
		// queued. A database without advisory locks answers no lock at all: queue unserialised.
		$attempt = NamedLock::attempt_network( 'unlock_mail_' . $user_id, self::LOCK_TIMEOUT, $enqueue );
		$queued  = $attempt->unsupported() ? $enqueue() : true === $attempt->result();

		if ( $queued ) {
			$this->queue->wake();
		}
	}

	/** The page the link opens: the Unlock button, or why the link cannot unlock. */
	private function confirm( string $token ): void {
		$check = self::check( $token );
		if ( $check instanceof \WP_Error ) {
			$this->result_screen( $check );
			return;
		}

		$lock = LoginLimiter::current_lock( $check['login'] );
		if ( null === $lock ) {
			$this->result_screen( null, __( 'Sign-in from your network address is no longer blocked. You can sign in now.', 'durabl' ) );
			return;
		}

		login_header( __( 'Unlock your access', 'durabl' ) );
		?>
		<form name="<?php echo esc_attr( self::ACTION ); ?>" id="lostpasswordform" action="<?php echo esc_url( self::request_url() ); ?>" method="post">
			<p>
				<?php
				printf(
					/* translators: 1: the visitor's IP address, 2: the date and time the lockout ends. */
					esc_html__( 'Sign-in from your network address %1$s is blocked until %2$s.', 'durabl' ),
					'<strong>' . esc_html( Request::instance()->get_ip() ) . '</strong>',
					esc_html( (string) Time::date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $lock['until'] ) )
				);
				?>
			</p>
			<p><?php esc_html_e( 'Select Unlock to allow sign-in from this address again. Other blocked addresses stay blocked.', 'durabl' ); ?></p>
			<input type="hidden" name="<?php echo esc_attr( self::FIELD_KEY ); ?>" value="<?php echo esc_attr( $token ); ?>" />
			<p class="submit">
				<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Unlock', 'durabl' ); ?>" />
			</p>
		</form>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Back to sign in', 'durabl' ); ?></a></p>
		<?php
		login_footer();
	}

	/** The Unlock button: spend the token and lift the lock it was requested for. */
	private function redeem( string $token ): void {
		$check = self::check( $token );
		if ( $check instanceof \WP_Error ) {
			$this->result_screen( $check );
			return;
		}

		if ( ! self::consume( $token ) ) {
			$this->result_screen( self::invalid_link() );
			return;
		}

		$lifted = $this->lockouts->unlock( $check['subject'] );

		Logger::log_warning(
			'[login-limit] lockout lifted from an emailed link',
			array(
				'user_id' => $check['user_id'],
				'source'  => 'email_link',
			)
		);

		$this->result_screen(
			null,
			true === $lifted
				? __( 'Sign-in from your network address is unlocked. You can sign in now.', 'durabl' )
				: __( 'Sign-in from your network address is no longer blocked. You can sign in now.', 'durabl' )
		);
	}

	/**
	 * Whether `$token` may lift a lock from this request: live, minted for an account that
	 * still administers the site, and requested for the lock this request answers to.
	 * Read-only.
	 *
	 * @return array{user_id: int, subject: string, created_at: int, login: string}|\WP_Error
	 */
	private static function check( string $token ) {
		$state = self::state( $token );
		if ( null === $state ) {
			return self::invalid_link();
		}

		$user = get_userdata( $state['user_id'] );
		if ( ! $user instanceof \WP_User || ! self::administers( $user ) ) {
			return self::invalid_link();
		}

		$subject = LoginLimiter::request_subject( (string) $user->user_login );
		if ( null === $subject || ! hash_equals( $state['subject'], $subject ) ) {
			return new \WP_Error(
				'durabl_unlock_other_network',
				__( 'Open this link on the device and network you were blocked on. It unlocks sign-in only for the network address the request came from.', 'durabl' )
			);
		}

		$state['login'] = (string) $user->user_login;

		return $state;
	}

	private static function invalid_link(): \WP_Error {
		return new \WP_Error(
			'durabl_unlock_link_invalid',
			__( 'This unlock link is invalid, has expired or has already been used.', 'durabl' )
		);
	}

	/** The request form, or after a request the one answer every request gets. */
	private function request_form( bool $sent ): void {
		if ( $sent ) {
			$message = sprintf(
				/* translators: %d: minutes the link stays valid. */
				__( 'If that account administers this site and sign-in from your network address is blocked, an unlock link is on its way to its email address. The link works once, for %d minutes, and only from the network you are on now.', 'durabl' ),
				intdiv( self::LINK_TTL, MINUTE_IN_SECONDS )
			);
		} else {
			$message = __( 'If you administer this site and sign-in from your network address is blocked, enter your username or email address. We will email you a link that unlocks sign-in from this address.', 'durabl' );
		}

		login_header( __( 'Unlock your access', 'durabl' ), '<p class="message">' . esc_html( $message ) . '</p>' );
		if ( ! $sent ) :
			?>
			<form name="<?php echo esc_attr( self::ACTION ); ?>" id="lostpasswordform" action="<?php echo esc_url( self::request_url() ); ?>" method="post">
				<p>
					<label for="<?php echo esc_attr( self::FIELD_LOGIN ); ?>"><?php esc_html_e( 'Username or Email Address', 'durabl' ); ?></label>
					<input type="text" name="<?php echo esc_attr( self::FIELD_LOGIN ); ?>" id="<?php echo esc_attr( self::FIELD_LOGIN ); ?>" class="input" value="" size="20" autocapitalize="off" autocomplete="username" required />
				</p>
				<p class="submit">
					<input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Email me an unlock link', 'durabl' ); ?>" />
				</p>
			</form>
			<?php
		endif;
		?>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Back to sign in', 'durabl' ); ?></a></p>
		<?php
		login_footer( $sent ? '' : self::FIELD_LOGIN );
	}

	/** The outcome of the link: an error, or the success message, and the way back. */
	private function result_screen( ?\WP_Error $error, string $message = '' ): void {
		login_header(
			__( 'Unlock your access', 'durabl' ),
			'' !== $message ? '<p class="message">' . esc_html( $message ) . '</p>' : '',
			$error
		);
		?>
		<p id="nav">
			<a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Sign in', 'durabl' ); ?></a>
			<?php if ( null !== $error ) : ?>
				| <a href="<?php echo esc_url( self::request_url() ); ?>"><?php esc_html_e( 'Request a new link', 'durabl' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
		login_footer();
	}

	/** The account `$login` names by login, then by email the way core's sign-in resolves it. */
	private static function account( string $login ): ?\WP_User {
		$login = trim( $login );
		if ( '' === $login ) {
			return null;
		}

		$user = get_user_by( 'login', sanitize_user( $login ) );
		if ( ! $user instanceof \WP_User && false !== strpos( $login, '@' ) ) {
			$user = get_user_by( 'email', sanitize_email( $login ) );
		}

		return $user instanceof \WP_User ? $user : null;
	}

	/** Whoever may lift any lockout on the admin screen; the lockout is network-wide. */
	private static function administers( \WP_User $user ): bool {
		return user_can( $user, Scope::capability( Scope::NETWORK ) );
	}

	/**
	 * Take one mail from the account's budget: at most {@see self::MAIL_LIMIT} in any
	 * {@see self::MAIL_WINDOW}. Called under the account's mail lock.
	 */
	private static function take_from_budget( int $user_id ): bool {
		$key = self::BUDGET_TRANSIENT_PREFIX . $user_id;

		NetworkOptions::forget_site_transient( $key );
		$stored = get_site_transient( $key );
		$now    = time();
		$sent   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $at ) {
			if ( is_int( $at ) && $at > $now - self::MAIL_WINDOW && $at <= $now ) {
				$sent[] = $at;
			}
		}

		if ( count( $sent ) >= self::MAIL_LIMIT ) {
			return false;
		}

		$sent[] = $now;
		set_site_transient( $key, $sent, self::MAIL_WINDOW );

		return true;
	}

	/** Store a new token for `$user_id` and the lock `$subject`. Called from the one background sender at a time. */
	private static function mint( int $user_id, string $subject ): string {
		$token = bin2hex( random_bytes( 32 ) );
		$hash  = self::hash( $token );

		set_site_transient(
			self::TOKEN_TRANSIENT_PREFIX . $hash,
			array(
				'user_id'    => $user_id,
				'subject'    => $subject,
				'created_at' => time(),
			),
			self::LINK_TTL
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
	 * Spend `$token`.
	 *
	 * @return bool Whether this call removed it; `false` when it was malformed, unknown,
	 *              expired or already spent.
	 */
	private static function consume( string $token ): bool {
		$state = self::state( $token );
		if ( null === $state ) {
			return false;
		}

		$hash    = self::hash( $token );
		$removed = delete_site_transient( self::TOKEN_TRANSIENT_PREFIX . $hash );
		self::store_hashes( $state['user_id'], array_values( array_diff( self::hashes( $state['user_id'] ), array( $hash ) ) ) );

		return $removed;
	}

	/**
	 * The live state of a token, `null` when it is malformed, unknown or expired.
	 *
	 * @return array{user_id: int, subject: string, created_at: int}|null
	 */
	private static function state( string $token ): ?array {
		if ( ! self::well_formed( $token ) ) {
			return null;
		}

		$key = self::TOKEN_TRANSIENT_PREFIX . self::hash( $token );
		NetworkOptions::forget_site_transient( $key );
		$state = get_site_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['user_id'], $state['subject'], $state['created_at'] ) || ! is_string( $state['subject'] ) ) {
			return null;
		}

		if ( (int) $state['created_at'] + self::LINK_TTL < time() ) {
			return null;
		}

		return array(
			'user_id'    => (int) $state['user_id'],
			'subject'    => $state['subject'],
			'created_at' => (int) $state['created_at'],
		);
	}

	/**
	 * A queued payload with its types checked, `null` when it does not name a lock.
	 *
	 * @param array<string, mixed> $payload
	 * @return array{subject: string, reason: string, until: int, ip: string, country: string, at: int}|null
	 */
	private static function queued_request( array $payload ): ?array {
		if ( ! isset( $payload['subject'], $payload['until'], $payload['at'] ) || ! is_string( $payload['subject'] ) ) {
			return null;
		}

		return array(
			'subject' => $payload['subject'],
			'reason'  => isset( $payload['reason'] ) && is_string( $payload['reason'] ) ? $payload['reason'] : '',
			'until'   => (int) $payload['until'],
			'ip'      => isset( $payload['ip'] ) && is_string( $payload['ip'] ) ? $payload['ip'] : '',
			'country' => isset( $payload['country'] ) && is_string( $payload['country'] ) ? $payload['country'] : '',
			'at'      => (int) $payload['at'],
		);
	}

	/**
	 * The city and region of the requesting address when the lookup found them in the request's
	 * country, else null.
	 *
	 * @param array{subject: string, reason: string, until: int, ip: string, country: string, at: int} $request
	 * @return array{city: string, region: string}|null
	 */
	private static function place( array $request, ?IpLocationService $locations ): ?array {
		$country = strtoupper( $request['country'] );
		if ( null === $locations || '' === $request['ip'] || 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return null;
		}

		try {
			$location = $locations->locate( array( $request['ip'] ) )[ IpUtil::normalize( $request['ip'] ) ] ?? null;
		} catch ( \Throwable $throwable ) {
			return null;
		}

		return null !== $location && $location['country'] === $country
			? array(
				'city'   => $location['city'],
				'region' => $location['region'],
			)
			: null;
	}

	/**
	 * Data for the unlock-access template, built in the account's locale.
	 *
	 * @param array{subject: string, reason: string, until: int, ip: string, country: string, at: int} $payload
	 * @param array{city: string, region: string}|null                                                 $place
	 * @return array<string,string|int>
	 */
	private static function message( array $payload, string $link, string $site_host, ?array $place = null ): array {
		$country  = strtoupper( $payload['country'] );
		$country  = 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
		$location = ReportFormat::country( $country, get_locale() );
		if ( null !== $place ) {
			$location = ReportFormat::place( $location, $place['city'], $place['region'] );
		}

		return array(
			'site'            => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_host'       => $site_host,
			'requested_at'    => ReportFormat::datetime( $payload['at'] ),
			'ip'              => '' !== $payload['ip'] ? $payload['ip'] : __( 'unknown', 'durabl' ),
			'country_code'    => $country,
			'location'        => $location,
			'reason'          => self::reason_label( $payload['reason'] ),
			'locked_until'    => ReportFormat::datetime( $payload['until'] ),
			'expires_minutes' => intdiv( self::LINK_TTL, MINUTE_IN_SECONDS ),
			'unlock_url'      => $link,
			// "Additional recovery options": the admin pages where every lockout is lifted and the
			// protection is changed, each '' (its row left out) off a saved host.
			'unlock_all_url'  => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'pause_url'       => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'settings' ),
		);
	}

	/** The words for a `LoginLimiter::REASON_*`, the labels Login Security → Activity shows. */
	private static function reason_label( string $reason ): string {
		switch ( $reason ) {
			case LoginLimiter::REASON_FAILURES:
				return __( 'Too many failed sign-ins', 'durabl' );
			case LoginLimiter::REASON_RESETS:
				return __( 'Too many password reset requests', 'durabl' );
			case LoginLimiter::REASON_UNKNOWN_USERNAME:
				return __( 'Unknown or blocked username', 'durabl' );
			case LoginLimiter::REASON_SHARED_BRUTEFORCE:
				return __( 'Shared brute-force intelligence', 'durabl' );
			default:
				return __( 'Other sign-in protection', 'durabl' );
		}
	}

	/** The token as submitted, `''` when it is not well formed. */
	private static function token_from( string $token ): string {
		return self::well_formed( $token ) ? $token : '';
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
