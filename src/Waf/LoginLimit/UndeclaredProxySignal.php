<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The record that failed sign-ins arrive through a CDN this installation has not
 * declared: the peer the IP resolver considers shared ({@see Request::is_ip_shared()} —
 * a public address that forwarded the request for someone else and lies inside the
 * published ranges of a trusted-proxy preset that is not selected,
 * {@see IpResolver::unselected_preset_for()}, which also names the preset recorded
 * here). Behind it every visitor reads as the edge's address, so {@see LoginLimiter}
 * counts and locks that address per username only.
 * {@see \Durabl\Plugin\Admin\UndeclaredProxyNotice} and
 * {@see \Durabl\Plugin\Admin\UndeclaredProxyHealthCheck} read it.
 *
 * **One record per preset**, stored as a map `preset => {peer, at, dismissed}` in one
 * option. A single slot let the first record decide for every CDN: a record relayed
 * through the wrong CDN hid the notice a site that really is behind the other one needed,
 * and once one preset's notice was dismissed a client relaying through the other preset's
 * edge was counted per username with no notice at all. Now a preset that has not been
 * dismissed is recorded beside one that has, and each is answered on its own.
 *
 * **Only on the preset ranges, never on a header alone**, and that is the same evidence
 * the limiter's per-username keying rests on: any client reaching the origin directly can
 * add a forwarding header, and a record built from that would ask the operator to trust
 * the attacker's own address as a proxy — after which it could name any client address
 * it liked. The connection address and the platform-delivered ranges are not chosen by
 * the client that connects, so a peer outside every preset is neither shared nor
 * recorded, and nothing is recorded while the IP source is explicitly `REMOTE_ADDR`
 * either (the operator has stated there is no proxy). **The ranges are still not proof
 * that this site is behind that CDN**: anyone can relay a request through it (a free
 * Cloudflare zone pointed at the origin, a Worker `fetch()`), so a client can raise a
 * record at will and, until it is dismissed, be counted per username rather than per
 * address. Dismissing it is the operator's answer for that preset, and it stops that
 * preset's ranges being read as shared ({@see self::dismissed_presets()}). Tools → IP
 * Detection's own detection covers proxies no preset names. Selecting the preset a record
 * names is safe without running detection: from that preset's ranges the resolver reads
 * only the header the preset writes ({@see IpResolver::PRESETS}).
 *
 * **Cheap on the sign-in path**: the first such failure per preset writes the option
 * once ({@see NetworkOptions::claim()} while it is absent) and every later one only reads
 * it. Nothing is written for a peer that is not shared or not in a preset's ranges, nor
 * for a preset already on record.
 *
 * **One-time per preset**: once dismissed it stays dismissed, and so does the answer it
 * carries. A record clears itself when its preset is selected or its peer otherwise
 * becomes a trusted proxy, and saving Tools → IP Detection drops every record
 * ({@see self::forget()}) — the dismissals with them, so those presets' ranges read as
 * shared again until they are raised and dismissed anew.
 *
 * Born network-scoped (one resolver configuration per network). Read on a sign-in or
 * password-reset request from a peer in an unselected preset's ranges (through
 * {@see Request::is_ip_shared()}, which is computed only when asked), by the wp-admin
 * notice and by Site Health: outside `NetworkOptionsMigrator::keys()`/`prime_keys()` —
 * an ordinary request never reads it — autoload off, swept by the uninstall's prefix
 * sweep and evicted by name in {@see \Durabl\Plugin\Lifecycle\Uninstaller}. Cleared with
 * {@see NetworkOptions::delete()}: no per-blog copy of it ever existed to resurrect.
 */
class UndeclaredProxySignal {

	public const OPTION = DURABL_PREFIX . 'undeclared_proxy';

	public static function register_hooks(): void {
		add_action( 'wp_login_failed', array( self::class, 'record_failure' ), 10, 2 );
	}

