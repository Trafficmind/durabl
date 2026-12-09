<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Container;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Notifications\MailerResult;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\FirewallEventPresenter;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Tools\FixedWindowCounter;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\Utf8;
use Durabl\Plugin\Waf\RateLimits\RateLimitFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * The source of `firewall.attack_threshold` and `firewall.ip_blocked` on the **local** pipeline: it
 * looks at every request that ends blocked and, when the attack event is on, counts it; and it hears
 * every address a rate limit rule bans ({@see RateLimitFirewall::AUTO_BLOCK_HOOK}), which is what
 * "IP address blocked" announces — a ban, not one blocked request (an OWASP match blocks a request,
 * not the address).
 *
 * **Registered with the local pipeline and nowhere else** (`Waf\WafKernel::register()`, beside
 * `RequestRecorder`). A proxied domain registers none of it, so on the edge this class never runs
 * and the Trafficmind panel — the only one that sees those blocks — originates both events there
 * (`Notifications/CLAUDE.md` → Edge-originated firewall events).
 *
 * **Where a block is counted: `shutdown`, from the final verdict.** `Request::set_verdict()` is
 * called by every layer, but not always for a block (OWASP in log mode records a score under the
 * `proxy` type, a challenge is its own type), and "the latest call wins". The verdict a request ends
 * with, read once at `shutdown`, is the one the recorder logs and the one the visitor met: counted
 * when it is one of {@see RequestLogType::SYSTEM_TYPES_BLOCK} except the AI crawler layer — an
 * operator's own policy, so a crawler hitting a blocked path is no attack. One request, one count,
 * whatever the layers did on the way. `shutdown` runs after the block page is served, so the count
 * never delays the answer, and core's own handler has flushed the output by then.
 *
 * **The hot path.** A request that is not blocked is `null === $type` and pays one method call and
 * one `in_array()`. A blocked one reads {@see FirewallWatch} (an autoloaded, primed option: no query)
 * and, when neither event is on, stops there. The rest is paid only by a blocked request on an
 * installation that switched an event on:
 * - the attack counter is {@see FixedWindowCounter} over a **network** key — the firewall is one
 *   for the network. Once the window has announced, a block reads that claim and stops, so the
 *   flood the event reports costs reads, not writes. The claim is given back (and the alert rests a
 *   minute) when the deferred send does not go out, so a mail that never left cannot silence the window. Without a persistent object cache one count is
 *   about two reads and a write on one `wp_options` row pair, the marker check two reads: **two
 *   rows in total, however long the flood**, and a few queries per blocked request, which the
 *   block's own `request_logs` insert already costs. With one, nothing touches the database;
 * - the address memory is {@see IpBlockMemory}, bounded, and is asked only while the alert limit
 *   has room and the hourly budget of {@see self::NEW_ADDRESSES_PER_HOUR} first sightings is open.
 *
 * **The window is fixed, not sliding.** {@see FixedWindowCounter} opens a window with its first hit and
 * lets it expire `minutes` later, so a burst split across two windows can stay under the threshold
 * in both. The email says "N blocks within the window", not "the last N minutes".
 *
 * **Never inline, never throws.** The email waits for the end of the request
 * ({@see DeferredDispatch}); a failure here is swallowed, because a block must stay a block.
 */
final class BlockWatcher {

	/** First sightings of an address `firewall.ip_blocked` may record in an hour, whatever the alert limit. */
	public const NEW_ADDRESSES_PER_HOUR = 60;

	/** Rows of the alert's recent requests: the banning request and the ones before it. */
	private const RECENT_REQUESTS = 5;

	private const ATTACK_BUCKET = 'fw_attack';
	private const ATTACK_SENT   = 'fw_attack_sent';

	/** The lock the window's claim is taken under, and how long a crossing request waits for it. */
	private const CLAIM_LOCK      = 'fw_attack_claim';
	private const CLAIM_LOCK_WAIT = 2;
	private const ATTACK_PAUSE    = 'fw_attack_pause';
	private const ADDRESS_NEW     = 'fw_ip_new';
	private const NETWORK_KEY     = 'network';

	/** Seconds the attack alert rests after a send that did not go out, or while the alert limit is spent. */
	private const RETRY_PAUSE = MINUTE_IN_SECONDS;

	/** @var AlertLimiter|null */
	private static $limiter;

	/** @var BlockSummary|null */
	private static $summary;

	public static function register(): void {
		add_action( 'shutdown', array( self::class, 'inspect' ), 10, 0 );
		add_action( RateLimitFirewall::AUTO_BLOCK_HOOK, array( self::class, 'on_auto_block' ), 10, 3 );
	}

	/**
	 * Block verdicts the events count: every blocking layer but the AI crawler one.
	 *
	 * @return string[]
	 */
	public static function counted_types(): array {
		return array_values( array_diff( RequestLogType::SYSTEM_TYPES_BLOCK, array( RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER ) ) );
	}

