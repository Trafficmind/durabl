<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Notifications\Events\NotificationEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Connected transport: queues a notification email through the Trafficmind
 * platform. The platform renders its own template, so this transport consumes
 * the structured event and ignores the standalone rendered body.
 *
 * Every event, the scan report and the delivery test included, goes to
 * `POST /wordpress/notification` as {@see NotificationEvent::to_wire()} — no markup, no address.
 *
 * It is the account owner's channel alone ({@see DeliveryResolver}): the platform
 * mails the email address of the Trafficmind account that owns the installation,
 * and the request carries no address.
 *
 * @phpstan-import-type Rendered from Mailer
 */
class ConnectedMailer implements Mailer {

	/** @var PlatformConnection */
	private $connection;

	public function __construct(
		PlatformConnection $connection
	) {
		$this->connection = $connection;
	}

	public function name(): string {
		return NotificationSettingsService::METHOD_SERVICE;
	}

	/**
	 * Queue the event on the connected platform account.
	 *
	 * @param NotificationEvent $event      The event; its `data` is what the platform renders from.
	 * @param string[]          $recipients Unused by this transport: the platform addresses the account owner.
	 * @param Rendered          $rendered   Unused by this transport.
	 */
	public function send( NotificationEvent $event, array $recipients, array $rendered ): MailerResult {
		// A delivery test (Send test) and a real event read differently: only the first is a test.
		$test = $event->is_test();

		if ( ! AccessGate::connected() ) {
			if ( $test ) {
				$error = __( 'Connect your Trafficmind account before sending a test report', 'durabl' );
			} else {
				$error = __( 'Account is not connected', 'durabl' );
			}

			return MailerResult::error( $this->name(), $error );
		}

		try {
			// Success is "no exception"; the response body is not consumed.
			$this->connection->send_notification( $event->to_wire() );

			// Use the plugin's own canonical report URL (already in the event's data),
			// not a value echoed back by the service. The report lives only in
			// wp-admin, so the link is known locally — never trust a round-tripped
			// URL into the stored delivery status or the admin UI.
			$report_url = (string) ( $event->data()['report_url'] ?? '' );

			return MailerResult::sent( $this->name(), '' !== $report_url ? $report_url : null );
		} catch ( ApiException $exception ) {
			// An if/else rather than a ternary: wp-cli attaches a translators comment to every
			// string starting on the line after it, and where a `//` comment ends depends on the
			// PHP version (the token carries its newline before PHP 8.0). Next to a second
			// string, the comment then reached it on PHP 7.4 only, so the extracted template
			// depended on the stand it was built on.
			if ( $exception->status > 0 ) {
				// translators: %d is the HTTP status code returned by the reporting service.
				$error = sprintf( __( 'Service rejected the notification (HTTP %d)', 'durabl' ), $exception->status );
			} else {
				$error = __( 'Could not reach the notification service', 'durabl' );
			}

			return MailerResult::error( $this->name(), $error );
		} catch ( \Throwable $exception ) {
			if ( $test ) {
				$error = __( 'The connected email service could not send the test report', 'durabl' );
			} else {
				$error = __( 'Connected delivery failed', 'durabl' );
			}

			return MailerResult::error( $this->name(), $error );
		}
	}
}
