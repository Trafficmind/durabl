<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\WeakPasswordsCheck;
use Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanNotify;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Records the verdict of a password checked as it was set as a scanner finding, so
 * the operator hears about a weak one now rather than at the next scheduled scan.
 * The plaintext never reaches this class: it is handed an account and a verdict
 * ({@see \Durabl\Plugin\LoginSecurity\PasswordUpdateMonitor} keeps the password).
 *
 * **The finding joins the retained run, it does not start one.** The scan page lists
 * one run's issues and only one closed run is ever kept, so a weak verdict becomes a
 * `new` `weak_password` issue on {@see ScanRunsRepository::latest_closed()} — worded by
 * {@see WeakPasswordsCheck::finding_for()}, so it reads exactly as the scan's own — and
 * the run's counts are recounted the way `close_run()` counts them. That is the scan's
 * own lifecycle, unchanged: the next scan builds its own set and retires this run's
 * rows with the run, so it re-reports the account if its hash still matches one of its
 * candidates and drops the issue otherwise (its candidate list is narrower than the
 * plaintext rules, which a hash cannot be tested against). Before the first scan there
 * is no run to join and nothing is recorded. The retained run is the one the scan page
 * shows, a failed run included (`ScanRunService::fail_run()` closes it like any other).
 *
 * **Deduplicated by the scanner's own identity** ({@see ScanIgnoreRuleService}: the
 * login, for this type). An open issue for the account is left as it is, and an
 * ignore rule for it suppresses the insert — the same filter the scan applies.
 *
 * **A strong verdict resolves.** The scanner's "mark as fixed" deletes the issue, so a
 * strong password deletes the account's open `weak_password` issues on the run; an
 * ignored one stays, being the operator's rule rather than a finding.
 *
 * **While a scan is running the verdict waits for it to close.** Writing into a run the
 * scan is still filling would duplicate a finding its own weak-password pass may yet
 * produce, and writing into the closed run would lose it when the new run retires that
 * one. So the verdict is queued ({@see self::OPTION_PENDING}: account id, verdict, the
 * finding's severity, the verdict's reason codes and a fingerprint of the stored hash —
 * never the password; taken fail-fast, since it runs inside the save) and applied by {@see self::flush_pending()}
 * on `durabl_scan_complete`, ahead of the report, to the run that just closed —
 * whatever its status, a failed run included, since the scan page shows that run until
 * the next one starts. An entry whose hash changed since is dropped: a later
 * change was checked on its own, and one through a path this plugin does not see must
 * not be judged by the earlier password. A scan that starts between the read of the
 * scan lock and the insert into the closed run would retire that row with the run, so
 * the lock is read again after the insert and the verdict is queued as well when a scan
 * has started meanwhile.
 *
 * **Only an account whose privilege it cannot grant itself is acted on**
 * ({@see self::eligible()}): a super administrator, or an account holding `edit_posts`
 * on the main site through a role self-registration does not hand out. Any signed-in
 * account can set its own password, on a network an account becomes administrator of a
 * blog of its own through site sign-up, and a single site with open registration may
 * give every new account a contributor or author default role, so none of these is
 * evidence of trust. Every other account produces no finding, no queue
 * entry and no report here — the scheduled scan still tests it against its candidates.
 * The one predicate gates recording, resolving, queue admission and the queue's apply.
 */
class WeakPasswordFindingService {

	/**
	 * Network-scoped queue of verdicts taken while a scan was running, keyed by
	 * account id. Born network-scoped and never read on the request path, so it is in
	 * neither `NetworkOptionsMigrator::keys()` nor `prime_keys()`; the uninstall
	 * prefix sweep removes it.
	 */
	public const OPTION_PENDING = DURABL_PREFIX . 'scan_weak_password_pending';

	/**
	 * Upper bound on queued verdicts; past it the lowest-severity entry gives way, the
	 * oldest of those first.
	 */
	public const MAX_PENDING = 200;

	/**
	 * Most matches the identity lookup reads. One open issue per account is the norm;
	 * the bound only keeps a damaged table from turning the lookup into a full read.
	 */
	private const LOOKUP_LIMIT = 20;

	private const LOCK_NAME = 'scan_weak_password_pending';

	/** The close path may wait for a save in flight; it runs in a background request. */
	private const FLUSH_LOCK_TIMEOUT_SECONDS = 2;

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanLockGuard */
	private $lock_guard;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanNotificationDispatcher */
	private $dispatcher;
	/** @var ScanStatus */
	private $scan_status;

