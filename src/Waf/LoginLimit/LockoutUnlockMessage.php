<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Model\PendingMessage;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\QueuedMessage;

defined( 'ABSPATH' ) || exit;

/**
 * The "Unlock your access" email, sent from the queue. Payload: the lock's `subject`,
 * `reason` and `until`, and the requesting client's `ip`, `country` and request time `at`.
 * The token and the link are made when the row is sent ({@see LockoutUnlock::deliver()}).
 */
class LockoutUnlockMessage implements QueuedMessage {

	public const KIND = 'lockout_unlock';

	/** @var AccountMail */
	private $mail;

	public function __construct( AccountMail $mail ) {
		$this->mail = $mail;
	}

	public function kind(): string {
		return self::KIND;
	}

	public function send( PendingMessage $message ): string {
		return LockoutUnlock::deliver( $message->user_id, $message->payload, $this->mail );
	}
}
