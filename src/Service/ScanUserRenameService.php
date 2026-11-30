<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\SuspiciousAdminUsersCheck;

defined( 'ABSPATH' ) || exit;

/**
 * "Rename user" on an administrator whose login brute-force bots try first (`admin` and
 * the rest of {@see SuspiciousAdminUsersCheck::is_risky_username()}).
 *
 * WordPress has no API for this — `wp_update_user()` ignores `user_login` — so the row is
 * written directly, and on a network the super-admin list with it, which core keys by
 * login. Only the login changes: the `user_nicename` (the author-archive slug, also in
 * the REST API) and the display name (every byline) are public, so copying the new login
 * into them would publish it the moment it is set. Left as they are, they show a name
 * that no longer signs in. The account keeps its
 * ID, so its posts, sessions, passkeys and second factor are untouched. Renaming oneself
 * re-issues the auth cookie on the same session, because the cookie names the login and
 * the old one would sign the browser out.
 */
class ScanUserRenameService {

	/** `user_login` is `varchar(60)`. */
	private const MAX_LENGTH = 60;

	/** @var ScanIssuesRepository */
	private $issues;

	/** @var ScanRunRecount|null */
	private $recount;

	public function __construct( ScanIssuesRepository $issues, ?ScanRunRecount $recount = null ) {
		$this->issues  = $issues;
		$this->recount = $recount;
	}

	/**
	 * Renames the account a risky-username finding names.
	 *
	 * @return array{user_login:string,current_user:bool}|\WP_Error
	 */
	public function rename( int $id, string $requested ) {
		$issue = $this->issues->find( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		$ctx = is_array( $issue->context ) ? $issue->context : array();
		if ( CheckFinding::TYPE_SUSPICIOUS_USER !== $issue->type || empty( $ctx['can_rename'] ) ) {
			return ApiError::validation( 'not_renamable', __( 'This finding does not offer a rename', 'durabl' ) );
		}
		if ( ScanIssue::STATUS_NEW !== $issue->status && ScanIssue::STATUS_IGNORED !== $issue->status ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$user_id = (int) ( $ctx['user_id'] ?? 0 );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return ApiError::not_found( 'user_not_found', __( 'The account this finding names no longer exists', 'durabl' ) );
		}
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return ApiError::permission( 'rename_not_allowed', __( 'You are not allowed to edit this account', 'durabl' ) );
		}
		if ( (string) ( $ctx['user_login'] ?? '' ) !== $user->user_login ) {
			return ApiError::precondition( 'scan_stale', __( 'This account has been renamed since the scan. Run a new scan.', 'durabl' ) );
		}

		$login = $this->validate( $requested );
		if ( is_wp_error( $login ) ) {
			return $login;
		}

		$old = $user->user_login;
		if ( ! $this->write( $user, $login ) ) {
			Logger::log_error( 'Scanner: renaming an account failed.', array( 'id' => $user_id ) );
			return ApiError::internal( 'rename_failed' );
		}

		$this->rename_super_admin( $old, $login );
		// The direct write fires no account hook, so the cached administrator names are
		// dropped here, once the super administrator list names the new login too.
		AdminUserMonitor::forget_named();

		$current = get_current_user_id() === $user_id;
		if ( $current ) {
			$token = wp_get_session_token();
			wp_set_auth_cookie( $user_id, $this->remembered( $user_id, $token ), '', $token );
		}

		$this->issues->delete( $id );
		if ( null !== $this->recount ) {
			$this->recount->recount_run( $issue->scan_run_id );
		}
		Logger::log_info( 'Scanner: renamed an administrator account with a risky username.', array( 'id' => $user_id ) );

		return array(
			'user_login'   => $login,
			'current_user' => $current,
		);
	}

	/**
	 * Whether the session was signed in with "Remember Me": its expiry lies beyond what
	 * a session cookie gets, so the re-issued cookie keeps it persistent.
	 */
	private function remembered( int $user_id, string $token ): bool {
		$session = '' !== $token ? \WP_Session_Tokens::get_instance( $user_id )->get( $token ) : null;
		if ( ! is_array( $session ) || ! isset( $session['expiration'] ) ) {
			return false;
		}

		/** This filter is documented in wp-includes/pluggable.php */
		$session_length = (int) apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user_id, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

		return (int) $session['expiration'] > time() + $session_length;
	}

	/**
	 * The new login, or the reason it cannot be one.
	 *
	 * @return string|\WP_Error
	 */
	private function validate( string $requested ) {
		$requested = trim( $requested );
		$login     = sanitize_user( $requested, true );

		if ( '' === $login || $login !== $requested ) {
			return ApiError::validation( 'invalid_username', __( 'Usernames may contain letters, numbers, spaces and the characters . - _ @', 'durabl' ) );
		}
		if ( mb_strlen( $login ) > self::MAX_LENGTH ) {
			return ApiError::validation( 'invalid_username', __( 'The username can be at most 60 characters long', 'durabl' ) );
		}
		if ( SuspiciousAdminUsersCheck::is_risky_username( $login ) ) {
			return ApiError::validation( 'username_risky', __( 'This username is one brute-force attacks try first. Choose a less predictable one.', 'durabl' ) );
		}

		$illegal = array_map( 'strtolower', (array) apply_filters( 'illegal_user_logins', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		if ( in_array( strtolower( $login ), $illegal, true ) ) {
			return ApiError::validation( 'username_not_allowed', __( 'This username is not allowed', 'durabl' ) );
		}
		if ( false !== username_exists( $login ) ) {
			return ApiError::validation( 'username_exists', __( 'This username is already taken', 'durabl' ) );
		}

		return $login;
	}

	/**
	 * Writes the new login.
	 */
	private function write( \WP_User $user, string $login ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update( $wpdb->users, array( 'user_login' => $login ), array( 'ID' => $user->ID ), array( '%s' ), array( '%d' ) );

		// The cache is keyed by the old login too, so drop it from the object that still
		// carries it.
		clean_user_cache( $user );

		return false !== $updated;
	}

	/**
	 * Keeps a renamed super administrator one: core lists them by login, per network.
	 */
	private function rename_super_admin( string $old, string $login ): void {
		if ( ! is_multisite() ) {
			return;
		}

		$networks = get_networks( array( 'fields' => 'ids' ) );
		foreach ( is_array( $networks ) ? $networks : array() as $network_id ) {
			$admins = get_network_option( (int) $network_id, 'site_admins', array() );
			if ( ! is_array( $admins ) || ! in_array( $old, $admins, true ) ) {
				continue;
			}
			$admins = array_map(
				static function ( $name ) use ( $old, $login ) {
					return $old === $name ? $login : $name;
				},
				$admins
			);
			update_network_option( (int) $network_id, 'site_admins', array_values( array_unique( $admins ) ) );
		}
	}
}