	/**
	 * `shutdown`: count the request when it ended blocked.
	 */
	public static function inspect(): void {
		$request = Request::instance();
		$type    = $request->get_verdict_system_type();

		if ( null === $type || ! in_array( $type, self::counted_types(), true ) ) {
			return;
		}

		$attack = FirewallWatch::read()['attack'];
		if ( ! $attack['on'] ) {
			return;
		}

		try {
			$event = self::attack_event( $attack );
			if ( null !== $event ) {
				DeferredDispatch::queue(
					$event,
					static function ( $result ) use ( $attack ): void {
						self::settle_attack( $attack, $result );
					}
				);
			}
		} catch ( \Throwable $throwable ) {
			// A block must stay a block: nothing here may reach the visitor or the log's own commit.
			return;
		}
	}

	/**
	 * {@see RateLimitFirewall::AUTO_BLOCK_HOOK}: a rate limit rule banned an address.
	 *
	 * @param mixed $client  The banned address, or an IPv6 client's /64.
	 * @param mixed $rule    The rule's name.
	 * @param mixed $seconds How long the ban lasts.
	 */
	public static function on_auto_block( $client = '', $rule = '', $seconds = 0 ): void {
		if ( ! is_string( $client ) || '' === $client || ! FirewallWatch::read()['ip']['on'] ) {
			return;
		}

		try {
			$event = self::address_event( Request::instance(), $client, is_string( $rule ) ? $rule : '', (int) $seconds );
			if ( null !== $event ) {
				DeferredDispatch::queue( $event );
			}
		} catch ( \Throwable $throwable ) {
			// A ban must stay a ban: nothing here may reach the visitor.
			return;
		}
	}

	/**
	 * Count one block; the event when this one crossed the threshold and the window had not announced yet.
	 *
	 * @param array{attacks:int,minutes:int} $attack
	 */
	private static function attack_event( array $attack ): ?NotificationEvent {
		$window = $attack['minutes'] * MINUTE_IN_SECONDS;
		// A different threshold or window is a different counter: changing either starts clean.
		$key = $attack['minutes'] . ':' . $attack['attacks'];

		// Announced already in this window: the flood goes on, the count no longer matters.
		if ( FixedWindowCounter::hits( self::ATTACK_SENT, $key, true ) > 0 ) {
			return null;
		}
		// Resting after a send that did not go out (or a spent alert limit): reads only, so a failing
		// mail server is tried once a minute, not once per blocked request.
		if ( FixedWindowCounter::hits( self::ATTACK_PAUSE, $key, true ) > 0 ) {
			return null;
		}

		if ( ! FixedWindowCounter::exceeded( self::ATTACK_BUCKET, $key, $attack['attacks'], $window, true ) ) {
			return null;
		}

		// The type's hourly limit may be spent: do not claim the window for an email it would drop.
		if ( ! self::limiter()->would_allow( EventCatalogue::FIREWALL_ATTACK_LIMIT ) ) {
			self::pause_attack( $key );
			return null;
		}

		// Two requests can cross together: only the first claims the window and sends. Without a
		// persistent object cache the counter is a read and a write, so the claim is taken under a
		// network lock (unserialised where the database takes none, as before). The claim is given
		// back by settle_attack() when the mail does not go out.
		$claim   = static function () use ( $key, $window ): bool {
			return ! FixedWindowCounter::exceeded( self::ATTACK_SENT, $key, 1, $window, true );
		};
		$claimed = NamedLock::with_network( self::CLAIM_LOCK, self::CLAIM_LOCK_WAIT, $claim );
		if ( ! ( null === $claimed ? $claim() : $claimed ) ) {
			return null;
		}

		$observed = max( $attack['attacks'] + 1, FixedWindowCounter::hits( self::ATTACK_BUCKET, $key, true ) );
		$summary  = self::summary()->for_window( time() - $window );

		return new NotificationEvent(
			EventCatalogue::FIREWALL_ATTACK_LIMIT,
			array(
				'attacks'        => $observed,
				'threshold'      => $attack['attacks'],
				'window_minutes' => $attack['minutes'],
				'occurred_at'    => current_time( 'mysql', true ),
			) + $summary
		);
	}

	/**
	 * After the deferred send: keep the window's claim when the mail went out, or when nobody is
	 * configured to get it (a retry every minute of an attack would reach no one); otherwise give it
	 * back, so the alert is not silenced for the window by an email that never left, and rest a minute.
	 *
	 * @param array{attacks:int,minutes:int} $attack
	 * @param MailerResult|null              $result The dispatcher's outcome, null when nothing was attempted.
	 */
	private static function settle_attack( array $attack, $result ): void {
		if ( $result instanceof MailerResult && ( $result->is_sent() || $result->is_skipped() ) ) {
			return;
		}

		$key = $attack['minutes'] . ':' . $attack['attacks'];
		FixedWindowCounter::forget( self::ATTACK_SENT, $key, true );
		self::pause_attack( $key );
	}

