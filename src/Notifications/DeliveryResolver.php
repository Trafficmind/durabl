<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\NotificationEvent;

defined( 'ABSPATH' ) || exit;

/**
 * The delivery core (spec D1/D6): the channel depends on the address, not on the site.
 *
 * - **The account owner** (the connected Trafficmind account; its address comes with the
 *   heartbeat, {@see InstallationState::account_email()}) gets the event through the panel
 *   ({@see ConnectedMailer}), which renders its own template. When that fails (not 2xx, timeout,
 *   network) and fallback is on, the owner's copy alone goes through `wp_mail()`. With "Send
 *   through WordPress" on, the owner is simply one more `wp_mail()` address.
 * - **Every other address** gets the locally rendered email through `wp_mail()`
 *   ({@see WordPressMailer}). There is no reverse fallback: a `wp_mail()` failure never goes to
 *   the panel, which mails the owner only (it must not become a channel for arbitrary addresses).
 *
 * Connection is account-scoped ({@see AccessGate::connected()}, the stored token alone): Free is
 * enough, no zone needed. Each transport's failure, a throw included, is that channel's error;
 * the other channel still goes out.
 *
 * @phpstan-import-type Rendered from Mailer
 */
class DeliveryResolver {

	/** @var NotificationSettingsService */
	private $settings;
	/** @var WordPressMailer */
	private $wordpress;
	/** @var ConnectedMailer */
	private $connected;

	public function __construct(
		NotificationSettingsService $settings,
		WordPressMailer $wordpress,
		ConnectedMailer $connected
	) {
		$this->settings  = $settings;
		$this->wordpress = $wordpress;
		$this->connected = $connected;
	}

	/**
	 * Who gets the email on which channel: whether the owner's copy goes through the panel, the
	 * owner's address (`''` when unknown or not connected) and the `wp_mail()` addresses, owner
	 * included when it is sent through WordPress, without duplicates.
	 *
	 * @return array{service:bool,owner:string,addresses:string[]}
	 */
	public function plan(): array {
		$connected = AccessGate::connected();
		$owner     = $connected ? self::owner_address() : '';
		$service   = $connected && ! $this->settings->send_through_wordpress();

		$addresses = array();
		if ( ! $service && '' !== $owner ) {
			$addresses[ strtolower( $owner ) ] = $owner;
		}
		foreach ( $this->settings->recipients() as $address ) {
			$key = strtolower( $address );
			// The owner's copy goes through the panel: the same address must not get a second one.
			if ( $service && strtolower( $owner ) === $key ) {
				continue;
			}
			$addresses[ $key ] = $addresses[ $key ] ?? $address;
		}

		return array(
			'service'   => $service,
			'owner'     => $owner,
			'addresses' => array_values( $addresses ),
		);
	}

	/** Whether a notification would reach anyone at all. */
	public function reaches_anyone(): bool {
		$plan = $this->plan();

		return $plan['service'] || array() !== $plan['addresses'];
	}

	/**
	 * Deliver the event on every channel {@see plan()} names.
	 *
	 * @param NotificationEvent $event    The event; the panel renders from its data.
	 * @param Rendered          $rendered The local rendering for `wp_mail()`: a complete document, already in the
	 *                                    shared layout; sent as it is.
	 */
	public function deliver( NotificationEvent $event, array $rendered ): Delivery {
		$plan     = $this->plan();
		$channels = array();

		if ( $plan['service'] ) {
			$owner = $this->attempt(
				NotificationSettingsService::METHOD_SERVICE,
				function () use ( $event, $rendered ): MailerResult {
					return $this->connected->send( $event, array(), $rendered );
				}
			);
			if ( ! $owner->is_sent() && '' !== $plan['owner'] && $this->settings->allow_fallback() ) {
				$owner = $this->send_wordpress( $event, array( $plan['owner'] ), $rendered )->as_fallback();
			}
			$channels[ Delivery::CHANNEL_SERVICE ] = $owner;
		}

		if ( array() !== $plan['addresses'] ) {
			$channels[ Delivery::CHANNEL_WORDPRESS ] = $this->send_wordpress( $event, $plan['addresses'], $rendered );
		}

		return new Delivery( $channels );
	}

	/**
	 * The owner's address from the heartbeat, `''` when unknown or not an address.
	 */
	private static function owner_address(): string {
		$email = sanitize_email( InstallationState::account_email() );

		return '' !== $email && (bool) is_email( $email ) ? $email : '';
	}

	/**
	 * Send the locally rendered email to `$recipients` through `wp_mail()`.
	 *
	 * @param string[] $recipients
	 * @param Rendered $rendered
	 */
	private function send_wordpress( NotificationEvent $event, array $recipients, array $rendered ): MailerResult {
		return $this->attempt(
			NotificationSettingsService::METHOD_WORDPRESS,
			function () use ( $event, $recipients, $rendered ): MailerResult {
				return $this->wordpress->send( $event, $recipients, $rendered );
			}
		);
	}

	/**
	 * Run one transport; a throw (an SMTP plugin's replaced `wp_mail()`) is that channel's error.
	 *
	 * @param callable(): MailerResult $send
	 */
	private function attempt( string $transport, callable $send ): MailerResult {
		try {
			return $send();
		} catch ( \Throwable $throwable ) {
			// The class only: a mailer exception's message can carry an address.
			Logger::log_warning(
				'[messages] A notification email could not be delivered.',
				array(
					'transport' => $transport,
					'exception' => get_class( $throwable ),
				)
			);

			return MailerResult::error( $transport, __( 'Delivery failed.', 'durabl' ) );
		}
	}
}
