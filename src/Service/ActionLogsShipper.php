<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\SubscriptionState;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\AuditLogConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Model\ActionLog;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Repository\ActionLogsRepository;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the audit log to the platform while the installation has a live subscription
 * granting {@see FeaturesState::AUDIT_LOG_HISTORY} and the "Diagnostic logs" agreement ({@see ConsentService::AGREEMENT_LOG_SHARING}): the
 * platform keeps two years of what this site keeps for {@see ActionLogsService::retention_days()}
 * days. Both halves of the list go, each behind its own cursor: the records of
 * `action_logs` and the sign-ins of `login_attempts`, and a failure of one half does
 * not hold the other back.
 *
 * Runs hourly, and within minutes of a request that wrote a record, so the platform is
 * at most minutes behind. A record younger than a minute waits for the next run
 * ({@see self::settled()}), and so does what a run left past its batch budget. A failed
 * batch leaves its cursor in place for the next run. A batch of either half the panel
 * refuses as invalid (a 400/422 in its error envelope), or one this site cannot
 * encode, is halved until the record it refuses stands alone, and that record is
 * skipped: one record the panel never takes must not hold every record behind it back
 * for good.
 */
class ActionLogsShipper {

	public const SHIP_HOOK = DURABL_PREFIX . 'ship_action_logs';

	/** Id of the last `action_logs` record sent. */
	public const OPTION_LOG_CURSOR = DURABL_PREFIX . 'action_logs_ship_cursor';

	/** Id of the last `login_attempts` row sent. */
	public const OPTION_LOGIN_CURSOR = DURABL_PREFIX . 'action_logs_ship_login_cursor';

	/** Records per request, the most the panel takes. */
	private const BATCH = 100;

	/**
	 * Batches per source per run: 1 200 records each, and the two sources together stay
	 * under the panel's 30 batches a minute.
	 */
	private const MAX_BATCHES = 12;

	/** The shortest time between two runs on a network. */
	private const RUN_WINDOW = MINUTE_IN_SECONDS;

	/** How long after a written record the platform is sent it: past {@see self::MIN_AGE}. */
	private const SOON_DELAY = 90;

	/** How old a row is before it is sent. */
	private const MIN_AGE = MINUTE_IN_SECONDS;

	/** The bytes of search text the panel matches, at most. */
	private const SEARCH_MAX = 8192;

	/** The bytes of a record's JSON the panel takes, at most. */
	private const RECORD_MAX_BYTES = 32768;

	/** A parameter value's first cut when a record is too big. */
	private const PARAM_VALUE_CUT = 500;

	/** @var ActionLogsRepository */
	private $logs;
	/** @var LoginAttemptsRepository */
	private $logins;
	/** @var AuditLogConnection */
	private $connection;

	/** @var bool Whether this run left rows to send: too young, or past its batch budget. */
	private $pending = false;

	public function __construct( ActionLogsRepository $logs, LoginAttemptsRepository $logins, AuditLogConnection $connection ) {
		$this->logs       = $logs;
		$this->logins     = $logins;
		$this->connection = $connection;
	}

	/** The platform keeps the audit log: the audit log history capability and the agreement. */
	public const STATE_ACTIVE = 'active';

	/** The capability without the "Diagnostic logs" agreement: nothing is sent. */
	public const STATE_NEEDS_CONSENT = 'needs_consent';

	/**
	 * No live subscription granting {@see FeaturesState::AUDIT_LOG_HISTORY} (none, or one
	 * whose add-ons do not grant it): the site keeps its records alone, for
	 * {@see ActionLogsService::retention_days()}.
	 */
	public const STATE_NEEDS_SUBSCRIPTION = 'needs_subscription';

	/**
	 * Whether the platform keeps this installation's audit log: a live subscription granting
	 * {@see FeaturesState::AUDIT_LOG_HISTORY} and the "Diagnostic logs" agreement, which
	 * covers every log the plugin sends.
	 */
	public static function enabled(): bool {
		return self::STATE_ACTIVE === self::state();
	}

	/** Which of the three states the audit log history is in. */
	public static function state(): string {
		if ( ! self::granted() ) {
			return self::STATE_NEEDS_SUBSCRIPTION;
		}

		return ConsentService::granted( ConsentService::AGREEMENT_LOG_SHARING ) ? self::STATE_ACTIVE : self::STATE_NEEDS_CONSENT;
	}

