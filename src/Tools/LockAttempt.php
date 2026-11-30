<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of {@see NamedLock::attempt_network()}: the callback ran under the lock,
 * another session held the lock until the wait ran out, or the database cannot take
 * advisory locks at all.
 *
 * @template T
 */
final class LockAttempt {

	public const ACQUIRED    = 'acquired';
	public const BUSY        = 'busy';
	public const UNSUPPORTED = 'unsupported';

	/** @var string */
	private $status;

	/** @var T|null */
	private $result;

	/**
	 * An outcome and, when the lock was taken, what the callback answered.
	 *
	 * @param string $status One of the constants above.
	 * @param T|null $result The callback's answer; null unless acquired.
	 */
	public function __construct( string $status, $result = null ) {
		$this->status = $status;
		$this->result = $result;
	}

	/** The lock was taken and the callback ran. */
	public function acquired(): bool {
		return self::ACQUIRED === $this->status;
	}

	/** Another session held the lock for the whole wait; the callback did not run. */
	public function busy(): bool {
		return self::BUSY === $this->status;
	}

	/** `GET_LOCK()` answered NULL: no advisory locks here, or the query failed. The callback did not run. */
	public function unsupported(): bool {
		return self::UNSUPPORTED === $this->status;
	}

	/**
	 * The callback's answer; null unless {@see self::acquired()}.
	 *
	 * @return T|null
	 */
	public function result() {
		return $this->result;
	}
}
