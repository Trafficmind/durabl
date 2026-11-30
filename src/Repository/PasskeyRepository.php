<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\Model\Passkey;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\UserEnrollmentScope;

defined( 'ABSPATH' ) || exit;

/**
 * The `passkeys` table. Rows are narrowed by `user_id` — never by blog: the credential
 * proves an account, and accounts are installation-wide (see {@see
 * \Durabl\Plugin\Migration\Migration0014CreatePasskeys}).
 *
 * **Two encodings live here and nowhere else.** The three binary columns cross the wire
 * hex-encoded (`UNHEX()` in, `LOWER(HEX())` out) because a raw byte string through a
 * `%s` placeholder goes through the connection's charset handling; and
 * `credential_id_hash` — the sha256 that makes a 1023-byte credential ID indexable — is
 * derived here on every write and every lookup, so no caller ever holds it.
 */
class PasskeyRepository {

	/**
	 * Columns every read selects, in the shape {@see Passkey::from_row()} expects.
	 *
	 * `credential_id_hash` is absent deliberately: it is an index key, not a fact about
	 * the credential, and selecting it would invite a caller to pass it back.
	 */
	private const SELECT_COLS = '`id`, `user_id`, LOWER(HEX(`credential_id`)) AS `credential_id`, '
		. 'LOWER(HEX(`public_key`)) AS `public_key`, LOWER(HEX(`user_handle`)) AS `user_handle`, '
		. '`sign_count`, `transports`, `label`, `created_at`, `updated_at`, `last_used_at`, `rp_id`';

	/** Physical width of `label`, in characters (utf8mb4 `varchar(255)`). */
	private const MAX_LABEL_CHARS = 255;

	/** Physical width of `transports`. */
	private const MAX_TRANSPORTS_BYTES = 255;

	/** Ceiling of the authenticator's signature counter — WebAuthn defines it as uint32. */
	private const MAX_SIGN_COUNT = 4294967295;

