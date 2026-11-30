<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Model\CspSource;

defined( 'ABSPATH' ) || exit;

/**
 * CSP (Content Security Policy) learning mode: its state, kept beside the policies in
 * {@see SecurityHeaderSettings::OPTION} under {@see SecurityHeaderSettings::LEARNING} as
 * `{ started_at, ends_at, collector }` (UTC Unix timestamps), and the limits of a
 * session's collected sources.
 *
 * No key is `idle`; before `ends_at` the session is `running`, after it `finished` —
 * the end needs no write. Stop moves `ends_at` to now; Done removes the key and the
 * collected rows.
 *
 * A collected source is stored under the directive the browser reported; its card row,
 * the row that decides for it and its status are read from the current policy
 * ({@see self::items()}), and Allow and Dismiss change the policy through
 * {@see self::allowed_policy()} and {@see self::dismissed_policy()}.
 */
final class CspLearning {

	public const STATE_IDLE     = 'idle';
	public const STATE_RUNNING  = 'running';
	public const STATE_FINISHED = 'finished';

	/** The browser reached the report address when learning started. */
	public const COLLECTOR_OK = 'ok';

	/** The report address refused the self-check. */
	public const COLLECTOR_UNREACHABLE = 'unreachable';

	/** The self-check got no answer to judge. */
	public const COLLECTOR_UNKNOWN = 'unknown';

	public const COLLECTORS = array( self::COLLECTOR_OK, self::COLLECTOR_UNREACHABLE, self::COLLECTOR_UNKNOWN );

	/** The session lengths offered, in days. */
	public const DURATIONS = array( 1, 7, 30 );

	public const DEFAULT_DURATION = 7;

	/** Sources one session of a network records in all. */
	public const MAX_SOURCES = 500;

	/** Sources one session records per reported directive, so one directive cannot fill the list. */
	public const MAX_SOURCES_PER_DIRECTIVE = 100;

	/** Pages recorded per source. */
	public const MAX_PAGES_PER_SOURCE = 100;

	/** Days a finished session that was never closed is kept after it ended. */
	public const RETENTION_DAYS = 30;

	/** New sources one client may add to a session per hour ({@see self::NEW_SOURCES_WINDOW}). */
	public const NEW_SOURCES_PER_CLIENT = 30;

	/** The window of {@see self::NEW_SOURCES_PER_CLIENT} and {@see self::NEW_PAGES_PER_CLIENT}, in seconds. */
	public const NEW_SOURCES_WINDOW = HOUR_IN_SECONDS;

	/**
	 * Pages one client may add to sources per hour ({@see self::NEW_SOURCES_WINDOW}),
	 * counted per page stored: a new source's first page counts too.
	 */
	public const NEW_PAGES_PER_CLIENT = 300;

	/** The public namespace of the report route: browsers post to it unauthenticated. */
	public const REPORT_NAMESPACE = 'csp-learning/v1';

	/** The report route inside {@see self::REPORT_NAMESPACE}. */
	public const REPORT_ROUTE = '/report';

	/** The report route as `WP_REST_Request::get_route()` reads it. */
	public const REPORT_PATH = '/' . self::REPORT_NAMESPACE . self::REPORT_ROUTE;

	/** A detected source's status, computed from the policy and the dismissed mark, never stored. */
	public const STATUS_PENDING   = 'pending';
	public const STATUS_ALLOWED   = 'allowed';
	public const STATUS_DISMISSED = 'dismissed';

	public const STATUSES = array( self::STATUS_PENDING, self::STATUS_ALLOWED, self::STATUS_DISMISSED );

	/**
	 * Sources that weaken the policy on every page they are allowed for. A forged report can
	 * name them, so they are allowed only by a request naming one source (D9).
	 */
	public const SENSITIVE_SOURCES = array(
		"'unsafe-inline'",
		"'unsafe-eval'",
		"'wasm-unsafe-eval'",
		'data:',
		'blob:',
		'filesystem:',
		'mediastream:',
	);