	public function __construct(
		ScanIssuesRepository $issues,
		ScanRunsRepository $runs,
		ScanLockGuard $lock_guard,
		ScanIgnoreRuleService $ignore_rules,
		ScanNotificationDispatcher $dispatcher,
		ScanStatus $scan_status
	) {
		$this->issues       = $issues;
		$this->runs         = $runs;
		$this->lock_guard   = $lock_guard;
		$this->ignore_rules = $ignore_rules;
		$this->dispatcher   = $dispatcher;
		$this->scan_status  = $scan_status;
	}

	/**
	 * A weak password was set for `$user`: record the finding and report it.
	 *
	 * @param \WP_User $user
	 */
	public function record_weak( $user ): void {
		if ( ! self::eligible( $user ) ) {
			return;
		}

		$finding = WeakPasswordsCheck::finding_for( $user, $this->roles( $user ) );

		if ( $this->lock_guard->is_in_progress() ) {
			$this->queue( $user, true, $finding->severity );
			return;
		}

		$run = $this->runs->latest_closed();
		if ( null === $run ) {
			Logger::log_debug( 'Weak password check: no scan run to record the finding on yet.' );
			return;
		}

		if ( ! $this->insert( $run->id, $finding ) ) {
			return;
		}

		$this->recount( $run->id );

		// A scan that started since the first read retires this run, and the row with it.
		if ( $this->lock_guard->is_in_progress() ) {
			$this->queue( $user, true, $finding->severity );
		}

		$this->dispatcher->on_out_of_scan_finding( $run->id, $finding->severity );
	}

	/**
	 * A strong password was set for `$user`: resolve its open weak-password finding.
	 *
	 * @param \WP_User $user
	 */
	public function resolve( $user ): void {
		if ( ! self::eligible( $user ) ) {
			return;
		}

		$finding = WeakPasswordsCheck::finding_for( $user, $this->roles( $user ) );

		if ( $this->lock_guard->is_in_progress() ) {
			$this->queue( $user, false, $finding->severity );
			return;
		}

		$run = $this->runs->latest_closed();
		if ( null !== $run && $this->delete_open( $run->id, $finding ) ) {
			$this->recount( $run->id );
		}
	}

	/**
	 * Whether a verdict on `$user` is acted on outside a scan: only for an account whose
	 * privilege it cannot have granted itself — a super administrator on a network, or an
	 * account that may `edit_posts` on the main site (on single-site: on the site) through
	 * a role self-registration does not hand out. A role on another blog of the network
	 * does not count, since site sign-up or `add_new_users` can make any account the
	 * administrator of a blog of its own. Nor does the default role of a single site whose
	 * open registration grants `edit_posts` (a contributor or author default): every
	 * account registering there holds it, so only another role granting the capability
	 * counts — an account an administrator gave that same role is left to the scheduled
	 * scan as well. On a network core's sign-up adds no role on the main site, so the
	 * main site's registration settings are not consulted.
	 *
	 * @param \WP_User $user
	 */
	public static function eligible( $user ): bool {
		$user_id = (int) $user->ID;
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( is_multisite() && is_super_admin( $user_id ) ) {
			return true;
		}

		// By id, so the capabilities are loaded for the main site rather than for the
		// blog the object was built on.
		return (bool) ScanSites::within(
			ScanSites::main_site_id(),
			static function () use ( $user_id ): bool {
				if ( ! user_can( $user_id, 'edit_posts' ) ) {
					return false;
				}

				$self_granted = self::self_registration_role();
				if ( null === $self_granted ) {
					return true;
				}

				$account = get_userdata( $user_id );
				foreach ( $account instanceof \WP_User ? (array) $account->roles : array() as $role ) {
					$object = get_role( (string) $role );
					if ( $self_granted !== $role && null !== $object && $object->has_cap( 'edit_posts' ) ) {
						return true;
					}
				}

				return false;
			}
		);
	}

	/**
	 * The role a single site's open registration hands out, when that role grants
	 * `edit_posts`; null otherwise. A network's sign-up adds no role on the main site.
	 */
	private static function self_registration_role(): ?string {
		if ( is_multisite() || ! (bool) get_option( 'users_can_register' ) ) {
			return null;
		}

		$role   = (string) get_option( 'default_role', 'subscriber' );
		$object = get_role( $role );

		return null !== $object && $object->has_cap( 'edit_posts' ) ? $role : null;
	}

