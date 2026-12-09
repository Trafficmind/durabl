<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Connected transport: queues a notification email through the Trafficmind
 * platform. The platform renders its own template, so this transport consumes
 * the structured event and ignores the standalone rendered body.
 *
 * Every event, the scan report and the delivery test included, goes to
 * `POST /wordpress/notification` as {@see NotificationEvent::to_wire()} — no markup.
 * The account owner is always included by the platform. The additional addresses are
 * exactly the list {@see DeliveryResolver::plan()} assigns to this call; this transport
 * does not decide who is eligible. The panel answers with the sent addresses it does not
 * hold as verified under the site's restricted key (`unverified`), carried on the result.
 *
 * The recipient records belong to the site's restricted key, so a call that names
 * recipients carries the registered key as proof ({@see PlatformConnection::send_notification()}).
 * While the key is not registered, such a call is not made: the result is an error, and
 * {@see DeliveryResolver::deliver()} sends the owner and the recipients through `wp_mail()`
 * as its fallback. This transport never registers the key: a recipient request does, and a
 * refusal of the key on a send or a recipient call books {@see RecipientKeyRegistration}.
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
	 * @param string[]          $recipients The additional addresses of this call, sent as `recipients` when any.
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
			$wire            = $event->to_wire();
			$unsubscribe_url = ReportLinks::unsubscribe();
			if ( '' !== $unsubscribe_url ) {
				$wire['unsubscribe_url'] = $unsubscribe_url;
			}
			$sent = NotificationSettingsService::sanitize_recipients( $recipients );
			if ( array() !== $sent ) {
				// The panel would refuse the recipients without a key it accepts as proof.
				if ( ! RestrictedKey::usable() ) {
					return MailerResult::error( $this->name(), __( 'The site is not registered with the notification service for additional recipients yet', 'durabl' ) );
				}
				$wire['recipients'] = $sent;
			}

			// Success is "no exception"; the body only adds the unverified addresses.
			$response = $this->connection->send_notification( $wire );
			if ( array() !== $sent ) {
				RecipientKeyRegistration::proof_accepted();
			}

			// Use the plugin's own canonical report URL (already in the event's data),
			// not a value echoed back by the service. The report lives only in
			// wp-admin, so the link is known locally — never trust a round-tripped
			// URL into the stored delivery status or the admin UI.
			$report_url = (string) ( $event->data()['report_url'] ?? '' );

			$result = MailerResult::sent( $this->name(), '' !== $report_url ? $report_url : null );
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

		// The panel accepted the notification: nothing read from its answer turns that into an error.
		try {
			return $result->with_unverified( self::unverified( $response, $sent ) );
		} catch ( \Throwable $exception ) {
			return $result;
		}
	}

	/**
	 * The addresses of this call the panel reports as not verified under the site's
	 * restricted key: its `unverified` list, read only when it is a list of strings and only as far as it
	 * names addresses sent in this call (compared without letter case). Anything else in
	 * the answer is ignored, and so is the list when no address was sent.
	 *
	 * @param mixed    $response The unwrapped answer of the notification route.
	 * @param string[] $sent     The `recipients` of this call.
	 * @return string[] The sent addresses, as sent.
	 */
	private static function unverified( $response, array $sent ): array {
		if ( array() === $sent || ! is_array( $response ) || ! isset( $response['unverified'] ) ) {
			return array();
		}
		$reported = $response['unverified'];
		if ( ! is_array( $reported ) || array_values( $reported ) !== $reported ) {
			return array();
		}
		$keys = array();
		foreach ( $reported as $email ) {
			if ( ! is_string( $email ) ) {
				return array();
			}
			$keys[ strtolower( trim( $email ) ) ] = true;
		}

		$unverified = array();
		foreach ( $sent as $email ) {
			if ( isset( $keys[ strtolower( $email ) ] ) ) {
				$unverified[] = $email;
			}
		}

		return $unverified;
	}
}