	/** Why Allow or Dismiss left a source as it was. */
	public const SKIP_NOT_FOUND   = 'not_found';
	public const SKIP_SENSITIVE   = 'sensitive';
	public const SKIP_TOO_MANY    = 'too_many';
	public const SKIP_INVALID     = 'invalid';
	public const SKIP_LAST_SOURCE = 'last_source';

	/** The pages a listed source shows; the source's own answer holds them all. */
	public const LISTED_PAGES = 10;

	/** The rows a reported `*-elem` or `*-attr` directive falls back to. */
	private const PARENT_ROWS = array(
		'script-src-elem' => 'script-src',
		'script-src-attr' => 'script-src',
		'style-src-elem'  => 'style-src',
		'style-src-attr'  => 'style-src',
	);

	/** The rows browsers never read from `default-src`. */
	private const ROWS_WITHOUT_FALLBACK = array( 'base-uri', 'form-action' );

	/**
	 * The sandbox tokens the collector needs while the enforced `sandbox` covers a page:
	 * `allow-scripts` to run at all, `allow-same-origin` so the page keeps its origin
	 * (an opaque origin sends `Origin: null`, and the report route drops the packet).
	 */
	public const COLLECTOR_SANDBOX_TOKENS = array( 'allow-scripts', 'allow-same-origin' );

