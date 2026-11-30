<?php

namespace Durabl\Plugin\Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Domain error raised while connecting the install to the Trafficmind panel.
 *
 * Carries the HTTP status the REST controller should surface and a user-facing
 * (already translated) message that is safe to return verbatim — the technical
 * cause is logged at the throw site, never put on the wire.
 */
class OAuthException extends \RuntimeException {

	/** @var int */
	public $status;

	/**
	 * The REST error code the controller answers with when the throw site names
	 * the refusal more precisely than the route does (`invalid_email`,
	 * `invalid_code`, `invalid_two_factor_code`, `owned_by_another_account`);
	 * `''` leaves the route's own code.
	 *
	 * @var string
	 */
	public $error_code;

	public function __construct( string $message, int $status = 500, string $error_code = '' ) {
		parent::__construct( $message );
		$this->status     = $status;
		$this->error_code = $error_code;
	}
}
