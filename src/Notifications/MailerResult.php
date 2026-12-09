<?php

namespace Durabl\Plugin\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of one delivery attempt by a {@see Mailer}. A small immutable value
 * object the dispatcher records as the last-delivery status — it carries only the
 * status, the transport that produced it, a short safe error description, an
 * optional report URL (returned by the connected service), a flag marking the
 * attempt as a fallback and, for a panel send, the addresses the panel reported as
 * not verified under the site's restricted key.
 *
 * No secrets, tokens or auth headers ever go in `error` — the stored status and
 * the admin UI must stay free of them.
 */
class MailerResult {

	public const STATUS_SENT    = 'sent';
	public const STATUS_ERROR   = 'error';
	public const STATUS_SKIPPED = 'skipped';

	/** @var string */
	private $status;
	/** @var string */
	private $transport;
	/** @var string */
	private $error;
	/** @var bool */
	private $fallback;
	/** @var string|null */
	private $report_url;
	/** @var bool */
	private $attachments_dropped = false;
	/** @var string[] */
	private $unverified = array();

	private function __construct(
		string $status,
		string $transport,
		string $error,
		bool $fallback,
		?string $report_url
	) {
		$this->status     = $status;
		$this->transport  = $transport;
		$this->error      = $error;
		$this->fallback   = $fallback;
		$this->report_url = $report_url;
	}

	/**
	 * A successful send. `$report_url` is the link the connected service returns
	 * (null for the Standalone transport, which has none).
	 */
	public static function sent( string $transport, ?string $report_url = null ): self {
		return new self( self::STATUS_SENT, $transport, '', false, $report_url );
	}

	/**
	 * A failed send. `$error` is a short, secret-free description suitable for the
	 * stored last-delivery status and the admin UI.
	 */
	public static function error( string $transport, string $error ): self {
		return new self( self::STATUS_ERROR, $transport, $error, false, null );
	}

	/**
	 * Nothing was attempted (e.g. no recipients, transport unavailable). Distinct
	 * from `error` so the UI can tell "tried and failed" from "did not try".
	 */
	public static function skipped( string $transport, string $error = '' ): self {
		return new self( self::STATUS_SKIPPED, $transport, $error, false, null );
	}

	/**
	 * Same outcome, re-flagged as a fallback attempt — used by
	 * {@see DeliveryResolver} when the primary transport failed and `wp_mail()`
	 * is retried. Returns a new instance (the object is immutable).
	 */
	public function as_fallback(): self {
		$copy                      = new self( $this->status, $this->transport, $this->error, true, $this->report_url );
		$copy->attachments_dropped = $this->attachments_dropped;
		$copy->unverified          = $this->unverified;

		return $copy;
	}

	/**
	 * The same outcome, carrying the addresses the panel reported as not verified under
	 * the site's restricted key ({@see ConnectedMailer}). Returns a new instance.
	 *
	 * @param string[] $addresses
	 */
	public function with_unverified( array $addresses ): self {
		$copy                      = new self( $this->status, $this->transport, $this->error, $this->fallback, $this->report_url );
		$copy->attachments_dropped = $this->attachments_dropped;
		$copy->unverified          = array_values( $addresses );

		return $copy;
	}

	/**
	 * The addresses the panel reported as not verified under the site's restricted key;
	 * empty for every other result.
	 *
	 * @return string[]
	 */
	public function unverified(): array {
		return $this->unverified;
	}

	/**
	 * The same outcome, marked as handed on without its attachments: a mail plugin that
	 * replaces `wp_mail()` never runs `phpmailer_init`, where they are added, and
	 * {@see WordPressMailer} adds nothing to a message with a changed body unless it is
	 * still this send's own (the same subject and recipients), which gets the files alone.
	 */
	public function without_attachments(): self {
		$copy                      = new self( $this->status, $this->transport, $this->error, $this->fallback, $this->report_url );
		$copy->attachments_dropped = true;
		$copy->unverified          = $this->unverified;

		return $copy;
	}

	/** Whether the message went without the attachments it was given. */
	public function attachments_dropped(): bool {
		return $this->attachments_dropped;
	}

	public function status(): string {
		return $this->status;
	}

	public function transport(): string {
		return $this->transport;
	}

	public function error_message(): string {
		return $this->error;
	}

	public function report_url(): ?string {
		return $this->report_url;
	}

	public function is_fallback(): bool {
		return $this->fallback;
	}

	public function is_sent(): bool {
		return self::STATUS_SENT === $this->status;
	}

	public function is_error(): bool {
		return self::STATUS_ERROR === $this->status;
	}

	/**
	 * Nothing was attempted: nobody is configured to receive it. Not a failure, so a producer that
	 * retries a failed send does not retry this one.
	 */
	public function is_skipped(): bool {
		return self::STATUS_SKIPPED === $this->status;
	}
}
