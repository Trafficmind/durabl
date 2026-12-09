<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\PublicSuffixList;
use Durabl\Plugin\LoginSecurity\RelyingPartyResolver;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads the Public Suffix List and decides whether it may replace the one in use.
 *
 * **Three triggers:** after activation
 * (after the setup screen's acceptance on a new installation), when no list is stored
 * ({@see self::FETCH_HOOK}, a background event — activation never waits on the
 * network); at the start of a passkey registration while no passkey exists
 * on the installation ({@see self::refresh_before_registration()}, conditional, at most
 * once a day, 5 s); and the administrator's Update button ({@see self::update()},
 * unconditional, unthrottled). publicsuffix.org asks for no more
 * than one download a day; the automatic paths keep to that, and the button is a
 * person's — the screen holds it while a request is in flight, and the lock below makes
 * two administrators' clicks wait on each other rather than write twice.
 *
 * **The two automatic paths wait for the first-run setup screen's acceptance**
 * ({@see SetupConsent}): before it they download nothing, and the acceptance books the
 * fetch that activation would otherwise have booked. The button is not gated: the
 * administrator reaches it only after the setup screen.
 *
 * **A list never moves the relying party of a host that has passkeys on its own.** Every
 * download is weighed by {@see self::impact()} before it is stored: a change for a host
 * with credentials makes the button ask for confirmation (the candidate waits server-side
 * behind a token) and makes an automatic download decline. Changes for hosts without
 * credentials only move a default nobody has registered under, and are applied.
 *
 * **Nothing about the request comes from the caller.** The URL is a constant, the user
 * agent names the plugin and not the site, and a body is accepted only when it is a
 * complete list ({@see PublicSuffixList::parse()}) that fit under the size limit —
 * WordPress truncates silently at that limit, so a body that reaches it is refused.
 */
class PublicSuffixListUpdater {

	public const SOURCE_URL = 'https://publicsuffix.org/list/public_suffix_list.dat';

	/** One-shot background fetch booked by activation or by the setup screen's acceptance. */
	public const FETCH_HOOK = DURABL_PREFIX . 'passkeys_psl_fetch';

	/** Pre-registration refresh throttle. */
	public const AUTO_TRANSIENT = DURABL_PREFIX . 'passkeys_psl_auto';

	/** The one candidate waiting for confirmation. */
	public const PENDING_TRANSIENT = DURABL_PREFIX . 'passkeys_psl_pending';

	public const STATUS_UP_TO_DATE            = 'up_to_date';
	public const STATUS_UPDATED               = 'updated';
	public const STATUS_CONFIRMATION_REQUIRED = 'confirmation_required';

	private const AUTO_INTERVAL    = DAY_IN_SECONDS;
	private const PENDING_TTL      = 10 * MINUTE_IN_SECONDS;
	private const TIMEOUT          = 15;
	private const TIMEOUT_REGISTER = 5;
	private const MAX_BYTES        = 1048576;
	private const LOCK             = 'passkeys_psl';
	private const LOCK_WAIT        = 10;
	private const MAX_LISTED       = 20;

	/** @var PublicSuffixListService */
	private $suffixes;
	/** @var RelyingPartyResolver */
	private $relying_party;
	/** @var PasskeyRepository */
	private $passkeys;

	public function __construct(
		PublicSuffixListService $suffixes,
		RelyingPartyResolver $relying_party,
		PasskeyRepository $passkeys
	) {
		$this->suffixes      = $suffixes;
		$this->relying_party = $relying_party;
		$this->passkeys      = $passkeys;
	}

