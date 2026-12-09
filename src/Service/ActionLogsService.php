<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\AuditLogConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\ActionLog\ContentEvents;
use Durabl\Plugin\ActionLog\MultisiteEvents;
use Durabl\Plugin\ActionLog\SettingsEvents;
use Durabl\Plugin\ActionLog\UpdateEvents;
use Durabl\Plugin\ActionLog\UserEvents;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\LoginSecurity\LoginMethod;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Model\ActionLog;
use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\QuickActions\ActionJournal;
use Durabl\Plugin\Repository\ActionLogsRepository;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\Sentences;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * The one writer of `action_logs`. Events are collected during the request and written
 * at shutdown as one record: who made the request, what was requested, and the events.
 */
class ActionLogsService {

	public const OPTION_MODE           = DURABL_PREFIX . 'action_log_mode';
	public const OPTION_RETENTION_DAYS = DURABL_PREFIX . 'action_log_retention_days';

	public const MODE_DISABLED    = 'disabled';
	public const MODE_SIGNIFICANT = 'significant';
	public const MODE_ALL         = 'all';
	public const MODE_DEFAULT     = self::MODE_SIGNIFICANT;

	/** The retention periods the settings offer, in days. */
	public const RETENTION_PERIODS = array( 30, 90, 180, 365, 730 );

	public const RETENTION_DEFAULT = 30;

	/** How many days the platform keeps the records of an installation holding the audit log history capability. */
	public const HISTORY_DAYS = 730;

	/**
	 * The window the site's own tables answer, in seconds: what the last day holds.
	 * A window reaching further back is read from the platform, up to the oldest
	 * record not sent yet ({@see self::history_boundary()}).
	 */
	private const LOCAL_WINDOW = DAY_IN_SECONDS;

	public const PURGE_HOOK = DURABL_PREFIX . 'purge_action_logs';

	/** Records removed per statement; their events go with them. */
	private const PURGE_BATCH = 1000;

	private const PURGE_MAX_BATCHES = 20;

	public const CATEGORY_AUTHENTICATION = 'authentication';
	public const CATEGORY_USERS          = 'users';
	public const CATEGORY_UPDATES        = 'updates';
	public const CATEGORY_FIREWALL       = 'firewall';
	public const CATEGORY_SETTINGS       = 'settings';
	public const CATEGORY_MULTISITE      = 'multisite';
	/** Recorded only in the "All events" mode. */
	public const CATEGORY_CONTENT = 'content';

	public const ORIGIN_ADMIN  = 'wp-admin';
	public const ORIGIN_REST   = 'rest';
	public const ORIGIN_CRON   = 'cron';
	public const ORIGIN_CLI    = 'cli';
	public const ORIGIN_XMLRPC = 'xmlrpc';
	public const ORIGIN_SITE   = 'site';

	/** Records one export holds at most. */
	public const EXPORT_MAX = 10000;

	private const EXPORT_PAGE = 500;

	private const CSV_HEADER = array( 'source', 'id', 'time', 'category', 'events', 'user', 'ip', 'method', 'path', 'status', 'target', 'origin' );

	/** What a stored sign-in falls back to for a field it lacks. */
	private const LOGIN_FIELDS = array(
		'id'         => 0,
		'status'     => '',
		'username'   => '',
		'ip'         => '',
		'country'    => '',
		'site'       => '',
		'origin'     => '',
		'created_at' => '',
	);

	/** The panel accepts only these (admin_panel `internal/dto/plugin_audit_log.go`): add a new one there first. */
	public const CATEGORIES = array(
		self::CATEGORY_AUTHENTICATION,
		self::CATEGORY_USERS,
		self::CATEGORY_UPDATES,
		self::CATEGORY_FIREWALL,
		self::CATEGORY_SETTINGS,
		self::CATEGORY_MULTISITE,
		self::CATEGORY_CONTENT,
	);

	/** @var ActionLogsRepository */
	private $log;

	/** @var array<int, array<string, mixed>> */
	private $events = array();

	/** @var int */
	private $user_id = 0;

	/** @var AuditLogConnection|null */
	private $history;

	/** @var LoginAttemptsRepository|null */
	private $logins;

	public function __construct( ActionLogsRepository $log, ?AuditLogConnection $history = null, ?LoginAttemptsRepository $logins = null ) {
		$this->log     = $log;
		$this->history = $history;
		$this->logins  = $logins;
	}

