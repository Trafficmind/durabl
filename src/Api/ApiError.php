<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Client\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's REST error taxonomy: one factory per kind of failure, each
 * owning the status it answers with and stamping `data.kind` so a client can
 * branch on the category without parsing a status or matching an error code.
 *
 * The status belongs to the factory, never to the caller: `$data` is merged
 * *under* `status`/`kind`, so a call site cannot override either. The error
 * `code` stays per-call-site — it names *which* thing failed, while `kind`
 * names *what kind of answer* this is.
 *
 * Three rules the factories encode rather than merely document:
 *
 * - An entitlement refusal is **402**, a permission refusal **403**. Merged,
 *   "your plan does not include this" and "you may not do this" would be one
 *   indistinguishable answer — the same axis split {@see \Durabl\Plugin\Access\AccessGate}
 *   and {@see \Durabl\Plugin\Access\Scope} already keep apart.
 * - A technical detail — exception text, a cURL string, an SQL error — never
 *   becomes a message. {@see self::internal()} and {@see self::upstream()}
 *   carry fixed sentences; the cause goes to {@see \Durabl\Plugin\Logging\Logger}
 *   at the call site, which is also the only place that knows what to log with it.
 * - The panel's own refusal is the one message we pass through
 *   ({@see self::from_upstream()}), because the panel crafted it for this
 *   operator. Everything else it answers is `upstream` with our sentence.
 *
 * `kind` is absent from errors WordPress itself produces (`rest_invalid_param`,
 * `rest_no_route`) and from any call site not yet migrated, so a consumer
 * treats it as a refinement of the status, not a replacement — see the table in
 * `Api/CLAUDE.md`.
 */
final class ApiError {

	/** Input the caller can fix: malformed (400) or semantically rejected (422). */
	public const VALIDATION = 'validation';

	/** This user may not do this — role, reach, or the subsite policy (401/403). */
	public const PERMISSION = 'permission';

	/** The plan does not include it (402). Nothing about the request is wrong. */
	public const ENTITLEMENT = 'entitlement';

	/** The install is not in a state where this is possible yet (409). */
	public const PRECONDITION = 'precondition';

	/** The addressed thing does not exist (404). */
	public const NOT_FOUND = 'not_found';

	/** The payload exceeds a bound this endpoint enforces (413). */
	public const TOO_LARGE = 'too_large';

	/** The caller is asking too often (429). */
	public const RATE_LIMITED = 'rate_limited';

	/** The panel refused this on business grounds; its own 4xx and message. */
	public const REJECTED = 'rejected';

	/** The panel could not be reached or answered 5xx (502/503). */
	public const UPSTREAM = 'upstream';

	/** This site malfunctioned (500). Always a fixed sentence outward. */
	public const INTERNAL = 'internal';

	/**
	 * Every kind, with the statuses it may answer with. `REJECTED` is empty
	 * because its status is whatever 4xx the panel answered
	 * ({@see self::from_upstream()}) — the one kind not pinned to a status here.
	 *
	 * @var array<string, int[]>
	 */
	public const KINDS = array(
		self::VALIDATION   => array( 400, 422 ),
		self::PERMISSION   => array( 401, 403 ),
		self::ENTITLEMENT  => array( 402 ),
		self::PRECONDITION => array( 409 ),
		self::NOT_FOUND    => array( 404 ),
		self::TOO_LARGE    => array( 413 ),
		self::RATE_LIMITED => array( 429 ),
		self::REJECTED     => array(),
		self::UPSTREAM     => array( 502, 503 ),
		self::INTERNAL     => array( 500 ),
	);

