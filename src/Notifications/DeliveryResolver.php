<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\NotificationEvent;

defined( 'ABSPATH' ) || exit;

/**
 * The delivery core (spec D1/D6). {@see self::plan()} is the one place that decides who gets an
 * event on which channel, from the site's state:
 *
 * - **A possible copy** ({@see InstallationTokenState::ownership_unproven()}: a copy of the site, or a
 *   move whose address is not confirmed): the panel is never called and nothing falls back to it;
 *   the verified addresses get the local email through `wp_mail()`, and the account owner gets nothing.
 * - **Not connected**: the verified addresses through `wp_mail()`; there is no owner.
 * - **Connected with a linked domain** ({@see AccessGate::domain_linked()}): one panel call
 *   ({@see ConnectedMailer}) for the account owner and every verified address, as `recipients`.
 * - **Connected otherwise**: the account owner through the panel, every other verified address
 *   through `wp_mail()`.
 * - Each `wp_mail()` address gets its own message ({@see WordPressMailer}), so that recipients
 *   do not see each other.
 *
 * The site's own address ({@see NotificationSettingsService::site_recipient()}, the administrator
 * email a fresh install saved) is trusted without a code in every state, a linked domain included:
 * while the platform has not verified it, it gets the owner's copy through `wp_mail()` in the same
 * send, unless it is the owner's address the panel mails. Verified by the platform, it is an
 * ordinary recipient; reported unverified again, it loses that verification and gets `wp_mail()`
 * from the next event. A change of state (a linked domain gained or lost, a disconnect) changes
 * only its channel, never whether it receives email.
 *
 * The owner's address comes with the heartbeat ({@see InstallationState::account_email()}) and is
 * never mailed twice (compared without letter case). Any failure of the panel call (not 2xx,
 * timeout, network, a throw) sends the owner and that call's `recipients` through `wp_mail()` instead,
 * flagged as a fallback: the owner the owner's rendering, the recipients their own (with the unsubscribe
 * link) when the caller gave one. There is no reverse fallback: a `wp_mail()` failure never goes to the panel.
 * After a panel call the panel accepted, the addresses it reported as not verified for this
 * installation lose their local verification; that step never changes the delivery's outcome.
 * Each transport's failure, a throw included, is that channel's error; the other channel still goes out.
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
	 * Who gets the email on which channel: whether the panel is called (`service`), whether that
	 * call carries the additional addresses (`remote`, a linked domain), the owner's address (`''`
	 * when unknown or not called), the additional addresses of that call, the `wp_mail()`
	 * addresses, and the site's own address, to which the `wp_mail()` channel sends the owner's
	 * copy (`site_addresses`), without duplicates. Only verified addresses and the site's own are named.
	 *
	 * @return array{service:bool,remote:bool,owner:string,service_recipients:string[],addresses:string[],site_addresses:string[]}
	 */
	public function plan(): array {
		$state   = self::service_state();
		$service = $state['service'];
		$remote  = $state['remote'];
		$owner   = $service ? self::owner_address() : '';

		$addresses          = array();
		$service_recipients = array();
		foreach ( $this->settings->recipients() as $address ) {
			$key = strtolower( $address );
			// The owner's copy goes through the panel: the same address must not get a second one.
			if ( $service && '' !== $owner && strtolower( $owner ) === $key ) {
				continue;
			}
			if ( $remote ) {
				$service_recipients[ $key ] = $service_recipients[ $key ] ?? $address;
			} else {
				$addresses[ $key ] = $addresses[ $key ] ?? $address;
			}
		}

		$site = $this->settings->site_recipient();

		return array(
			'service'            => $service,
			'remote'             => $remote,
			'owner'              => $owner,
			'service_recipients' => array_values( $service_recipients ),
			'addresses'          => array_values( $addresses ),
			// The owner's address is the owner's copy already, sent by the panel.
			'site_addresses'     => '' !== $site && ! self::same_address( $site, $owner ) ? array( $site ) : array(),
		);
	}

	/**
	 * The saved addresses that receive nothing until they are verified: the unverified ones,
	 * without the site's own address, which receives email in every state (through `wp_mail()`,
	 * or as the owner's address the panel mails).
	 *
	 * @return string[]
	 */
	public function unreached_recipients(): array {
		$unverified = $this->settings->unverified_recipients();
		$site       = $this->settings->site_recipient();
		if ( '' === $site ) {
			return $unverified;
		}

		return array_values(
			array_filter(
				$unverified,
				static function ( string $email ) use ( $site ): bool {
					return ! self::same_address( $email, $site );
				}
			)
		);
	}

	/**
	 * Which panel delivery the site's state allows, the one source of {@see plan()} and of the
	 * settings page: `service`, the panel is called for the account owner (connected, and not a
	 * possible copy); `remote`, that call also carries every verified address (a linked domain).
	 *
	 * @return array{service:bool,remote:bool}
	 */
	public static function service_state(): array {
		// A possible copy is checked first: it never calls the panel, whatever its plan.
		$service = AccessGate::connected() && ! InstallationTokenState::ownership_unproven();

		return array(
			'service' => $service,
			'remote'  => $service && AccessGate::domain_linked(),
		);
	}

	/** Whether a notification would reach anyone at all. */
	public function reaches_anyone(): bool {
		$plan = $this->plan();

		return $plan['service'] || array() !== $plan['addresses'] || array() !== $plan['site_addresses'];
	}

	/**
	 * Deliver the event on every channel {@see plan()} names.
	 *
	 * @param NotificationEvent $event              The event; the panel renders from its data.
	 * @param Rendered          $rendered           The owner's rendering for `wp_mail()`, sent as it is.
	 * @param Rendered|null     $recipient_rendered The additional recipients' rendering, with their unsubscribe link;
	 *                                                `null` sends everyone `$rendered`.
	 */
	public function deliver( NotificationEvent $event, array $rendered, ?array $recipient_rendered = null ): Delivery {
		$plan     = $this->plan();
		$channels = array();

		if ( $plan['service'] ) {
			$result = $this->attempt(
				NotificationSettingsService::METHOD_SERVICE,
				function () use ( $event, $plan, $rendered ): MailerResult {
					return $this->connected->send( $event, $plan['service_recipients'], $rendered );
				}
			);
			if ( $result->is_sent() ) {
				self::forget_unverified( $result );
			} else {
				$owners   = '' !== $plan['owner'] ? array( $plan['owner'] ) : array();
				$fallback = $this->send_copies( $event, 'owner', $owners, $plan['service_recipients'], $rendered, $recipient_rendered, true );
				if ( null !== $fallback ) {
					$result = $fallback->as_fallback();
				}
			}
			$channels[ Delivery::CHANNEL_SERVICE ] = $result;
		}

		$wordpress = $this->send_copies( $event, 'site', $plan['site_addresses'], $plan['addresses'], $rendered, $recipient_rendered, false );
		if ( null !== $wordpress ) {
			$channels[ Delivery::CHANNEL_WORDPRESS ] = $wordpress;
		}

		return new Delivery( $channels );
	}

	/**
	 * Send the owner's copy to `$owners` and the recipients' copy to `$recipients` through
	 * `wp_mail()`: one send to all of them without a recipients' rendering. Two sends are one
	 * outcome for the channel: sent when either went out (a retry would mail those addresses
	 * twice), otherwise the first error. When exactly one of two sends failed, a warning names
	 * the copy that was lost (`$owner_copy` or `recipients`), since the outcome no longer shows
	 * it. `null` when there is nobody.
	 *
	 * @param string[]      $owners
	 * @param string[]      $recipients
	 * @param Rendered      $rendered
	 * @param Rendered|null $recipient_rendered
	 */
	private function send_copies( NotificationEvent $event, string $owner_copy, array $owners, array $recipients, array $rendered, ?array $recipient_rendered, bool $fallback ): ?MailerResult {
		if ( null === $recipient_rendered ) {
			$everyone = array_values( array_merge( $owners, $recipients ) );

			return array() !== $everyone ? $this->send_wordpress( $event, $everyone, $rendered ) : null;
		}

		$results = array();
		if ( array() !== $owners ) {
			$results[ $owner_copy ] = $this->send_wordpress( $event, $owners, $rendered );
		}
		if ( array() !== $recipients ) {
			$results['recipients'] = $this->send_wordpress( $event, $recipients, $recipient_rendered );
		}
		if ( array() === $results ) {
			return null;
		}
		$failed = array_filter(
			$results,
			static function ( MailerResult $result ): bool {
				return $result->is_error();
			}
		);
		if ( 2 === count( $results ) && 1 === count( $failed ) ) {
			foreach ( $failed as $copy => $result ) {
				// The copy and the transport only: no addresses, no message.
				Logger::log_warning(
					$fallback
						? '[messages] One copy of a fallback notification email could not be delivered.'
						: '[messages] One copy of a notification email could not be delivered.',
					array(
						'copy'      => $copy,
						'transport' => $result->transport(),
					)
				);
			}
		}
		foreach ( $results as $result ) {
			if ( $result->is_sent() ) {
				return $result;
			}
		}
		foreach ( $results as $result ) {
			if ( $result->is_error() ) {
				return $result;
			}
		}

		return array_values( $results )[0];
	}

	/**
	 * Forget the local verification of the addresses the panel reported as not verified for
	 * this installation. Its own failure is logged and never changes the delivery: the panel
	 * has already queued the email.
	 */
	private static function forget_unverified( MailerResult $result ): void {
		try {
			NotificationRecipientVerification::forget_unverified( $result->unverified() );
		} catch ( \Throwable $throwable ) {
			Logger::log_warning(
				'[messages] The unverified notification recipients could not be updated.',
				array( 'exception' => get_class( $throwable ) )
			);
		}
	}

	/** Whether two addresses are one, without letter case; `''` matches nothing. */
	private static function same_address( string $first, string $second ): bool {
		return '' !== $first && strtolower( $first ) === strtolower( $second );
	}

	/**
	 * The owner's address from the heartbeat, `''` when unknown or not an address.
	 */
	private static function owner_address(): string {
		$email = sanitize_email( InstallationState::account_email() );

		return '' !== $email && (bool) is_email( $email ) ? $email : '';
	}

	/**
	 * Send the locally rendered email through `wp_mail()`, one message to each address with the same
	 * body: no address sees the others. The addresses make one channel outcome: sent when the email reached at least
	 * one of them (so a producer does not repeat it to those it reached), the first error when it
	 * reached none. A throw or a failure for one address never stops the others; the log counts the
	 * addresses that failed, never names them. An empty address is skipped.
	 *
	 * @param string[] $recipients
	 * @param Rendered $rendered
	 */
	private function send_wordpress( NotificationEvent $event, array $recipients, array $rendered ): MailerResult {
		$sent    = 0;
		$failed  = 0;
		$first   = null;
		$dropped = false;
		foreach ( $recipients as $address ) {
			if ( '' === trim( $address ) ) {
				continue;
			}
			$result = $this->attempt(
				NotificationSettingsService::METHOD_WORDPRESS,
				function () use ( $event, $address, $rendered ): MailerResult {
					return $this->wordpress->send( $event, array( $address ), $rendered );
				}
			);
			if ( $result->is_sent() ) {
				++$sent;
				$dropped = $dropped || $result->attachments_dropped();
				continue;
			}
			++$failed;
			$first = $first ?? $result;
		}

		if ( 0 === $sent ) {
			return $first ?? MailerResult::skipped( NotificationSettingsService::METHOD_WORDPRESS, __( 'Add at least one recipient for email reports', 'durabl' ) );
		}
		if ( $failed > 0 ) {
			Logger::log_warning(
				'[messages] A notification email could not be delivered to some recipients.',
				array(
					'transport' => NotificationSettingsService::METHOD_WORDPRESS,
					'failed'    => $failed,
					'count'     => $failed + $sent,
				)
			);
		}

		$result = MailerResult::sent( NotificationSettingsService::METHOD_WORDPRESS );

		return $dropped ? $result->without_attachments() : $result;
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
