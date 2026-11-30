<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\RecaptchaStatsService;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that decides a protected submission. {@see RecaptchaForms} decides
 * *whether* a request is a protected submission and turns the verdict into its hook's
 * error; everything in between is here.
 *
 * **Fail-closed.** A score below the threshold, a missing or refused token, and a check
 * that could not be made at all are decided alike: sign-in falls back to email
 * verification ({@see RecaptchaEmailVerification}), registration is refused. The first
 * two the client controls entirely, so letting them through would make the feature
 * optional for whoever skips the script. Only `error` is a real fail-open question, and
 * closed costs a real user nothing on sign-in, since the mailbox still lets them in.
 * Test mode lets everything through: a scored submission still reaches the histogram,
 * and nothing is written to Live Traffic.
 *
 * **Exempt, and never sent to Google:** API requests (XML-RPC, REST — which is how a
 * passkey signs in — GraphQL, `determine_current_user`), WP-CLI, cron, an application
 * password core accepted, an IP allowlisted on Access Rules, an address on Login
 * Security's trusted list ({@see GeneralPolicy::request_trusted()} — so no score reaches
 * the histogram and the email fallback is never offered), a client the login limit has
 * locked out (it is refused at priority 99 anyway), and whatever the
 * `durabl_recaptcha_required` filter answers `false` for.
 *
 * Repeated `error` outcomes — a revoked secret, outbound traffic to Google blocked — are
 * counted network-wide; a burst is logged once per window and raises the admin notice.
 */
class RecaptchaGate {

	/** Filter: `(bool $required, string $form)`; `false` exempts the submission. */
	public const REQUIRED_FILTER = DURABL_PREFIX . 'recaptcha_required';

	/** The posted field the browser's token travels in. */
	public const FIELD_TOKEN = 'tm_recaptcha_token';

	/** A score passes when it is within this of the threshold or above it. */
	public const EPSILON = 0.0001;

	/** Site transient: the running count of `error` outcomes in the current window. */
	public const ERROR_BURST_TRANSIENT = DURABL_PREFIX . 'recaptcha_error_burst';

	/** Site transient: when the last burst was detected; drives the admin notice. */
	public const UNAVAILABLE_TRANSIENT = DURABL_PREFIX . 'recaptcha_unavailable';

	public const ERROR_BURST_LIMIT = 5;

	public const ERROR_BURST_WINDOW = 10 * MINUTE_IN_SECONDS;

	/** How long the admin notice stays after the last burst. */
	public const UNAVAILABLE_NOTICE_TTL = HOUR_IN_SECONDS;

	/** @var RecaptchaVerifier */
	private $verifier;
	/** @var RecaptchaStatsService */
	private $stats;

	public function __construct(
		RecaptchaVerifier $verifier,
		RecaptchaStatsService $stats
	) {
		$this->verifier = $verifier;
		$this->stats    = $stats;
	}

