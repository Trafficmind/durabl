<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Waf\LoginLimit\LockoutIndex;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Active login lockouts on Login Security → Activity: the list and the unlock.
 *
 * The list is {@see LockoutIndex} checked against {@see LoginLimiter}'s own state, so
 * it shows only what is still enforced and the time it really ends — a lock lifted or
 * expired elsewhere (an evicted cache entry included) is left out. Lifting deletes
 * both: the limiter's state row, which is what refuses the next attempt, and the
 * index entry, which is what the screen lists.
 *
 * Network-scoped like the limiter: one lockout set for every blog's sign-in form.
 */
class LoginLockoutsService {

	/**
	 * The active lockouts, longest-locked first. `until` is UTC (`Y-m-d H:i:s`), the
	 * form every other timestamp the plugin stores is answered in.
	 *
	 * @return list<array{subject: string, ip: string, username: string, reason: string, until: string}>
	 */
	public function active(): array {
		$now     = time();
		$entries = array();

		foreach ( LockoutIndex::entries() as $entry ) {
			$remaining = LoginLimiter::remaining_for_subject( $entry['subject'] );
			if ( $remaining <= 0 ) {
				continue;
			}

			$entries[] = array(
				'subject'  => $entry['subject'],
				'ip'       => $entry['ip'],
				'username' => $entry['username'],
				'reason'   => $entry['reason'],
				'until'    => gmdate( 'Y-m-d H:i:s', $now + $remaining ),
			);
		}

		return $entries;
	}

	/**
	 * Lift the lockout stored under `$subject`, so the next sign-in or password reset
	 * from that client is served.
	 *
	 * A subject that is neither listed nor locked answers 404: the lock has already
	 * ended or someone else lifted it, and the screen should say so rather than
	 * report a success that changed nothing. A subject still locked but missing from
	 * the index (dropped by its cap) is lifted all the same.
	 *
	 * @return bool|\WP_Error
	 */
	public function unlock( string $subject ) {
		$locked = LoginLimiter::remaining_for_subject( $subject ) > 0;
		$listed = LockoutIndex::remove( $subject );

		if ( ! $locked && ! $listed ) {
			return ApiError::not_found(
				'durabl_lockout_not_found',
				__( 'This lockout has already ended or been lifted', 'durabl' )
			);
		}

		LoginLimiter::lift( $subject );

		return true;
	}
}
