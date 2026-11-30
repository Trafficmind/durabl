<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * "Last login" on the Users screen — the one place the stamp this plugin already keeps
 * is worth showing.
 *
 * It is registered on **both** user lists, a blog's `users.php` and the network's, for
 * the same reason the stamp is user meta: an account is the installation's, so the
 * answer does not change between them. Columns are the only surface — nothing here
 * sorts, because `durabl_last_login` has no row for an account that has not signed
 * in since the plugin was installed, and a meta sort silently drops exactly those.
 *
 * The capability is the screen's own: both lists already demand `list_users`, and this
 * adds no data beyond what the row is about.
 */
class LastLoginColumn {

	private const COLUMN = DURABL_PREFIX . 'last_login';

	public function register(): void {
		// The setting is read inside the callbacks, not here: `register()` runs on
		// `plugins_loaded` for every request, and this option is deliberately outside
		// `NetworkOptionsMigrator::prime_keys()` — reading it here would put one
		// uncached `sitemeta` SELECT on every front-end hit for a column only a user
		// list ever draws.
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'wpmu_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render' ), 10, 3 );
	}

	/**
	 * Append the column to a user list.
	 *
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) || ! GeneralPolicy::last_login_column() ) {
			return $columns;
		}

		$columns[ self::COLUMN ] = __( 'Last login', 'durabl' );

		return $columns;
	}

	/**
	 * One account's cell.
	 *
	 * @param string $output      What another handler already produced.
	 * @param string $column_name The column being rendered.
	 * @param int    $user_id
	 * @return string
	 */
	public function render( $output, $column_name = '', $user_id = 0 ) {
		if ( self::COLUMN !== $column_name || ! is_numeric( $user_id ) || (int) $user_id <= 0 || ! GeneralPolicy::last_login_column() ) {
			return $output;
		}

		$stamp = (int) get_user_meta( (int) $user_id, DURABL_LAST_LOGIN_META_KEY, true );

		if ( $stamp <= 0 ) {
			// Never signed in, or signed in before the plugin was keeping the stamp —
			// two states this cannot tell apart, so it claims neither.
			return '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">'
				. esc_html__( 'No recorded sign-in', 'durabl' ) . '</span>';
		}

		// The stamp is a UTC timestamp; both halves are rendered in the site's own
		// timezone, and the exact instant rides on the title for anyone who needs it.
		return sprintf(
			'<span title="%s">%s</span>',
			esc_attr( (string) Time::date( 'Y-m-d H:i', $stamp ) ),
			esc_html(
				sprintf(
					/* translators: %s: human-readable time difference, e.g. "2 days". */
					__( '%s ago', 'durabl' ),
					human_time_diff( $stamp, time() )
				)
			)
		);
	}
}