	/**
	 * The Update button: download, compare, and store or hold for confirmation.
	 *
	 * @return array<string, mixed>|\WP_Error `status` plus, for a held candidate, the
	 *         token and the hosts whose relying party it would move.
	 */
	public function update( \WP_User $actor ) {
		$download = $this->download( false, self::TIMEOUT );

		if ( ! is_array( $download ) ) {
			return self::download_error( (string) $download );
		}

		$outcome = NamedLock::with_network(
			self::LOCK,
			self::LOCK_WAIT,
			function () use ( $download, $actor ) {
				if ( $this->already_stored( $download ) ) {
					return array( 'status' => self::STATUS_UP_TO_DATE );
				}

				$impact = $this->impact( PublicSuffixList::from_normalized( $download['parsed']['rules'] ) );

				if ( array() === $impact['affected'] ) {
					return $this->store( $download ) ? array(
						'status'           => self::STATUS_UPDATED,
						'changed_defaults' => $impact['changed_defaults'],
					) : self::not_saved();
				}

				$token = bin2hex( random_bytes( 32 ) );

				set_site_transient(
					self::PENDING_TRANSIENT,
					array(
						'token_hash'  => hash( 'sha256', $token ),
						'user_id'     => $actor->ID,
						'network_id'  => get_current_network_id(),
						'base_sha256' => $this->suffixes->active_sha256(),
						'parsed'      => $download['parsed'],
						'etag'        => $download['etag'],
					),
					self::PENDING_TTL
				);

				return array(
					'status'             => self::STATUS_CONFIRMATION_REQUIRED,
					'confirmation_token' => $token,
					'affected'           => array_slice( $impact['affected'], 0, self::MAX_LISTED ),
					'affected_total'     => count( $impact['affected'] ),
				);
			}
		);

		return $outcome ?? self::busy();
	}

	/**
	 * Store the candidate {@see self::update()} held, for the administrator it was held
	 * for, while the list it was weighed against is still the one in use.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function confirm( \WP_User $actor, string $token ) {
		$outcome = NamedLock::with_network(
			self::LOCK,
			self::LOCK_WAIT,
			function () use ( $actor, $token ) {
				$pending = get_site_transient( self::PENDING_TRANSIENT );

				// One answer for every mismatch: which part was wrong is nobody's business.
				if (
					! is_array( $pending )
					|| ! hash_equals( (string) ( $pending['token_hash'] ?? '' ), hash( 'sha256', $token ) )
					|| (int) ( $pending['user_id'] ?? 0 ) !== $actor->ID
					|| (int) ( $pending['network_id'] ?? 0 ) !== get_current_network_id()
					|| ! is_array( $pending['parsed'] ?? null )
					|| ! is_string( $pending['parsed']['rules'] ?? null )
				) {
					return ApiError::precondition(
						'passkeys_psl_confirmation_expired',
						__( 'This update request has expired. Run the update again.', 'durabl' )
					);
				}

				if ( ! hash_equals( (string) ( $pending['base_sha256'] ?? '' ), $this->suffixes->active_sha256() ) ) {
					delete_site_transient( self::PENDING_TRANSIENT );

					return ApiError::precondition(
						'passkeys_psl_stale',
						__( 'The Public Suffix List was changed in the meantime. Run the update again.', 'durabl' )
					);
				}

				$parsed = array(
					'rules'   => $pending['parsed']['rules'],
					'version' => isset( $pending['parsed']['version'] ) ? (string) $pending['parsed']['version'] : null,
				);

				// The private section is stored apart from the rules; without it, a Whois
				// lookup would treat private suffixes such as github.io as ICANN ones.
				if ( is_string( $pending['parsed']['private'] ?? null ) ) {
					$parsed['private'] = $pending['parsed']['private'];
				}

				$candidate = array(
					'parsed' => $parsed,
					'etag'   => (string) ( $pending['etag'] ?? '' ),
				);

				// The candidate stays until it is stored, so a failed write can be retried.
				if ( ! $this->store( $candidate ) ) {
					return self::not_saved();
				}

				delete_site_transient( self::PENDING_TRANSIENT );

				// A candidate is only ever held because it moves the relying party of a host
				// with passkeys, and the browser no longer offers those credentials there. An
				// account that turned its password off would be left with neither way in — the
				// lockout a changed override guards against the same way.
				PasskeyPolicy::forget_password_auth_preferences();

				return array( 'status' => self::STATUS_UPDATED );
			}
		);

		return $outcome ?? self::busy();
	}

	/**
	 * The background fetch booked after activation, or by the setup screen's acceptance:
	 * fetch a full list when none is stored yet.
	 */
	public function refresh_if_missing(): void {
		if ( SetupConsent::pending() ) {
			return;
		}

		if ( null === $this->suffixes->stored() ) {
			$this->refresh_automatically( self::TIMEOUT );
		}
	}