	/**
	 * Add an event to this request's record.
	 *
	 * @param array<string, mixed> $data What the event needs to be described later.
	 */
	public function add( string $category, string $type, string $subject = '', array $data = array() ): void {
		$mode = self::mode();
		if ( self::MODE_DISABLED === $mode || ( self::MODE_SIGNIFICANT === $mode && self::CATEGORY_CONTENT === $category ) ) {
			return;
		}

		$this->record( $category, $type, $subject, $data );
	}

	/**
	 * Add an event whatever the mode: the mode change itself, and a quick action's run
	 * (`QuickActions\ActionJournal`).
	 *
	 * @param array<string, mixed> $data
	 */
	public function record( string $category, string $type, string $subject, array $data ): void {
		if ( array() === $this->events ) {
			add_action( 'shutdown', array( $this, 'flush' ) );
		}

		// Cut to the columns: `wpdb` refuses a value longer than its column, and the event with it.
		$this->events[] = array(
			'category' => self::cut( $category, 32 ),
			'type'     => self::cut( $type, 64 ),
			'subject'  => self::cut( $subject, 255 ),
			'data'     => $data,
		);

		// The first signed-in user seen: a sign-out ends the session before shutdown.
		if ( 0 === $this->user_id ) {
			$this->user_id = get_current_user_id();
		}
	}

	/**
	 * Name the account this request's record is about when nobody is signed in any more
	 * (a sign-out ends the session before the event).
	 */
	public function act_as( int $user_id ): void {
		if ( 0 === $this->user_id ) {
			$this->user_id = $user_id;
		}
	}

	/** Write the collected events as one record. */
	public function flush(): void {
		if ( array() === $this->events ) {
			return;
		}

		// Uninstalled in this request: the table is gone, and so is the record's subject.
		if ( Migrator::tables_dropped() ) {
			$this->events = array();
			return;
		}

		$events       = $this->events;
		$this->events = array();

		if ( 0 === $this->user_id ) {
			$this->user_id = get_current_user_id();
		}
		$user    = $this->user_id > 0 ? get_userdata( $this->user_id ) : false;
		$request = Request::instance();
		$status  = http_response_code();

		$this->log->insert(
			array(
				'user_id'        => $this->user_id,
				'email'          => false !== $user ? (string) $user->user_email : '',
				// Anonymize IP addresses covers the Audit Log too.
				'ip'             => LiveTrafficSettingsService::anonymize_ip() ? IpUtil::anonymize( $request->get_ip() ) : $request->get_ip(),
				'method'         => self::cut( $request->get_method(), 10 ),
				'host'           => self::cut( $request->get_host(), 255 ),
				'path'           => self::cut( Redactor::redact_path( $request->get_path() ), 500 ),
				'request_action' => self::cut( ActionLogParams::action( $request ), 100 ),
				'content_type'   => self::cut( $request->get_header( 'Content-Type' ), 100 ),
				'referer'        => self::cut( Redactor::redact_uri( $request->get_referer(), Redactor::CREDENTIALS ), 500 ),
				'http_status'    => is_int( $status ) ? $status : 0,
				'role'           => false !== $user ? self::cut( (string) reset( $user->roles ), 64 ) : '',
				'login_method'   => (string) LoginMethod::current( $this->user_id ),
				'country'        => 1 === preg_match( '/^[A-Z]{2}$/', $request->get_country() ) ? $request->get_country() : '',
				'user_agent'     => self::cut( $request->get_user_agent(), 500 ),
				'params'         => ActionLogParams::from_request( $request ),
				'origin'         => self::origin(),
			),
			$events
		);

		ActionLogsShipper::schedule_soon();
	}

	/**
	 * One page of the log, newest first, shaped for the Audit Log tab. A window reaching
	 * past the last day is read from the platform while it keeps the log
	 * ({@see self::history_days()}), except for its newest part: everything from the
	 * oldest record not sent yet on is read here, as this site stores it, and the
	 * platform answers what is older ({@see self::history_boundary()}). Pages are
	 * linked by cursor, since the platform counts no total: `$cursor` is the
	 * `next_cursor` of the page before, `null` for the newest page. `null` when a local
	 * read failed, a `WP_Error` when the platform's did or the cursor is not one.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string}|\WP_Error|null
	 */
	public function events( array $filters, ?string $cursor, int $per_page ) {
		if ( null === $cursor || '' === $cursor ) {
			return $this->page( $filters, self::first_position( $this->history_boundary( $filters ) ), $per_page );
		}

		$position = self::decode_cursor( $cursor );
		if ( null === $position ) {
			return ApiError::validation( 'action_log_invalid_cursor', __( 'The page cursor is not valid. Reload the list.', 'durabl' ) );
		}

		return $this->page( $filters, $position, $per_page );
	}

