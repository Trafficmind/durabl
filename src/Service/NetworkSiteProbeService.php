<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the panel to probe one blog's host: does a request for it reach this
 * install, and does it arrive through the edge.
 *
 * The DNS signals (`DomainSettingsService::host_proxied()` here, `dns_status` in the
 * panel's registry) describe how the zone is *configured*; a proxied record cannot
 * prove traffic follows it. This measures what actually happens, which is why it is
 * a button rather than a background job.
 *
 * **It changes nothing local.** In particular it never feeds
 * {@see \Durabl\Plugin\Access\AccessGate::domain_proxied()} — that gate is each
 * blog's own standing verdict, and one failed round-trip must not disarm a
 * protected site or leave a proxied one filtering twice.
 *
 * We mint the one-shot token ({@see DomainVerificationService}) and name the path;
 * the request carries no host at all, so nothing here can aim that outbound fetch.
 * The registry row it is taken from is filled by *this* installation's sync, which
 * is why the panel also refuses a host its bound zone does not cover — that zone,
 * not the row, is the boundary. Reach is the caller's: the route driving this
 * carries `Scope::requires( Scope::NETWORK )`.
 */
class NetworkSiteProbeService {

	/** @var DomainVerificationService */
	private $verification;
	/** @var PlatformConnection */
	private $platform;

	public function __construct(
		DomainVerificationService $verification,
		PlatformConnection $platform
	) {
		$this->verification = $verification;
		$this->platform     = $platform;
	}

	/**
	 * Probe `$blog_id`'s host and return what the panel found.
	 *
	 * A host that answered nothing is a result, not a failure — `probe_state:
	 * unreachable`. `WP_Error` is reserved for a question that cannot be asked: no
	 * such blog, no panel connection, or a refused call.
	 *
	 * @return array{blog_id:int, host:string, probe_state:string, probe_checked_at:?string, resolves_to_edge:bool, reason:string}|\WP_Error
	 */
	public function check( int $blog_id ) {
		if ( ! self::reported_by_this_network( $blog_id ) ) {
			return ApiError::not_found(
				'durabl_unknown_blog',
				__( 'That site is not part of this network.', 'durabl' )
			);
		}

		if ( ! $this->platform->has_credentials() ) {
			return ApiError::precondition(
				'durabl_not_connected',
				__( 'Connect your Trafficmind account before checking a host.', 'durabl' )
			);
		}

		$token = $this->verification->issue_token();

		try {
			$result = $this->platform->check_network_site(
				$blog_id,
				DomainVerificationService::verify_path( $blog_id ),
				$token
			);
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'NetworkSiteProbe: host check rejected.',
				array(
					'blog_id' => $blog_id,
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);

			// 404 is the one refusal with a different fix: the blog exists here, but no
			// sync run has reported it upstream yet.
			if ( 404 === $e->status ) {
				return ApiError::precondition(
					'durabl_site_not_synced',
					__( 'Trafficmind does not know this site yet. It is reported automatically; try again later.', 'durabl' )
				);
			}

			return ApiError::from_upstream( $e, 'durabl_probe_failed', __( 'Trafficmind could not check this host.', 'durabl' ) );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'NetworkSiteProbe: host check failed.',
				array(
					'blog_id'   => $blog_id,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);

			return ApiError::upstream( 'durabl_probe_failed', __( 'Trafficmind could not check this host.', 'durabl' ) );
		} finally {
			$this->verification->clear_token();
		}

		return self::normalize_result( $blog_id, $result );
	}

	/**
	 * True when `$blog_id` names a blog this installation reports upstream — checked
	 * before a token is minted, so a doomed round-trip cannot clear a verification in
	 * flight elsewhere on the network.
	 *
	 * Each refusal has its own reason: `0` and below, because `get_site( 0 )` answers
	 * with the *current* blog; single-site, which has no registry upstream; and a blog
	 * of a neighbouring network, which reports under that network's own token.
	 */
	private static function reported_by_this_network( int $blog_id ): bool {
		if ( $blog_id < 1 || ! is_multisite() ) {
			return false;
		}

		$site = get_site( $blog_id );

		return null !== $site && get_current_network_id() === (int) $site->network_id;
	}

	/**
	 * Project the panel's answer onto the wire contract the route returns.
	 *
	 * `probe_state` is the panel's vocabulary (`edge`, `direct`, `mismatch`,
	 * `unreachable`, `unknown`), passed through rather than re-derived — the plugin
	 * holds no evidence of its own.
	 *
	 * @param array<string, mixed> $result
	 * @return array{blog_id:int, host:string, probe_state:string, probe_checked_at:?string, resolves_to_edge:bool, reason:string}
	 */
	private static function normalize_result( int $blog_id, array $result ): array {
		$state   = isset( $result['probe_state'] ) ? (string) $result['probe_state'] : '';
		$checked = isset( $result['probe_checked_at'] ) ? (string) $result['probe_checked_at'] : '';

		return array(
			'blog_id'          => $blog_id,
			'host'             => isset( $result['host'] ) ? (string) $result['host'] : '',
			'probe_state'      => '' !== $state ? $state : 'unknown',
			'probe_checked_at' => '' !== $checked ? $checked : null,
			'resolves_to_edge' => ! empty( $result['resolves_to_edge'] ),
			'reason'           => isset( $result['reason'] ) ? (string) $result['reason'] : '',
		);
	}
}
