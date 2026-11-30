<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\LoginSecurity\WebAuthn\Base64Url;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebAuthnException;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;

defined( 'ABSPATH' ) || exit;

/**
 * Every decision about passkeys that is this installation's rather than the
 * specification's: which relying party a ceremony runs under, which origins may run one,
 * how many credentials an account keeps, and what its user handle is.
 *
 * **The relying party starts from the blog's own `site_url()` host.** Both ceremonies
 * only ever run on an admin screen or on `wp-login.php`, and core builds both out of
 * `siteurl` — `admin_url()` resolves through `get_site_url()`, `wp_login_url()` is
 * `site_url( 'wp-login.php' )`. `home_url()` is the *front page's* host, and the two are
 * different names on more installs than it looks (a `www`/apex split is the ordinary
 * one): read from there, the RP ID named a host no ceremony is ever on, and registration
 * and sign-in both failed — one generic sentence, and nothing in the log saying why.
 * Which RP ID that host resolves to — its registrable domain, as the Public Suffix List
 * draws it, unless credentials on file say otherwise — is
 * {@see RelyingPartyResolver}'s answer, so a passkey registered on one blog of a
 * subdomain network is offered on its siblings.
 *
 * **A ceremony's origin is checked twice.** `WebOrigin::covers_rp_id()` is the
 * specification's floor — an origin outside the relying party's subtree is some other
 * server — and {@see self::effective_hostnames()} is this installation's own, narrower
 * answer above it. By default the list holds this blog's host alone, so under a shared
 * parent domain — automatic or overridden — it is what keeps `evil.example.com` from
 * running ceremonies for this site. The serving blog's own host is always in the enforced
 * list, whatever is stored, because a list that cannot run on the host reading it has no
 * outcome.
 */
final class PasskeyPolicy {

	/**
	 * Whether this installation offers passkeys at all.
	 *
	 * **Network-scoped, and the network administrator's alone** — one login form policy
	 * per installation, set on a tab only they are served (Login Security → Settings).
	 * Per blog it would be a switch a subsite administrator can neither see nor reach,
	 * over a credential table and a user table that are both installation-wide.
	 *
	 * Absent means **on**: the feature shipped enabled, and an install that never opens
	 * the tab keeps what it already had.
	 */
	public const OPTION_ENABLED = DURABL_PREFIX . 'passkeys_enabled';

	/**
	 * Which roles may or must use passkeys — `role => policy`, absent roles `optional`.
	 * {@see MethodPolicy} owns what the map means.
	 */
	public const OPTION_ROLES = DURABL_PREFIX . 'passkeys_roles';

	/**
	 * A relying-party ID to use instead of the automatic one ({@see RelyingPartyResolver}),
	 * `''` for none.
	 *
	 * The override must still cover this blog's own host, or it is ignored
	 * ({@see RelyingPartyResolver::effective()}) and refused on save; a public suffix
	 * (`co.uk`) is refused on save too, against the active Public Suffix List
	 * ({@see RelyingPartyResolver::override_problem()}). A stored override that later
	 * becomes a suffix is reported by the settings card rather than dropped, so a list
	 * update never moves the relying party.
	 *
	 * **Moving it voids every credential on file**, since the browser will not offer a
	 * passkey registered under another RP ID, so the save drops every account's
	 * "passkeys only" choice ({@see self::forget_password_auth_preferences()}).
	 */
	public const OPTION_RP_ID_OVERRIDE = DURABL_PREFIX . 'passkeys_rp_id_override';

	/**
	 * Hostnames a ceremony may run on, beyond the relying party itself.
	 *
	 * Tested by {@see self::origin_allowed()} **on top of** the specification's own rule,
	 * never instead of it: an origin outside the relying party's subtree is refused
	 * whatever this list says. Defaults to this blog's own host, and
	 * {@see self::effective_hostnames()} adds that host back whatever is stored — a list
	 * that cannot run on the host reading it is a configuration with no outcome.
	 */
	public const OPTION_ALLOWED_HOSTNAMES = DURABL_PREFIX . 'passkeys_allowed_hostnames';

