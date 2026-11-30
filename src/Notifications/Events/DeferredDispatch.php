<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Container;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\MailerResult;

defined( 'ABSPATH' ) || exit;

/**
 * Sends notification events after the response is complete, from `shutdown`.
 *
 * For a producer that runs inside a request somebody is waiting on — an administrator saving
 * the firewall mode, a visitor being blocked — and must not make that request wait for a mail
 * server. `queue()` keeps the event and hooks `shutdown` once, at the last priority; the hook
 * completes the response (PHP-FPM's `fastcgi_finish_request()` or LiteSpeed's) and only then
 * hands every queued event to {@see NotificationDispatcher}. That is the order
 * `LoginSecurity\NewDeviceAlert` uses for its email, and the priority matters the same way:
 * core flushes its output buffers on `shutdown` at priority 1, so a finish call before it
 * would cut the response off.
 *
 * - **Never through cron.** An event booked in the cron of the blog serving the request waits
 *   for that blog's next visit, which on a quiet subsite may never come.
 * - **Never throws.** The caller has no one to report to; a failure is logged by class only.
 * - **Under WP-CLI** there is no response to finish, and `shutdown` runs when the command ends.
 * - **The dispatcher is built on demand** from a fresh container: a request blocked at
 *   `plugins_loaded` priority 1 ends before the plugin's own runtime starts, and nothing about
 *   an event is worth starting it for. Only a request that really sends pays this.
 */
final class DeferredDispatch {

	/** Last on `shutdown`, so core's output flush (priority 1) and every other handler ran first. */
	public const PRIORITY = PHP_INT_MAX;

	/**
	 * The events waiting for the end of the request, each with the callback to tell the outcome to.
	 *
	 * @var array<int,array{0:NotificationEvent,1:(callable(MailerResult|null): void)|null}>
	 */
	private static $queue = array();

	/**
	 * Other sends for the end of the request (an account email, D3), run before the events.
	 *
	 * @var array<int,callable(): void>
	 */
	private static $jobs = array();

	/** @var bool */
	private static $hooked = false;

	/** @var (callable(): void)|null */
	private static $finish_response;

	/** @var (callable(): NotificationDispatcher)|null */
	private static $dispatcher;

	/**
	 * Keep an event for the end of the request.
	 *
	 * @param NotificationEvent                         $event The event.
	 * @param (callable(MailerResult|null): void)|null $done  Told the dispatcher's outcome (null: nothing was attempted) once it ran — for a producer that holds a claim to give back when the mail did not go out. Never throws into the request.
	 */
	public static function queue( NotificationEvent $event, ?callable $done = null ): void {
		// The subsite is the one raising it, not the one the send runs on (D14).
		self::$queue[] = array( EventSubsite::attach( $event ), $done );
		self::hook();
	}

	/**
	 * Keep another send for the end of the request, after the response is complete: an account email a
	 * producer raises beside its event (the 2FA lock's own notice to the account holder). Never throws into
	 * the request; a failure is logged by class.
	 *
	 * @param callable(): void $job
	 */
	public static function after_response( callable $job ): void {
		self::$jobs[] = $job;
		self::hook();
	}

	private static function hook(): void {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), self::PRIORITY, 0 );
		}
	}

	/**
	 * `shutdown`: complete the response, then dispatch what was queued.
	 */
	public static function flush(): void {
		self::$hooked = false;

		if ( array() === self::$queue && array() === self::$jobs ) {
			return;
		}

		$events      = self::$queue;
		$jobs        = self::$jobs;
		self::$queue = array();
		self::$jobs  = array();

		try {
			self::finish_response();
		} catch ( \Throwable $throwable ) {
			self::log( $throwable );
		}

		foreach ( $jobs as $job ) {
			try {
				$job();
			} catch ( \Throwable $throwable ) {
				self::log( $throwable );
			}
		}
		if ( array() === $events ) {
			return;
		}

		try {
			$dispatcher = null !== self::$dispatcher ? ( self::$dispatcher )() : ( new Container() )->make( NotificationDispatcher::class );
		} catch ( \Throwable $throwable ) {
			self::log( $throwable );
			return;
		}

		// One event per try: a failure must not cost the rest of the queue, nor a producer its callback
		// (the attack alert gives its window claim back there).
		foreach ( $events as $entry ) {
			$result = null;
			try {
				$result = $dispatcher->dispatch( $entry[0] );
			} catch ( \Throwable $throwable ) {
				self::log( $throwable );
			}

			if ( null === $entry[1] ) {
				continue;
			}
			try {
				( $entry[1] )( $result );
			} catch ( \Throwable $throwable ) {
				self::log( $throwable );
			}
		}
	}

	private static function log( \Throwable $throwable ): void {
		// The class only: a mailer exception's message can carry an address.
		Logger::log_error( '[messages] A notification event could not be sent.', array( 'error' => get_class( $throwable ) ) );
	}

	/**
	 * Replace the response-finishing call and the dispatcher factory. For tests.
	 *
	 * @param (callable(): void)|null                   $finish_response
	 * @param (callable(): NotificationDispatcher)|null $dispatcher
	 */
	public static function use_for_tests( ?callable $finish_response, ?callable $dispatcher ): void {
		self::$finish_response = $finish_response;
		self::$dispatcher      = $dispatcher;
	}

	/**
	 * Drop everything queued and the hook flag. For tests.
	 */
	public static function reset(): void {
		self::$queue           = array();
		self::$jobs            = array();
		self::$hooked          = false;
		self::$finish_response = null;
		self::$dispatcher      = null;
	}

	private static function finish_response(): void {
		if ( null !== self::$finish_response ) {
			( self::$finish_response )();

			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}
}