	/**
	 * Malformed or unknown input — 400. The counterpart for input that parsed
	 * but cannot be accepted is {@see self::unprocessable()}.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function validation( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::VALIDATION, 400, $data );
	}

	/**
	 * Well-formed input the domain rejects — 422 (an IP that is whitelisted, a
	 * purge type this zone cannot run, a licence key the panel called invalid).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function unprocessable( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::VALIDATION, 422, $data );
	}

	/**
	 * This user may not do this — 403. Route-level reach conditions
	 * ({@see \Durabl\Plugin\Access\Scope::requires()}) and the subsite
	 * policy answer here; so does a path a handler refuses to touch.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function permission( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::PERMISSION, 403, $data );
	}

	/**
	 * No usable credential on the request — 401. The transport's expired sign-in
	 * session answers here ({@see \Durabl\Plugin\Ajax\AjaxDispatcher}'s
	 * `session_expired`), before any route runs.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function unauthenticated( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::PERMISSION, 401, $data );
	}

	/**
	 * The plan does not include this — 402. `$feature` lands in the payload as
	 * `feature` so a client can name the add-on it would have to buy; pass ''
	 * where the refusal is the subscription itself rather than one add-on.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function entitlement( string $code, string $message, string $feature = '', array $data = array() ): \WP_Error {
		if ( '' !== $feature ) {
			$data['feature'] = $feature;
		}

		return self::build( $code, $message, self::ENTITLEMENT, 402, $data );
	}

	/**
	 * The install is not in a state where this is possible — 409: no domain
	 * bound, no CDN storage, a scan already running. Retrying without changing
	 * that state answers the same way.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function precondition( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::PRECONDITION, 409, $data );
	}

	/**
	 * The addressed thing does not exist — 404.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function not_found( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::NOT_FOUND, 404, $data );
	}

	/**
	 * The payload exceeds a bound this endpoint enforces — 413.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function too_large( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::TOO_LARGE, 413, $data );
	}

	/**
	 * The caller is asking too often — 429.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function rate_limited( string $code, string $message, array $data = array() ): \WP_Error {
		return self::build( $code, $message, self::RATE_LIMITED, 429, $data );
	}

	/**
	 * The panel could not be reached, or answered 5xx — 502 (503 for a source
	 * that is expected back shortly). The message is fixed: whatever failed
	 * carries transport detail no operator can act on, and
	 * `trafficmind_unavailable` is the flag the admin UI branches its
	 * "not connected" notice on.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function upstream( string $code, ?string $message = null, int $status = 502, array $data = array() ): \WP_Error {
		$data['trafficmind_unavailable'] = true;

		return self::build(
			$code,
			$message ?? self::upstream_message(),
			self::UPSTREAM,
			in_array( $status, self::KINDS[ self::UPSTREAM ], true ) ? $status : 502,
			$data
		);
	}

	/**
	 * An upstream that is **not** the Trafficmind panel could not be reached —
	 * wordpress.org's file store today ({@see \Durabl\Plugin\Service\ScanIssueFileService}
	 * fetching an official original). Same kind as {@see self::upstream()} and
	 * deliberately without its `trafficmind_unavailable` flag: that flag makes
	 * the admin UI report *our* panel as unreachable, which would be a wrong
	 * answer for a third party's outage.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function external_unavailable( string $code, string $message, int $status = 503, array $data = array() ): \WP_Error {
		return self::build(
			$code,
			$message,
			self::UPSTREAM,
			in_array( $status, self::KINDS[ self::UPSTREAM ], true ) ? $status : 503,
			$data
		);
	}

	/**
	 * This site malfunctioned — 500. `$message` must be a fixed sentence; the
	 * cause belongs in a log line beside this call, never in the response.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function internal( string $code, ?string $message = null, array $data = array() ): \WP_Error {
		return self::build( $code, $message ?? self::internal_message(), self::INTERNAL, 500, $data );
	}

	/**
	 * One caught `ApiException` mapped onto the two answers it can be: the
	 * panel's own 4xx refusal (`REJECTED`, its status kept) or everything else
	 * — a transport failure or a panel 5xx, which a caller cannot tell apart
	 * and should report and retry identically ({@see ApiException::is_upstream_unavailable()}).
	 *
	 * A 403 the panel typed `permission_denied` ({@see ApiException::is_permission_denied()})
	 * is the third answer: a **permission** refusal (403, kind `permission`) with the
	 * plugin's own sentence, whatever `$message` says.
	 *
	 * `$message` replaces the text on *both* branches. Left null, the rejection
	 * keeps the panel's own sentence — it was crafted for this operator — and
	 * the unavailable branch takes {@see self::upstream_message()}. Pass one
	 * where the panel's wording would not make sense on this screen.
	 *
	 * The panel's sentence is only kept when the panel actually sent its JSON
	 * envelope (`$e->body`, set by `ApiClient::error_from_response()` alone). A
	 * 4xx without one — an ingress or WAF page in front of the panel, e.g. a
	 * 413 HTML page for an oversized zone-file import — carries the client's own
	 * diagnostic ("unexpected response shape …"), which is a technical detail
	 * and answers with {@see self::rejected_message()} instead.
	 *
	 * Logging is the caller's: only it knows which call this was.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function from_upstream( ApiException $e, string $code, ?string $message = null, array $data = array() ): \WP_Error {
		if ( $e->is_upstream_unavailable() ) {
			return self::upstream( $code, $message, 502, $data );
		}

		$data['trafficmind_unavailable'] = false;

		// A permission the panel holds this account to is a permission refusal like the
		// plugin's own, in the plugin's own words: the call site's sentence would name
		// the operation and hide why it failed, and the panel's is English.
		if ( $e->is_permission_denied() ) {
			return self::permission( $code, self::permission_denied_message(), $data );
		}

		return self::build(
			$code,
			$message ?? ( null !== $e->body ? $e->getMessage() : self::rejected_message() ),
			self::REJECTED,
			$e->status,
			$data
		);
	}

	/**
	 * A write of several parts in which some failed while the others were written: the
	 * answer of `$first`, the first part that failed — its status, its kind and its data —
	 * under the call site's code and sentence. `$first` must itself come from a factory,
	 * so its message can be quoted in `$message`. An error with no status of the
	 * taxonomy answers as {@see self::internal()}.
	 */
	public static function partial( string $code, string $message, \WP_Error $first ): \WP_Error {
		$data   = $first->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$status = isset( $data['status'] ) && is_int( $data['status'] ) ? $data['status'] : 500;
		$kind   = isset( $data['kind'] ) && is_string( $data['kind'] ) ? $data['kind'] : '';

		if ( ! isset( self::KINDS[ $kind ] ) || ( array() !== self::KINDS[ $kind ] && ! in_array( $status, self::KINDS[ $kind ], true ) ) ) {
			$kind = self::INTERNAL;
			foreach ( self::KINDS as $candidate => $statuses ) {
				if ( in_array( $status, $statuses, true ) ) {
					$kind = $candidate;
					break;
				}
			}
		}
		if ( self::INTERNAL === $kind ) {
			$status = 500;
		}
		unset( $data['status'], $data['kind'] );

		return self::build( $code, $message, $kind, $status, $data );
	}