	private static function pause_attack( string $key ): void {
		FixedWindowCounter::exceeded( self::ATTACK_PAUSE, $key, PHP_INT_MAX, self::RETRY_PAUSE, true );
	}

	/**
	 * The event for an address banned for the first time in a day, when it may be sent at all; the
	 * request that crossed the rule names the path. `$subject` is the banned client (an IPv6 /64).
	 */
	private static function address_event( Request $request, string $subject, string $rule, int $seconds ): ?NotificationEvent {
		$ip = $request->get_ip();

		// Cheapest refusals first, and the write last: a flood must not write markers past the hourly
		// budget of first sightings. Over its alert limit the event goes into the hourly summary, so
		// the limit holds nothing back here.
		if ( FixedWindowCounter::hits( self::ADDRESS_NEW, self::NETWORK_KEY, true ) >= self::NEW_ADDRESSES_PER_HOUR ) {
			return null;
		}
		if ( IpBlockMemory::seen( $subject ) ) {
			return null;
		}
		if ( ! IpBlockMemory::remember( $subject ) ) {
			return null;
		}
		FixedWindowCounter::exceeded( self::ADDRESS_NEW, self::NETWORK_KEY, PHP_INT_MAX, HOUR_IN_SECONDS, true );

		return ( new NotificationEvent(
			EventCatalogue::FIREWALL_IP_BLOCKED,
			array(
				// The privacy switch of Live Traffic holds for the email too: no full address while it is on.
				'ip'          => LiveTrafficSettingsService::anonymize_ip() ? IpUtil::anonymize( $ip ) : $ip,
				'layer'       => RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT,
				'rule'        => Utf8::cut( $rule, 200 ),
				'duration'    => max( 0, $seconds ),
				'path'        => self::path( $request ),
				'requests'    => self::requests( $request, $ip ),
				'country'     => $request->get_country(),
				// Looked up on the real address: a network names no one, and both copies show it (D2).
				'network'     => ReportFormat::network( $ip ),
				'occurred_at' => current_time( 'mysql', true ),
			) + LoginEventFacts::device_families_of( $request->get_user_agent() )
		) )->with_addresses( array( '' => $ip ) );
	}

	/**
	 * The request path, never its query: secrets redacted like the log does, control characters
	 * dropped, at most 200 bytes.
	 */
	private static function path( Request $request ): string {
		return self::clean_path( $request->get_logged_path() );
	}

	private static function clean_path( string $path ): string {
		return Utf8::cut( Utf8::clean( Redactor::redact_path( $path ) ), 200 );
	}

	/**
	 * The banning request, answered with 429, and the address's latest requests before it in the
	 * request log of the last day, newest first. The log is read only while it keeps full
	 * addresses: an anonymized one is a whole subnet's.
	 *
	 * @return array<int,array{at:string,method:string,path:string,status?:int}>
	 */
	private static function requests( Request $request, string $ip ): array {
		$requests = array();
		$path     = self::path( $request );
		if ( '' !== $path ) {
			$requests[] = array(
				'at'     => current_time( 'mysql', true ),
				'method' => self::method( $request->get_method() ),
				'path'   => $path,
				'status' => 429,
			);
		}
		if ( LiveTrafficSettingsService::anonymize_ip() ) {
			return $requests;
		}

		try {
			$logged = ( new RequestLogsRepository() )->recent_for_ip( $ip, time() - DAY_IN_SECONDS, self::RECENT_REQUESTS - 1 );
		} catch ( \Throwable $throwable ) {
			// The alert goes without the history rather than not at all.
			$logged = null;
		}
		foreach ( null !== $logged ? $logged : array() as $row ) {
			$path = self::clean_path( $row['path'] );
			if ( '' === $path ) {
				continue;
			}
			$entry = array(
				'at'     => $row['created_at'],
				'method' => self::method( $row['method'] ),
				'path'   => $path,
			);
			if ( $row['response_status'] >= 100 && $row['response_status'] <= 599 ) {
				$entry['status'] = $row['response_status'];
			}
			$requests[] = $entry;
		}

		return $requests;
	}

	/** An HTTP method as a token of up to ten capital letters, '' for anything else. */
	private static function method( string $method ): string {
		$method = strtoupper( $method );

		return 1 === preg_match( '/^[A-Z]{1,10}$/D', $method ) ? $method : '';
	}

	private static function limiter(): AlertLimiter {
		if ( null === self::$limiter ) {
			self::$limiter = ( new Container() )->make( AlertLimiter::class );
		}

		return self::$limiter;
	}

	private static function summary(): BlockSummary {
		if ( null === self::$summary ) {
			self::$summary = new BlockSummary( new RequestLogsRepository(), ( new Container() )->make( FirewallEventPresenter::class ) );
		}

		return self::$summary;
	}

	/**
	 * Replace the collaborators. For tests.
	 *
	 * @param AlertLimiter|null $limiter
	 * @param BlockSummary|null $summary
	 */
	public static function use_for_tests( $limiter, $summary ): void {
		self::$limiter = $limiter;
		self::$summary = $summary;
	}
}
