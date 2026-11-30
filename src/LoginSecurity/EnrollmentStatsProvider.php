<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * How a sign-in method reports its enrollment to the User Summary — the whole
 * contract between that summary and the module owning the method's storage.
 *
 * The summary never reads a method's tables; it only asks its provider. A method
 * with no provider registered in {@see EnrollmentStatsRegistry} is reported as
 * unavailable, which is a different answer from "nobody is enrolled".
 */
interface EnrollmentStatsProvider {

	public const TWO_FACTOR = 'two_factor';
	public const PASSKEYS   = 'passkeys';

	/** {@see self::TWO_FACTOR} or {@see self::PASSKEYS}. */
	public function method(): string;

	/**
	 * Whether the method is switched on. While it is off nobody signs in with it,
	 * so the summary reports zero active users without asking for counts.
	 */
	public function enabled(): bool;

	/**
	 * Distinct **accounts** holding at least one enrollment — the installation's,
	 * not one blog's. `wp_users` is one table per installation and an enrollment
	 * belongs to the account, so this is the figure the summary divides by its own
	 * `total_users` (`get_user_count()`); narrowing it to the current blog would
	 * put a subset over a network-wide total and report a percentage nobody
	 * measured.
	 */
	public function count_enrolled(): int;

	/**
	 * Enrolled accounts per role **of the blog this runs in**, keyed by role slug —
	 * roles are per blog, so this half is necessarily narrower than
	 * {@see self::count_enrolled()} and the summary presents it as such. A user
	 * holding several roles counts under each, as in core's `count_users()`; a
	 * role with no enrolled user may be left out.
	 *
	 * @return array<string, int>
	 */
	public function count_enrolled_by_role(): array;
}
