<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The hourly summary (`digest.batched`) of batched events the alert limit held back (spec D7).
 *
 * The first event held back opens the summary and books {@see self::HOOK} an hour later; every event
 * after it is added (counted per type, the first {@see self::MAX_ITEMS} kept with address and time).
 * The summary is sent through the dispatcher like any event, outside switches and the limit, and is
 * cleared only once it went out; a failed send is tried again {@see self::RETRY_SECONDS} later.
 *
 * One network option, changed under a network lock. The cron event is booked on the blog whose request
 * opened the summary; the hourly report tick on every blog flushes a due summary too, so a lost event
 * delays it by an hour at most.
 */
class AlertDigest {

	public const OPTION = DURABL_PREFIX . 'notify_digest';

	public const HOOK = DURABL_PREFIX . 'notify_digest';

	public const MAX_ITEMS = 50;

	private const DELAY_SECONDS = HOUR_IN_SECONDS;
	private const RETRY_SECONDS = 15 * MINUTE_IN_SECONDS;

	private const LOCK         = 'notify_digest';
	private const LOCK_TIMEOUT = 2;

	/**
	 * Add one held-back event; the first one opens the summary and books its send.
	 */
	public static function add( NotificationEvent $event ): void {
		self::locked(
			static function () use ( $event ): void {
				$digest = self::read();
				if ( null === $digest ) {
					$digest = array(
						'opened_at'   => time(),
						'alert_limit' => NotificationSettingsService::current_alert_limit_per_hour(),
						'counts'      => array(),
						'items'       => array(),
					);
					self::book( time() + self::DELAY_SECONDS );
				}

				$id                      = $event->id();
				$digest['counts'][ $id ] = (int) ( $digest['counts'][ $id ] ?? 0 ) + 1;
				if ( count( $digest['items'] ) < self::MAX_ITEMS ) {
					$data              = $event->data();
					$digest['items'][] = array(
						'event'       => $id,
						'ip'          => (string) ( $data['ip'] ?? '' ),
						'occurred_at' => (string) ( $data['occurred_at'] ?? current_time( 'mysql', true ) ),
					);
				}

				NetworkOptions::update( self::OPTION, $digest, false );
			}
		);
	}

	/**
	 * Send the summary when it is due (the hook, and the hourly report tick). Nothing due is a no-op.
	 *
	 * Taken out under the lock and sent outside it, so a slow mail server never holds {@see self::add()};
	 * a send that did not go out is put back and tried again later; one with nobody to receive it is dropped.
	 */
	public static function flush( NotificationDispatcher $dispatcher ): void {
		$taken = null;
		self::locked(
			static function () use ( &$taken ): void {
				$digest = self::read();
				if ( null !== $digest && time() >= $digest['opened_at'] + self::DELAY_SECONDS ) {
					$taken = $digest;
					NetworkOptions::delete( self::OPTION );
				}
			}
		);
		if ( null === $taken ) {
			return;
		}

		$result = $dispatcher->dispatch( new NotificationEvent( EventCatalogue::DIGEST_BATCHED, self::data( $taken ) ) );
		// Sent, or nobody is configured to receive it: put back only a summary a retry could deliver.
		if ( null !== $result && ( $result->is_sent() || $result->is_skipped() ) ) {
			return;
		}

		self::locked(
			static function () use ( $taken ): void {
				$digest = self::read();
				if ( null !== $digest ) {
					$taken['opened_at'] = min( $taken['opened_at'], $digest['opened_at'] );
					foreach ( $digest['counts'] as $id => $count ) {
						$taken['counts'][ $id ] = (int) ( $taken['counts'][ $id ] ?? 0 ) + $count;
					}
					$taken['items'] = array_slice( array_merge( $taken['items'], $digest['items'] ), 0, self::MAX_ITEMS );
				}
				NetworkOptions::update( self::OPTION, $taken, false );
				self::book( time() + self::RETRY_SECONDS );
			}
		);
	}

	/** Clear the booked send (uninstall, cron teardown). */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::HOOK );
	}

	/**
	 * The event's data, as {@see EventCatalogue::data_contract()} names it.
	 *
	 * @param array{opened_at:int,alert_limit:int,counts:array<string,int>,items:array<int,array{event:string,ip:string,occurred_at:string}>} $digest
	 * @return array<string,mixed>
	 */
	private static function data( array $digest ): array {
		$counts = array();
		foreach ( $digest['counts'] as $id => $count ) {
			$counts[] = array(
				'event' => (string) $id,
				'count' => (int) $count,
			);
		}

		return array(
			'period_start' => gmdate( 'Y-m-d H:i:s', $digest['opened_at'] ),
			'period_end'   => current_time( 'mysql', true ),
			'total'        => (int) array_sum( $digest['counts'] ),
			'alert_limit'  => $digest['alert_limit'] > 0 ? $digest['alert_limit'] : NotificationSettingsService::current_alert_limit_per_hour(),
			'counts'       => $counts,
			'items'        => $digest['items'],
		);
	}

	/**
	 * The stored summary, null when none is open.
	 *
	 * @return array{opened_at:int,alert_limit:int,counts:array<string,int>,items:array<int,array{event:string,ip:string,occurred_at:string}>}|null
	 */
	private static function read(): ?array {
		$stored = NetworkOptions::get( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['opened_at'] ) ) {
			return null;
		}

		$counts = array();
		foreach ( (array) ( $stored['counts'] ?? array() ) as $id => $count ) {
			if ( EventCatalogue::is_batched( (string) $id ) ) {
				$counts[ (string) $id ] = (int) $count;
			}
		}
		$items = array();
		foreach ( (array) ( $stored['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && EventCatalogue::is_batched( (string) ( $item['event'] ?? '' ) ) ) {
				$items[] = array(
					'event'       => (string) $item['event'],
					'ip'          => (string) ( $item['ip'] ?? '' ),
					'occurred_at' => (string) ( $item['occurred_at'] ?? '' ),
				);
			}
		}

		$limit = (int) ( $stored['alert_limit'] ?? 0 );
		return array(
			'opened_at'   => (int) $stored['opened_at'],
			'alert_limit' => $limit >= 1 && $limit <= 1000 ? $limit : 0,
			'counts'      => $counts,
			'items'       => array_slice( $items, 0, self::MAX_ITEMS ),
		);
	}

	private static function book( int $at ): void {
		Cron::unschedule_hook( self::HOOK );
		wp_schedule_single_event( $at, self::HOOK );
	}

	/**
	 * Run a read-modify-write under the network lock; unserialised where the database takes no
	 * advisory locks or the wait ran out.
	 *
	 * @param callable(): void $body
	 */
	private static function locked( callable $body ): void {
		$ran = NamedLock::with_network(
			self::LOCK,
			self::LOCK_TIMEOUT,
			static function () use ( $body ): bool {
				$body();
				return true;
			}
		);
		if ( true !== $ran ) {
			$body();
		}
	}
}