	/**
	 * Decide one submission of `$form`.
	 *
	 * @param \WP_User|null $account       The account core authenticated (sign-in only), the one
	 *                                     a posted email link must be bound to.
	 * @param mixed         $authenticated What `authenticate` produced so far (sign-in only).
	 * @param mixed         $password      The password as posted (sign-in only).
	 */
	public function evaluate( string $form, ?\WP_User $account = null, $authenticated = null, $password = null ): RecaptchaVerdict {
		if ( ! RecaptchaForm::is_known( $form ) || ! RecaptchaPolicy::is_active() || $this->exempt( $form, $authenticated, $password ) ) {
			return RecaptchaVerdict::exempt();
		}

		$sign_in = RecaptchaForm::is_sign_in( $form );

		if ( $sign_in && null !== $account ) {
			$link = RecaptchaEmailVerification::posted_token();
			if ( '' !== $link && RecaptchaEmailVerification::accepts( $link, (int) $account->ID ) ) {
				return RecaptchaVerdict::decided( RecaptchaVerdict::PASSED, null );
			}
		}

		$request = Request::instance();
		$result  = $this->verifier->verify( self::posted_token(), $form, $request->get_ip() );

		$passes = RecaptchaResult::OUTCOME_SCORED === $result->outcome()
			&& (float) $result->score() + self::EPSILON >= RecaptchaPolicy::threshold();

		if ( $passes ) {
			$decision = RecaptchaVerdict::PASSED;
		} elseif ( RecaptchaPolicy::test_mode() ) {
			$decision = RecaptchaVerdict::WOULD_BLOCK;
		} else {
			$decision = $sign_in ? RecaptchaVerdict::VERIFY_EMAIL : RecaptchaVerdict::BLOCKED;
		}

		$this->stats->record( $form, $result );

		if ( RecaptchaResult::OUTCOME_ERROR === $result->outcome() ) {
			self::count_error( $result );
		}

		if ( RecaptchaVerdict::BLOCKED === $decision || RecaptchaVerdict::VERIFY_EMAIL === $decision ) {
			$request->set_verdict(
				RequestLogType::SYSTEM_TYPE_BLOCK_BY_RECAPTCHA,
				array(
					'recaptcha' => array(
						'form'     => $form,
						'outcome'  => $result->outcome(),
						'score'    => $result->score(),
						'decision' => $decision,
					),
				)
			);
		}

		return RecaptchaVerdict::decided( $decision, $result );
	}

	/** When verification last failed repeatedly, `null` when it has not recently. */
	public static function unavailable_since(): ?int {
		$at = get_site_transient( self::UNAVAILABLE_TRANSIENT );

		return is_numeric( $at ) ? (int) $at : null;
	}

	/**
	 * Whether the check does not apply to this submission at all.
	 *
	 * @param mixed $authenticated
	 * @param mixed $password
	 */
	private function exempt( string $form, $authenticated, $password ): bool {
		if (
			SignInContext::is_api_request()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| Cron::doing_cron()
		) {
			return true;
		}

		if ( $authenticated instanceof \WP_User && SignInContext::is_application_password_sign_in( $authenticated, $password ) ) {
			return true;
		}

		if ( WafExemptions::is_allowlisted( Request::instance() ) || GeneralPolicy::request_trusted() ) {
			return true;
		}

		if ( RecaptchaForm::is_sign_in( $form ) && LoginLimiter::request_locked_out() ) {
			return true;
		}

		return false === (bool) apply_filters( self::REQUIRED_FILTER, true, $form ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	private static function posted_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified with Google, and the verifier refuses anything outside the token alphabet; the forms carry no nonce.
		$token = isset( $_POST[ self::FIELD_TOKEN ] ) && is_string( $_POST[ self::FIELD_TOKEN ] ) ? wp_unslash( $_POST[ self::FIELD_TOKEN ] ) : '';

		return trim( (string) $token );
	}

	/**
	 * Count one `error` outcome; the burst limit within one window logs once and raises
	 * the notice. Unserialised on purpose: a lost increment under concurrency only
	 * delays an alert that the next error raises.
	 */
	private static function count_error( RecaptchaResult $result ): void {
		$now   = time();
		$state = get_site_transient( self::ERROR_BURST_TRANSIENT );
		if ( ! is_array( $state ) || (int) ( $state['since'] ?? 0 ) + self::ERROR_BURST_WINDOW < $now ) {
			$state = array(
				'count'  => 0,
				'since'  => $now,
				'logged' => false,
			);
		}

		$state['count'] = (int) $state['count'] + 1;

		if ( $state['count'] >= self::ERROR_BURST_LIMIT ) {
			set_site_transient( self::UNAVAILABLE_TRANSIENT, $now, self::UNAVAILABLE_NOTICE_TTL );

			if ( empty( $state['logged'] ) ) {
				$state['logged'] = true;
				Logger::log_error(
					'[recaptcha] verification unavailable',
					array(
						'error_code' => implode( ',', $result->error_codes() ),
						'count'      => $state['count'],
					)
				);
			}
		}

		set_site_transient( self::ERROR_BURST_TRANSIENT, $state, max( 1, (int) $state['since'] + self::ERROR_BURST_WINDOW - $now ) );
	}
}