	/** Whether verdicts are waiting for a scan to close — a cheap read for the hook. */
	public static function has_pending(): bool {
		return array() !== (array) NetworkOptions::get( self::OPTION_PENDING, array() );
	}

	/**
	 * `durabl_scan_complete`, ahead of the report: apply the verdicts queued while
	 * the scan ran to the run that just closed. A run that closed `complete` or
	 * `timed_out` is reported by its own completion, which follows and carries the
	 * totals, so nothing is sent from here. A `stopped` or `failed` run is not reported
	 * at all ({@see ScanNotificationDispatcher::reports_completion()}), so a weak verdict
	 * applied to it is reported as an out-of-scan finding instead — the treatment it
	 * would have had had it been set a moment after the scan closed.
	 */
	public function flush_pending( int $run_id, string $status ): void {
		$entries = NamedLock::with_network(
			self::LOCK_NAME,
			self::FLUSH_LOCK_TIMEOUT_SECONDS,
			static function (): array {
				NetworkOptions::unprime( self::OPTION_PENDING );
				$entries = (array) NetworkOptions::get( self::OPTION_PENDING, array() );
				NetworkOptions::delete( self::OPTION_PENDING );

				return $entries;
			}
		);
		if ( empty( $entries ) ) {
			return;
		}

		$changed  = false;
		$reported = '';
		foreach ( $entries as $user_id => $entry ) {
			$user = get_userdata( (int) $user_id );
			if ( ! $user instanceof \WP_User || ! is_array( $entry )
				|| ! hash_equals( (string) ( $entry['hash'] ?? '' ), self::fingerprint( $user ) )
				|| ! self::eligible( $user ) ) {
				continue;
			}

			$finding = WeakPasswordsCheck::finding_for( $user, $this->roles( $user ) );
			if ( empty( $entry['weak'] ) ) {
				$changed = $this->delete_open( $run_id, $finding ) || $changed;
				continue;
			}
			if ( ! $this->insert( $run_id, $finding ) ) {
				continue;
			}

			$changed = true;
			if ( ( ScanNotify::SEVERITY_RANK[ $finding->severity ] ?? -1 ) > ( ScanNotify::SEVERITY_RANK[ $reported ] ?? -1 ) ) {
				$reported = $finding->severity;
			}
		}

		if ( $changed ) {
			$this->recount( $run_id );
		}
		if ( '' !== $reported && ! ScanNotificationDispatcher::reports_completion( $status ) ) {
			$this->dispatcher->on_out_of_scan_finding( $run_id, $reported );
		}
	}

	/**
	 * Store a finding on a run unless an ignore rule suppresses it or the account already
	 * has an open one there.
	 */
	private function insert( int $run_id, CheckFinding $finding ): bool {
		if ( array() === $this->ignore_rules->filter_already_ignored( array( $finding ) ) ) {
			return false;
		}
		if ( array() !== $this->open_issue_ids( $run_id, $finding ) ) {
			return false;
		}

		// The same row ScanRunService's chunk callback writes for a scan finding.
		$this->issues->insert_batch(
			array(
				array(
					'scan_run_id'   => $run_id,
					'type'          => $finding->type,
					'severity'      => $finding->severity,
					'short_message' => $finding->title,
					'long_message'  => $finding->description,
					'context'       => $finding->data,
					'rel_path_hash' => '',
				),
			)
		);

		return true;
	}

	/** Delete the account's open weak-password issues on a run, as "mark as fixed" does. */
	private function delete_open( int $run_id, CheckFinding $finding ): bool {
		$ids = $this->open_issue_ids( $run_id, $finding );
		foreach ( $ids as $id ) {
			$this->issues->delete( $id );
		}

		return array() !== $ids;
	}

	/**
	 * Ids of the run's `new` issues sharing this finding's identity. One bounded
	 * statement filtered by the login in the stored context
	 * ({@see ScanIssuesRepository::find_new_by_context_value()}), then confirmed against
	 * the scanner's identity — no paging over every weak-password row of the run.
	 *
	 * @return int[]
	 */
	private function open_issue_ids( int $run_id, CheckFinding $finding ): array {
		$identity = $this->ignore_rules->identity_hash( $finding );
		$login    = (string) ( $finding->data['user_login'] ?? '' );
		if ( null === $identity || '' === $login ) {
			return array();
		}

		$ids = array();
		foreach ( $this->issues->find_new_by_context_value( $run_id, CheckFinding::TYPE_WEAK_PASSWORD, 'user_login', $login, self::LOOKUP_LIMIT ) as $issue ) {
			if ( $this->ignore_rules->identity_hash_of( $issue->type, $issue->context ?? array(), $issue->short_message ) === $identity ) {
				$ids[] = $issue->id;
			}
		}

		return $ids;
	}