	/**
	 * How strictly an assertion's signature counter is judged.
	 *
	 * {@see self::SIGN_COUNT_REJECT_LOWER} is the default and the specification's own
	 * reading. The strict mode below it refuses an authenticator that never counts, which
	 * is most platform ones — see {@see self::sign_count_acceptable()}.
	 */
	public const OPTION_SIGN_COUNT_MODE = DURABL_PREFIX . 'passkeys_sign_count_mode';

	/** Any counter is accepted — for authenticators known to count unreliably. */
	public const SIGN_COUNT_ALLOW = 'allow';

	/** A non-zero counter must increase; a pair of zeros means "does not count". */
	public const SIGN_COUNT_REJECT_LOWER = 'reject-lower';

	public const DEFAULT_ENABLED         = true;
	public const DEFAULT_SIGN_COUNT_MODE = self::SIGN_COUNT_REJECT_LOWER;

	/** As above, and a counter that resets to zero is refused too. */
	public const SIGN_COUNT_REJECT_LOWER_AND_ZERO = 'reject-lower-and-zero';

	public const SIGN_COUNT_MODES = array(
		self::SIGN_COUNT_ALLOW,
		self::SIGN_COUNT_REJECT_LOWER,
		self::SIGN_COUNT_REJECT_LOWER_AND_ZERO,
	);

	/** Credentials one account may keep. Beyond this the list stops being manageable. */
	public const MAX_PASSKEYS_PER_USER = 20;

	/** Label length offered to the user; the column holds 255. */
	public const MAX_LABEL_CHARS = 64;

	/** Bytes of user handle — the account identifier a discoverable credential stores. */
	public const USER_HANDLE_BYTES = 32;

	/**
	 * The account's user handle, base64url in user meta.
	 *
	 * `wp_usermeta` is installation-wide, which is the right scope: the handle identifies
	 * an account, and an account is the installation's.
	 */
	public const META_USER_HANDLE = DURABL_PREFIX . 'passkey_user_handle';

	/**
	 * Whether the account may still sign in with its password, `'0'` when not.
	 *
	 * Absent means yes: an account that never opened the screen keeps the sign-in it
	 * has always had, and so does every account on an install that adds passkeys.
	 */
	public const META_PASSWORD_AUTH = DURABL_PREFIX . 'passkey_password_auth';

	/** Registration ceremonies one account may start per window. */
	public const REGISTRATION_RATE_LIMIT = 20;

	public const REGISTRATION_RATE_WINDOW = 600;

	/**
	 * Whether passkeys are offered on this installation.
	 *
	 * Read on the login page as well as behind the REST surface, which is why it is an
	 * option rather than a query: it rides the autoloaded set on single-site and the
	 * `sitemeta` prime on a network, so asking costs nothing a request was not paying.
	 */
	public static function passkeys_enabled(): bool {
		return '0' !== (string) NetworkOptions::get( self::OPTION_ENABLED, (string) (int) self::DEFAULT_ENABLED );
	}

