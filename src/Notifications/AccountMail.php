<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Compat\Users;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Mail to one account holder about their own account.
 *
 * Sent through {@see WordPressMailer}, not through the
 * installation's delivery resolver (see `Notifications/CLAUDE.md`), and composed in the
 * account's own locale. Presentation lives in `resources/email/account/`; callers name
 * a template and supply its data. A failure is logged with the transport's reason,
 * email addresses redacted: the reason can name the recipient, and logs may be shipped.
 *
 * @phpstan-import-type Rendered from Mailer
 */
class AccountMail {

	/** Outcomes of {@see self::send_template_with_attachments()}. */
	public const SENT                     = 'sent';
	public const SENT_WITHOUT_ATTACHMENTS = 'sent_without_attachments';
	public const FAILED                   = 'failed';

	/** @var WordPressMailer */
	private $mailer;

	/** @var EmailTemplateRenderer */
	private $templates;

	public function __construct( WordPressMailer $mailer, ?EmailTemplateRenderer $templates = null ) {
		$this->mailer    = $mailer;
		$this->templates = $templates ?? new EmailTemplateRenderer();
	}

	/**
	 * Send a named template to one account holder. Whether the message was handed
	 * on — not whether it arrived.
	 *
	 * `$data['graphics']` may be the slot images from {@see Graphics\EmailGraphics}, or a
	 * closure that returns them. A closure is run on its own: when it throws or returns
	 * anything but an array, the email goes out without images (S2).
	 *
	 * @param array<string,mixed>|callable():array<string,mixed> $data
	 */
	public function send_template( \WP_User $user, string $address, string $template, $data, string $kind ): bool {
		return null !== $this->deliver_result(
			$user,
			$address,
			function () use ( $user, $address, $template, $data ): array {
				return $this->render_template( $user, $address, $template, $data );
			},
			$kind
		);
	}

	/**
	 * Render a named template for one account holder, with the shared defaults and the
	 * slot images of `$data['graphics']` ({@see self::send_template()}).
	 *
	 * @param array<string,mixed>|callable():array<string,mixed> $data
	 * @return Rendered
	 */
	private function render_template( \WP_User $user, string $address, string $template, $data ): array {
		$values = is_callable( $data ) ? $data() : $data;
		if ( array_key_exists( 'graphics', $values ) ) {
			$values['graphics'] = self::graphics( $values['graphics'] );
		}
		$site_url = function_exists( 'home_url' ) ? OriginAuth::saved_host_url( (string) home_url( '/' ) ) : '';
		$host     = (string) wp_parse_url( $site_url, PHP_URL_HOST );
		$defaults = array(
			'greeting'          => self::greeting( $user ),
			'recipient_address' => $address,
			'site'              => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'          => $site_url,
			'site_host'         => '' !== $host ? $host : ReportLinks::host(),
		);

		return $this->templates->render( $template, array_merge( $defaults, $values ) );
	}

	/**
	 * Send a named template with in-memory attachments to one account holder: the
	 * attachments are added to the message after it is rendered, beside the inline images
	 * the template may have, and never written to a file.
	 *
	 * @param array<string,mixed>|callable():array<string,mixed>          $data
	 * @param list<array{content: string, filename: string, type: string}> $attachments
	 * @return string `sent`, `sent_without_attachments` (the mail transport sent the message
	 *                without them, {@see MailerResult::attachments_dropped()}) or `failed`.
	 */
	public function send_template_with_attachments( \WP_User $user, string $address, string $template, $data, string $kind, array $attachments ): string {
		$result = $this->deliver_result(
			$user,
			$address,
			function () use ( $user, $address, $template, $data, $attachments ): array {
				$message                = $this->render_template( $user, $address, $template, $data );
				$message['attachments'] = array_merge( (array) ( $message['attachments'] ?? array() ), $attachments );

				return $message;
			},
			$kind
		);
		if ( null === $result ) {
			return self::FAILED;
		}

		return $result->attachments_dropped() ? self::SENT_WITHOUT_ATTACHMENTS : self::SENT;
	}

	/**
	 * Render and deliver one message, logging a failure safely.
	 *
	 * A \Throwable while rendering or handing over to the transport — a
	 * partially deployed `resources/email` directory makes the renderer throw —
	 * is reported like a failed send rather than fataling the verification-code,
	 * reCAPTCHA or password-reset flow the caller is in the middle of. The log
	 * line carries a fixed reason: an exception message can hold a filesystem
	 * path, and logs may be shipped.
	 *
	 * @param callable(): Rendered $render
	 * @return MailerResult|null The sent result, or null when the message did not go.
	 */
	private function deliver_result( \WP_User $user, string $address, callable $render, string $kind ): ?MailerResult {
		$switched = Users::switch_locale( $user->ID );
		$reason   = '';
		$listener = static function ( \WP_Error $error ) use ( &$reason ): void {
			$reason = $error->get_error_message();
		};

		add_action( 'wp_mail_failed', $listener );
		try {
			$message = $render();
			$result  = $this->mailer->send( new Events\NotificationEvent( 'account_mail' ), array( $address ), $message );
		} catch ( \Throwable $throwable ) {
			Logger::log_warning(
				'An account email could not be sent.',
				array(
					'kind'   => $kind,
					'reason' => 'The message could not be rendered or handed to the transport.',
				)
			);

			return null;
		} finally {
			remove_action( 'wp_mail_failed', $listener );
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		if ( $result->is_sent() ) {
			return $result;
		}

		Logger::log_warning(
			'An account email could not be sent.',
			array(
				'kind'   => $kind,
				'reason' => self::redact_addresses( '' !== $reason ? $reason : $result->error_message() ),
			)
		);

		return null;
	}

	/**
	 * The slot images for the renderer, which checks each one again. A failing builder
	 * leaves the email without images.
	 *
	 * Only a closure is run: a slot list is an array, and a string or an array that
	 * happens to name a function is never called.
	 *
	 * @param mixed $graphics Slot images, or a closure that returns them.
	 * @return array<string, mixed>
	 */
	private static function graphics( $graphics ): array {
		if ( $graphics instanceof \Closure ) {
			try {
				$graphics = $graphics();
			} catch ( \Throwable $throwable ) {
				Logger::log_warning( 'The images of an account email could not be built; it is sent without them.' );
				return array();
			}
		}

		return is_array( $graphics ) ? $graphics : array();
	}

	/**
	 * The greeting line every message opens with.
	 */
	public static function greeting( \WP_User $user ): string {
		return sprintf(
			/* translators: %s: the account's display name. */
			__( 'Hi %s,', 'durabl' ),
			'' !== $user->display_name ? $user->display_name : $user->user_login
		);
	}

	private static function redact_addresses( string $text ): string {
		return (string) preg_replace( '/[^\s<>@]+@[^\s<>@]+/', '[email]', $text );
	}
}