	/**
	 * Where the platform's part of a window ends: the time of the oldest record not
	 * sent yet (UTC `Y-m-d H:i:s`), from which on this site's tables hold every record,
	 * sent or not. `''` when everything is sent, `false` when the window is read here
	 * alone, `null` when the local read failed.
	 *
	 * @param array{from?: string} $filters
	 * @return string|false|null
	 */
	private function history_boundary( array $filters ) {
		if ( null === $this->history || ! self::reaches_past_day( $filters ) || ! ActionLogsShipper::enabled() ) {
			return false;
		}

		$oldest = $this->log->oldest_after( (int) NetworkOptions::get( ActionLogsShipper::OPTION_LOG_CURSOR, 0 ) );
		if ( null === $oldest ) {
			return null;
		}

		// A disabled log neither sends nor shows the sign-ins.
		if ( null !== $this->logins && self::MODE_DISABLED !== self::mode() ) {
			$login = $this->logins->oldest_after( (int) NetworkOptions::get( ActionLogsShipper::OPTION_LOGIN_CURSOR, 0 ) );
			if ( null === $login ) {
				return null;
			}
			if ( '' !== $login && ( '' === $oldest || $login < $oldest ) ) {
				$oldest = $login;
			}
		}

		return $oldest;
	}

	/**
	 * Where a window's first page starts: the boundary that splits it
	 * ({@see self::history_boundary()}), and the start of its local part. `null` when
	 * the local read failed.
	 *
	 * @param string|false|null $boundary
	 * @return array{boundary: string|false, offset: ?int, history: ?string}|null
	 */
	private static function first_position( $boundary ): ?array {
		if ( null === $boundary ) {
			return null;
		}

		return array(
			'boundary' => $boundary,
			'offset'   => 0,
			'history'  => null,
		);
	}

	/**
	 * One page of a window split at the boundary: the local part first, since every
	 * record in it is newer than the platform's, then the platform's. Both bounds are
	 * inclusive and to the second, so the platform's part ends a second before the
	 * boundary and no record is in both. A position is where the page starts: an
	 * offset into the local part, or, once that is read, the platform's own cursor
	 * (`null` for its newest page). The boundary travels in the cursor, so records
	 * sent while the list is paged through stay in the local part.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @param array{boundary: string|false, offset: ?int, history: ?string}|null     $position
	 * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string}|\WP_Error|null
	 */
	private function page( array $filters, ?array $position, int $per_page ) {
		if ( null === $position ) {
			return null;
		}

		// The cursor comes from the client: the platform is read on it only while the
		// history still is (a copy of the site, a withdrawn agreement, or an ended
		// subscription or audit log history capability stops it). A page of the local part goes on over the site's own
		// tables, whose newest records are that part; a page of the platform's has no
		// local counterpart.
		if ( false !== $position['boundary'] && ! ActionLogsShipper::enabled() ) {
			if ( null === $position['offset'] ) {
				return ApiError::precondition( 'action_log_history_unavailable', __( 'The audit log history is no longer available. Reload the list.', 'durabl' ) );
			}
			$position['boundary'] = false;
		}

		$per_page = max( 1, $per_page );
		$boundary = $position['boundary'];
		$history  = $this->history;
		$from     = $filters['from'] ?? '';
		$to       = $filters['to'] ?? '';

		// The site's own tables alone: no history, or a window that starts after the boundary.
		if ( false === $boundary || null === $history || ( '' !== $boundary && '' !== $from && $boundary <= $from ) ) {
			$offset = $position['offset'] ?? 0;
			$local  = $this->local_events( $filters, $offset, $per_page );
			if ( null === $local ) {
				return null;
			}

			return array(
				'items'       => $local['items'],
				'next_cursor' => $offset + $per_page < $local['total'] ? self::encode_cursor( $boundary, $offset + $per_page, null ) : null,
			);
		}

		// The platform alone: everything is sent, or the window ends before the boundary.
		if ( '' === $boundary || ( '' !== $to && $boundary > $to ) ) {
			return $this->history_page( $history, $filters, $boundary, $position['history'], $per_page );
		}

		$history_filters = array( 'to' => gmdate( 'Y-m-d H:i:s', (int) strtotime( $boundary . ' UTC' ) - 1 ) ) + $filters;
		if ( null === $position['offset'] ) {
			return $this->history_page( $history, $history_filters, $boundary, $position['history'], $per_page );
		}

		$offset = $position['offset'];
		$local  = $this->local_events( array( 'from' => $boundary ) + $filters, $offset, $per_page );
		if ( null === $local ) {
			return null;
		}
		if ( $offset + $per_page < $local['total'] ) {
			return array(
				'items'       => $local['items'],
				'next_cursor' => self::encode_cursor( $boundary, $offset + $per_page, null ),
			);
		}

		// The local part ends on this page: the platform's newest records fill the rest.
		// A page the local part fills still asks for one record, to know whether a
		// next page holds any.
		$missing = $per_page - count( $local['items'] );
		$older   = $this->history_events( $history, $history_filters, null, max( 1, $missing ) );
		if ( $older instanceof \WP_Error ) {
			return $older;
		}

		if ( $missing > 0 ) {
			return array(
				'items'       => array_merge( $local['items'], $older['items'] ),
				'next_cursor' => null !== $older['next_cursor'] ? self::encode_cursor( $boundary, null, $older['next_cursor'] ) : null,
			);
		}

		return array(
			'items'       => $local['items'],
			'next_cursor' => array() !== $older['items'] ? self::encode_cursor( $boundary, null, null ) : null,
		);
	}