	public static function set_passkeys_enabled( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION_ENABLED, $enabled ? '1' : '0', true );
	}

	/** The stored RP override, or `''`. Honoured by {@see RelyingPartyResolver} — see the constant. */
	public static function rp_id_override(): string {
		return (string) NetworkOptions::get( self::OPTION_RP_ID_OVERRIDE, '' );
	}

	public static function set_rp_id_override( string $rp_id ): bool {
		return NetworkOptions::put( self::OPTION_RP_ID_OVERRIDE, $rp_id, false );
	}

	/**
	 * The stored hostname list — what the settings card shows and saves.
	 *
	 * Defaults to **this blog's own host**, not the relying party: with an override in
	 * place the two differ, and a default of `example.com` would refuse the very admin
	 * screen the operator is sitting on. The default has to describe what already works.
	 *
	 * @return string[]
	 */
	public static function allowed_hostnames(): array {
		$stored = NetworkOptions::get( self::OPTION_ALLOWED_HOSTNAMES, null );

		if ( ! is_array( $stored ) ) {
			$host = self::site_host();

			return '' === $host ? array() : array( $host );
		}

		return array_values(
			array_filter(
				array_map( 'strval', $stored ),
				static function ( $host ) {
					return '' !== $host;
				}
			)
		);
	}

	/**
	 * The list {@see self::origin_allowed()} actually tests, which is the stored one
	 * **plus this blog's own host, always**.
	 *
	 * Kept apart from the stored value rather than folded into it, and self-healing on
	 * purpose. A network's blogs each have their own host and only one of them belongs
	 * to whoever saved the list; a blog left out would simply have no working ceremony,
	 * and a list that cannot run on the host it is read from is a configuration with no
	 * outcome. Unioning at read time also keeps one blog's save from writing its
	 * neighbours' hostnames into the stored value.
	 *
	 * @return string[]
	 */
	public static function effective_hostnames(): array {
		$hosts = self::allowed_hostnames();
		$own   = self::site_host();

		if ( '' !== $own && ! in_array( $own, $hosts, true ) ) {
			$hosts[] = $own;
		}

		return $hosts;
	}

	/**
	 * Drop every account's "passkeys only" choice.
	 *
	 * Called when the relying party moves, which is the one change that silently voids
	 * every credential on file: the browser will not offer a passkey registered under a
	 * different RP ID, and nothing in the row says which one it was. An account that had
	 * turned its password off would be left with neither way in — the same lockout the
	 * installation switch is careful to avoid, arriving instead through a hostname field.
	 *
	 * The credentials themselves are kept: moving the RP back restores them.
	 */
	public static function forget_password_auth_preferences(): bool {
		return (bool) delete_metadata( 'user', 0, self::META_PASSWORD_AUTH, '', true );
	}

	/**
	 * Replace the stored hostname list.
	 *
	 * @param string[] $hostnames
	 */
	public static function set_allowed_hostnames( array $hostnames ): bool {
		return NetworkOptions::put( self::OPTION_ALLOWED_HOSTNAMES, array_values( $hostnames ), false );
	}

	/** One of {@see self::SIGN_COUNT_MODES}, applied by {@see self::sign_count_acceptable()}. */
	public static function sign_count_mode(): string {
		$stored = (string) NetworkOptions::get( self::OPTION_SIGN_COUNT_MODE, self::DEFAULT_SIGN_COUNT_MODE );

		return in_array( $stored, self::SIGN_COUNT_MODES, true ) ? $stored : self::SIGN_COUNT_REJECT_LOWER;
	}

	public static function set_sign_count_mode( string $mode ): bool {
		if ( ! in_array( $mode, self::SIGN_COUNT_MODES, true ) ) {
			return false;
		}

		return NetworkOptions::put( self::OPTION_SIGN_COUNT_MODE, $mode, false );
	}

	/** This blog's own host: `siteurl`'s, never `home`'s — see the class note. */
	public static function site_host(): string {
		$host = wp_parse_url( site_url( '/' ), PHP_URL_HOST );

		return is_string( $host ) ? WebOrigin::normalize_host( $host ) : '';
	}

	/**
	 * Whether `$rp_id` is one the browser would accept from this blog's own host — the
	 * host itself, or a domain it sits under.
	 *
	 * The specification's coverage rule only: a `co.uk` passes here, and the public
	 * suffix half is {@see RelyingPartyResolver::override_problem()}'s.
	 */
	public static function host_covered_by( string $rp_id ): bool {
		$rp_id = WebOrigin::normalize_host( $rp_id );
		$host  = self::site_host();

		if ( '' === $rp_id || '' === $host ) {
			return false;
		}

		return $host === $rp_id || (string) substr( $host, -strlen( $rp_id ) - 1 ) === '.' . $rp_id;
	}

	/** What the authenticator shows the user. Falls back to the host. */
	public static function rp_name( string $rp_id ): string {
		$name = trim( (string) get_bloginfo( 'name', 'display' ) );

		return '' === $name ? $rp_id : $name;
	}

	/**
	 * Whether a ceremony reported by the browser may be accepted.
	 *
	 * Two conditions, and the hostname list is the tighter one — see the class note.
	 */
	public static function origin_allowed( WebOrigin $origin, string $rp_id ): bool {
		if ( '' === $rp_id || ! $origin->is_secure_context() ) {
			return false;
		}

		// Two conditions, and neither replaces the other. `covers_rp_id()` is the
		// specification's floor — an origin outside the relying party's subtree is some
		// other server, whatever this installation has configured. The hostname list is
		// the installation's own, narrower answer on top of it: by default it holds this
		// blog's host alone, whatever parent domain the relying party is.
		return $origin->covers_rp_id( $rp_id )
			&& in_array( $origin->host(), self::effective_hostnames(), true );
	}

	/**
	 * Whether a page served on `$host` can run a ceremony: the host sits under the
	 * relying party and is in {@see self::effective_hostnames()} — the two checks
	 * {@see self::origin_allowed()} applies to the browser's origin. Option reads only.
	 *
	 * **Conservative by construction.** The relying party in force is
	 * {@see RelyingPartyResolver::effective()}, which reads the `passkeys` table; this
	 * check runs on front-end renders and stays on options, so it judges against the
	 * honoured override, else this blog's own host — the narrowest relying party the
	 * resolver can answer with, since every answer it gives covers that host. A host it
	 * accepts can run a ceremony; a host it refuses might still, under an automatic
	 * relying party that is a parent domain, and is offered no button rather than one
	 * that could fail.
	 */
	public static function host_is_ceremony_origin( string $host ): bool {
		$host     = WebOrigin::normalize_host( $host );
		$override = WebOrigin::normalize_host( self::rp_id_override() );
		$rp_id    = '' !== $override && self::host_covered_by( $override ) ? $override : self::site_host();

		if ( '' === $host || '' === $rp_id ) {
			return false;
		}

		try {
			$origin = WebOrigin::parse( 'https://' . ( false !== strpos( $host, ':' ) ? '[' . $host . ']' : $host ) );
		} catch ( WebAuthnException $e ) {
			return false;
		}

		return $origin->covers_rp_id( $rp_id )
			&& in_array( $origin->host(), self::effective_hostnames(), true );
	}

	/**
	 * The label as it will be stored, or `''` when the input cannot be one.
	 *
	 * Control characters are stripped rather than escaped: the label is shown in a list
	 * the account owner reads, and a name that renders as something else is the one thing
	 * a self-chosen string here could be used for.
	 */
	public static function normalize_label( string $label ): string {
		// Checked before the patterns below run: `preg_replace()` with `/u` answers null
		// on invalid UTF-8, which would turn a broken label into an empty one silently.
		if ( ! mb_check_encoding( $label, 'UTF-8' ) ) {
			return '';
		}

		$label = (string) preg_replace( '/[\x00-\x1f\x7f]+/u', ' ', $label );
		$label = trim( (string) preg_replace( '/\s+/u', ' ', $label ) );

		return mb_substr( $label, 0, self::MAX_LABEL_CHARS );
	}

	/**
	 * The account's user handle, minted on first use.
	 *
	 * Minted through `add_user_meta( …, true )`, never a read-then-write: two ceremonies
	 * started at once would otherwise each mint one and store the second, leaving the
	 * first credential pointing at a handle the account no longer has — a passkey that
	 * can never sign in and cannot be told from a stolen one.
	 */
	public static function user_handle( \WP_User $user ): string {
		$stored = self::stored_user_handle( $user );

		if ( null !== $stored ) {
			return $stored;
		}

		$bytes = random_bytes( self::USER_HANDLE_BYTES );

		if ( ! (bool) add_user_meta( $user->ID, self::META_USER_HANDLE, Base64Url::encode( $bytes ), true ) ) {
			// Someone else won the race; theirs is the one the credentials will carry.
			return self::stored_user_handle( $user ) ?? '';
		}

		return $bytes;
	}

	/**
	 * The stored handle as raw bytes, or null when the account has none.
	 *
	 * Meta is text, so the bytes live there base64url-encoded; a row that does not decode
	 * reads as absent rather than as an empty handle, which would match a credential whose
	 * own handle failed to decode.
	 */
	public static function stored_user_handle( \WP_User $user ): ?string {
		$stored = get_user_meta( $user->ID, self::META_USER_HANDLE, true );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		try {
			return Base64Url::decode( $stored );
		} catch ( WebAuthn\WebAuthnException $e ) {
			return null;
		}
	}

	/**
	 * Whether this account may still sign in with its password.
	 *
	 * The stored value is only half the answer, and the other half is what keeps the
	 * switch from being a lock with no key: **an account with no passkey may always use
	 * its password**, whatever the flag says. The two ways to reach that state are the
	 * ordinary ones — removing the last passkey, or an administrator deleting it — and in
	 * both the alternative is an account nobody can sign in to. A third is the network
	 * administrator switching passkeys off for the whole installation
	 * ({@see self::passkeys_enabled()}), which outranks the account's choice for the same
	 * reason.
	 *
	 * This override is what holds *while* the preference is stale;
	 * {@see \Durabl\Plugin\Service\PasskeyService::remove()} clears the preference
	 * itself when the last credential goes, so it cannot come back to life behind the next
	 * registration. The one still relying on the override is an administrator deleting a
	 * row out from under the account, which passes through no service.
	 *
	 * @param bool $has_passkey Whether the account holds at least one credential.
	 */
	public static function password_auth_enabled( \WP_User $user, bool $has_passkey ): bool {
		// The installation-wide switch outranks the account's own choice, and has to:
		// turning passkeys off while an account signs in by passkey alone would leave it
		// with neither way in. The stored preference is kept, not cleared — switching the
		// feature back on returns the person the choice they made.
		if ( ! $has_passkey || ! self::passkeys_enabled() ) {
			return true;
		}

		return '0' !== (string) get_user_meta( $user->ID, self::META_PASSWORD_AUTH, true );
	}

	/** The stored preference alone, for the screen that renders it. */
	public static function password_auth_preference( \WP_User $user ): bool {
		return '0' !== (string) get_user_meta( $user->ID, self::META_PASSWORD_AUTH, true );
	}

	public static function set_password_auth_enabled( \WP_User $user, bool $enabled ): void {
		update_user_meta( $user->ID, self::META_PASSWORD_AUTH, $enabled ? '1' : '0' );
	}

	/**
	 * Whether an assertion's signature counter may follow the stored one.
	 *
	 * An authenticator that counts must count up; one that does not support counters
	 * reports `0` forever, and the pair of zeros is the only way to tell that apart from a
	 * counter that went backwards. A counter that did go backwards is the specification's
	 * signal for a cloned authenticator, so it is refused rather than logged.
	 */
	public static function sign_count_acceptable( int $stored, int $asserted ): bool {
		$mode = self::sign_count_mode();

		if ( self::SIGN_COUNT_ALLOW === $mode ) {
			return true;
		}

		// The strict mode demands a counter that really moves, which **excludes most
		// platform authenticators**: Touch ID, Windows Hello and iCloud Keychain all
		// report zero forever, so turning it on stops them signing in at all. The
		// settings card says so in a caution note whenever this mode is selected.
		if ( self::SIGN_COUNT_REJECT_LOWER_AND_ZERO === $mode ) {
			return $asserted > $stored;
		}

		if ( 0 === $stored && 0 === $asserted ) {
			return true;
		}

		return $asserted > $stored;
	}
}