	/**
	 * `wp_login_failed`: record the first failure from a shared peer, once per preset. The
	 * limiter's own refusals are skipped, as they are by the counter: they are not a new
	 * attempt. A dismissed preset never arrives here — {@see Request::is_ip_shared()} no
	 * longer reads its ranges as shared.
	 *
	 * @param mixed $username The hook's first argument; names the attempt for {@see LoginFailureError}.
	 * @param mixed $error    The `WP_Error` the attempt failed with (WP 5.4+; before it,
	 *                        {@see LoginFailureError} supplies it).
	 */
	public static function record_failure( $username = '', $error = null ): void {
		$error = LoginFailureError::resolve( $username, $error );
		if ( $error instanceof \WP_Error && LoginLimiter::ERROR_CODE === $error->get_error_code() ) {
			return;
		}

		$request = Request::instance();
		if ( ! $request->is_ip_shared() ) {
			return;
		}

		// IpResolver::is_shared_peer() never reports a private peer; this guard keeps it
		// so — there is no CDN to name, and a malformed range cache must not invent one.
		if ( IpUtil::is_private( $request->get_ip() ) ) {
			return;
		}

		$preset = IpResolver::unselected_preset_for( $request->get_ip() );
		if ( '' === $preset ) {
			return;
		}

		$records = self::stored();
		if ( isset( $records[ $preset ] ) ) {
			return;
		}

		$entry = array(
			'peer'      => $request->get_ip(),
			'at'        => time(),
			'dismissed' => false,
		);

		if ( false === NetworkOptions::get( self::OPTION, false ) ) {
			$claim = NetworkOptions::claim( self::OPTION, array( $preset => $entry ), false );
			if ( $claim['claimed'] ) {
				return;
			}

			// Another request stored the option first; add this preset beside its record.
			$records = self::normalise( $claim['value'] );
			if ( isset( $records[ $preset ] ) ) {
				return;
			}
		}

		$records[ $preset ] = $entry;
		NetworkOptions::update( self::OPTION, $records, false );
	}

	/**
	 * The undeclared CDNs to tell the operator about, in preset order: every record not
	 * dismissed and not declared since — its preset selected, or its peer trusted by hand.
	 *
	 * @return array<int, array{peer: string, preset: string, label: string, at: int}>
	 */
	public static function pending(): array {
		$pending = array();

		foreach ( self::stored() as $preset => $record ) {
			if (
				$record['dismissed']
				|| IpResolver::is_trusted_proxy( $record['peer'] )
				|| IpResolver::unselected_preset_for( $record['peer'] ) !== $preset
			) {
				continue;
			}

			$pending[] = array(
				'peer'   => $record['peer'],
				'preset' => $preset,
				'label'  => IpResolver::PRESETS[ $preset ]['label'],
				'at'     => $record['at'],
			);
		}

		return $pending;
	}

	/**
	 * The presets the operator has said this site is not behind — those whose record was
	 * dismissed. {@see Request::is_ip_shared()} stops treating their ranges as shared from
	 * then on: anyone can relay a request through a public CDN, so on a site that is not
	 * behind it the ranges are no evidence of a proxy, only of a relay. Another preset's
	 * ranges still are. A dismissal lasts until saving Tools → IP Detection drops the
	 * records ({@see self::forget()}).
	 *
	 * @return string[]
	 */
	public static function dismissed_presets(): array {
		return array_keys(
			array_filter(
				self::stored(),
				static function ( array $record ): bool {
					return $record['dismissed'];
				}
			)
		);
	}

	/**
	 * Stop showing `$preset`'s record — and stop treating its ranges as shared
	 * ({@see self::dismissed_presets()}). A later failure through the same CDN does not
	 * raise it again; the other preset's record is left as it is.
	 */
	public static function dismiss( string $preset ): void {
		$records = self::stored();
		if ( ! isset( $records[ $preset ] ) || $records[ $preset ]['dismissed'] ) {
			return;
		}

		$records[ $preset ]['dismissed'] = true;
		NetworkOptions::update( self::OPTION, $records, false );
	}

	/**
	 * Drop every record — the IP detection configuration they described has been changed,
	 * so the next failure through a still-undeclared proxy records afresh.
	 */
	public static function forget(): void {
		if ( false !== NetworkOptions::get( self::OPTION, false ) ) {
			NetworkOptions::delete( self::OPTION );
		}
	}

	/**
	 * The stored records, normalised: preset => record, unknown presets and malformed
	 * entries dropped.
	 *
	 * @return array<key-of<IpResolver::PRESETS>, array{peer: string, at: int, dismissed: bool}>
	 */
	private static function stored(): array {
		return self::normalise( NetworkOptions::get( self::OPTION, false ) );
	}

	/**
	 * A stored value as records: every preset with a valid peer, in preset order. Any value
	 * that is not such a map reads as no records and is replaced by the next write.
	 *
	 * @param mixed $value
	 * @return array<key-of<IpResolver::PRESETS>, array{peer: string, at: int, dismissed: bool}>
	 */
	private static function normalise( $value ): array {
		$records = array();
		if ( ! is_array( $value ) ) {
			return $records;
		}

		foreach ( array_keys( IpResolver::PRESETS ) as $preset ) {
			$record = $value[ $preset ] ?? null;
			if ( ! is_array( $record ) || ! is_string( $record['peer'] ?? null ) || ! IpUtil::is_valid( $record['peer'] ) ) {
				continue;
			}

			$records[ $preset ] = array(
				'peer'      => $record['peer'],
				'at'        => (int) ( $record['at'] ?? 0 ),
				'dismissed' => ! empty( $record['dismissed'] ),
			);
		}

		return $records;
	}
}
