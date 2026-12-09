<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

class ApiException extends \RuntimeException {

	/**
	 * The panel's `error.type` for a 403 that says this account lacks a permission the
	 * panel holds it to (an invited account whose rights the owner narrowed). Wire
	 * contract with the panel (`middleware.PluginPermissionDeniedType`): renaming it on
	 * either side breaks the reader with no test failing on the other. It is **not**
	 * the `forbidden` type, which is how the panel says a zone is not this
	 * installation's and which {@see \Durabl\Plugin\Service\DomainSettingsService} answers by
	 * dropping its binding — a missing permission must never do that.
	 */
	public const PERMISSION_DENIED_TYPE = 'permission_denied';

	/**
	 * The panel's `error.type` for a 409 on the notification recipient routes and on a
	 * notification that names recipients, sent with the installation token: the
	 * request carried no `restricted_key`, or one the panel does not accept as this
	 * installation's (malformed, unknown, retired, or registered for another
	 * installation). Wire contract with the panel (`errs.RestrictedKeyRequiredType`).
	 */
	public const RESTRICTED_KEY_REQUIRED_TYPE = 'restricted_key_required';

	/** @var int */
	public $status;

	/** @var string|null */
	public $type;

	/**
	 * Raw decoded JSON body returned by the Trafficmind API, if any.
	 *
	 * @var array<string, mixed>|null
	 */
	public $body;

	/**
	 * A 429's `Retry-After` in seconds, null when the answer carried none in the
	 * delta-seconds form. It is what tells a short refusal (a per-minute limiter)
	 * from a long one (a daily budget) when both answer 429.
	 *
	 * @var int|null
	 */
	public $retry_after;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>|null $body
	 */
	public function __construct( string $message, int $status = 0, ?array $body = null, ?string $type = null, ?int $retry_after = null ) {
		parent::__construct( $message );
		$this->status      = $status;
		$this->body        = $body;
		$this->type        = $type;
		$this->retry_after = $retry_after;
	}

	/**
	 * Whether the panel refused this account a permission (403 typed
	 * {@see self::PERMISSION_DENIED_TYPE}), as opposed to any other refusal.
	 */
	public function is_permission_denied(): bool {
		return 403 === $this->status && self::PERMISSION_DENIED_TYPE === $this->type;
	}

	/**
	 * Whether the panel refused the restricted key sent as proof beside the
	 * installation token (409 typed {@see self::RESTRICTED_KEY_REQUIRED_TYPE}).
	 */
	public function is_restricted_key_required(): bool {
		return 409 === $this->status && self::RESTRICTED_KEY_REQUIRED_TYPE === $this->type;
	}

	/**
	 * True unless the panel answered with a genuine client/business error
	 * (4xx — a real HTTP response the panel crafted, e.g. rejected upload,
	 * invalid value). Covers both a transport-level failure (`status === 0`,
	 * `ApiClient::request()`'s `is_wp_error()` branch — cURL never reached the
	 * panel) and a panel-side 5xx: to a caller neither is distinguishable from
	 * "Trafficmind could not be reached", and both should be reported and
	 * retried the same way rather than surfaced as a business error.
	 *
	 * Mirrors the boundary {@see \Durabl\Plugin\Service\ResolvesRemoteOrLocal::remote_write_or_local()}
	 * already draws between `remote_write_rejected` (4xx, real message kept)
	 * and `remote_write_failed` (everything else, generic message) — this is
	 * the same rule available to callers that map `ApiException` by hand.
	 */
	public function is_upstream_unavailable(): bool {
		return ! ( $this->status >= 400 && $this->status < 500 );
	}

	/**
	 * The reasons the panel's error envelope lists under `error.details`
	 * (`[{ field?, message }]`), joined into one sentence, or null when it lists none.
	 *
	 * A validation refusal carries its generic `error.message` ("Validation error")
	 * beside the reasons that say what was wrong; a caller naming the refusal of one
	 * item prefers these.
	 */
	public function details_message(): ?string {
		$details = $this->body['error']['details'] ?? null;
		if ( ! is_array( $details ) ) {
			return null;
		}

		$messages = array();
		foreach ( $details as $detail ) {
			$message = is_array( $detail ) && is_string( $detail['message'] ?? null ) ? trim( $detail['message'] ) : '';
			if ( '' !== $message ) {
				$messages[] = rtrim( $message, '.' );
			}
		}

		return array() === $messages ? null : implode( '; ', array_unique( $messages ) ) . '.';
	}
}
