<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Model\PendingMessage;

defined( 'ABSPATH' ) || exit;

/**
 * One kind of email the background sender delivers. It builds the message from the
 * queued row when the row is sent, so the address, language and links are current.
 */
interface QueuedMessage {

	/** Sent: the row goes. */
	public const SENT = 'sent';

	/** Not sent: the row is tried again later. */
	public const FAILED = 'failed';

	/** Nothing to send any more (the account is gone or no longer needs it): the row goes. */
	public const OBSOLETE = 'obsolete';

	/** The `kind` this class sends. */
	public function kind(): string;

	/**
	 * Build and send the email for one queued row.
	 *
	 * @return string One of the three constants above.
	 */
	public function send( PendingMessage $message ): string;
}
