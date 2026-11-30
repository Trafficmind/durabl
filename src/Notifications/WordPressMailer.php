<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Graphics\EmailGraphics;

defined( 'ABSPATH' ) || exit;

/**
 * Standalone transport: sends the notification through WordPress's `wp_mail()`. It consumes
 * the already-rendered subject/body ({@see EmailTemplateRenderer}) and ignores the structured
 * event (that is the connected transport's concern).
 *
 * The sender address is whatever WordPress, or an SMTP plugin, uses. The sender name is the site's
 * too, except WordPress' stock "WordPress": the plugin's own email is then sent under the name Durabl
 * ({@see self::sender_name_filter()}). A name the site set (an SMTP plugin, WooCommerce, a filter) is
 * kept, and no other email of the site is changed.
 *
 * @phpstan-import-type Rendered from Mailer
 */
class WordPressMailer implements Mailer {

	/** The sender name `wp_mail()` uses when nothing on the site sets one. */
	private const DEFAULT_SENDER_NAME = 'WordPress';

	/** The sender name of the plugin's own email in place of {@see self::DEFAULT_SENDER_NAME}. */
	private const SENDER_NAME = 'Durabl';

	/** The PHPMailer transports that send its MIME as built, so inline images survive. */
	private const INLINE_MAILERS = array( 'mail', 'smtp', 'sendmail', 'qmail' );

	/** Why the images were left out of a message, as logged. */
	private const LEFT_OUT_BODY_CHANGED     = 'body_changed';
	private const LEFT_OUT_REPLACED_WP_MAIL = 'replaced_wp_mail';
	private const LEFT_OUT_NOT_HTML         = 'not_html';
	private const LEFT_OUT_TRANSPORT        = 'transport';
	private const LEFT_OUT_NO_INLINE_BODY   = 'no_inline_body';
	private const LEFT_OUT_INVALID          = 'invalid';
	private const LEFT_OUT_EMOJI            = 'emoji';
	private const LEFT_OUT_ERROR            = 'error';

	/**
	 * At most this many passes of `wp_staticize_emoji()` bring an HTML body to the text
	 * core's `wp_mail` filter leaves unchanged; one pass alone is not idempotent.
	 */
	private const EMOJI_PASSES = 3;

	public function name(): string {
		return NotificationSettingsService::METHOD_WORDPRESS;
	}

	/**
	 * Send the rendered email via wp_mail(). `$event` is unused by this transport (it sends the
	 * pre-rendered body, not the structured event).
	 *
	 * @param Events\NotificationEvent $event      Unused by this transport.
	 * @param string[]                 $recipients Validated recipient addresses.
	 * @param Rendered                 $rendered
	 */
	public function send( Events\NotificationEvent $event, array $recipients, array $rendered ): MailerResult {
		if ( empty( $recipients ) ) {
			return MailerResult::skipped( $this->name(), __( 'Add at least one recipient for email reports', 'durabl' ) );
		}
		if ( '' === trim( (string) ( $rendered['body'] ?? '' ) ) ) {
			return MailerResult::error( $this->name(), __( 'The email could not be built, so it was not sent.', 'durabl' ) );
		}

		$is_html     = ! empty( $rendered['is_html'] );
		$body        = (string) $rendered['body'];
		$inline_body = (string) ( $rendered['inline_body'] ?? '' );
		$headers     = array(
			'Content-Type: ' . ( $is_html ? 'text/html' : 'text/plain' ) . '; charset=UTF-8',
		);

		// Core's `wp_mail` filter turns emoji in an HTML body into images; the unchanged-body
		// check compares the body after it, so both HTML variants are given its fixed point first.
		$inline_refused = '';
		if ( $is_html && $this->staticizes_emoji() ) {
			$normalised_body   = self::emoji_fixed_point( $body );
			$normalised_inline = '' !== $inline_body ? self::emoji_fixed_point( $inline_body ) : '';
			if ( null !== $normalised_body ) {
				$body = $normalised_body;
			}
			if ( null === $normalised_body || null === $normalised_inline ) {
				$inline_refused = self::LEFT_OUT_EMOJI;
			} else {
				$inline_body = $normalised_inline;
			}
		}

		$subject     = (string) ( $rendered['subject'] ?? '' );
		$attachments = (array) ( $rendered['attachments'] ?? array() );
		$parts       = $this->parts(
			$body,
			$is_html,
			(string) ( $rendered['text'] ?? '' ),
			$inline_body,
			$attachments,
			$inline_refused
		);
		$action      = null !== $parts ? $this->parts_action( $parts ) : null;
		$on_failure  = null !== $parts ? self::failure_action( $parts ) : null;

		if ( null !== $parts ) {
			// What `wp_mail()` is given beside the body: the action tells this send's own
			// message by them when another plugin changed the body.
			$parts['subject']    = $subject;
			$parts['recipients'] = self::address_set( $recipients );
		}
		if ( null !== $action && null !== $on_failure ) {
			add_action( 'phpmailer_init', $action, PHP_INT_MAX );
			add_action( 'wp_mail_failed', $on_failure, PHP_INT_MIN );
		}
		$sender_name = self::sender_name_filter();
		add_filter( 'wp_mail_from_name', $sender_name, PHP_INT_MAX );
		try {
			$sent = wp_mail(
				$recipients,
				$subject,
				$body,
				$headers
			);
		} finally {
			// Always drop the actions and the filter, even if wp_mail() throws, so they never reach unrelated mail.
			remove_filter( 'wp_mail_from_name', $sender_name, PHP_INT_MAX );
			if ( null !== $action && null !== $on_failure ) {
				remove_action( 'phpmailer_init', $action, PHP_INT_MAX );
				remove_action( 'wp_mail_failed', $on_failure, PHP_INT_MIN );
			}
			if ( null !== $parts ) {
				self::clean_up( $parts );
			}
		}

		if ( ! $sent ) {
			return MailerResult::error( $this->name(), __( 'WordPress could not send the email. Check the site’s email configuration.', 'durabl' ) );
		}

		$this->log_missing_parts( $attachments, $parts );

		// A caller whose file is the message reads this: none of the attachments went in when
		// `phpmailer_init` never ran, when the body was changed and the message is not this
		// send's own or carries no file, or when the message had images alone and they were
		// left out.
		$dropped = array() !== $attachments && ( null === $parts || true !== $parts['added'] );

		return $dropped ? MailerResult::sent( $this->name() )->without_attachments() : MailerResult::sent( $this->name() );
	}