	/**
	 * A live subscription whose add-ons grant {@see FeaturesState::AUDIT_LOG_HISTORY} — the
	 * panel's own check (an activated, live seat holding the capability), so the site
	 * neither sends nor reads what the panel refuses. Which add-ons grant it is the
	 * panel's to decide. Never on a copy of the site ({@see InstallationTokenState::may_be_copy()}):
	 * it holds the original's token and cursors, and would send its records into the
	 * original's history and read that history back.
	 */
	private static function granted(): bool {
		if ( ! AccessGate::connected() || InstallationTokenState::reconnect_required() || InstallationTokenState::may_be_copy() ) {
			return false;
		}

		$subscription = SubscriptionState::subscription();

		return null !== $subscription && true === $subscription['is_live']
			&& FeaturesState::has_feature_current( FeaturesState::AUDIT_LOG_HISTORY );
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::SHIP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SHIP_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::SHIP_HOOK );
	}

	/**
	 * Start both cursors over, so the next run sends every record the site still holds.
	 * Called when the connection ends and when a new one is made: the panel deletes an
	 * installation's history on a disconnect and on a connect after one, and a record
	 * the panel still holds is stored once again under the same key, not twice.
	 */
	public static function reset_cursors(): void {
		NetworkOptions::delete( self::OPTION_LOG_CURSOR );
		NetworkOptions::delete( self::OPTION_LOGIN_CURSOR );
	}

	/**
	 * Book a run a minute and a half from now, once: called after a request wrote a
	 * record, and by a run that left rows to send (too young, or past its batch budget).
	 * The hourly event is the same hook, so a run due by then is enough; WP-Cron also
	 * drops a single event within ten minutes of another one of the hook, so the run may
	 * come up to that much later. The hourly event is booked here too when it is
	 * missing: it is booked on activation and on a version bump only, and an
	 * installation subscribed since has neither.
	 */
	public static function schedule_soon(): void {
		if ( ! self::enabled() ) {
			return;
		}

		self::schedule();

		$next = wp_next_scheduled( self::SHIP_HOOK );
		if ( false === $next || $next > time() + self::SOON_DELAY ) {
			wp_schedule_single_event( time() + self::SOON_DELAY, self::SHIP_HOOK );
		}
	}

	public function ship(): void {
		if ( ! self::enabled() ) {
			return;
		}

		// A minute between runs: on a network every blog books the job, and back-to-back
		// runs of up to 24 batches each would pass the panel's 30 batches a minute.
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_ACTION_LOGS_SHIP,
			self::RUN_WINDOW,
			function (): void {
				self::rewind( self::OPTION_LOG_CURSOR, $this->logs->max_id() );
				self::rewind( self::OPTION_LOGIN_CURSOR, $this->logins->max_id() );

				// Each half behind its own cursor: records that cannot go hold no sign-in back.
				$this->pending = false;
				$this->ship_records();
				$this->ship_logins();

				if ( $this->pending ) {
					self::schedule_soon();
				}
			}
		);
	}

	/**
	 * The rows of a batch up to the first one younger than {@see self::MIN_AGE}, which
	 * waits with every row after it. A row is sent once its id's neighbours have had
	 * time to settle: a record's events are written after it, one statement each, and
	 * a concurrent write with a lower id can become visible after a higher one. Sent
	 * before that, the record would go without its events, or the cursor would pass
	 * the lower id for good. Cut at the first young row, never filtered: a server
	 * whose clock runs behind writes rows that look older than their id says.
	 *
	 * @template T of ActionLog|LoginAttempt
	 * @param T[] $rows In id order.
	 * @return T[]
	 */
	private function settled( array $rows ): array {
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - self::MIN_AGE );
		$settled = array();
		foreach ( $rows as $row ) {
			if ( $row->created_at > $cutoff ) {
				$this->pending = true;
				break;
			}
			$settled[] = $row;
		}

		return $settled;
	}

	/**
	 * Start a cursor over when it points past the table's highest id: the id counter
	 * was set back (a restart on an emptied table, a restored backup), so every row
	 * written since has an id the cursor would pass over for good. Rows sent before
	 * are stored once again on the platform under the same key, not twice.
	 */
	private static function rewind( string $cursor, ?int $max_id ): void {
		if ( null === $max_id ) {
			return;
		}

		NetworkOptions::flush_cache( $cursor );
		if ( (int) NetworkOptions::get( $cursor, 0 ) > $max_id ) {
			NetworkOptions::update( $cursor, 0 );
		}
	}

	/** Send the records past the cursor. */
	private function ship_records(): void {
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			if ( ! self::still_enabled() ) {
				return;
			}

			NetworkOptions::flush_cache( self::OPTION_LOG_CURSOR );
			$cursor = (int) NetworkOptions::get( self::OPTION_LOG_CURSOR, 0 );
			$logs   = $this->logs->find_after( $cursor, self::BATCH );
			if ( null === $logs || array() === $logs ) {
				return;
			}

			$settled = $this->settled( $logs );
			if ( array() === $settled || ! $this->push_rows( self::OPTION_LOG_CURSOR, $cursor, $settled, array( self::class, 'log_record' ) ) ) {
				return;
			}

			if ( count( $settled ) < self::BATCH ) {
				return;
			}
		}

		$this->pending = true;
	}

	/**
	 * Send the sign-ins past the cursor. While the audit log is off they are passed
	 * over unsent: the list leaves them out then too.
	 */
	private function ship_logins(): void {
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			if ( ! self::still_enabled() ) {
				return;
			}

			NetworkOptions::flush_cache( self::OPTION_LOGIN_CURSOR );
			$cursor = (int) NetworkOptions::get( self::OPTION_LOGIN_CURSOR, 0 );
			$logins = $this->logins->find_after( $cursor, self::BATCH );
			if ( null === $logins || array() === $logins ) {
				return;
			}

			$settled = $this->settled( $logins );
			if ( array() === $settled ) {
				return;
			}

			$sent = ActionLogsService::MODE_DISABLED === ActionLogsService::mode()
				? self::advance( self::OPTION_LOGIN_CURSOR, $cursor, end( $settled )->id )
				: $this->push_rows( self::OPTION_LOGIN_CURSOR, $cursor, $settled, array( self::class, 'login_record' ) );
			if ( ! $sent ) {
				return;
			}

			if ( count( $settled ) < self::BATCH ) {
				return;
			}
		}

		$this->pending = true;
	}

	/**
	 * Send these rows and move the cursor past them, halving a batch the panel refuses
	 * as invalid until the row it refuses stands alone, and skipping that one: the
	 * cursor moves past it, or the same batch is refused by every run to come. False
	 * when a batch failed for another reason, which ends the run with the cursor in
	 * place, or when the cursor moved while the batch was out ({@see self::advance()}).
	 *
	 * @template T of ActionLog|LoginAttempt
	 * @param string $option The cursor's option.
	 * @param int    $cursor The cursor as read before these rows.
	 * @param T[]    $rows   In id order, past `$cursor`.
	 * @param callable(T): array{source: string, id: int, created_at: string, categories: string[], search: string, record: array<string, mixed>} $to_record The row as the platform stores it.
	 */
	private function push_rows( string $option, int $cursor, array $rows, callable $to_record ): bool {
		if ( array() === $rows ) {
			return true;
		}

		// A record whose JSON cannot be encoded (a NaN or an over-deep array in an
		// event's data) is refused here, as the panel would refuse an invalid one: the
		// client's own failure has no status and would read as an outage, every run.
		$records = array_map( $to_record, $rows );
		$status  = false === wp_json_encode( $records, JSON_UNESCAPED_UNICODE ) ? 0 : null;
		if ( null === $status ) {
			try {
				$this->connection->push( $records );
			} catch ( ApiException $e ) {
				if ( ! self::is_invalid( $e ) ) {
					Logger::log_warning( '[action_logs] Shipping failed.', array( 'status' => $e->status ) );
					return false;
				}
				$status = $e->status;
			}
		}

		if ( null !== $status ) {
			if ( 1 < count( $rows ) ) {
				$half  = (int) floor( count( $rows ) / 2 );
				$first = array_slice( $rows, 0, $half );

				return $this->push_rows( $option, $cursor, $first, $to_record )
					&& $this->push_rows( $option, $first[ $half - 1 ]->id, array_slice( $rows, $half ), $to_record );
			}

			Logger::log_warning(
				'[action_logs] Skipping a record the panel refuses.',
				array(
					'kind'   => $rows[0] instanceof LoginAttempt ? 'login_attempt' : 'action_log',
					'id'     => $rows[0]->id,
					'status' => $status,
				)
			);
		}

		return self::advance( $option, $cursor, end( $rows )->id );
	}

	/**
	 * Move a cursor from `$from` to `$to`, only while it still reads `$from`: the
	 * connection may have ended or started again while the batch was out, and the
	 * cursors reset then ({@see self::reset_cursors()}) must hold, or the records the
	 * panel deleted since would not be sent again. False when it moved, which ends the run.
	 */
	private static function advance( string $option, int $from, int $to ): bool {
		NetworkOptions::flush_cache( $option );
		if ( (int) NetworkOptions::get( $option, 0 ) !== $from ) {
			return false;
		}

		NetworkOptions::update( $option, $to );

		return true;
	}

	/**
	 * A refusal the records themselves caused — the panel's validation answers 400 to a
	 * body it cannot parse and 422 to one that fails a rule — never a quota, a lapsed
	 * subscription or an outage, which a retry of the same batch may still answer. Only
	 * in the panel's own error envelope (`ApiException::$type`, set from its
	 * `error.type`): a 400 a proxy or a WAF in front of the panel answers says nothing
	 * about the records, and halving the batch for it would skip them.
	 */
	private static function is_invalid( ApiException $e ): bool {
		return ( 400 === $e->status || 422 === $e->status ) && null !== $e->type;
	}

	/**
	 * Read past this request's cache: the subscription, its capabilities or the
	 * connection may have changed in another request since the last batch.
	 */
	private static function still_enabled(): bool {
		NetworkOptions::flush_cache( InstallationTokenState::OPTION_TOKEN );
		NetworkOptions::flush_cache( SubscriptionState::OPTION_SUBSCRIPTION );
		NetworkOptions::flush_cache( FeaturesState::OPTION_FEATURES );
		NetworkOptions::flush_cache( ConsentService::OPTION_CONSENTS );
		SubscriptionState::reset_cache();
		FeaturesState::reset_cache();

		return self::enabled();
	}

	/**
	 * A record as the platform stores it: a copy cleaned for leaving the site, the
	 * categories of its events and the text a search may match — built from the cleaned
	 * copy alone, so a search there cannot confirm what was left out.
	 *
	 * The copy is cleaned the way everything leaving the site is (`Redactor::PERSONAL`,
	 * `Logging/CLAUDE.md`), whatever Live Traffic's privacy switches say: the address
	 * shortened, the account's email address masked, the referring page, the request
	 * parameters and the events' data rid of personal contact data as well as
	 * credentials.
	 *
	 * @return array{source: string, id: int, created_at: string, categories: string[], search: string, record: array<string, mixed>}
	 */
	private static function log_record( ActionLog $log ): array {
		$record               = $log->jsonSerialize();
		$record['ip']         = IpUtil::anonymize( $log->ip );
		$record['email']      = '' !== $log->email ? ActionLogParams::mask( $log->email ) : '';
		$record['referer']    = '' !== $log->referer ? Redactor::redact_uri( $log->referer, Redactor::PERSONAL ) : '';
		$record['params']     = self::personal_params( $log->params );
		$record['user_agent'] = $log->user_agent;
		$record['events']     = array();
		foreach ( $log->events as $event ) {
			$record['events'][] = array(
				'id'       => $event->id,
				'category' => $event->category,
				'type'     => $event->type,
				'subject'  => self::personal_name( $event->subject ),
				'data'     => Redactor::redact_array( $event->data, Redactor::PERSONAL ),
			);
		}

		$user  = $log->user_id > 0 ? get_userdata( $log->user_id ) : false;
		$terms = array( $record['ip'], $log->path, $record['email'], false !== $user ? self::personal_name( $user->user_login ) : '' );
		foreach ( $log->events as $event ) {
			array_push( $terms, self::personal_name( $event->subject ), $event->type, str_replace( '_', ' ', $event->type ) );
		}

		return array(
			'source'     => 'action_log',
			'id'         => $log->id,
			'created_at' => self::time( $log->created_at ),
			'categories' => array_values( array_unique( array_column( $log->events, 'category' ) ) ),
			'search'     => self::search( $terms ),
			'record'     => self::fit_record( $record ),
		);
	}

	/**
	 * A record cut to what the panel takes. The panel measures the JSON it receives, so
	 * the size is measured the way the body is encoded ({@see AuditLogConnection::push()}).
	 * What goes first is what makes a record big: the parameter values, then the values
	 * at all — the keys stay, so the request is still described — then the events' data,
	 * and at last the longest lists' tails, which only a pathological record reaches.
	 *
	 * @param array<string, mixed> $record
	 * @return array<string, mixed>
	 */
	private static function fit_record( array $record ): array {
		if ( self::record_size( $record ) <= self::RECORD_MAX_BYTES ) {
			return $record;
		}

		foreach ( $record['params'] as $i => $param ) {
			if ( isset( $param['value'] ) && is_string( $param['value'] ) ) {
				$record['params'][ $i ]['value'] = Utf8::cut( $param['value'], self::PARAM_VALUE_CUT );
			}
		}
		if ( self::record_size( $record ) <= self::RECORD_MAX_BYTES ) {
			return $record;
		}

		foreach ( $record['params'] as $i => $param ) {
			$record['params'][ $i ] = array(
				'key'    => $param['key'],
				'hidden' => true,
			);
		}
		if ( self::record_size( $record ) <= self::RECORD_MAX_BYTES ) {
			return $record;
		}

		foreach ( $record['events'] as $i => $event ) {
			$record['events'][ $i ]['data'] = array();
		}

		while ( self::record_size( $record ) > self::RECORD_MAX_BYTES && ( array() !== $record['params'] || array() !== $record['events'] ) ) {
			if ( count( $record['params'] ) >= count( $record['events'] ) ) {
				array_pop( $record['params'] );
			} else {
				array_pop( $record['events'] );
			}
		}

		return $record;
	}

	/**
	 * The bytes the record's JSON takes on the wire. Encoded the way the body is: a
	 * non-ASCII character is its UTF-8 self, not the six bytes of an escape.
	 *
	 * @param array<string, mixed> $record
	 */
	private static function record_size( array $record ): int {
		return strlen( (string) wp_json_encode( $record, JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * A sign-in as the platform stores it: the address always shortened, and a failed
	 * sign-in without the name that was typed — often an email address, now and then a
	 * password typed into the wrong field. A successful one names the account it
	 * signed in to by its login, not by the address it may have been typed as
	 * ({@see self::account_login()}), and masked when that login is itself an address.
	 *
	 * @return array{source: string, id: int, created_at: string, categories: string[], search: string, record: array<string, mixed>}
	 */
	private static function login_record( LoginAttempt $attempt ): array {
		$ip    = IpUtil::anonymize( $attempt->ip );
		$login = LoginAttempt::STATUS_SUCCESS === $attempt->status ? self::account_login( $attempt->username ) : '';
		$name  = self::personal_name( $login );
		$type  = LoginAttempt::STATUS_SUCCESS === $attempt->status ? 'user_logged_in' : 'login_failed';

		return array(
			'source'     => 'login_attempt',
			'id'         => $attempt->id,
			'created_at' => self::time( $attempt->created_at ),
			'categories' => array( ActionLogsService::CATEGORY_AUTHENTICATION ),
			'search'     => self::search( array( $ip, $name, $attempt->site, $type, str_replace( '_', ' ', $type ) ) ),
			'record'     => array(
				'id'         => $attempt->id,
				'status'     => $attempt->status,
				'username'   => $name,
				'ip'         => $ip,
				'country'    => $attempt->country,
				'site'       => $attempt->site,
				'origin'     => $attempt->origin,
				'created_at' => $attempt->created_at,
			),
		);
	}

	/** A name as it leaves the site: masked when it is an email address, as a login may be. */
	private static function personal_name( string $name ): string {
		return (bool) is_email( $name ) ? ActionLogParams::mask( $name ) : $name;
	}

	/**
	 * The login of the account a successful sign-in used, whatever it was typed as: an
	 * account signed in to by its email address is named by its login.
	 */
	private static function account_login( string $typed ): string {
		if ( ! (bool) is_email( $typed ) ) {
			return $typed;
		}

		$user = get_user_by( 'email', $typed );

		return $user instanceof \WP_User ? $user->user_login : $typed;
	}

	/**
	 * The stored parameters cleaned for leaving the site: a parameter with a personal name
	 * hidden too, and every value rid of personal contact data.
	 *
	 * @param mixed[] $params
	 * @return array<int, array<string, mixed>>
	 */
	private static function personal_params( array $params ): array {
		$cleaned = array();
		foreach ( $params as $param ) {
			if ( ! is_array( $param ) || ! isset( $param['key'] ) ) {
				continue;
			}

			$key = (string) $param['key'];
			if ( ! empty( $param['hidden'] ) || ! isset( $param['value'] ) || Redactor::is_secret_name( $key, Redactor::PERSONAL ) ) {
				$cleaned[] = array(
					'key'    => $key,
					'hidden' => true,
				);
				continue;
			}

			$cleaned[] = array(
				'key'   => $key,
				'value' => Redactor::redact_text( (string) $param['value'], false, Redactor::PERSONAL ),
			);
		}

		return $cleaned;
	}

	/** A stored UTC `Y-m-d H:i:s` as RFC 3339. */
	private static function time( string $created_at ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $created_at . ' UTC' ) );
	}

	/**
	 * The terms as one lowercased text, cut to what the panel takes.
	 *
	 * @param string[] $terms
	 */
	private static function search( array $terms ): string {
		$terms = array_filter(
			array_unique( $terms ),
			static function ( string $term ): bool {
				return '' !== $term;
			}
		);

		return Utf8::cut( mb_strtolower( implode( "\n", $terms ) ), self::SEARCH_MAX );
	}
}
