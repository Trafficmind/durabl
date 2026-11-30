<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Model\PendingMessage;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\QueuedMessage;

defined( 'ABSPATH' ) || exit;

/**
 * The Reset passwords email, sent from the queue. Payload: `site` (the name the
 * administrator's site had when the action ran — the sender may run on any blog) and
 * `credentials_removed`.
 */
class PasswordResetMessage implements QueuedMessage {

	public const KIND = 'quick_action_password_reset';

	/** @var AccountMail */
	private $mail;

	public function __construct( AccountMail $mail ) {
		$this->mail = $mail;
	}

	public function kind(): string {
		return self::KIND;
	}

	public function send( PendingMessage $message ): string {
		$user = get_userdata( $message->user_id );

		// Gone, or the password was already changed: the link would ask for nothing.
		if ( ! $user instanceof \WP_User || ! PasswordResetGate::required( (int) $user->ID ) ) {
			return self::OBSOLETE;
		}

		// True also when a sign-in mailed a link moments ago: a new one would void it.
		$sent = PasswordResetGate::email_link(
			$user,
			$this->mail,
			! empty( $message->payload['credentials_removed'] ),
			isset( $message->payload['site'] ) ? (string) $message->payload['site'] : null
		);

		return $sent ? self::SENT : self::FAILED;
	}
}