	/**
	 * One page of the platform's part of a window, from its cursor.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @param string                                                                 $boundary {@see self::history_boundary()}
	 * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string}|\WP_Error
	 */
	private function history_page( AuditLogConnection $history, array $filters, string $boundary, ?string $cursor, int $per_page ) {
		$page = $this->history_events( $history, $filters, $cursor, $per_page );
		if ( $page instanceof \WP_Error ) {
			return $page;
		}

		return array(
			'items'       => $page['items'],
			'next_cursor' => null !== $page['next_cursor'] ? self::encode_cursor( $boundary, null, $page['next_cursor'] ) : null,
		);
	}

	/**
	 * The cursor of a page: the boundary of its window, and an offset into the local
	 * part or the platform's cursor. Opaque to the screen, which sends it back as is.
	 *
	 * @param string|false $boundary
	 */
	private static function encode_cursor( $boundary, ?int $offset, ?string $history ): string {
		$json = (string) wp_json_encode(
			array(
				'b' => $boundary,
				'o' => $offset,
				'h' => $history,
			)
		);

		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an opaque URL-safe cursor, not obfuscation.
	}

	/**
	 * The position a cursor names, or `null` when it is not one this site made.
	 *
	 * @return array{boundary: string|false, offset: ?int, history: ?string}|null
	 */
	private static function decode_cursor( string $cursor ): ?array {
		$json = base64_decode( strtr( $cursor, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the cursor encode_cursor() made.
		$data = false !== $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || ! array_key_exists( 'b', $data ) || ! array_key_exists( 'o', $data ) || ! array_key_exists( 'h', $data ) ) {
			return null;
		}

		$boundary = $data['b'];
		$offset   = $data['o'];
		$history  = $data['h'];
		$valid    = ( false === $boundary || ( is_string( $boundary ) && ( '' === $boundary || 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $boundary ) ) ) )
			&& ( null === $offset || ( is_int( $offset ) && $offset >= 0 ) )
			&& ( null === $history || ( is_string( $history ) && '' !== $history ) )
			&& ( null === $offset || null === $history );
		if ( ! $valid ) {
			return null;
		}

		return array(
			'boundary' => $boundary,
			'offset'   => $offset,
			'history'  => $history,
		);
	}

	/**
	 * One page of this site's own tables, as they store the records.
	 *
	 * `$offset` is a multiple of `$per_page`: a cursor moves the local part a page at a time.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @return array{items: array<int, array<string, mixed>>, total: int}|null
	 */
	private function local_events( array $filters, int $offset, int $per_page ): ?array {
		// Login Security keeps its history whatever the mode; a disabled log shows none of it.
		$filters['logins'] = self::MODE_DISABLED !== self::mode();
		// A sign-in shows what it stores shortened or left out; the search must not confirm it.
		$filters['hide_ip']           = LiveTrafficSettingsService::anonymize_ip();
		$filters['hide_failed_names'] = LiveTrafficSettingsService::exclude_personal_data();

		$result = $this->log->find_page( $filters, intdiv( $offset, max( 1, $per_page ) ) + 1, $per_page );
		if ( null === $result ) {
			return null;
		}

		$items = array();
		foreach ( $result['data'] as $row ) {
			$items[] = $row instanceof LoginAttempt ? $this->login_item( $row ) : $this->item( $row );
		}

		return array(
			'items' => $items,
			'total' => $result['total'],
		);
	}