	/**
	 * The one-shot `wp_mail_from_name` filter of one send, added at `PHP_INT_MAX` so it sees the
	 * name every other filter left: WordPress' stock name becomes {@see self::SENDER_NAME}, any
	 * other name is kept. Only its first call is this send's: `wp_mail()` applies the filter once
	 * per message, so a nested `wp_mail()` of anything else keeps its name. An SMTP plugin that
	 * sets the name in `phpmailer_init` still has the last word.
	 *
	 * @return callable(mixed): mixed
	 */
	private static function sender_name_filter(): callable {
		$ran = false;

		return static function ( $name ) use ( &$ran ) {
			if ( $ran ) {
				return $name;
			}
			$ran = true;

			return self::DEFAULT_SENDER_NAME === $name ? self::SENDER_NAME : $name;
		};
	}

	/**
	 * The parts this send adds in `phpmailer_init`, or null when there is nothing to add:
	 * `wp_mail()` accepts attachments only as file paths and has no plain-text part.
	 *
	 * The images (attachments with a `cid`) are kept only for an HTML message with an
	 * `inline_body` and only when every one of them is an image the plugin builds or ships
	 * ({@see self::is_image()}, S4); otherwise they are dropped and `left_out` says why. An
	 * image is never attached as a file.
	 *
	 * @param array<int|string, mixed> $attachments
	 * @param string                   $inline_refused Why the images cannot go in at all, or an empty string.
	 * @return \ArrayObject<string, mixed>|null The per-send state the action and the clean-up share.
	 */
	private function parts( string $body, bool $is_html, string $text, string $inline_body, array $attachments, string $inline_refused = '' ): ?\ArrayObject {
		$files  = array();
		$images = array();
		$valid  = true;
		foreach ( $attachments as $attachment ) {
			if ( ! is_array( $attachment ) ) {
				continue;
			}
			if ( '' !== (string) ( $attachment['cid'] ?? '' ) ) {
				$images[] = $attachment;
				$valid    = $valid && self::is_image( $attachment );
				continue;
			}
			$content  = (string) ( $attachment['content'] ?? '' );
			$filename = (string) ( $attachment['filename'] ?? '' );
			if ( '' !== $content && '' !== $filename ) {
				$files[] = array(
					'content'  => $content,
					'filename' => $filename,
					'type'     => (string) ( $attachment['type'] ?? '' ),
				);
			}
		}

		$left_out = '';
		if ( array() !== $images ) {
			if ( ! $is_html || '' === trim( $inline_body ) ) {
				$left_out = self::LEFT_OUT_NO_INLINE_BODY;
			} elseif ( '' !== $inline_refused ) {
				$left_out = $inline_refused;
			} elseif ( ! $valid ) {
				$left_out = self::LEFT_OUT_INVALID;
			}
		}
		$alt_body = $is_html ? $text : '';
		$embed    = '' === $left_out ? $images : array();
		if ( '' === $alt_body && array() === $files && array() === $embed && '' === $left_out ) {
			return null;
		}

		return new \ArrayObject(
			array(
				'body'        => $body,
				'alt_body'    => $alt_body,
				'inline_body' => $inline_body,
				'files'       => $files,
				'images'      => $embed,
				'image_count' => self::reported_count( $images ),
				'subject'     => null,
				'recipients'  => null,
				'ran'         => false,
				'added'       => false,
				'touched'     => null,
				'files_only'  => false,
				'left_out'    => $left_out,
			)
		);
	}

