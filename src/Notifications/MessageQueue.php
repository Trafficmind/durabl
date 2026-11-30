<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Repository\PendingMessagesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Puts emails in the queue {@see MessageSender} works off, so a request that has many to
 * send finishes in time and every send is retried.
 */
class MessageQueue {

	/** @var PendingMessagesRepository */
	private $messages;

	public function __construct( PendingMessagesRepository $messages ) {
		$this->messages = $messages;
	}

	/**
	 * Queue one email. The payload is what the message kind needs to build it — never an
	 * address or a link, which are resolved when it is sent.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function enqueue( string $kind, int $user_id, array $payload = array() ): bool {
		return $this->messages->insert( $kind, $user_id, $payload );
	}

	/** Have the sender run now instead of at its next tick. Call once after queueing. */
	public function wake(): void {
		MessageSender::run_soon();
	}
}
