<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The per-blog pass of a network-wide activation that did not fit in the activation
 * request ({@see Activator}): background steps, each provisioning the next blogs in id
 * order for {@see BackgroundStep::budget()} and handing the rest to the next step.
 *
 * The cursor ({@see self::OPTION_CURSOR}) is the last blog provisioned, and it exists
 * only while blogs are left. A step travels over the loopback or as a WP-Cron event
 * ({@see BackgroundStep::dispatch()}). A lost one is sent again by the watchdog event or,
 * where WP-Cron cannot reach the site, by the next Network Admin page
 * ({@see self::keep_running()}). A blog no step reaches still provisions itself on its
 * first request ({@see Upgrader::run()}).
 */
class ActivationSweep {

	/** Network option: `{blog, at}`, the last blog provisioned and when the pass last moved. */
	public const OPTION_CURSOR = DURABL_PREFIX . 'activation_cursor';

	public const STEP_HOOK     = DURABL_PREFIX . 'activation_step';
	public const WATCHDOG_HOOK = DURABL_PREFIX . 'activation_watchdog';

	private const LOCK_NAME = 'activation_sweep';

	/** How long a step may be lost before the watchdog runs one. */
	private const WATCHDOG_SECONDS = 5 * MINUTE_IN_SECONDS;

	/** A pass that has not moved for this long, with no step running, lost its step. */
	private const STALE_SECONDS = 3 * BackgroundStep::MAX_SECONDS;

	/** @var SiteProvisioner */
	private $provisioner;

	public function __construct( SiteProvisioner $provisioner ) {
		$this->provisioner = $provisioner;
	}

	/**
	 * Hand the blogs after `$cursor` to the background. The first step is booked once
	 * WordPress has recorded the plugin as network-active: a step sent from inside the
	 * activation hook would load without the plugin and be lost.
	 */
	public static function continue_after( int $cursor ): void {
		// Moved at 0: the first Network Admin page after the activation sends the step.
		self::save( $cursor, 0 );
		add_action( 'activated_plugin', array( self::class, 'start' ), 10, 0 );
	}

	/**
	 * Book a WP-Cron step for where nobody opens Network Admin; that page's first load
	 * sends the step at once ({@see self::keep_running()}). A minute ahead: the cron run
	 * the activation spawned may still be in flight, loaded without the plugin, and it
	 * would consume a step due now with nothing to run it.
	 */
	public static function start(): void {
		if ( false === wp_next_scheduled( self::STEP_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP_HOOK );
		}
		self::book_watchdog();
	}

	/** One step: the next blogs, then the step after it while blogs are left. */
	public function step(): void {
		$more = self::locked(
			function (): bool {
				return $this->advance();
			}
		);

		// Another step holds the lock and books what follows itself.
		if ( null === $more ) {
			return;
		}

		if ( $more ) {
			BackgroundStep::dispatch( DURABL_AJAX_ACTIVATION_STEP, self::STEP_HOOK );
			self::book_watchdog();
		} else {
			// Done: a cron step booked while the loopback ran the pass is left with nothing to do.
			self::unschedule();
		}
	}

	/**
	 * Send a lost step from a Network Admin page: where WP-Cron cannot reach the site
	 * (a CDN, an edge WAF, hairpin NAT), neither the first step nor the watchdog runs.
	 * The page WordPress redirects to after the activation is the first to send it, so
	 * the loopback is detected there rather than in the activation request.
	 */
	public static function keep_running(): void {
		if ( ! is_network_admin() || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		// Read before the lock, so a page loaded while the pass moves never takes it: a
		// step dispatched meanwhile would find it busy and return without booking the next.
		$cursor = self::cursor();
		if ( null === $cursor || ! self::stale( $cursor['at'] ) ) {
			return;
		}

		$lost = self::locked(
			static function (): bool {
				NetworkOptions::unprime( self::OPTION_CURSOR );
				$cursor = self::cursor();
				if ( null === $cursor || ! self::stale( $cursor['at'] ) ) {
					return false;
				}

				self::save( $cursor['blog'], time() );

				return true;
			}
		);

		if ( true === $lost ) {
			BackgroundStep::dispatch( DURABL_AJAX_ACTIVATION_STEP, self::STEP_HOOK );
		}
	}

	/** Whether a pass that last moved at `$at` has lost its step. */
	private static function stale( int $at ): bool {
		$now = time();

		return $at > $now || $now - $at >= self::STALE_SECONDS;
	}

	/**
	 * Stop the pass: a network deactivation leaves no blogs to provision. A step running
	 * now finds the cursor gone and stops after its current blog ({@see self::advance()}).
	 */
	public static function stop(): void {
		NetworkOptions::delete( self::OPTION_CURSOR );
		self::unschedule();
	}

	/** Remove the background pass's events. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::STEP_HOOK );
		Cron::unschedule_hook( self::WATCHDOG_HOOK );
	}

	/** The wall-clock deadline of a step starting now. */
	protected function deadline(): float {
		return microtime( true ) + BackgroundStep::budget();
	}

	/**
	 * Provision the blogs after the cursor until the deadline.
	 *
	 * @return bool Whether blogs are left.
	 */
	private function advance(): bool {
		NetworkOptions::unprime( self::OPTION_CURSOR );
		$cursor = self::cursor();
		if ( null === $cursor ) {
			return false;
		}

		$last = NetworkSites::each_blog_after(
			$cursor['blog'],
			$this->deadline(),
			function (): void {
				$this->provisioner->activate( true, true );
			},
			'activation'
		);

		if ( 0 === $last ) {
			NetworkOptions::delete( self::OPTION_CURSOR );

			return false;
		}

		// A network deactivation deleted the cursor while the blogs were provisioned.
		NetworkOptions::unprime( self::OPTION_CURSOR );
		if ( null === self::cursor() ) {
			return false;
		}

		self::save( $last, time() );

		return true;
	}

	/**
	 * The stored cursor, or null when no blogs are left.
	 *
	 * @return array{blog: int, at: int}|null
	 */
	private static function cursor(): ?array {
		$cursor = NetworkOptions::get( self::OPTION_CURSOR, null );
		if ( ! is_array( $cursor ) || (int) ( $cursor['blog'] ?? 0 ) <= 0 ) {
			return null;
		}

		return array(
			'blog' => (int) $cursor['blog'],
			'at'   => (int) ( $cursor['at'] ?? 0 ),
		);
	}

	private static function save( int $blog, int $at ): void {
		NetworkOptions::update(
			self::OPTION_CURSOR,
			array(
				'blog' => $blog,
				'at'   => $at,
			),
			false
		);
	}

	/**
	 * Run `$callback` under the network lock, or unlocked on a server without advisory
	 * locks rather than never.
	 *
	 * @param callable(): bool $callback
	 * @return bool|null `null` when a step holds the lock.
	 */
	private static function locked( callable $callback ): ?bool {
		$attempt = NamedLock::attempt_network( self::LOCK_NAME, 0, $callback );
		if ( $attempt->acquired() ) {
			return (bool) $attempt->result();
		}

		return $attempt->unsupported() ? $callback() : null;
	}

	private static function book_watchdog(): void {
		if ( false === wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
			wp_schedule_single_event( time() + self::WATCHDOG_SECONDS, self::WATCHDOG_HOOK );
		}
	}
}
