<?php

namespace Durabl\Plugin\QuickActions;

defined( 'ABSPATH' ) || exit;

/**
 * One quick action. `$actor` is the administrator running it: an action must leave
 * that account signed in and able to sign in again.
 */
interface QuickAction {

	public function key(): string;

	/**
	 * Run the action. A `WP_Error` means nothing was done.
	 *
	 * @param array<string, mixed> $args  The action's own arguments, unvalidated.
	 * @param \WP_User             $actor The administrator running it.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor );
}