	/**
	 * How many days back the list reaches: two years while the platform keeps the log
	 * (a live subscription granting the audit log history capability and the "Diagnostic
	 * logs" agreement), what this site keeps otherwise.
	 */
	public static function history_days(): int {
		return ActionLogsShipper::enabled() ? self::HISTORY_DAYS : self::retention_days();
	}

	/**
	 * Whether a window starts before the day the site's own tables answer; one without
	 * a start reaches as far back as anything does. Minutes of slack: the screen
	 * measures "Last 24 hours" from the moment it was chosen, so its start lies a
	 * little before the cutoff by the time it is read.
	 *
	 * @param array{from?: string} $filters
	 */
	private static function reaches_past_day( array $filters ): bool {
		if ( empty( $filters['from'] ) ) {
			return true;
		}

		$from = strtotime( $filters['from'] . ' UTC' );

		return false !== $from && $from < time() - self::LOCAL_WINDOW - 10 * MINUTE_IN_SECONDS;
	}

	/**
	 * One page of the platform's copy of the log from its cursor, shaped the way the
	 * local records are: the platform hands back each record as this site sent it. The
	 * platform needs both ends of the window, so an open one is closed at the history's
	 * reach and at now.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string}|\WP_Error
	 */
	private function history_events( AuditLogConnection $history, array $filters, ?string $cursor, int $limit ) {
		$query = array(
			'from'     => ! empty( $filters['from'] ) ? self::rfc3339( $filters['from'] ) : gmdate( 'Y-m-d\TH:i:s\Z', time() - self::HISTORY_DAYS * DAY_IN_SECONDS ),
			'to'       => ! empty( $filters['to'] ) ? self::rfc3339( $filters['to'] ) : gmdate( 'Y-m-d\TH:i:s\Z' ),
			'category' => $filters['category'] ?? '',
			'search'   => $filters['search'] ?? '',
		);
		// A disabled log shows no sign-ins, here as on the site.
		if ( self::MODE_DISABLED === self::mode() ) {
			$query['source'] = 'action_log';
		}

		try {
			$result = $history->events( $query, $cursor, $limit );
		} catch ( ApiException $e ) {
			Logger::log_warning( '[action_logs] History read failed.', array( 'status' => $e->status ) );
			return ApiError::from_upstream( $e, 'action_log_history_failed' );
		}

		$items = array();
		foreach ( $result['items'] as $row ) {
			$record = is_array( $row['record'] ?? null ) ? $row['record'] : array();
			if ( 'login_attempt' === ( $row['source'] ?? '' ) ) {
				$items[] = $this->login_item( LoginAttempt::from_row( $record + self::LOGIN_FIELDS ) );
			} elseif ( 'action_log' === ( $row['source'] ?? '' ) ) {
				$items[] = $this->item( self::stored_log( $record ) );
			}
		}

		return array(
			'items'       => $items,
			'next_cursor' => $result['next_cursor'],
		);
	}

	/**
	 * A record from its JSON ({@see ActionLog::jsonSerialize()}) as the platform stored it.
	 *
	 * @param array<string, mixed> $record
	 */
	private static function stored_log( array $record ): ActionLog {
		$columns = array( 'id', 'user_id', 'email', 'ip', 'method', 'host', 'path', 'request_action', 'content_type', 'referer', 'http_status', 'role', 'login_method', 'country', 'user_agent', 'origin', 'created_at' );

		$row = array();
		foreach ( $columns as $column ) {
			$row[ $column ] = is_scalar( $record[ $column ] ?? null ) ? $record[ $column ] : '';
		}
		$row['params'] = (string) wp_json_encode( is_array( $record['params'] ?? null ) ? $record['params'] : array() );

		$log = ActionLog::from_row( $row );
		foreach ( is_array( $record['events'] ?? null ) ? $record['events'] : array() as $event ) {
			if ( is_array( $event ) ) {
				$log->events[] = new ActionLogEvent(
					(int) ( $event['id'] ?? 0 ),
					$log->id,
					(string) ( $event['category'] ?? '' ),
					(string) ( $event['type'] ?? '' ),
					(string) ( $event['subject'] ?? '' ),
					is_array( $event['data'] ?? null ) ? $event['data'] : array()
				);
			}
		}

		return $log;
	}