	/**
	 * The sentence a panel 4xx answers with when the panel sent no message of
	 * its own to pass through (see {@see self::from_upstream()}).
	 */
	public static function rejected_message(): string {
		return __( 'The Trafficmind service rejected this request', 'durabl' );
	}

	/**
	 * The sentence a panel permission refusal (`permission_denied`) is told in: the
	 * plugin's own translated words, never the panel's English. For a caller that
	 * lists a refusal per item instead of answering with an error
	 * ({@see self::from_upstream()} is the one that does).
	 */
	public static function permission_denied_message(): string {
		return __( 'Your Trafficmind account is not allowed to do this. Ask the account owner to give it access.', 'durabl' );
	}

	/**
	 * A sign-in the `authenticate` chain refused — 401, with the chain's own sentence.
	 *
	 * The second message passed through, for the reason {@see self::from_upstream()} passes
	 * the panel's: it was written for the person at the login form by whatever refused —
	 * core, the login limiter, reCAPTCHA, the second factor — and is already masked where
	 * masking applies (`LoginHardening::mask_login_error()`), so it is the sentence that form
	 * would print. Reduced to inline markup (the reset link those sentences carry); the
	 * refusal's code and data stay behind, since the code is what masking hides.
	 */
	public static function sign_in_refused( \WP_Error $refusal ): \WP_Error {
		return self::build(
			'durabl_sign_in_refused',
			wp_kses(
				(string) apply_filters( 'login_errors', $refusal->get_error_message() ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
				array(
					'a'      => array( 'href' => true ),
					'strong' => array(),
					'em'     => array(),
					'br'     => array(),
				)
			),
			self::PERMISSION,
			401,
			array()
		);
	}

	/**
	 * The one sentence every unreachable-panel answer carries. Mirrored in
	 * `frontend/src/lib/trafficmindConnection.js` for the inline empty states
	 * that name the same failure.
	 */
	public static function upstream_message(): string {
		return __( 'Could not connect to Trafficmind. Check your connection and try again.', 'durabl' );
	}

	/** The one sentence a malfunction on this site answers with. */
	public static function internal_message(): string {
		return __( 'The request could not be completed. Try again.', 'durabl' );
	}

	/**
	 * Assemble the `WP_Error`. `status` and `kind` are written last so a
	 * caller's `$data` can add to the payload but never redefine the taxonomy.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function build( string $code, string $message, string $kind, int $status, array $data ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array_merge(
				$data,
				array(
					'status' => $status,
					'kind'   => $kind,
				)
			)
		);
	}
}
