<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The alert limit (spec D7): at most N emails an hour **for each event type**, in a sliding hour.
 *
 * - **Critical events are never held back** ({@see EventCatalogue::is_critical()}): an attacker who
 *   floods a frequent alert must not silence "New administrator" or "Firewall turned off".
 * - **Batched events** ({@see EventCatalogue::is_batched()}) over the limit are not lost: the
 *   dispatcher hands them to {@see AlertDigest}, which mails them together an hour later.
 * - **Other events over the limit are dropped**, counted, and the first drop per type in an hour logged.
 *
 * The counts are one network option of minute buckets per event (`{event: {minute: [sent, batched,
 * skipped]}}`, at most 60 per event), written under a network lock. The settings are the main
 * site's, whichever blog asks. A test send never reaches this class.
 */
class AlertLimiter {

	public const OPTION = DURABL_PREFIX . 'notify_alert_counts';

	public const WINDOW_SECONDS = HOUR_IN_SECONDS;

	/** The sliding hour in minute buckets. */
	private const WINDOW_MINUTES = 60;

	public const SEND  = 'send';
	public const BATCH = 'batch';
	public const DROP  = 'drop';

	private const LOCK         = 'notify_alert_counts';
	private const LOCK_TIMEOUT = 2;

	private const SENT    = 0;
	private const BATCHED = 1;
	private const SKIPPED = 2;

	/** @var NotificationSettingsService */
	private $settings;

	public function __construct( NotificationSettingsService $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Decide one email of `$event_id` and count it: {@see self::SEND}, {@see self::BATCH} or {@see self::DROP}.
	 */
	public function admit( string $event_id ): string {
		if ( EventCatalogue::is_critical( $event_id ) ) {
			return self::SEND;
		}

		$limit = $this->limit();
		if ( null === $limit ) {
			return self::SEND;
		}

		return $this->locked(
			function () use ( $event_id, $limit ): string {
				$counts   = $this->read();
				$sent     = self::sum( $counts, $event_id, self::SENT );
				$decision = $sent < $limit ? self::SEND : ( EventCatalogue::is_batched( $event_id ) ? self::BATCH : self::DROP );

				$slot    = array(
					self::SEND  => self::SENT,
					self::BATCH => self::BATCHED,
					self::DROP  => self::SKIPPED,
				)[ $decision ];
				$minute  = self::minute();
				$current = $counts[ $event_id ][ $minute ] ?? array( 0, 0, 0 );

				++$current[ $slot ];
				$counts[ $event_id ][ $minute ] = $current;
				NetworkOptions::update( self::OPTION, $counts, false );

				if ( self::DROP === $decision && 1 === self::sum( $counts, $event_id, self::SKIPPED ) ) {
					Logger::log_warning(
						'[messages] The hourly alert limit for an event type was reached; further emails of that type are dropped for now.',
						array( 'event' => $event_id )
					);
				}

				return $decision;
			}
		);
	}

	/**
	 * Give back the slot {@see self::admit()} counted for an email that was never handed to a transport
	 * (its template failed), so a broken template does not spend the type's hour.
	 */
	public function release( string $event_id ): void {
		$this->locked(
			function () use ( $event_id ): string {
				$counts = $this->read();
				$minute = self::minute();
				if ( ( $counts[ $event_id ][ $minute ][ self::SENT ] ?? 0 ) > 0 ) {
					--$counts[ $event_id ][ $minute ][ self::SENT ];
					NetworkOptions::update( self::OPTION, $counts, false );
				}

				return '';
			}
		);
	}

	/**
	 * Whether an email of `$event_id` would go out (sent or batched), **without counting**. A producer
	 * that writes something before it dispatches (a per-address marker, a claimed window, "already
	 * announced" state) asks first. A read only: a concurrent request may take the last slot.
	 */
	public function would_allow( string $event_id ): bool {
		if ( EventCatalogue::is_critical( $event_id ) || EventCatalogue::is_batched( $event_id ) ) {
			return true;
		}

		$limit = $this->limit();

		return null === $limit || self::sum( $this->read(), $event_id, self::SENT ) < $limit;
	}

	/**
	 * What the limit held back in the last hour, over every event: dropped, and put into the summary.
	 *
	 * @return array{skipped:int,batched:int}
	 */
	public function held_back(): array {
		$counts  = $this->read();
		$skipped = 0;
		$batched = 0;
		foreach ( array_keys( $counts ) as $event_id ) {
			$skipped += self::sum( $counts, (string) $event_id, self::SKIPPED );
			$batched += self::sum( $counts, (string) $event_id, self::BATCHED );
		}

		return array(
			'skipped' => $skipped,
			'batched' => $batched,
		);
	}

	/** The hourly limit, or null while it is off. Read on the main site. */
	private function limit(): ?int {
		return ScanSites::within(
			ScanSites::main_site_id(),
			function (): ?int {
				return $this->settings->alert_limit_enabled() ? $this->settings->alert_limit_per_hour() : null;
			}
		);
	}

	/**
	 * The stored buckets, minutes older than the window removed.
	 *
	 * @return array<string,array<int,array{0:int,1:int,2:int}>>
	 */
	private function read(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$oldest = self::minute() - self::WINDOW_MINUTES + 1;
		$counts = array();
		foreach ( $stored as $event_id => $buckets ) {
			if ( ! is_string( $event_id ) || ! is_array( $buckets ) ) {
				continue;
			}
			foreach ( $buckets as $minute => $bucket ) {
				if ( (int) $minute < $oldest || ! is_array( $bucket ) ) {
					continue;
				}
				$counts[ $event_id ][ (int) $minute ] = array(
					(int) ( $bucket[ self::SENT ] ?? 0 ),
					(int) ( $bucket[ self::BATCHED ] ?? 0 ),
					(int) ( $bucket[ self::SKIPPED ] ?? 0 ),
				);
			}
		}

		return $counts;
	}

	/**
	 * One count of an event over the hour.
	 *
	 * @param array<string,array<int,array{0:int,1:int,2:int}>> $counts
	 * @param 0|1|2                                              $slot
	 */
	private static function sum( array $counts, string $event_id, int $slot ): int {
		$total = 0;
		foreach ( $counts[ $event_id ] ?? array() as $bucket ) {
			$total += $bucket[ $slot ];
		}

		return $total;
	}

	private static function minute(): int {
		return (int) floor( time() / MINUTE_IN_SECONDS );
	}

	/**
	 * Run a read-modify-write under the network lock; unserialised where the database takes no
	 * advisory locks or the wait ran out (a count may then be off by one, an email never lost).
	 *
	 * @param callable(): string $body
	 */
	private function locked( callable $body ): string {
		$result = NamedLock::with_network( self::LOCK, self::LOCK_TIMEOUT, $body );

		return is_string( $result ) ? $result : $body();
	}
}