	/**
	 * How many of the attachments a log of left-out parts counts: all but the static email
	 * images ({@see self::log_missing_parts()}).
	 *
	 * @param array<int|string, mixed> $attachments
	 */
	private static function reported_count( array $attachments ): int {
		$count = 0;
		foreach ( $attachments as $attachment ) {
			if ( ! is_array( $attachment ) || ! EmailAssets::is_attachment( $attachment ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Whether an attachment with a `cid` is one of the two kinds of inline image: drawn from
	 * data ({@see EmailGraphics::is_attachment()}) or a static email image shipped with the
	 * plugin ({@see EmailAssets::is_attachment()}). Both are PNG.
	 *
	 * @param array<string, mixed> $attachment
	 */
	private static function is_image( array $attachment ): bool {
		return EmailGraphics::is_attachment( $attachment ) || EmailAssets::is_attachment( $attachment );
	}

	/**
	 * The one-shot `phpmailer_init` action of one send, registered at priority
	 * `PHP_INT_MAX` so it runs after every other listener.
	 *
	 * While the message's body is still exactly the body this send handed to `wp_mail()`,
	 * it adds the plain-text part and the files, and swaps in `inline_body` with its images
	 * only when core's `wp_mail()` builds an HTML message for a transport that sends
	 * PHPMailer's MIME as it is: images first, then the body, and on any error the body is
	 * restored and the images removed.
	 *
	 * A message with another body gets no text part, no image and no body of this send. It
	 * gets the files alone, and only when it is still this send's own message
	 * ({@see self::is_own_message()}): a plugin that rewrote the body of every email. A
	 * nested `wp_mail()` with another subject or other recipients is left as it is.
	 *
	 * @param \ArrayObject<string, mixed> $parts
	 * @return callable(mixed): void
	 */
	private function parts_action( \ArrayObject $parts ): callable {
		return function ( $phpmailer ) use ( $parts ): void {
			if ( true === $parts['ran'] ) {
				return;
			}
			$parts['ran'] = true;
			$this->apply_parts( $parts, $phpmailer );
		};
	}

	/**
	 * The body of the action of {@see parts_action()}, run once per send.
	 *
	 * @param \ArrayObject<string, mixed>               $parts
	 * @param \PHPMailer\PHPMailer\PHPMailer|\PHPMailer $phpmailer The message `wp_mail()` built; the global `PHPMailer` class before WordPress 5.5.
	 */
	private function apply_parts( \ArrayObject $parts, $phpmailer ): void {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		if ( ! is_object( $phpmailer ) || $parts['body'] !== $phpmailer->Body ) {
			$parts['left_out'] = self::LEFT_OUT_BODY_CHANGED;
			if ( array() !== $parts['files'] && self::is_own_message( $parts, $phpmailer ) ) {
				// Only the files are this send's here: the body and the text part stay as they are.
				$parts['touched']    = $phpmailer;
				$parts['files_only'] = true;
				self::attach_files( $phpmailer, $parts['files'] );
				$parts['added'] = true;
			}
			return;
		}
		$parts['touched'] = $phpmailer;

		if ( '' !== $parts['alt_body'] ) {
			$phpmailer->AltBody = $parts['alt_body'];
		}
		self::attach_files( $phpmailer, $parts['files'] );
		$parts['added'] = array() !== $parts['files'];
		if ( array() === $parts['images'] ) {
			return;
		}

		$refusal = $this->inline_refusal( $phpmailer );
		if ( '' !== $refusal ) {
			$parts['left_out'] = $refusal;
			return;
		}

		try {
			foreach ( $parts['images'] as $image ) {
				if ( false === $phpmailer->addStringEmbeddedImage( $image['content'], $image['cid'], $image['filename'], 'base64', EmailGraphics::TYPE ) ) {
					throw new \RuntimeException( 'An inline image could not be embedded.' );
				}
			}
			$phpmailer->Body = $parts['inline_body'];
			$parts['added']  = true;
		} catch ( \Throwable $throwable ) {
			$phpmailer->Body = $parts['body'];
			$phpmailer->clearAttachments();
			self::attach_files( $phpmailer, $parts['files'] );
			$parts['added']    = array() !== $parts['files'];
			$parts['left_out'] = self::LEFT_OUT_ERROR;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Whether a message whose body differs from the one this send handed to `wp_mail()` is
	 * still this send's own: its subject is exactly the subject passed, and its To addresses
	 * are exactly the recipients passed, compared as sets ({@see self::address_set()}).
	 * Anything that cannot be read answers false: no `Subject`, no `getToAddresses()`, a
	 * getter that throws, a list that is not an array, an entry without a string address.
	 * Cc and Bcc are not compared, as on a message with an unchanged body.
	 *
	 * @param \ArrayObject<string, mixed> $parts
	 * @param mixed                       $phpmailer The message `wp_mail()` built.
	 */
	private static function is_own_message( \ArrayObject $parts, $phpmailer ): bool {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		if ( ! is_object( $phpmailer ) || ! isset( $phpmailer->Subject ) || ! method_exists( $phpmailer, 'getToAddresses' ) ) {
			return false;
		}
		if ( ! is_string( $parts['subject'] ) || $parts['subject'] !== $phpmailer->Subject ) {
			return false;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		try {
			$to = $phpmailer->getToAddresses();
		} catch ( \Throwable $throwable ) {
			return false;
		}
		if ( ! is_array( $to ) ) {
			return false;
		}

		$addresses = array();
		foreach ( $to as $entry ) {
			// PHPMailer keeps each recipient as `array( address, name )`.
			if ( ! is_array( $entry ) || ! isset( $entry[0] ) || ! is_string( $entry[0] ) ) {
				return false;
			}
			$addresses[] = $entry[0];
		}
		$sent_to = self::address_set( $addresses );

		return null !== $sent_to && array() !== $sent_to && $sent_to === $parts['recipients'];
	}

	/**
	 * The addresses as a set to compare: trimmed, lower-cased, unique and sorted. Null when
	 * an entry is not a string.
	 *
	 * @param array<int|string, mixed> $addresses
	 * @return string[]|null
	 */
	private static function address_set( array $addresses ): ?array {
		$set = array();
		foreach ( $addresses as $address ) {
			if ( ! is_string( $address ) ) {
				return null;
			}
			$set[] = strtolower( trim( $address ) );
		}
		$set = array_values( array_unique( $set ) );
		sort( $set, SORT_STRING );

		return $set;
	}

	/**
	 * The one-shot `wp_mail_failed` listener of one send, added at `PHP_INT_MIN` so it runs
	 * before any other: a listener that sends another email reuses the PHPMailer instance,
	 * which an older `wp_mail()` does not reset, so this send's text part, files and images
	 * are cleared first.
	 *
	 * @param \ArrayObject<string, mixed> $parts
	 * @return callable(mixed): void
	 */
	private static function failure_action( \ArrayObject $parts ): callable {
		return static function () use ( $parts ): void {
			self::clean_up( $parts );
			// Whatever went in is out again: a message sent after this one carries none of it.
			$parts['added'] = false;
		};
	}

	/**
	 * Whether core's `wp_mail` filter will run `wp_staticize_emoji()` over the body. A
	 * test overrides it.
	 */
	protected function staticizes_emoji(): bool {
		return false !== has_filter( 'wp_mail', 'wp_staticize_emoji_for_email' ) && function_exists( 'wp_staticize_emoji' );
	}

	/**
	 * `$html` passed through `wp_staticize_emoji()` until it stops changing, at most
	 * {@see self::EMOJI_PASSES} times; null when it is still changing after them.
	 */
	private static function emoji_fixed_point( string $html ): ?string {
		for ( $pass = 0; $pass < self::EMOJI_PASSES; $pass++ ) {
			$next = (string) wp_staticize_emoji( $html );
			if ( $next === $html ) {
				return $html;
			}
			$html = $next;
		}

		return null;
	}

	/**
	 * Why the images cannot go into this message, or an empty string when they can: core's
	 * `wp_mail()` from `wp-includes/pluggable.php` (a replacement may build the MIME
	 * differently), an HTML content type, and a transport that sends PHPMailer's own MIME.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer|\PHPMailer $phpmailer
	 */
	private function inline_refusal( $phpmailer ): string {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		if ( ! $this->wp_mail_is_core() ) {
			return self::LEFT_OUT_REPLACED_WP_MAIL;
		}
		if ( 'text/html' !== $phpmailer->ContentType ) {
			return self::LEFT_OUT_NOT_HTML;
		}
		if ( ! in_array( $phpmailer->Mailer, self::INLINE_MAILERS, true ) ) {
			return self::LEFT_OUT_TRANSPORT;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return '';
	}

	/**
	 * Whether `wp_mail()` is core's own, defined in `wp-includes/pluggable.php`. A test
	 * overrides it.
	 */
	protected function wp_mail_is_core(): bool {
		return self::defined_in_pluggable( 'wp_mail' );
	}

	/**
	 * Whether the function `$name` is declared in `ABSPATH . WPINC . '/pluggable.php'`,
	 * both paths resolved and normalised. A test passes a function of its own.
	 */
	protected static function defined_in_pluggable( string $name ): bool {
		if ( ! function_exists( $name ) || ! defined( 'ABSPATH' ) || ! defined( 'WPINC' ) ) {
			return false;
		}

		$file = ( new \ReflectionFunction( $name ) )->getFileName();
		$core = realpath( ABSPATH . WPINC . '/pluggable.php' );
		$file = false !== $file ? realpath( $file ) : false;

		return false !== $file && false !== $core && wp_normalize_path( $file ) === wp_normalize_path( $core );
	}

	/**
	 * Add the in-memory files of a send.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer|\PHPMailer             $phpmailer
	 * @param array<int, array{content: string, filename: string, type: string}> $files
	 */
	private static function attach_files( $phpmailer, array $files ): void {
		foreach ( $files as $file ) {
			$phpmailer->addStringAttachment( $file['content'], $file['filename'], 'base64', $file['type'] );
		}
	}

	/**
	 * Clear what the action set on the message it changed: an older `wp_mail()` reuses
	 * the PHPMailer instance without resetting its plain-text part, so the next message
	 * would carry this one's text, files or images. A message that got the files alone
	 * loses its attachments only: its body and text part are not this send's.
	 *
	 * @param \ArrayObject<string, mixed> $parts
	 */
	private static function clean_up( \ArrayObject $parts ): void {
		$phpmailer = $parts['touched'];
		if ( null === $phpmailer ) {
			return;
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		if ( true === $parts['files_only'] ) {
			$phpmailer->clearAttachments();
		} else {
			$phpmailer->AltBody = '';
			$phpmailer->clearAttachments();
			$phpmailer->Body = '';
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$parts['touched'] = null;
	}

	/**
	 * Log, without any address or subject, the parts a sent message went without:
	 * everything when `phpmailer_init` never ran (a mail plugin that replaces `wp_mail()`,
	 * or a `pre_wp_mail` filter), everything when the body was changed and no file went
	 * in, and the images alone otherwise. The message still reads whole: images carry alt
	 * text and the figures are in tables. The static email images ({@see EmailAssets}) are
	 * not counted: every email carries them, and a transport that cannot embed them leaves
	 * them out by design, so a warning for them would come with every email of such a site.
	 *
	 * @param array<int|string, mixed>         $attachments
	 * @param \ArrayObject<string, mixed>|null $parts
	 */
	private function log_missing_parts( array $attachments, ?\ArrayObject $parts ): void {
		if ( null === $parts ) {
			return;
		}
		if ( true !== $parts['ran'] ) {
			$count = self::reported_count( $attachments );
			if ( 0 !== $count ) {
				Logger::log_warning(
					'An email was sent without its attachments: the mail transport did not run phpmailer_init.',
					array( 'count' => $count )
				);
			}
			return;
		}

		$reason = (string) $parts['left_out'];
		$count  = self::LEFT_OUT_BODY_CHANGED === $reason && true !== $parts['added'] ? self::reported_count( $attachments ) : (int) $parts['image_count'];
		if ( '' === $reason || 0 === $count ) {
			return;
		}

		Logger::log_warning(
			'An email was sent without some of its attachments.',
			array(
				'count'  => $count,
				'reason' => $reason,
			)
		);
	}
}
