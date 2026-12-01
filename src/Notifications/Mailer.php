<?php

namespace Durabl\Plugin\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * A notification transport: turns a notification event into an actually-sent
 * email. Implementations are the extension point for delivery — adding a new way
 * to deliver (today: {@see WordPressMailer} via `wp_mail()` and
 * {@see ConnectedMailer} via the platform API) is a new class, not a change to
 * the delivery core.
 * {@see DeliveryResolver} picks one per address and owns the fallback policy.
 *
 * The three arguments are deliberately decoupled so one transport can ignore
 * what it does not need: the Standalone `wp_mail()` transport sends the
 * pre-rendered `$rendered` body and never touches `$event`, while the connected
 * transport forwards the structured `$event` (its service renders its own
 * template) and ignores `$rendered`. `$recipients` is the validated address list
 * for `wp_mail()`; the connected transport is handed none, since the platform
 * mails the account that owns the installation and accepts no address from the plugin.
 *
 * `$rendered` is what a renderer returns: `body` is HTML when `is_html` is true and
 * plain text otherwise, `text` is the plain-text alternative of an HTML body, and
 * `attachments` are files held in memory. An attachment with a `cid` is an inline
 * image drawn from data that only `inline_body` references as `cid:<cid>`: `body`
 * never carries a `cid:` reference, and `inline_body` is the same HTML with the drawn
 * images, which a transport sends only when it can embed every one of them. The static
 * images (header, flags, arrows, icons) are links to the image host in both. The others are
 * attached files. `test` marks a test send; the email looks the same as any other.
 * {@see ConnectedMailer} ignores `$rendered`, and with it `inline_body` and the images.
 *
 * @phpstan-type Attachment array{content: string, filename: string, type: string, cid?: string}
 * @phpstan-type Rendered array{subject: string, body: string, is_html: bool, text?: string, inline_body?: string, attachments?: list<Attachment>, test?: bool}
 */
interface Mailer {

	/**
	 * Deliver the event's email and report the outcome — never throws for an ordinary
	 * delivery failure; a failed send is a {@see MailerResult} with an `error`
	 * status so the caller can record it and decide on fallback.
	 *
	 * @param Events\NotificationEvent $event      The event and its `data` ({@see Events\EventCatalogue::data_contract()}).
	 * @param string[]                 $recipients Validated recipient email addresses.
	 * @param Rendered                 $rendered   Pre-rendered subject/body ({@see EmailTemplateRenderer::render_event()}).
	 */
	public function send( Events\NotificationEvent $event, array $recipients, array $rendered ): MailerResult;

	/**
	 * The transport identifier — one of the
	 * {@see NotificationSettingsService}::METHOD_WORDPRESS / METHOD_SERVICE
	 * constants. Used as the `method` in the stored last-delivery status.
	 */
	public function name(): string;
}