	/** A stored UTC `Y-m-d H:i:s` as RFC 3339. */
	private static function rfc3339( string $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $time . ' UTC' ) );
	}

	/**
	 * Every record matching the filters as CSV, newest first, one line per record with
	 * its events joined — the columns the Audit Log tab's export defines. At most
	 * {@see self::EXPORT_MAX} records; `truncated` says when there were more. `null` when
	 * a local read failed, a `WP_Error` when the platform's did.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @return array{csv: string, truncated: bool}|\WP_Error|null
	 */
	public function export( array $filters ) {
		$lines = array( self::csv_line( self::CSV_HEADER ) );
		$count = 0;
		// One boundary for every page: records sent while the export runs stay in the local part.
		$position = self::first_position( $this->history_boundary( $filters ) );
		$next     = null;

		while ( $count < self::EXPORT_MAX ) {
			$result = $this->page( $filters, $position, self::EXPORT_PAGE );
			if ( null === $result || $result instanceof \WP_Error ) {
				return $result;
			}

			foreach ( $result['items'] as $item ) {
				$lines[] = self::csv_line(
					array(
						$item['source'],
						$item['id'],
						$item['created_at'],
						$item['category'],
						implode( '; ', array_column( $item['events'], 'label' ) ),
						$item['actor']['user'],
						$item['actor']['ip'],
						$item['request']['method'] ?? '',
						$item['request']['path'] ?? '',
						$item['request']['status'] ?? '',
						$item['target'] ?? '',
						$item['origin'] ?? '',
					)
				);
			}
			$count += count( $result['items'] );

			$next = $result['next_cursor'];
			if ( null === $next ) {
				break;
			}
			$position = self::decode_cursor( $next );
		}

		return array(
			'csv'       => implode( "\r\n", $lines ),
			'truncated' => null !== $next,
		);
	}

	/**
	 * One CSV line. A cell starting with `=`, `+`, `-`, `@`, a tab or a carriage return is
	 * prefixed with `'`, or a spreadsheet would run it as a formula — the log holds what
	 * visitors typed. The same rule as the Tools page's own `csvCell()`.
	 *
	 * @param array<int, mixed> $cells
	 */
	private static function csv_line( array $cells ): string {
		$out = array();
		foreach ( $cells as $cell ) {
			$text  = (string) $cell;
			$text  = 1 === preg_match( '/^[=+\-@\t\r]/', $text ) ? "'" . $text : $text;
			$out[] = 1 === preg_match( '/[",\r\n]/', $text ) ? '"' . str_replace( '"', '""', $text ) . '"' : $text;
		}

		return implode( ',', $out );
	}

	/**
	 * A record as the tab reads it: the request, who made it, and its events.
	 *
	 * @return array<string, mixed>
	 */
	private function item( ActionLog $log ): array {
		$user = $log->user_id > 0 ? get_userdata( $log->user_id ) : false;

		return array(
			'id'         => $log->id,
			'source'     => 'action_log',
			'created_at' => gmdate( 'c', (int) strtotime( $log->created_at . ' UTC' ) ),
			'category'   => array() !== $log->events ? $log->events[0]->category : '',
			'target'     => self::target( $log->events ),
			'origin'     => '' !== $log->origin ? $log->origin : null,
			'events'     => array_map( array( $this, 'event' ), $log->events ),
			'request'    => array(
				'method'       => $log->method,
				'host'         => $log->host,
				'path'         => $log->path,
				'status'       => $log->http_status > 0 ? $log->http_status : null,
				'action'       => '' !== $log->request_action ? $log->request_action : null,
				'encoding'     => self::encoding( $log->content_type ),
				'content_type' => '' !== $log->content_type ? $log->content_type : null,
				'referer'      => '' !== $log->referer ? $log->referer : null,
			),
			'actor'      => array(
				'user'           => false !== $user ? $user->user_login : ( '' !== $log->email ? $log->email : null ),
				'user_id'        => $log->user_id > 0 ? $log->user_id : null,
				'role'           => '' !== $log->role ? UserEvents::role_name( $log->role ) : null,
				'signed_in_with' => '' !== $log->login_method ? self::login_method_name( $log->login_method ) : null,
				'ip'             => $log->ip,
				'country'        => '' !== $log->country ? $log->country : null,
				'user_agent'     => $log->user_agent,
				'profile_url'    => false !== $user ? get_edit_user_link( $user->ID ) : null,
			),
			'params'     => $log->params,
		);
	}

	/**
	 * A sign-in from Login Security's history, in the same shape. It has one event and no
	 * request: the history keeps only who, from where and on which site.
	 *
	 * @return array<string, mixed>
	 */
	private function login_item( LoginAttempt $attempt ): array {
		// The name a refused sign-in typed is the signed-out visitor's, often an email address.
		$name = LoginAttempt::STATUS_FAILED === $attempt->status && LiveTrafficSettingsService::exclude_personal_data() ? '' : $attempt->username;

		$user = '' !== $name ? get_user_by( 'login', $name ) : false;
		if ( false === $user && (bool) is_email( $name ) ) {
			$user = get_user_by( 'email', $name );
		}

		if ( LoginAttempt::STATUS_SUCCESS === $attempt->status ) {
			$label = __( 'User logged in', 'durabl' );
			/* translators: %s: the username signed in with. */
			$description = sprintf( __( '%s signed in', 'durabl' ), $attempt->username );
		} else {
			$label       = __( 'Login failed', 'durabl' );
			$description = '' !== $name
				/* translators: %s: the username a sign-in was tried with. */
				? sprintf( __( 'A sign-in as %s failed', 'durabl' ), $name )
				: __( 'A sign-in failed', 'durabl' );
		}

		return array(
			'id'         => $attempt->id,
			'source'     => 'login_attempt',
			'created_at' => gmdate( 'c', (int) strtotime( $attempt->created_at . ' UTC' ) ),
			'category'   => self::CATEGORY_AUTHENTICATION,
			'target'     => '' !== $name ? $name : null,
			'origin'     => '' !== $attempt->origin ? $attempt->origin : null,
			'events'     => array(
				array(
					'label'       => $label,
					'title'       => '' !== $name ? $label . ': ' . $name : $label,
					'description' => $description,
				),
			),
			'request'    => null,
			'actor'      => array(
				'user'           => $name,
				'user_id'        => false !== $user ? (int) $user->ID : null,
				'role'           => false !== $user && array() !== $user->roles ? UserEvents::role_name( (string) reset( $user->roles ) ) : null,
				'signed_in_with' => null,
				// Login Security keeps the address whole for failed sign-in sharing; the Audit Log shows it shortened.
				'ip'             => LiveTrafficSettingsService::anonymize_ip() ? IpUtil::anonymize( $attempt->ip ) : $attempt->ip,
				'country'        => '' !== $attempt->country ? $attempt->country : null,
				'user_agent'     => null,
				'profile_url'    => false !== $user ? get_edit_user_link( $user->ID ) : null,
			),
			'site'       => $attempt->site,
			'params'     => array(),
		);
	}

	/**
	 * What the record acted on: the subject of its first event that names one.
	 *
	 * @param ActionLogEvent[] $events
	 */
	private static function target( array $events ): ?string {
		foreach ( $events as $event ) {
			if ( '' !== $event->subject ) {
				return $event->subject;
			}
		}
		return null;
	}

	/** Where the current request came from. */
	public static function origin(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return self::ORIGIN_CLI;
		}
		if ( Cron::doing_cron() ) {
			return self::ORIGIN_CRON;
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return self::ORIGIN_XMLRPC;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return self::ORIGIN_REST;
		}
		// Durabl's own screens reach their routes through admin-ajax, so they count here.
		return is_admin() ? self::ORIGIN_ADMIN : self::ORIGIN_SITE;
	}

	/**
	 * An event's text as the tab shows it.
	 *
	 * @return array{label: string, title: string, description: string}
	 */
	private function event( ActionLogEvent $event ): array {
		$texts = self::event_texts( $event );
		// A type without its own text is named by its key.
		$label = $texts[0] ?? ucfirst( str_replace( '_', ' ', $event->type ) );

		$description = $texts[1] ?? '';
		if ( ! empty( $event->data['site'] ) ) {
			/* translators: %s: site address. */
			$description = Sentences::join( $description, sprintf( __( 'Site: %s', 'durabl' ), (string) $event->data['site'] ) );
		}

		return array(
			'label'       => $label,
			'title'       => '' !== $event->subject ? $label . ': ' . $event->subject : $label,
			'description' => $description,
		);
	}

	/**
	 * The site an event of one site happened on, for its data: the log is the network's,
	 * so a site's setting or a role on it says which site. Empty on a single site.
	 *
	 * @return array{blog_id?: int, site?: string}
	 */
	public static function site(): array {
		$site = is_multisite() ? get_site() : null;
		if ( ! $site instanceof \WP_Site ) {
			return array();
		}

		return array(
			'blog_id' => (int) $site->blog_id,
			'site'    => $site->domain . untrailingslashit( $site->path ),
		);
	}

	/**
	 * An event's label and description from the class that records it, or `[]` for a
	 * type none of them knows.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	private static function event_texts( ActionLogEvent $event ): array {
		foreach ( array( UserEvents::class, UpdateEvents::class, AuthEvents::class, SettingsEvents::class, MultisiteEvents::class, ContentEvents::class, ActionJournal::class ) as $events ) {
			$texts = $events::texts( $event );
			if ( array() !== $texts ) {
				return $texts;
			}
		}

		return array();
	}

	/** The short name the tab shows for a request body's content type. */
	private static function encoding( string $content_type ): ?string {
		$type = strtolower( trim( explode( ';', $content_type )[0] ) );
		$map  = array(
			'application/x-www-form-urlencoded' => 'urlencoded',
			'multipart/form-data'               => 'multipart',
			'application/json'                  => 'json',
		);

		return $map[ $type ] ?? null;
	}

	private static function login_method_name( string $method ): string {
		$names = array(
			LoginMethod::PASSWORD             => __( 'Password', 'durabl' ),
			LoginMethod::PASSWORD_2FA         => __( 'Password + 2FA', 'durabl' ),
			LoginMethod::PASSKEY              => __( 'Passkey', 'durabl' ),
			LoginMethod::APPLICATION_PASSWORD => __( 'Application password', 'durabl' ),
		);

		return $names[ $method ] ?? $method;
	}

	/**
	 * The saved mode and retention period, as the Audit log settings drawer shows
	 * them, how many days back the list reaches ({@see self::history_days()}) and
	 * whether the platform keeps the log ({@see ActionLogsShipper::state()}).
	 *
	 * @return array{mode: string, retention_days: int, history_days: int, history: string}
	 */
	public function settings(): array {
		return array(
			'mode'           => self::mode(),
			'retention_days' => self::retention_days(),
			'history_days'   => self::history_days(),
			'history'        => ActionLogsShipper::state(),
		);
	}

	/**
	 * Save the mode and, when sent, the retention period; an unknown value of
	 * either is stored as the default.
	 *
	 * @param array{mode: string, retention_days?: int} $settings
	 */
	public function update_settings( array $settings ): void {
		$from = array(
			'mode'           => self::mode(),
			'retention_days' => self::retention_days(),
		);
		$to   = array(
			'mode'           => self::normalize_mode( $settings['mode'] ),
			'retention_days' => isset( $settings['retention_days'] ) ? self::normalize_retention( (int) $settings['retention_days'] ) : $from['retention_days'],
		);
		NetworkOptions::put( self::OPTION_MODE, $to['mode'], false );

		if ( isset( $settings['retention_days'] ) ) {
			NetworkOptions::put( self::OPTION_RETENTION_DAYS, $to['retention_days'], false );
		}

		// Recorded whatever the new mode is: turning the log off is the change it must not miss.
		if ( $from !== $to ) {
			$this->record( self::CATEGORY_SETTINGS, SettingsEvents::DURABL_SETTINGS_CHANGED, '/tools/audit-log/settings', array( 'method' => 'PUT' ) );
		}
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::PURGE_HOOK );
	}

	/** Delete this network's records older than the retention period, oldest first. */
	public function purge(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_ACTION_LOGS_PURGE,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS );

				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->log->delete_older_than( $cutoff, self::PURGE_BATCH );
					if ( null === $deleted ) {
						Logger::log_error( '[action_logs] Retention purge failed.' );
					}
					if ( self::PURGE_BATCH !== $deleted ) {
						return;
					}
				}
			}
		);
	}

	public static function mode(): string {
		return self::normalize_mode( (string) NetworkOptions::get( self::OPTION_MODE, self::MODE_DEFAULT ) );
	}

	private static function normalize_mode( string $mode ): string {
		return in_array( $mode, array( self::MODE_DISABLED, self::MODE_SIGNIFICANT, self::MODE_ALL ), true ) ? $mode : self::MODE_DEFAULT;
	}

	public static function retention_days(): int {
		return self::normalize_retention( (int) NetworkOptions::get( self::OPTION_RETENTION_DAYS, self::RETENTION_DEFAULT ) );
	}

	private static function normalize_retention( int $days ): int {
		return in_array( $days, self::RETENTION_PERIODS, true ) ? $days : self::RETENTION_DEFAULT;
	}

	/**
	 * Text as a column takes it: valid UTF-8 and no longer than the column. These values
	 * come from the client, and `wpdb` refuses a whole row for one invalid byte, so a
	 * header could otherwise keep a request out of the log.
	 */
	private static function cut( string $value, int $length ): string {
		// Not `wp_check_invalid_utf8()`: its `iconv()` answers false for the whole value.
		return mb_substr( Utf8::clean( $value ), 0, $length );
	}
}
