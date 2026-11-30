<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A database operation that cannot go on (TM-3009). The message is a sentence written for
 * the administrator and shown as it is; what the server said — an SQL error, a path — is
 * the detail, which goes to the log and the backup's own log, never onto the screen.
 *
 * The optional code names the cause of a failed scheduled backup (`site.backup_failed`): the
 * notification carries the code, never the translated sentence. No code means `unexpected`.
 */
final class OperationFailure extends \RuntimeException {

	public const CODE_DISK_FULL        = 'disk_full';
	public const CODE_WRITE_FAILED     = 'write_failed';
	public const CODE_STALLED          = 'stalled';
	public const CODE_CRON_NOT_RUNNING = 'cron_not_running';
	public const CODE_UNEXPECTED       = 'unexpected';

	/** @var string */
	private $detail;

	/** @var string|null */
	private $cause;

	public function __construct( string $message, string $detail = '', ?string $code = null ) {
		parent::__construct( $message );
		$this->detail = $detail;
		$this->cause  = $code;
	}

	/** The cause code, or null when the failure names none. */
	public function code_name(): ?string {
		return $this->cause;
	}

	public function detail(): string {
		return $this->detail;
	}
}