	/**
	 * The ticked source rows the rules accept, in the card's order: the rows a header carries.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @return string[]
	 */
	public static function valid_rows( array $policy ): array {
		$errors = ContentSecurityPolicy::errors( $policy );
		$rows   = array();
		foreach ( ContentSecurityPolicy::SOURCE_DIRECTIVES as $row ) {
			if ( ! empty( $policy['fields'][ $row ]['send'] ) && ! isset( $errors[ $row ] ) ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Whether the `sandbox` this policy enforces during a session stops the collector:
	 * the card is on, the sandbox row is ticked (it stays enforced while learning,
	 * {@see CspHeaders::ENFORCED_WHILE_LEARNING}) and it lacks a token of
	 * {@see self::COLLECTOR_SANDBOX_TOKENS}.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 */
	public static function sandbox_blocks_collector( array $policy ): bool {
		$sandbox = $policy['fields'][ ContentSecurityPolicy::SANDBOX ] ?? null;
		if ( empty( $policy['enabled'] ) || empty( $sandbox['send'] ) ) {
			return false;
		}

		return array() !== array_diff( self::COLLECTOR_SANDBOX_TOKENS, (array) $sandbox['value'] );
	}

	/**
	 * The card row a reported directive belongs to under this policy: a `*-elem` or `*-attr`
	 * directive its own row while that row is ticked and valid, else `script-src` or
	 * `style-src`; `frame-src` the `child-src` row; any other directive its own row.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 */
	public static function target_row( string $directive, array $policy ): string {
		return self::target_of( $directive, self::own_rows( $policy ) );
	}

	/**
	 * Each `*-elem` and `*-attr` directive and the row it belongs to under this policy: read
	 * once per policy, since a listing resolves hundreds of entries.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, string>
	 */
	private static function own_rows( array $policy ): array {
		$valid = self::valid_rows( $policy );
		$rows  = array();
		foreach ( self::PARENT_ROWS as $directive => $parent ) {
			$rows[ $directive ] = in_array( $directive, $valid, true ) ? $directive : $parent;
		}

		return $rows;
	}

	/**
	 * The card row of a reported directive, given {@see self::own_rows()}.
	 *
	 * @param array<string, string> $own_rows
	 */
	private static function target_of( string $directive, array $own_rows ): string {
		if ( isset( $own_rows[ $directive ] ) ) {
			return $own_rows[ $directive ];
		}

		return 'frame-src' === $directive ? 'child-src' : $directive;
	}

	/**
	 * The rows a browser reads for a card row, nearest first: the row, its `script-src` or
	 * `style-src` parent, for `worker-src` `child-src` then `script-src`, then `default-src`.
	 * `base-uri` and `form-action` have no fallback.
	 *
	 * @return string[]
	 */
	public static function chain( string $row ): array {
		if ( in_array( $row, self::ROWS_WITHOUT_FALLBACK, true ) ) {
			return array( $row );
		}

		$chain = array( $row );
		if ( isset( self::PARENT_ROWS[ $row ] ) ) {
			$chain[] = self::PARENT_ROWS[ $row ];
		}
		if ( 'worker-src' === $row ) {
			$chain[] = 'child-src';
			$chain[] = 'script-src';
		}
		if ( 'default-src' !== $row ) {
			$chain[] = 'default-src';
		}

		return $chain;
	}

	/**
	 * The row that decides for a card row: the first ticked, valid row of its chain. Null
	 * when none is, and then a source of that row is neither shown nor counted.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 */
	public static function effective_row( string $target, array $policy ): ?string {
		$valid = self::valid_rows( $policy );
		foreach ( self::chain( $target ) as $row ) {
			if ( in_array( $row, $valid, true ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether a list holds a source. Compared case-insensitively: a detected source is a
	 * keyword, a scheme or an origin, none of which depends on case.
	 *
	 * @param mixed  $sources
	 * @param string $source
	 */
	public static function holds( $sources, string $source ): bool {
		if ( ! is_array( $sources ) ) {
			return false;
		}

		foreach ( $sources as $item ) {
			if ( is_string( $item ) && 0 === strcasecmp( $item, $source ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether a source is one of {@see self::SENSITIVE_SOURCES}. */
	public static function is_sensitive( string $source ): bool {
		return in_array( strtolower( $source ), self::SENSITIVE_SOURCES, true );
	}

	/**
	 * The detected sources as the panel lists them: entries of one source whose directives
	 * belong to one card row are one item (equivalent entries), represented by the oldest
	 * id. An entry whose row has no effective row is left out. Items are in the card's row
	 * order, oldest first within a row.
	 *
	 * Status: `allowed` while the effective row holds the source, else `dismissed` while
	 * every entry of the item is marked, else `pending`.
	 *
	 * @param CspSource[]                                                                  $sources
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @return list<array{id: int, ids: int[], directive: string, effective: string, source: string, status: string, sensitive: bool}>
	 */
	public static function items( array $sources, array $policy ): array {
		$own_rows  = self::own_rows( $policy );
		$effective = array();
		$items     = array();
		foreach ( $sources as $entry ) {
			$target = self::target_of( $entry->directive, $own_rows );
			if ( ! array_key_exists( $target, $effective ) ) {
				$effective[ $target ] = self::effective_row( $target, $policy );
			}
			if ( null === $effective[ $target ] ) {
				continue;
			}

			$key = $target . ' ' . $entry->source;
			if ( ! isset( $items[ $key ] ) ) {
				$items[ $key ] = array(
					'id'        => $entry->id,
					'ids'       => array(),
					'directive' => $target,
					'effective' => $effective[ $target ],
					'source'    => $entry->source,
					'dismissed' => true,
				);
			}

			$items[ $key ]['id']        = min( $items[ $key ]['id'], $entry->id );
			$items[ $key ]['ids'][]     = $entry->id;
			$items[ $key ]['dismissed'] = $items[ $key ]['dismissed'] && $entry->dismissed;
		}

		$order  = array_flip( ContentSecurityPolicy::SOURCE_DIRECTIVES );
		$listed = array();
		foreach ( $items as $item ) {
			sort( $item['ids'] );
			$allowed  = self::holds( $policy['fields'][ $item['effective'] ]['value'] ?? null, $item['source'] );
			$listed[] = array(
				'id'        => $item['id'],
				'ids'       => $item['ids'],
				'directive' => $item['directive'],
				'effective' => $item['effective'],
				'source'    => $item['source'],
				'status'    => self::status_of( $allowed, $item['dismissed'] ),
				'sensitive' => self::is_sensitive( $item['source'] ),
			);
		}

		usort(
			$listed,
			static function ( array $a, array $b ) use ( $order ): int {
				return array( $order[ $a['directive'] ] ?? PHP_INT_MAX, $a['id'] ) <=> array( $order[ $b['directive'] ] ?? PHP_INT_MAX, $b['id'] );
			}
		);

		return $listed;
	}

	/** `allowed` while the effective row holds the source, else `dismissed` by the mark, else `pending`. */
	public static function status_of( bool $allowed, bool $dismissed ): string {
		if ( $allowed ) {
			return self::STATUS_ALLOWED;
		}

		return $dismissed ? self::STATUS_DISMISSED : self::STATUS_PENDING;
	}

	/**
	 * The policy with a source allowed in its card row (D12): a ticked row takes the source;
	 * an unticked row is ticked with the effective row's sources plus this one, replacing
	 * its draft. `'none'` is dropped either way, since it cannot stand beside a source.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function allowed_policy( array $policy, string $target, string $effective, string $source ): array {
		$row     = $policy['fields'][ $target ];
		$sources = $row['send'] ? $row['value'] : $policy['fields'][ $effective ]['value'];

		$list = array();
		foreach ( is_array( $sources ) ? $sources : array() as $item ) {
			if ( is_string( $item ) && 0 !== strcasecmp( $item, "'none'" ) ) {
				$list[] = $item;
			}
		}
		if ( ! self::holds( $list, $source ) ) {
			$list[] = $source;
		}

		$policy['fields'][ $target ] = array(
			'send'  => true,
			'value' => $list,
		);

		return $policy;
	}

	/**
	 * The policy with a source taken out of its effective row, or null when the row would be
	 * left empty: an empty ticked row is refused, and unticking it would widen the policy.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null
	 */
	public static function dismissed_policy( array $policy, string $effective, string $source ): ?array {
		$sources = $policy['fields'][ $effective ]['value'];

		$list = array();
		foreach ( is_array( $sources ) ? $sources : array() as $item ) {
			if ( is_string( $item ) && 0 !== strcasecmp( $item, $source ) ) {
				$list[] = $item;
			}
		}
		if ( array() === $list ) {
			return null;
		}

		$row                            = $policy['fields'][ $effective ];
		$row['value']                   = $list;
		$policy['fields'][ $effective ] = $row;

		return $policy;
	}

	/**
	 * The stored state, or null for none. A value without both timestamps is no session;
	 * an unknown collector answer reads as `unknown`.
	 *
	 * @param mixed $stored
	 * @return array{started_at: int, ends_at: int, collector: string}|null
	 */
	public static function normalize( $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$started_at = self::timestamp( $stored['started_at'] ?? null );
		$ends_at    = self::timestamp( $stored['ends_at'] ?? null );
		if ( null === $started_at || null === $ends_at ) {
			return null;
		}

		$collector = $stored['collector'] ?? null;

		return array(
			'started_at' => $started_at,
			'ends_at'    => max( $started_at, $ends_at ),
			'collector'  => in_array( $collector, self::COLLECTORS, true ) ? $collector : self::COLLECTOR_UNKNOWN,
		);
	}

	/**
	 * `idle`, `running` or `finished`.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string}|null $learning
	 */
	public static function state( ?array $learning, int $now ): string {
		if ( null === $learning ) {
			return self::STATE_IDLE;
		}

		return $now < $learning['ends_at'] ? self::STATE_RUNNING : self::STATE_FINISHED;
	}

	/**
	 * The state with its stored values, `null` for each value an idle state has none of.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string}|null $learning
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}
	 */
	public static function status( ?array $learning, int $now ): array {
		return array(
			'state'      => self::state( $learning, $now ),
			'started_at' => null === $learning ? null : $learning['started_at'],
			'ends_at'    => null === $learning ? null : $learning['ends_at'],
			'collector'  => null === $learning ? null : $learning['collector'],
		);
	}

	/**
	 * A session starting now for `$days` days.
	 *
	 * @return array{started_at: int, ends_at: int, collector: string}
	 * @throws \InvalidArgumentException For a length not in {@see self::DURATIONS}: the route offers only those.
	 */
	public static function started( int $now, int $days, string $collector ): array {
		if ( ! in_array( $days, self::DURATIONS, true ) ) {
			throw new \InvalidArgumentException( esc_html( "Durabl: unsupported CSP learning duration {$days}." ) );
		}

		return array(
			'started_at' => $now,
			'ends_at'    => $now + $days * DAY_IN_SECONDS,
			'collector'  => in_array( $collector, self::COLLECTORS, true ) ? $collector : self::COLLECTOR_UNKNOWN,
		);
	}

	/**
	 * The session ended now. A session that already ended keeps its end.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string} $learning
	 * @return array{started_at: int, ends_at: int, collector: string}
	 */
	public static function stopped( array $learning, int $now ): array {
		$learning['ends_at'] = max( $learning['started_at'], min( $learning['ends_at'], $now ) );

		return $learning;
	}

	/**
	 * Whether a finished session is due for the nightly purge: one day before
	 * {@see self::RETENTION_DAYS} have passed since it ended, so the purge, which runs once
	 * a day, removes it within that period.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string}|null $learning
	 */
	public static function expired( ?array $learning, int $now ): bool {
		return null !== $learning && $now >= $learning['ends_at'] + ( self::RETENTION_DAYS - 1 ) * DAY_IN_SECONDS;
	}

	/**
	 * Whether a session holding `$sources` sources has reached {@see self::MAX_SOURCES}, so
	 * new sources are no longer recorded.
	 */
	public static function truncated( int $sources ): bool {
		return $sources >= self::MAX_SOURCES;
	}

	/**
	 * Allow the sources `$ids` name (D12), each with its equivalent entries, on the policy as
	 * stored: see {@see self::allowed_policy()}. A sensitive source
	 * ({@see self::SENSITIVE_SOURCES}) is allowed only when it is the one id asked for; a
	 * source already in its effective row changes no row. A source whose row the rules
	 * would refuse once it is added is left out (`too_many`, `invalid`); the others go on.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @param CspSource[]                                                                  $sources Every stored entry.
	 * @param int[]                                                                        $ids
	 * @return array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, done: int[], skipped: list<array{id: int, reason: string}>, marks: int[]}
	 *         `policy` null when no row changed; `marks` the entries whose dismissed mark is cleared.
	 */
	public static function allow( array $policy, array $sources, array $ids ): array {
		return self::review( $policy, $sources, $ids, true );
	}

	/**
	 * Dismiss the sources `$ids` name, each with its equivalent entries: a pending source is
	 * marked; an allowed one is also taken out of its effective row
	 * ({@see self::dismissed_policy()}), refused with `last_source` when it is the row's
	 * only source.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy A normalised CSP policy.
	 * @param CspSource[]                                                                  $sources Every stored entry.
	 * @param int[]                                                                        $ids
	 * @return array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, done: int[], skipped: list<array{id: int, reason: string}>, marks: int[]}
	 *         `policy` null when no row changed; `marks` the entries to mark dismissed.
	 */
	public static function dismiss( array $policy, array $sources, array $ids ): array {
		return self::review( $policy, $sources, $ids, false );
	}

	/**
	 * Allow or Dismiss each requested id in turn, on the policy as the previous ids left it.
	 * An id that is an equivalent of one already decided shares its outcome.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param CspSource[]                                                                  $sources
	 * @param int[]                                                                        $ids
	 * @return array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, done: int[], skipped: list<array{id: int, reason: string}>, marks: int[]}
	 */
	private static function review( array $policy, array $sources, array $ids, bool $allow ): array {
		$ids   = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$by_id = array();
		foreach ( $sources as $entry ) {
			$by_id[ $entry->id ] = $entry;
		}

		$alone   = 1 === count( $ids );
		$changed = false;
		$settled = array();
		$marks   = array();
		$done    = array();
		$skipped = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $id, $settled ) ) {
				$entry = $by_id[ $id ] ?? null;
				$group = null === $entry ? array() : self::equivalents( $entry, $sources, $policy );
				if ( array() === $group ) {
					$settled[ $id ] = self::SKIP_NOT_FOUND;
				} else {
					$target = self::target_row( $entry->directive, $policy );
					$result = $allow
						? self::allow_one( $policy, $target, $entry->source, $alone )
						: self::dismiss_one( $policy, $target, $entry->source );
					if ( null !== $result['policy'] ) {
						$policy  = $result['policy'];
						$changed = true;
					}
					foreach ( $group as $member ) {
						$settled[ $member ] = $result['reason'];
						if ( null === $result['reason'] ) {
							$marks[] = $member;
						}
					}
				}
			}

			if ( null === $settled[ $id ] ) {
				$done[] = $id;
			} else {
				$skipped[] = array(
					'id'     => $id,
					'reason' => $settled[ $id ],
				);
			}
		}

		return array(
			'policy'  => $changed ? $policy : null,
			'done'    => $done,
			'skipped' => $skipped,
			'marks'   => array_values( array_unique( $marks ) ),
		);
	}

	/**
	 * The ids of an entry and its equivalents — the entries of the same source whose
	 * directives belong to the same card row — or none when that row has no effective row
	 * (the entry is not listed).
	 *
	 * @param CspSource[]                                                                  $sources
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return int[]
	 */
	private static function equivalents( CspSource $entry, array $sources, array $policy ): array {
		$own_rows = self::own_rows( $policy );
		$target   = self::target_of( $entry->directive, $own_rows );
		if ( null === self::effective_row( $target, $policy ) ) {
			return array();
		}

		$group = array();
		foreach ( $sources as $other ) {
			if ( $other->source === $entry->source && self::target_of( $other->directive, $own_rows ) === $target ) {
				$group[] = $other->id;
			}
		}

		return $group;
	}

	/**
	 * Allow one source in its card row: the policy to go on with (null when no row
	 * changed) and why it was left out (null when it was allowed).
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, reason: string|null}
	 */
	private static function allow_one( array $policy, string $target, string $source, bool $alone ): array {
		if ( self::is_sensitive( $source ) && ! $alone ) {
			return array(
				'policy' => null,
				'reason' => self::SKIP_SENSITIVE,
			);
		}

		$effective = (string) self::effective_row( $target, $policy );
		if ( self::holds( $policy['fields'][ $effective ]['value'], $source ) ) {
			return array(
				'policy' => null,
				'reason' => null,
			);
		}

		$allowed = self::allowed_policy( $policy, $target, $effective, $source );
		$errors  = ContentSecurityPolicy::errors( $allowed );
		if ( isset( $errors[ $target ] ) ) {
			return array(
				'policy' => null,
				'reason' => ContentSecurityPolicy::ERROR_TOO_MANY === $errors[ $target ] ? self::SKIP_TOO_MANY : self::SKIP_INVALID,
			);
		}

		return array(
			'policy' => $allowed,
			'reason' => null,
		);
	}

	/**
	 * Dismiss one source: an allowed one leaves its effective row. The policy to go on with
	 * (null when no row changed) and why it was left out (null when it was dismissed).
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, reason: string|null}
	 */
	private static function dismiss_one( array $policy, string $target, string $source ): array {
		$effective = (string) self::effective_row( $target, $policy );
		if ( ! self::holds( $policy['fields'][ $effective ]['value'], $source ) ) {
			return array(
				'policy' => null,
				'reason' => null,
			);
		}

		$dismissed = self::dismissed_policy( $policy, $effective, $source );
		if ( null === $dismissed ) {
			return array(
				'policy' => null,
				'reason' => self::SKIP_LAST_SOURCE,
			);
		}

		if ( isset( ContentSecurityPolicy::errors( $dismissed )[ $effective ] ) ) {
			return array(
				'policy' => null,
				'reason' => self::SKIP_INVALID,
			);
		}

		return array(
			'policy' => $dismissed,
			'reason' => null,
		);
	}

	/**
	 * A positive whole number of seconds, or null.
	 *
	 * @param mixed $value
	 */
	private static function timestamp( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ) {
			return (int) $value;
		}

		return null;
	}
}
