<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Service\PublicSuffixListService;

defined( 'ABSPATH' ) || exit;

/**
 * Which relying party a ceremony on this blog runs under.
 *
 * **The override, when one is honoured; otherwise the automatic answer.** The override is
 * {@see PasskeyPolicy::OPTION_RP_ID_OVERRIDE}, honoured while it still covers this blog's
 * own host. The automatic answer starts from the registrable domain of that host — the
 * `site_url()` host, never `home_url()`'s, see {@see PasskeyPolicy::site_host()} — as the
 * Public Suffix List draws it: `login.example.co.uk` runs under `example.co.uk`, so a
 * passkey registered on one blog of a subdomain network is offered on the others.
 *
 * **Credentials on file outrank the list.** A credential is bound to the RP ID it was
 * registered under, and the browser offers it under no other, so the RP IDs the stored
 * credentials carry are the candidates that keep existing passkeys working. Of those that
 * cover the host (the host itself, or a parent of two or more labels): the registrable
 * domain when it is one of them, the longest otherwise, and the registrable domain only
 * when there is none. A downloaded list, a newer fallback or a plugin upgrade can
 * therefore move the default of a host with no passkeys, and never the RP ID of one that
 * has them. The rows are the only record — there is no "last RP" option to fall out of
 * step with a deletion, and removing the last credential under an RP ID releases it.
 */
final class RelyingPartyResolver {

	/** {@see self::override_problem()}: the override does not cover this blog's host. */
	public const OVERRIDE_NOT_COVERING = 'not_covering';

	/** {@see self::override_problem()}: the override is a public suffix, which browsers refuse. */
	public const OVERRIDE_PUBLIC_SUFFIX = 'public_suffix';

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var PublicSuffixListService */
	private $suffixes;

	/**
	 * RP ID => credentials carrying it, read once per request.
	 *
	 * @var array<string, int>|null
	 */
	private $candidates;

	public function __construct(
		PasskeyRepository $passkeys,
		PublicSuffixListService $suffixes
	) {
		$this->passkeys = $passkeys;
		$this->suffixes = $suffixes;
	}

	/**
	 * The RP ID a ceremony on this blog runs under, or `''` when the host could not be
	 * read — which the caller reports instead of sending the browser an empty RP ID.
	 */
	public function effective(): string {
		$override = self::override();

		return '' !== $override ? $override : $this->automatic();
	}

	/** Whether the stored override is the one in force. */
	public function override_in_effect(): bool {
		return '' !== self::override();
	}

	/** What this blog runs under without an override. */
	public function automatic(): string {
		return $this->for_host( PasskeyPolicy::site_host() );
	}

	/**
	 * The automatic RP ID for `$host`, under `$suffix_list` (the active one by default) — the
	 * question a list update asks for every host it might move.
	 */
	public function for_host( string $host, ?PublicSuffixList $suffix_list = null ): string {
		$host = WebOrigin::normalize_host( $host );

		if ( '' === $host ) {
			return '';
		}

		$covering = array_values(
			array_filter(
				array_keys( $this->candidates() ),
				static function ( string $rp_id ) use ( $host ): bool {
					return self::may_serve( $rp_id, $host );
				}
			)
		);

		// One candidate is the answer whichever way the rule below goes, and the common
		// case: no list has to be parsed for it.
		if ( 1 === count( $covering ) ) {
			return $covering[0];
		}

		$registrable = ( $suffix_list ?? $this->suffixes->active() )->registrable_domain( $host );
		$default     = '' === $registrable ? $host : $registrable;

		if ( array() === $covering || in_array( $default, $covering, true ) ) {
			return $default;
		}

		usort(
			$covering,
			static function ( string $a, string $b ): int {
				$longer = strlen( $b ) <=> strlen( $a );

				return 0 !== $longer ? $longer : strcmp( $a, $b );
			}
		);

		return $covering[0];
	}

	/**
	 * What is wrong with `$override` as this blog's RP ID, or null when nothing is (an
	 * empty override included).
	 *
	 * Both checks are the browser's, made here because the browser's refusal reaches no
	 * server: the RP ID must cover the origin's host, and it must not be a public suffix
	 * under the active list — `co.uk` covers `blog.example.co.uk` and is still refused.
	 * The host itself is always acceptable, whatever the list says about it.
	 *
	 * @return self::OVERRIDE_*|null
	 */
	public function override_problem( string $override ): ?string {
		$override = WebOrigin::normalize_host( $override );

		if ( '' === $override ) {
			return null;
		}

		if ( ! PasskeyPolicy::host_covered_by( $override ) ) {
			return self::OVERRIDE_NOT_COVERING;
		}

		if ( PasskeyPolicy::site_host() !== $override && $this->suffixes->active()->is_public_suffix( $override ) ) {
			return self::OVERRIDE_PUBLIC_SUFFIX;
		}

		return null;
	}

	/** How many credentials on file could serve a ceremony on `$host`. */
	public function passkeys_for_host( string $host ): int {
		$host  = WebOrigin::normalize_host( $host );
		$count = 0;

		foreach ( $this->candidates() as $rp_id => $credentials ) {
			if ( self::may_serve( (string) $rp_id, $host ) ) {
				$count += $credentials;
			}
		}

		return $count;
	}

	/**
	 * RP IDs on file and how many credentials carry each.
	 *
	 * @return array<string, int>
	 */
	public function candidates(): array {
		if ( null === $this->candidates ) {
			$this->candidates = $this->passkeys->rp_id_counts();
		}

		return $this->candidates;
	}

	/** The override, normalised, when it still covers this blog's host — `''` otherwise. */
	private static function override(): string {
		$override = WebOrigin::normalize_host( PasskeyPolicy::rp_id_override() );

		// Honoured only while it still covers this blog's own host. The browser refuses
		// an RP ID the origin is not under, with no server-side trace, so a stored value
		// that stopped covering the host — a blog renamed, a network grown a second
		// domain — would take passkeys down silently.
		return '' !== $override && PasskeyPolicy::host_covered_by( $override ) ? $override : '';
	}

	/**
	 * Whether a credential's RP ID can serve a ceremony on `$host`: the host itself, or a
	 * parent of at least two labels — a bare top-level name or an address is never a
	 * parent a browser accepts.
	 */
	private static function may_serve( string $rp_id, string $host ): bool {
		if ( $rp_id === $host ) {
			return true;
		}

		return false !== strpos( $rp_id, '.' )
			&& false === filter_var( $rp_id, FILTER_VALIDATE_IP )
			&& (string) substr( $host, -strlen( $rp_id ) - 1 ) === '.' . $rp_id;
	}
}