	/**
	 * Re-derive the run's frozen totals the way `ScanRunService::close_run()` does, and
	 * the weak-password check's totals in the live scan status while it still describes
	 * this run ({@see ScanStatus::refresh_check_findings()}) — the stage cards and the
	 * Dashboard read those, not the run row.
	 */
	private function recount( int $run_id ): void {
		$counts = $this->issues->count_by_severity( $run_id );
		$total  = (int) array_sum( $counts );

		$this->runs->update(
			$run_id,
			array(
				'issue_count'    => $total,
				'count_critical' => $counts['critical'],
				'count_high'     => $counts['high'],
				'count_medium'   => $counts['medium'],
				'count_low'      => $counts['low'],
			)
		);

		$this->scan_status->refresh_check_findings(
			$run_id,
			ScanSettings::CHECK_WEAK_PASSWORDS,
			$this->issues->count_outstanding_by_severity_of_type( $run_id, CheckFinding::TYPE_WEAK_PASSWORD ),
			$total
		);
	}

	/**
	 * Queue a verdict for the scan in progress. Fail-fast: this runs inside a password
	 * save, so a lock that cannot be had at once drops the verdict rather than hold the
	 * save or race another writer over the whole queue.
	 *
	 * @param \WP_User $user
	 */
	private function queue( $user, bool $weak, string $severity ): void {
		$entry = array(
			'weak'     => $weak,
			'hash'     => self::fingerprint( $user ),
			'severity' => $severity,
		);

		$queued = NamedLock::with_network(
			self::LOCK_NAME,
			0,
			static function () use ( $user, $entry ): bool {
				NetworkOptions::unprime( self::OPTION_PENDING );
				$entries = (array) NetworkOptions::get( self::OPTION_PENDING, array() );
				$user_id = (int) $user->ID;

				// Re-inserted at the end, so among equals the oldest verdict gives way.
				unset( $entries[ $user_id ] );
				$entries[ $user_id ] = $entry;
				// One entry in at a time, so one out keeps the queue at its cap.
				if ( count( $entries ) > self::MAX_PENDING ) {
					$least = self::least_severe( $entries );
					if ( null !== $least ) {
						unset( $entries[ $least ] );
					}
				}

				NetworkOptions::update( self::OPTION_PENDING, $entries, false );

				return true;
			}
		);

		if ( null === $queued ) {
			Logger::log_warning( 'Weak password check: the verdict could not be queued for the running scan.' );
		}
	}

	/**
	 * The key of the lowest-severity entry, the oldest of those when several tie. An
	 * entry without a known severity ranks lowest.
	 *
	 * @param array<int|string, mixed> $entries Non-empty.
	 * @return int|string|null Null only for an empty list.
	 */
	private static function least_severe( array $entries ) {
		reset( $entries );
		$key  = key( $entries );
		$rank = PHP_INT_MAX;
		foreach ( $entries as $user_id => $entry ) {
			$entry_rank = ScanNotify::SEVERITY_RANK[ is_array( $entry ) ? (string) ( $entry['severity'] ?? '' ) : '' ] ?? -1;
			if ( $entry_rank < $rank ) {
				$rank = $entry_rank;
				$key  = $user_id;
			}
		}

		return $key;
	}

	/**
	 * Every role the account holds on the network ({@see ScanSites::roles_anywhere()}).
	 *
	 * @param \WP_User $user
	 * @return string[]
	 */
	private function roles( $user ): array {
		return ScanSites::roles_anywhere( (int) $user->ID, (array) $user->roles );
	}

	/**
	 * A one-way fingerprint of the stored hash, enough to tell that the password
	 * changed since the verdict was taken. The hash is already in `wp_users`; this
	 * carries less than it does.
	 *
	 * @param \WP_User $user
	 */
	private static function fingerprint( $user ): string {
		return hash( 'sha256', (string) $user->user_pass );
	}
}
