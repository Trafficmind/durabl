<?php
namespace Durabl\Plugin\Scanner\Checks;

defined( 'ABSPATH' ) || exit;

interface CheckInterface {

	/**
	 * Unique slug used as the `type` prefix for findings.
	 * Example: 'server_state', 'weak_passwords'.
	 */
	public function id(): string;

	/**
	 * Human-readable label shown in scan progress.
	 */
	public function label(): string;

	/**
	 * Returns true when this check reads from the file index built by FileIndexCheck.
	 * CheckRegistry::enabled() auto-includes FileIndexCheck whenever at least
	 * one enabled check returns true here.
	 */
	public function requires_file_index(): bool;

	/**
	 * Returns true when this check requires hash verification to have run first.
	 * CheckRegistry::enabled() auto-includes all three hash checks
	 * (core, plugin, theme) whenever at least one enabled check returns true here.
	 */
	public function requires_hash_checks(): bool;

	/**
	 * Run (or resume) the check and return a result.
	 *
	 * Must never throw — catch exceptions internally and return
	 * an empty result instead.
	 *
	 * @param array<string, mixed>|null $state Null on the first call. If a previous call returned a
	 *                          non-null next_state, that value is passed back here so
	 *                          the check can resume where it left off.
	 * @return CheckRunResult findings + optional continuation state
	 */
	public function run( ?array $state = null ): CheckRunResult;
}