	/**
	 * Every passkey the account holds, oldest first.
	 *
	 * The order is `id`, not `created_at`: `idx_passkeys_user_id (user_id, id)` already
	 * answers it, and the two agree because `id` is a monotonic key.
	 *
	 * @return Passkey[]
	 */
	public function find_for_user( int $user_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql  = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `user_id` = %d ORDER BY `id` ASC',
			Passkey::table(),
			$user_id
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( Passkey::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Every credential the account holds, under whichever relying party it was registered.
	 *
	 * The answer for "does this account have a passkey at all" — the enrolment requirement,
	 * the per-account ceiling, the last-credential cleanup, and "passkeys only"
	 * ({@see \Durabl\Plugin\LoginSecurity\PasswordAuthGate}).
	 */
	public function count_for_user( int $user_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare( 'SELECT COUNT(*) FROM %i WHERE `user_id` = %d', Passkey::table(), $user_id );
		$total = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $total;
	}

	/**
	 * How many credentials each of the given accounts holds — one query for a page of a
	 * user list. An account holding none is absent from the answer.
	 *
	 * @param int[] $user_ids
	 * @return array<int, int> user id => credentials
	 */
	public function counts_for_users( array $user_ids ): array {
		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $user_ids ),
					static function ( int $id ): bool {
						return 0 !== $id;
					}
				)
			)
		);
		if ( array() === $user_ids ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i, one %d per id.
		$sql  = Sql::prepare(
			'SELECT `user_id`, COUNT(*) AS `credentials` FROM %i WHERE `user_id` IN (' . $placeholders . ') GROUP BY `user_id`',
			Passkey::table(),
			...$user_ids
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['user_id'] ] = (int) $row['credentials'];
		}

		return $counts;
	}

	public function find( int $id ): ?Passkey {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `id` = %d LIMIT 1',
			Passkey::table(),
			$id
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? Passkey::from_row( $row ) : null;
	}

	/**
	 * The login lookup: a discoverable credential comes back as raw `rawId` bytes and
	 * this is the only way to resolve it to a row.
	 *
	 * @param string $credential_id Raw credential ID bytes, as the browser returned them.
	 */
	public function find_by_credential_id( string $credential_id ): ?Passkey {
		global $wpdb;

		if ( '' === $credential_id ) {
			return null;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `credential_id_hash` = UNHEX(%s) LIMIT 1',
			Passkey::table(),
			self::credential_hash( $credential_id )
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? Passkey::from_row( $row ) : null;
	}

	/**
	 * Store a freshly registered credential.
	 *
	 * Returns `null` on a rejected write, which includes the one case that is not a
	 * failure of ours: the UNIQUE on `credential_id_hash` refusing an authenticator that
	 * is already registered. `excludeCredentials` is what normally prevents it, so a
	 * rejection here is a double-submitted registration — the caller reports it as such
	 * rather than creating a second row for one credential.
	 *
	 * @param string   $credential_id Raw credential ID bytes.
	 * @param string   $public_key    Raw COSE public key bytes.
	 * @param string   $user_handle   Raw user-handle bytes.
	 * @param string[] $transports    Transport hints the browser reported.
	 * @param string   $rp_id         Relying-party ID the registration ceremony ran under.
	 */
	public function insert(
		int $user_id,
		string $credential_id,
		string $public_key,
		string $user_handle,
		int $sign_count,
		array $transports,
		string $label,
		string $rp_id
	): ?Passkey {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'INSERT INTO %i (`user_id`, `credential_id`, `credential_id_hash`, `public_key`, `user_handle`,
			   `sign_count`, `transports`, `label`, `rp_id`, `created_at`, `updated_at`)
			 VALUES (%d, UNHEX(%s), UNHEX(%s), UNHEX(%s), UNHEX(%s), %d, %s, %s, %s, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
			Passkey::table(),
			$user_id,
			bin2hex( $credential_id ),
			self::credential_hash( $credential_id ),
			bin2hex( $public_key ),
			bin2hex( $user_handle ),
			self::clamp_sign_count( $sign_count ),
			self::encode_transports( $transports ),
			self::trim_label( $label ),
			$rp_id
		);

		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $result ? null : $this->find( (int) $wpdb->insert_id );
	}

	/**
	 * Record a successful assertion: the authenticator's new counter, and the stamp the
	 * list shows as "last used".
	 *
	 * The counter is written even when it did not move — an authenticator that always
	 * reports `0` is allowed by the specification, and the `last_used_at` beside it is
	 * the point of the write.
	 */
	public function touch_usage( int $id, int $sign_count ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'UPDATE %i SET `sign_count` = %d, `last_used_at` = UTC_TIMESTAMP(), `updated_at` = UTC_TIMESTAMP()
			 WHERE `id` = %d',
			Passkey::table(),
			self::clamp_sign_count( $sign_count ),
			$id
		);

		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false !== $result;
	}

	/**
	 * Remove one passkey belonging to one account.
	 *
	 * The owner is part of the statement rather than a check the caller makes first: this
	 * is the delete a REST route drives with an id from the request, and a `WHERE id = ?`
	 * alone would delete another account's credential on an off-by-one authorization bug.
	 *
	 * @return bool Whether a row was actually removed — false for an id that is not this
	 *              account's, which the caller reports as "not found".
	 */
	public function delete_for_user( int $id, int $user_id ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'DELETE FROM %i WHERE `id` = %d AND `user_id` = %d',
			Passkey::table(),
			$id,
			$user_id
		);

		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Rename one of the account's credentials.
	 *
	 * The owner is in the statement for the same reason {@see self::delete_for_user()}
	 * puts it there, and the answer is the stored row rather than a boolean because the
	 * affected-row count cannot carry it: MySQL reports 0 both for an id that is not this
	 * account's **and** for a rename to the name the row already has, so a caller reading
	 * the count would report the no-op rename as "no longer registered". The read after
	 * the write settles it — a row that comes back is this account's, whether or not the
	 * `UPDATE` had anything to change.
	 *
	 * @return Passkey|null The renamed row, or null for an id this account does not own.
	 */
	public function rename( int $id, int $user_id, string $label ): ?Passkey {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'UPDATE %i SET `label` = %s, `updated_at` = UTC_TIMESTAMP() WHERE `id` = %d AND `user_id` = %d',
			Passkey::table(),
			self::trim_label( $label ),
			$id,
			$user_id
		);

		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $result ? null : $this->find_owned( $id, $user_id );
	}

	/**
	 * One credential, narrowed to its owner — the read behind a write a REST route drives
	 * with an id from the request.
	 */
	public function find_owned( int $id, int $user_id ): ?Passkey {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `id` = %d AND `user_id` = %d LIMIT 1',
			Passkey::table(),
			$id,
			$user_id
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? Passkey::from_row( $row ) : null;
	}

	/**
	 * Every passkey of one account — the sweep a deleted user needs, since the row
	 * otherwise outlives the `wp_users` entry it authenticates.
	 *
	 * @return int|null Rows removed, or null when the statement failed — never `0` for a
	 *                  failure, so a caller can tell "nothing to remove" from "not removed".
	 */
	public function delete_all_for_user( int $user_id ): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare( 'DELETE FROM %i WHERE `user_id` = %d', Passkey::table(), $user_id );

		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $result ) {
			return null;
		}

		return max( 0, (int) $result );
	}

	/**
	 * Whether any credential exists at all.
	 *
	 * Deliberately **not** {@see self::count_enrolled_users()} `> 0`: that one answers
	 * the User Summary and drops spam and deleted accounts, while the question here is
	 * whether a change to the relying party could break a credential someone holds — and
	 * a spam account's passkey breaks exactly the same way.
	 */
	public function has_any(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare( 'SELECT 1 FROM %i LIMIT 1', Passkey::table() );

		$found = $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null !== $found;
	}

	/**
	 * The RP IDs credentials were registered under, and how many carry each.
	 *
	 * What keeps existing passkeys working when the default relying party would move
	 * (`LoginSecurity\RelyingPartyResolver`). Rows from before the column was recorded
	 * (`''`) name no RP ID and are left out.
	 *
	 * @return array<string, int>
	 */
	public function rp_id_counts(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			"SELECT `rp_id`, COUNT(*) AS `credentials` FROM %i WHERE `rp_id` <> '' GROUP BY `rp_id`",
			Passkey::table()
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['rp_id'] ] = (int) $row['credentials'];
		}

		return $counts;
	}

	/**
	 * Every account id holding a credential.
	 *
	 * For a user **list**, where the alternative is one `count_for_user()` per row: the
	 * set is bounded by how many people actually enrolled, which is small by definition,
	 * so one query answers a page of twenty and a page of two hundred alike.
	 *
	 * @return int[]
	 */
	public function enrolled_user_ids(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare( 'SELECT DISTINCT `user_id` FROM %i', Passkey::table() );

		$rows = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	/**
	 * Every account id holding a credential **and** having turned password sign-in off —
	 * the accounts whose passkey meets a role that requires both passkeys and two-factor
	 * authentication ({@see \Durabl\Plugin\LoginSecurity\MethodRequirement::for_user()}).
	 *
	 * Mirrors {@see PasskeyPolicy::password_auth_enabled()} for an account with a
	 * credential: password sign-in is off only where its meta row holds exactly `'0'`. The
	 * installation switch that outranks the preference is the caller's to check. Unnarrowed
	 * like {@see self::enrolled_user_ids()}, since it is an exclusion list and not a figure.
	 *
	 * @return int[]
	 */
	public function passwordless_user_ids(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names via %i.
		$sql = Sql::prepare(
			'SELECT DISTINCT `p`.`user_id` FROM %i AS `p`'
				. ' INNER JOIN %i AS `m` ON `m`.`user_id` = `p`.`user_id`'
				. ' WHERE `m`.`meta_key` = %s AND `m`.`meta_value` = %s',
			Passkey::table(),
			$wpdb->usermeta,
			PasskeyPolicy::META_PASSWORD_AUTH,
			'0'
		);

		$rows = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	/**
	 * Accounts holding at least one passkey, across the whole installation.
	 *
	 * The table carries no owner column — one `wp_users`, so a credential belongs to the
	 * account and to no blog — which is exactly the population the User Summary divides
	 * by, so this is a plain scan narrowed only by {@see UserEnrollmentScope}.
	 */
	public function count_enrolled_users(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i, join fragment built from literals.
		$sql = Sql::prepare(
			'SELECT COUNT(DISTINCT `p`.`user_id`) FROM %i AS `p`' . UserEnrollmentScope::countable_join( 'p' ),
			Passkey::table()
		);

		$total = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $total;
	}

	/**
	 * This blog's capability row for every account holding a passkey — what
	 * {@see UserEnrollmentScope::tally_roles()} turns into the per-role breakdown.
	 *
	 * An account enrolled but not a member of this blog has no such row and simply
	 * falls out, which is the right answer for a breakdown of *this blog's* roles.
	 *
	 * @return array<int, string> Serialised capability rows.
	 */
	public function enrolled_role_capabilities(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i, join fragment built from literals.
		$sql = Sql::prepare(
			'SELECT `c`.`meta_value` FROM %i AS `c`'
				. ' WHERE `c`.`meta_key` = %s AND `c`.`user_id` IN ('
				. ' SELECT DISTINCT `p`.`user_id` FROM %i AS `p`' . UserEnrollmentScope::countable_join( 'p' )
				. ' )',
			$wpdb->usermeta,
			UserEnrollmentScope::capabilities_key(),
			Passkey::table()
		);

		$rows = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	/** Hex sha256 of the raw credential ID — the value `credential_id_hash` stores. */
	private static function credential_hash( string $credential_id ): string {
		return hash( 'sha256', $credential_id );
	}

	private static function clamp_sign_count( int $sign_count ): int {
		return max( 0, min( self::MAX_SIGN_COUNT, $sign_count ) );
	}

	/** Cut to the physical column width, in characters — the column is utf8mb4. */
	private static function trim_label( string $label ): string {
		return mb_substr( $label, 0, self::MAX_LABEL_CHARS );
	}

	/**
	 * Join the transport hints into the column's comma-separated form.
	 *
	 * Anything outside `[a-z-]` is dropped rather than escaped: the separator is a comma,
	 * so a value containing one would come back as two transports, and the list is a
	 * browser-supplied display hint that no decision rests on. Overflow drops whole
	 * tokens — a truncated one would read back as a transport nobody reported.
	 *
	 * @param string[] $transports
	 */
	private static function encode_transports( array $transports ): string {
		$clean = array();

		foreach ( $transports as $transport ) {
			$transport = is_string( $transport ) ? strtolower( $transport ) : '';

			if ( '' === $transport || 1 !== preg_match( '/^[a-z-]+$/', $transport ) || in_array( $transport, $clean, true ) ) {
				continue;
			}

			$candidate = implode( ',', array_merge( $clean, array( $transport ) ) );

			if ( strlen( $candidate ) > self::MAX_TRANSPORTS_BYTES ) {
				break;
			}

			$clean[] = $transport;
		}

		return implode( ',', $clean );
	}
}
