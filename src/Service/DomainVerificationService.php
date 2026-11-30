<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Logging\Logger;

use Durabl\Plugin\Tools\UrlUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Domain routing verification (site half). {@see DomainSettingsService::create()}
 * calls {@see self::verify()} before registering: we mint a one-shot token and
 * the panel fetches our public endpoint on the entered domain
 * ({@see \Durabl\Plugin\Api\DomainVerifyController}) — a matching token
 * proves the domain routes here. The token lives in a short-TTL transient,
 * consumed after one round-trip.
 *
 * **The token is a site transient, i.e. network-scoped**, because minting it and
 * echoing it are not the same blog's work: the host probe
 * ({@see NetworkSiteProbeService}) starts in Network Admin — the main site's
 * context — while the endpoint that must echo the token is served by the *subsite
 * being checked*, where a per-blog transient is invisible. Single-site keeps the
 * same value and TTL, through the `*_site_transient` family.
 *
 * Single-flight by design: one key network-wide, so concurrent verifications
 * overwrite each other's token. Acceptable because the loser reads a token that no
 * longer matches, and every consumer treats a mismatch as a safe false-negative —
 * the domain form offers "Add anyway", the probe reports `mismatch`, and either can
 * be retried.
 */
class DomainVerificationService {

	public const TOKEN_TRANSIENT = DURABL_PREFIX . 'domain_verify_token';

	/**
	 * The public token route, split so {@see self::verify_path()} and the
	 * `register_rest_route()` call in {@see \Durabl\Plugin\Api\DomainVerifyController}
	 * stay in lock-step — the panel probes the path this service pushes.
	 */
	public const VERIFY_NAMESPACE = 'domain-verify/v1';
	public const VERIFY_REST_BASE = 'token';

	private const VERIFY_ROUTE = self::VERIFY_NAMESPACE . '/' . self::VERIFY_REST_BASE;

	/** Verification window — transient TTL bounding a single round-trip. */
	private const TOKEN_TTL = 600;

	/** @var DomainConnection */
	private $connection;

	public function __construct( DomainConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Run the verification round-trip for `$domain`. Always consumes the token
	 * afterwards. Never throws — a transport failure is reported as
	 * `verified: false` with a reason so the caller can decide whether to block.
	 *
	 * @return array{verified: bool, reason: string}
	 */
	public function verify( string $domain ): array {
		$token = $this->issue_token();

		try {
			$result = $this->connection->verify_domain( $domain, self::verify_path(), $token );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'DomainVerification: verify request failed.',
				array(
					'domain'    => $domain,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			$result = array();
		} finally {
			$this->clear_token();
		}

		return array(
			'verified' => ! empty( $result['verified'] ),
			'reason'   => isset( $result['reason'] ) ? (string) $result['reason'] : '',
		);
	}

	/**
	 * Mint a fresh one-shot token and stash it in a short-TTL transient. The
	 * public token endpoint reads exactly this value.
	 */
	public function issue_token(): string {
		$token = wp_generate_password( 32, false );
		set_site_transient( self::TOKEN_TRANSIENT, $token, self::TOKEN_TTL );
		return $token;
	}

	/**
	 * Current active verification token, or '' when no verification is in
	 * flight.
	 */
	public function peek_token(): string {
		return (string) get_site_transient( self::TOKEN_TRANSIENT );
	}

	public function clear_token(): void {
		delete_site_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Path (+ query) of the public token endpoint, for the panel to probe.
	 *
	 * `$blog_id` names the blog whose endpoint has to answer: in a subfolder network
	 * the blogs differ by exactly that path segment, so the host probe must push the
	 * checked subsite's path and not the one it runs on. Null keeps the current blog,
	 * which is what domain registration wants. `get_rest_url()` ignores a blog id on
	 * single-site.
	 */
	public static function verify_path( ?int $blog_id = null ): string {
		return UrlUtil::relative_route( get_rest_url( $blog_id, self::VERIFY_ROUTE ) );
	}
}