	/**
	 * Before a registration while no passkey exists anywhere: the registration is what
	 * fixes a relying party for good, so it first tries to do that against the full list.
	 * Throttled to once a day and bounded to a few seconds; a failure is logged and the
	 * registration goes on with the list it has.
	 */
	public function refresh_before_registration(): void {
		if ( SetupConsent::pending() || $this->passkeys->has_any() || false !== get_site_transient( self::AUTO_TRANSIENT ) ) {
			return;
		}

		set_site_transient( self::AUTO_TRANSIENT, time(), self::AUTO_INTERVAL );

		$this->refresh_automatically( self::TIMEOUT_REGISTER );
	}

	/**
	 * Book the background fetch, once per network: from activation once the setup screen
	 * has been accepted, or from the acceptance itself ({@see SetupConsent}).
	 */
	public static function schedule_fetch(): void {
		if ( false === wp_next_scheduled( self::FETCH_HOOK ) ) {
			wp_schedule_single_event( time(), self::FETCH_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::FETCH_HOOK );
	}

	/**
	 * Which hosts a candidate list would move, split by whether they have passkeys.
	 *
	 * The hosts asked about are this blog's own and every RP ID on file read as a host:
	 * a relying party can only move for a host when the list's default enters or leaves
	 * the RP IDs that cover it, and each of those is one of the names asked about. A host
	 * the override covers is skipped: the override is its relying party whatever the list
	 * says, so no list can move it — and reporting it would hold a candidate for nothing and
	 * have its confirmation drop every "passkeys only" choice.
	 *
	 * @return array{affected: array<int, array<string, mixed>>, changed_defaults: array<int, array<string, string>>}
	 */
	private function impact( PublicSuffixList $candidate ): array {
		$current  = $this->suffixes->active();
		$hosts    = array_unique( array_merge( array( PasskeyPolicy::site_host() ), array_map( 'strval', array_keys( $this->relying_party->candidates() ) ) ) );
		$override = WebOrigin::normalize_host( PasskeyPolicy::rp_id_override() );
		$affected = array();
		$defaults = array();

		foreach ( $hosts as $host ) {
			if ( '' === $host || ( '' !== $override && ( $host === $override || Str::ends_with( $host, '.' . $override ) ) ) ) {
				continue;
			}

			$before = $this->relying_party->for_host( $host, $current );
			$after  = $this->relying_party->for_host( $host, $candidate );

			if ( $before === $after ) {
				continue;
			}

			$passkeys = $this->relying_party->passkeys_for_host( $host );
			$change   = array(
				'host'     => $host,
				'current'  => $before,
				'proposed' => $after,
			);

			if ( $passkeys > 0 ) {
				$affected[] = $change + array( 'passkeys' => $passkeys );
			} elseif ( count( $defaults ) < self::MAX_LISTED ) {
				$defaults[] = $change;
			}
		}

		return array(
			'affected'         => $affected,
			'changed_defaults' => $defaults,
		);
	}

	/** An automatic download: applied when it moves no host with passkeys, declined otherwise. */
	private function refresh_automatically( int $timeout ): void {
		$download = $this->download( true, $timeout );

		if ( is_string( $download ) || null === $download ) {
			return;
		}

		NamedLock::with_network(
			self::LOCK,
			0,
			function () use ( $download ): void {
				if ( $this->already_stored( $download ) ) {
					return;
				}

				if ( array() !== $this->impact( PublicSuffixList::from_normalized( $download['parsed']['rules'] ) )['affected'] ) {
					Logger::log_info( 'Public Suffix List update declined.', array( 'reason' => 'it would move the relying party of a host with passkeys' ) );

					return;
				}

				if ( ! $this->store( $download ) ) {
					Logger::log_warning( 'Public Suffix List not stored.', array( 'reason' => 'option write failed' ) );
				}
			}
		);
	}

	/**
	 * Whether the download holds the rules already in use. A record stored before the
	 * private section was kept apart takes the download's section here: the rules are
	 * the same, so nothing a passkey depends on moves.
	 *
	 * @param array{parsed: array{rules: string, version: ?string, private?: string}, etag: string} $download
	 */
	private function already_stored( array $download ): bool {
		if ( ! hash_equals( $this->suffixes->active_sha256(), hash( 'sha256', $download['parsed']['rules'] ) ) ) {
			return false;
		}

		$stored = $this->suffixes->stored();
		if ( null !== $stored && null === $stored['private'] && ! $this->store( $download ) ) {
			Logger::log_warning( 'Public Suffix List not stored.', array( 'reason' => 'option write failed' ) );
		}

		return true;
	}

	/**
	 * Fetch and validate the list.
	 *
	 * @return array{parsed: array{rules: string, count: int, version: ?string, private: string}, etag: string}|string|null
	 *         The download; a failure reason (`unavailable`, `invalid`); or null for a
	 *         conditional request answered "not modified".
	 */
	private function download( bool $conditional, int $timeout ) {
		$headers = array( 'Accept' => 'text/plain' );
		$stored  = $conditional ? $this->suffixes->stored() : null;

		// A record stored before the private section was kept apart needs the whole
		// list once more, which a "not modified" answer would not give.
		if ( null !== $stored && '' !== $stored['etag'] && null !== $stored['private'] ) {
			$headers['If-None-Match'] = $stored['etag'];
		}

		$response = wp_safe_remote_get(
			self::SOURCE_URL,
			array(
				'timeout'             => $timeout,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_BYTES,
				// The plugin, not the site: the list is the same for everyone.
				'user-agent'          => 'Durabl/' . DURABL_PLUGIN_VERSION,
				'headers'             => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log_warning( 'Public Suffix List download failed.', array( 'reason' => 'transport error' ) );

			return 'unavailable';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $status && isset( $headers['If-None-Match'] ) ) {
			return null;
		}

		if ( 200 !== $status ) {
			Logger::log_warning( 'Public Suffix List download failed.', array( 'reason' => 'HTTP ' . $status ) );

			return 'unavailable';
		}

		$body   = (string) wp_remote_retrieve_body( $response );
		$parsed = strlen( $body ) < self::MAX_BYTES ? PublicSuffixList::parse( $body ) : null;

		if ( null === $parsed ) {
			Logger::log_warning( 'Public Suffix List download refused.', array( 'reason' => 'not a complete list' ) );

			return 'invalid';
		}

		$etag = wp_remote_retrieve_header( $response, 'etag' );
		$etag = is_string( $etag ) ? $etag : '';

		return array(
			'parsed' => $parsed,
			// Echoed back in a header later, so only a plausible validator is kept.
			'etag'   => 1 === preg_match( '/\A(?:W\/)?"[\x21\x23-\x7e]{1,200}"\z/', $etag ) ? $etag : '',
		);
	}

	/**
	 * Store a download.
	 *
	 * @param array{parsed: array{rules: string, version: ?string, private?: string}, etag: string} $download
	 */
	private function store( array $download ): bool {
		return $this->suffixes->store( $download['parsed'], $download['etag'] );
	}

	private static function download_error( string $reason ): \WP_Error {
		if ( 'invalid' === $reason ) {
			return ApiError::unprocessable(
				'passkeys_psl_invalid',
				__( 'The downloaded Public Suffix List was not valid. The current list is still in use.', 'durabl' )
			);
		}

		return ApiError::external_unavailable(
			'passkeys_psl_unavailable',
			__( 'The Public Suffix List could not be downloaded. The current list is still in use. Try again later.', 'durabl' )
		);
	}

	private static function busy(): \WP_Error {
		return ApiError::precondition(
			'passkeys_psl_busy',
			__( 'An update of the Public Suffix List is already in progress', 'durabl' )
		);
	}

	private static function not_saved(): \WP_Error {
		return ApiError::internal( 'passkeys_psl_not_saved' );
	}
}
