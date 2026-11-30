<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaEmailVerification;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlock;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\Service\VpnPromoBannerService;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Core's Export / Erase Personal Data tools, for the data this plugin keys to an
 * account: the request log's `user_id` rows, the account's passkeys, its two-factor
 * settings and the user-meta keys the eraser deletes — `durabl_last_login`,
 * {@see CriticalFindingsNotice::META_DISMISSED_RUN},
 * {@see CriticalFindingsNotice::META_DISMISSED_INCREMENTAL},
 * {@see VpnPromoBannerService::META_DISMISSED_SESSION},
 * {@see MethodRequirement::META_GRACE_STARTED},
 * {@see MethodRequirement::META_GRACE_DAYS}, and the passkey keys
 * {@see PasskeyPolicy::META_USER_HANDLE} and {@see PasskeyPolicy::META_PASSWORD_AUTH}.
 *
 * **Two-factor settings are exported but never erased.** Erasure requests arrive by
 * email address, and erasing on one would turn off the account's second factor for
 * whoever filed it; the eraser reports them as retained instead, and the account holder
 * turns 2FA off in My 2FA, where that takes a code.
 *
 * The two notice dismissals and the VPN promo banner's are **erased but not exported**,
 * deliberately. They record which scan notice this administrator dismissed (a run id, a
 * findings watermark) and the session that closed the banner (a session token's hash):
 * screen state the account produced, so an erasure has to take it, but nothing a subject
 * access request is asking about — handing back a scan run id would answer a question
 * nobody put. Erasing more than the export reports is the safe direction; the
 * converse would not be.
 *
 * The counterpart to {@see PrivacyPolicyContent}: a policy that advertises the
 * collection while core's erasure reports success with every row still in place
 * is worse than one that says nothing, so the two belong in the same change set
 * and stay in step.
 *
 * Scope is the account, not the visitor. Rows for a signed-out visitor carry no
 * `user_id` — only an IP address — and an IP is not something core hands an
 * exporter (its requests are keyed by email address), nor something this plugin
 * could match to a person without keeping a second index of exactly the data the
 * request is about. Those rows age out on the retention window instead, which is
 * what the policy text states — and what the eraser's terminal response says in
 * `messages`, because an erasure reporting nothing retained over data the plugin
 * knowingly keeps is a completeness it never had.
 *
 * Both callbacks are **paged by core**, which calls them with an increasing
 * `$page` until the response says `done`. The exporter reads a page and reports
 * `done` when the page came back short; the eraser deletes a chunk and reports
 * `done` when it removed nothing — so an account with more rows than one request
 * can handle is finished across several.
 *
 * **Neither reports `done` for a statement that failed**, and on both sides the
 * failure arrives as the value that means "finished": an empty page for the read,
 * a zero count for the delete. The repository answers null for each so the two can
 * be told apart, and both callbacks then return a `WP_Error`, which core treats as
 * a first-class answer — the request stays open for a retry instead of being
 * completed over a file that is missing rows, or over rows that are still there.
 */
class PersonalDataRequests {

	/** Rows handled per page. Bounded so one request cannot exhaust memory or time. */
	private const PAGE_SIZE = 250;

	/**
	 * How long the exporter's page cursors survive between core's round trips.
	 *
	 * An hour is generous for a sequence core drives with one AJAX call per page. Losing
	 * them is **not** harmless, and the earlier note here had it backwards: `id` is
	 * `AUTO_INCREMENT`, so nothing inserted during the export lands before the offset and
	 * the fallback cannot repeat a page. The one thing that diverges is the retention trim
	 * removing this account's oldest rows mid-export — which shifts every later row *down*,
	 * so the offset lands past the row it should have taken and skips exactly what the
	 * cursor exists to protect. A lost cursor is therefore a silently short export, and the
	 * fallback is a last resort rather than a second supported mode.
	 *
	 * The store stays a transient all the same. Under a persistent object cache one *can*
	 * be evicted, and the eviction-proof alternative here is user meta — but that would add
	 * another per-account key of this plugin's own, which is precisely the kind of thing
	 * this class then has to export and erase. A row written to answer a privacy request
	 * should not become part of what the next one is about; the window is one AJAX sequence
	 * long, and the fallback covers the eviction.
	 */
	private const CURSOR_TTL = 3600;

	/**
	 * Page cursors kept at once.
	 *
	 * The map is keyed by the page that *produced* each cursor, because a single account
	 * can have more than one export loop running: core's "Download personal data" and
	 * "Email data" are the same `.export-personal-data-handle` control and its script only
	 * marks a click `processing`, so both can be in flight over one request. Keyed by
	 * account alone, the loops overwrote one another's single cursor and page N of one loop
	 * resumed from page N of the other — 250 rows never reported, with the UI saying
	 * success. Reading `page - 1` makes concurrent loops converge on the same window
	 * instead, and four entries is enough for loops within a few pages of each other; a
	 * loop further behind than that reads no cursor and falls back to the offset, which is
	 * the documented last resort above and never a wrong window.
	 */
	private const CURSOR_PAGES = 4;

	/** The group the exported rows appear under on core's export screen. */
	private const GROUP_ID = 'durabl-request-log';

	/** @var RequestLogsRepository */
	private $logs;
	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		RequestLogsRepository $logs,
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->logs       = $logs;
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Adds this plugin's exporter to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['durabl'] = array(
			'exporter_friendly_name' => __( 'Durabl security log', 'durabl' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds this plugin's eraser to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['durabl'] = array(
			'eraser_friendly_name' => __( 'Durabl security log', 'durabl' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * One page of the account's request-log rows, plus the last-login meta.
	 *
	 * @param  string $email_address Subject of the request.
	 * @param  int    $page          1-based page number core is asking for.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|\WP_Error
	 */
	public function export( string $email_address, int $page = 1 ) {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof \WP_User ) {
			// No account: nothing here is keyed to this address (see the class
			// docblock on why visitor rows are not exportable).
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		// The cursor is what makes the paging keyset rather than offset-based: page N
		// resumes past the last id page N-1 reported, so a retention delete removing this
		// account's oldest rows mid-export cannot shift the window and skip a row. Read by
		// the page that produced it, so a second loop over the same account reads the
		// cursor for *its* previous page and not wherever the other loop has got to. Page 1
		// asks for index 0, which is never written, so it always starts from the beginning.
		$cursor = (int) ( $this->cursors( $user->ID )[ $page - 1 ] ?? 0 );
		$rows   = $this->logs->find_for_user( $user->ID, $offset, self::PAGE_SIZE, $cursor );

		// A failed read is not an empty page, and here the two are the same value: the
		// repository answers null so this side can tell them apart, for the same reason the
		// eraser's delete does. Read as an empty page it is `done`, and `done` is what core
		// completes the request on — the subject would be handed a ZIP missing every row
		// from the failing page onward, with nothing said anywhere.
		if ( null === $rows ) {
			return $this->export_failed();
		}

		$items = array();

		// The meta is one value for the account, so it rides on the first page
		// only — repeating it per page would duplicate it in the export.
		if ( 1 === $page ) {
			$last_login = get_user_meta( $user->ID, DURABL_LAST_LOGIN_META_KEY, true );
			if ( '' !== $last_login && null !== $last_login ) {
				$items[] = array(
					'group_id'    => 'durabl-account',
					'group_label' => __( 'Durabl account activity', 'durabl' ),
					'item_id'     => 'durabl-last-login',
					'data'        => array(
						array(
							'name'  => __( 'Last sign-in', 'durabl' ),
							'value' => gmdate( 'c', (int) $last_login ),
						),
					),
				);
			}
		}

		// Registered credentials are account data too, and they are few — they ride page
		// one whole rather than being paged. What is exported is what the account's own
		// screen shows: never the credential id or the public key, which identify the
		// credential to whoever holds this export rather than describing the subject.
		if ( 1 === $page ) {
			foreach ( $this->passkeys->find_for_user( $user->ID ) as $passkey ) {
				$items[] = array(
					'group_id'    => 'durabl-passkeys',
					'group_label' => __( 'Durabl passkeys', 'durabl' ),
					'item_id'     => 'durabl-passkey-' . $passkey->id,
					'data'        => array(
						array(
							'name'  => __( 'Name', 'durabl' ),
							'value' => $passkey->label,
						),
						array(
							'name'  => __( 'Added', 'durabl' ),
							'value' => $this->export_date( $passkey->created_at ),
						),
						array(
							'name'  => __( 'Last used', 'durabl' ),
							'value' => null === $passkey->last_used_at
								? ''
								: $this->export_date( $passkey->last_used_at ),
						),
					),
				);
			}
		}

		if ( 1 === $page ) {
			$two_factor = $this->two_factor_item( $user );
			if ( null !== $two_factor ) {
				$items[] = $two_factor;
			}
		}

		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'Durabl security log', 'durabl' ),
				'item_id'     => self::GROUP_ID . '-' . (int) ( $row['id'] ?? 0 ),
				'data'        => $this->export_fields( $row ),
			);
		}

		// A short page is the last one; a full page may be followed by more.
		$done = count( $rows ) < self::PAGE_SIZE;
		$this->remember_cursor( $user->ID, $page, $rows, $done );

		return array(
			'data' => $items,
			'done' => $done,
		);
	}

	/**
	 * Stores where the page after this one resumes from, or clears the map once the export
	 * is finished so the account's next request starts clean.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows just reported.
	 */
	private function remember_cursor( int $user_id, int $page, array $rows, bool $done ): void {
		$key = self::cursor_key( $user_id );

		if ( $done || array() === $rows ) {
			delete_transient( $key );

			return;
		}

		$last = end( $rows );
		$map  = $this->cursors( $user_id );

		// Keyed by the producing page, so two loops at the same page write the same entry
		// with the same id rather than leapfrogging one another.
		$map[ $page ] = (int) ( $last['id'] ?? 0 );

		if ( count( $map ) > self::CURSOR_PAGES ) {
			krsort( $map );
			$map = array_slice( $map, 0, self::CURSOR_PAGES, true );
		}

		set_transient( $key, $map, self::CURSOR_TTL );
	}

	/**
	 * The stored cursors for one account, as page => last id reported by that page.
	 *
	 * Anything that is not a map reads as none — which is what an install upgraded
	 * mid-export sees, the previous build having stored a bare integer there.
	 *
	 * @return array<int, int>
	 */
	private function cursors( int $user_id ): array {
		$map = get_transient( self::cursor_key( $user_id ) );

		return is_array( $map ) ? $map : array();
	}

	/** Cursor key for one account's export. */
	private static function cursor_key( int $user_id ): string {
		return DURABL_PREFIX . 'pde_cursor_' . $user_id;
	}

	/**
	 * The answer for a page whose read did not run: an error, not a short page.
	 *
	 * The mirror of {@see self::erasure_failed()}, and core supports it the same way:
	 * `wp_ajax_wp_privacy_export_personal_data()` tests the callback's return with
	 * `is_wp_error()` and answers `wp_send_json_error()`, so the request screen runs its
	 * `onExportFailure()` path and the request stays open for a retry instead of being
	 * completed over a file that is missing rows.
	 *
	 * The cursor is deliberately left where it was: this page reported nothing, so the
	 * page after it must still resume from the last page that did.
	 *
	 * Plain translated string for the same reason as the erasure's — a `WP_Error` message
	 * is escaped by whoever renders it — and no driver detail in it: the repository logs
	 * that, redacted ({@see \Durabl\Plugin\Repository\RequestLogsRepository}).
	 */
	private function export_failed(): \WP_Error {
		return new \WP_Error(
			DURABL_PREFIX . 'export_failed',
			__(
				'Durabl could not read this account\'s security-log entries: the database refused the query. No export was produced. See the site\'s error log for the reason, and run the export again once it is resolved.',
				'durabl'
			)
		);
	}

	/**
	 * Deletes a chunk of the account's request-log rows, and the last-login meta.
	 *
	 * @param  string $email_address Subject of the request.
	 * @param  int    $page          1-based page number core is asking for.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|\WP_Error
	 */
	public function erase( string $email_address, int $page = 1 ) {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof \WP_User ) {
			return $this->erasure_result( false, true );
		}

		$deleted = $this->logs->delete_for_user( $user->ID, self::PAGE_SIZE );

		// A failed statement is not an empty chunk, and the difference is the whole point
		// of the repository returning null: read as 0 it is this eraser's terminal
		// condition, so a lock-wait timeout or a deadlock would mark the request complete
		// with every row still in place. Reporting it as a finished-but-retained page was
		// only half the correction — `done` is what core completes the request on.
		//
		// It bails *before* the meta deletes below, so a page that reports failure has
		// mutated nothing. Core retries page 1 on the operator's next attempt, and with
		// the deletes above this check that retry found the keys already gone and could
		// report "no data found" for an account whose meta the failed attempt had erased.
		if ( null === $deleted ) {
			return $this->erasure_failed();
		}

		$removed  = $deleted > 0;
		$messages = array();

		// The account-level keys go on the first page, like the exported one: they are
		// single values, so repeating the delete per chunk would only re-answer false.
		if ( 1 === max( 1, $page ) ) {
			// The credentials first, then the handle they are matched against: the other
			// order leaves rows whose account handle is gone, which every sign-in reads as
			// a stolen credential rather than as an erased one. Removing them also hands
			// the account its password back, since the lockout guard in
			// `PasskeyPolicy::password_auth_enabled()` follows the credentials, not the
			// preference — an erasure must not be a way to lock someone out.
			//
			// A refused DELETE answers null, never 0, and it stops the page before the
			// handle goes: read as "nothing removed", the handle would be deleted from
			// under credentials still on file and the erasure reported as done. The log chunk
			// deleted above stays deleted; core retries page 1 on the operator's next
			// attempt, which takes the following chunk and the credentials, in the same order.
			$swept = $this->passkeys->delete_all_for_user( $user->ID );
			if ( null === $swept ) {
				return $this->passkey_erasure_failed();
			}

			$removed = $swept > 0 || $removed;
			$removed = delete_user_meta( $user->ID, PasskeyPolicy::META_USER_HANDLE ) || $removed;
			$removed = delete_user_meta( $user->ID, PasskeyPolicy::META_PASSWORD_AUTH ) || $removed;
			$removed = delete_user_meta( $user->ID, DURABL_LAST_LOGIN_META_KEY ) || $removed;
			$removed = delete_user_meta( $user->ID, CriticalFindingsNotice::META_DISMISSED_RUN ) || $removed;
			$removed = delete_user_meta( $user->ID, CriticalFindingsNotice::META_DISMISSED_INCREMENTAL ) || $removed;
			$removed = delete_user_meta( $user->ID, VpnPromoBannerService::META_DISMISSED_SESSION ) || $removed;
			// When this account was first told its role needs a second factor — a
			// timestamp about the person, like the keys above it, and not a credential:
			// erasing it only restarts their grace period, which is the kind side of
			// the one mistake this could make.
			$removed = delete_user_meta( $user->ID, MethodRequirement::META_GRACE_STARTED ) || $removed;
			$removed = delete_user_meta( $user->ID, MethodRequirement::META_GRACE_DAYS ) || $removed;
			// The addresses of the latest wrong sign-in codes: not exported, since a wrong
			// code is as often a stranger's who holds the password as the account holder's,
			// the same rule as the failed attempts of the login history.
			$removed = delete_user_meta( $user->ID, TwoFactorService::META_FAILURE_ATTEMPTS ) || $removed;
			// Security tokens rather than data about the subject, so never exported — but
			// stored against the account, so erased with it: the link tokens, the list
			// that finds them and the mail budget.
			$removed = RecaptchaEmailVerification::forget_user( (int) $user->ID ) || $removed;
			$removed = LockoutUnlock::forget_user( (int) $user->ID ) || $removed;

			if ( $this->two_factor->is_enabled( $user->ID ) ) {
				$messages[] = esc_html__(
					'Durabl kept this account\'s two-factor authentication settings: removing them on a request made by email would turn off its second factor. The account holder can turn two-factor authentication off in Login Security → My 2FA.',
					'durabl'
				);
			}
		}

		// Deleting nothing means the account's rows are gone; core stops asking.
		return $this->erasure_result( $removed, 0 === $deleted, $messages );
	}

	/**
	 * A stored timestamp, rendered the way the rest of the export renders one.
	 *
	 * `request_logs.created_at` is a bare `Y-m-d H:i:s` written in UTC, with nothing in
	 * the value saying so, while the exported last-sign-in beside it is `gmdate( 'c' )`
	 * and carries its offset. One ZIP holding both formats invites the reader — a data
	 * subject, or the DPO answering them — to take the bare one as site-local and
	 * mis-date every logged request in a subject access response. So it is normalised to
	 * the same ISO-8601 shape rather than the other one being loosened.
	 *
	 * An unparseable value is handed back as it stands: this is a display concern, and a
	 * row the export cannot date is still a row the subject is entitled to see.
	 *
	 * @param  string $stored Raw column value.
	 * @return string
	 */
	private function export_date( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		$timestamp = strtotime( $stored . ' UTC' );

		return false === $timestamp ? $stored : gmdate( 'c', $timestamp );
	}

	/**
	 * The fields of one log row, as core's export renders them.
	 *
	 * Deliberately a subset: the response and byte counters, the anomaly score
	 * and the WAF verdict describe how the site handled the request rather than
	 * the person who made it, so they are not personal data to hand back. The
	 * fields listed here are the ones {@see PrivacyPolicyContent} tells the
	 * visitor are kept, which is the set a subject access request is answering.
	 *
	 * @param  array<string, mixed> $row
	 * @return array<int, array{name: string, value: string}>
	 */
	private function export_fields( array $row ): array {
		// A list, not a label-keyed map: the labels are translated, so in a locale where
		// two of them render the same string a map would silently drop one field from the
		// subject's export.
		$fields = array(
			array( __( 'Date', 'durabl' ), $this->export_date( (string) ( $row['created_at'] ?? '' ) ) ),
			array( __( 'IP address', 'durabl' ), (string) ( $row['ip'] ?? '' ) ),
			array( __( 'Forwarded for', 'durabl' ), (string) ( $row['x_forwarded_for'] ?? '' ) ),
			array( __( 'Country', 'durabl' ), (string) ( $row['country'] ?? '' ) ),
			array( __( 'Host', 'durabl' ), (string) ( $row['host'] ?? '' ) ),
			array( __( 'Request', 'durabl' ), trim( (string) ( $row['method'] ?? '' ) . ' ' . (string) ( $row['uri'] ?? '' ) ) ),
			array( __( 'Referer', 'durabl' ), (string) ( $row['referer'] ?? '' ) ),
			array( __( 'User agent', 'durabl' ), (string) ( $row['user_agent'] ?? '' ) ),
			array( __( 'Username', 'durabl' ), (string) ( $row['username'] ?? '' ) ),
		);

		$out = array();
		foreach ( $fields as list( $name, $value ) ) {
			if ( '' === $value ) {
				continue;
			}
			$out[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}

		return $out;
	}

	/**
	 * An erasure response in the shape core expects.
	 *
	 * The terminal response carries a **disclosure without the flag**, and the two are
	 * genuinely separate channels: `wp-admin/js/privacy-tools.js` concatenates every
	 * page's `messages` and lists them whatever the flags say, while `items_retained`
	 * alone picks the summary line above them — true turns it into "Personal data was
	 * found for this user but was not erased" under a `notice-warning`. What this plugin
	 * keeps is not data it was asked to erase and declined to: the log rows of a
	 * signed-out visitor carry an IP address and no `user_id`, and the visitor counts in
	 * the traffic aggregates are keyed by a shortened fingerprint of an IP address —
	 * personal data by the site's own policy ({@see PrivacyPolicyContent}), but not
	 * matchable to the email address core hands this callback and therefore not this
	 * subject's. Setting the flag put that warning on **every** erasure the site ever
	 * runs, including one where no account and no row was found at all. So the fact is
	 * stated in `messages`, which is where an administrator processing the request reads
	 * it, and the summary stays the truthful one.
	 *
	 * The disclosure rides the terminal response alone because core collects the messages
	 * of every page: emitting it per chunk would repeat it once per 250 rows.
	 *
	 * `$messages` is the other kind: this subject's own data, found and deliberately kept
	 * (the two-factor settings). That is exactly what the flag reports, so it sets it.
	 *
	 * @param string[] $messages escaped notes on this account's data that was kept
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	private function erasure_result( bool $removed, bool $done, array $messages = array() ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => array() !== $messages,
			'messages'       => $done ? array_merge( $messages, array( $this->retained_message() ) ) : $messages,
			'done'           => $done,
		);
	}

	/**
	 * The account's two-factor settings as its own screen describes them, or null when
	 * 2FA is off: the method, where emailed codes go, and since when. Never the secret,
	 * the backup codes or their hashes, which would hand a second factor to whoever holds
	 * the export.
	 *
	 * @return array<string, mixed>|null
	 */
	private function two_factor_item( \WP_User $user ): ?array {
		$method = $this->two_factor->active_method( $user->ID );
		if ( null === $method ) {
			return null;
		}

		$data = array(
			array(
				'name'  => __( 'Method', 'durabl' ),
				'value' => TwoFactorService::METHOD_EMAIL === $method
					? __( 'Codes sent by email', 'durabl' )
					: __( 'Authenticator app', 'durabl' ),
			),
		);

		$address = $this->two_factor->email_factor_address( $user->ID );
		if ( '' !== $address ) {
			$data[] = array(
				'name'  => __( 'Codes sent to', 'durabl' ),
				'value' => $address,
			);
		}

		$enabled_at = $this->two_factor->enabled_at( $user->ID );
		if ( null !== $enabled_at ) {
			$data[] = array(
				'name'  => __( 'Turned on', 'durabl' ),
				'value' => gmdate( 'c', $enabled_at ),
			);
		}

		return array(
			'group_id'    => 'durabl-two-factor',
			'group_label' => __( 'Durabl two-factor authentication', 'durabl' ),
			'item_id'     => 'durabl-two-factor',
			'data'        => $data,
		);
	}

	/**
	 * The answer for a chunk whose `DELETE` did not run: an error, not a page.
	 *
	 * A statement the database refused is not something re-asking the same page resolves
	 * within one request sequence — but "finished" is not the only alternative to "call me
	 * again", and it was the wrong one. `done` is what core completes a request on: when
	 * this is the last registered eraser,
	 * `wp_privacy_process_personal_data_erasure_page()` calls
	 * `_wp_privacy_completed_request()` on it, so a failed delete flipped the request to
	 * Completed with every row still in the table.
	 *
	 * A `WP_Error` is the third answer and core supports it first-class:
	 * `wp_ajax_wp_privacy_erase_personal_data()` tests the callback's return with
	 * `is_wp_error()` and answers `wp_send_json_error()`, so the request screen runs its
	 * `onErasureFailure()` path — "An error occurred while attempting to find and erase
	 * personal data" — and the request stays open for a retry.
	 *
	 * The message is a plain translated string, deliberately not escaped like the ones in
	 * `messages`: those are injected into the screen as raw HTML, whereas a `WP_Error`
	 * message is escaped by whoever renders it, and escaping here would show the entity
	 * rather than the apostrophe. The driver's own message is not in it either — the
	 * repository logs that, redacted
	 * ({@see \Durabl\Plugin\Repository\RequestLogsRepository}), and an erasure
	 * response is not the place for a schema name.
	 */
	private function erasure_failed(): \WP_Error {
		return new \WP_Error(
			DURABL_PREFIX . 'erasure_failed',
			__(
				'Durabl could not delete this account\'s security-log entries: the database refused the deletion. The entries are still stored. See the site\'s error log for the reason, and run the erasure again once it is resolved.',
				'durabl'
			)
		);
	}

	/**
	 * The answer for a first page whose passkey delete did not run. Same contract as
	 * {@see self::erasure_failed()}: an error, so the request stays open for a retry, and a
	 * plain string, left for its renderer to escape.
	 */
	private function passkey_erasure_failed(): \WP_Error {
		return new \WP_Error(
			DURABL_PREFIX . 'erasure_failed',
			__(
				'Durabl could not delete this account\'s passkeys: the database refused the deletion. The passkeys are still stored. Run the erasure again once the database accepts changes.',
				'durabl'
			)
		);
	}

	/** What this plugin knowingly keeps after an erasure, and why. Escaped: see above. */
	private function retained_message(): string {
		return esc_html__(
			'Durabl retains security-log entries not linked to an account and visitor counts based on a shortened IP fingerprint. Neither can be matched to an email address, so these records were not erased. Both are deleted automatically when their retention periods end.',
			'durabl'
		);
	}
}
