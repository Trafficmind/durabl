<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubscriptionStanding;
use Durabl\Plugin\Access\SubscriptionState;

defined( 'ABSPATH' ) || exit;

/**
 * On Plugins, while the subscription this site uses keeps renewing: a line under
 * Durabl's row, and a confirmation on its Deactivate link, both saying that
 * removing the plugin does not cancel it and where to cancel it first.
 *
 * WordPress offers Delete only on a deactivated plugin's row, and a deactivated
 * plugin runs no code, so nothing of Durabl's can be shown at the moment of the
 * delete. The warning is therefore worded for the steps where it is seen — the
 * active row ("Before you deactivate and delete Durabl…") and the Deactivate click.
 * A deactivation that skips both (a bulk action, WP-CLI) is not reached; the
 * readme's FAQ answer "What happens when I delete the plugin?" says the same.
 *
 * Said only while it is true and the customer can act on it: the subscription is
 * live (the local snapshot, {@see SubscriptionState}), its end is not already
 * scheduled and it is not another account's key — a partner pays that one, and
 * this site has no Cancel for it ({@see SubscriptionStanding}). Shown to whoever may
 * manage the network, where the network is managed. No request: every read is a
 * local option.
 *
 * Not on what may be a copy of the connected site (a staging clone,
 * {@see InstallationTokenState::ownership_unproven()}): the card offers no Cancel
 * there, removing a copy never touches the subscription, and the warning would
 * invite whoever deletes a copy to cancel the original site's subscription.
 *
 * While the panel rejects the token the Subscription card has no Cancel (it needs a
 * usable connection), so the warning then says to reconnect first, links to the
 * activation banner (`#connection`), and names the Trafficmind account as the
 * other place to cancel.
 */
class SubscriptionDeletionNotice {

	/** Settings → General, where the Subscription card cancels it. */
	private const SETTINGS_PATH = 'admin.php?page=durabl-settings';

	/** Settings → General's activation banner, where a rejected token is reconnected. */
	private const RECONNECT_PATH = self::SETTINGS_PATH . '#connection';

	public function register(): void {
		add_action( 'after_plugin_row_' . DURABL_PLUGIN_BASENAME, array( $this, 'render' ) );
		// One of the two fires per screen: the single-site admin's Plugins or the network admin's.
		add_filter( 'plugin_action_links_' . DURABL_PLUGIN_BASENAME, array( $this, 'confirm_deactivation' ) );
		add_filter( 'network_admin_plugin_action_links_' . DURABL_PLUGIN_BASENAME, array( $this, 'confirm_deactivation' ) );
	}

	public function render(): void {
		if ( ! self::warns() ) {
			return;
		}

		$reconnect = InstallationTokenState::reconnect_required();

		printf(
			'<tr class="plugin-update-tr active"><td colspan="%1$d" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>%2$s <a href="%3$s">%4$s</a></p></div></td></tr>',
			absint( self::column_count() ),
			$reconnect
				? esc_html__( 'Before you deactivate and delete Durabl: removing the plugin does not cancel the Trafficmind subscription this site uses, and it keeps renewing until it is canceled. Reconnect your Trafficmind account in Durabl → Settings → General first, then cancel it from the Subscription card there, or cancel it in your Trafficmind account.', 'durabl' )
				: esc_html__( 'Before you deactivate and delete Durabl: removing the plugin does not cancel the Trafficmind subscription this site uses, and it keeps renewing until it is canceled. Cancel it first from the Subscription card in Durabl → Settings → General.', 'durabl' ),
			esc_url( Scope::admin_url( Scope::NETWORK, $reconnect ? self::RECONNECT_PATH : self::SETTINGS_PATH ) ),
			$reconnect ? esc_html__( 'Reconnect account', 'durabl' ) : esc_html__( 'Open Settings', 'durabl' )
		);
	}

	/**
	 * Ask before the Deactivate link goes on, while the warning applies: the step
	 * before Delete is the last one where Durabl can still say it.
	 *
	 * @param mixed $actions The row's action links, keyed by action.
	 * @return mixed The links, Deactivate asking first.
	 */
	public function confirm_deactivation( $actions ) {
		if ( ! is_array( $actions ) || ! isset( $actions['deactivate'] ) || ! is_string( $actions['deactivate'] ) || ! self::warns() ) {
			return $actions;
		}

		$question = InstallationTokenState::reconnect_required()
			? __( 'Deactivating or deleting Durabl does not cancel the Trafficmind subscription this site uses: it keeps renewing until it is canceled. Reconnect your Trafficmind account in Durabl → Settings → General first and cancel it from the Subscription card there, or cancel it in your Trafficmind account. Deactivate anyway?', 'durabl' )
			: __( 'Deactivating or deleting Durabl does not cancel the Trafficmind subscription this site uses: it keeps renewing until it is canceled from the Subscription card in Durabl → Settings → General. Deactivate anyway?', 'durabl' );
		// Every quote, `&`, `<` and `>` as a \u escape: `esc_attr()` leaves an entity a
		// translation carries as it is (`&quot;`), and the browser decodes it before the
		// handler runs, so none may reach the attribute.
		$json = wp_json_encode( $question, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$link = $actions['deactivate'];

		if ( ! is_string( $json ) || 1 !== preg_match( '/^<a\s/i', $link ) ) {
			return $actions;
		}

		// Spliced, not a regex replacement: `$0` or a backslash in the text stays as typed.
		$actions['deactivate'] = '<a onclick="' . esc_attr( 'return window.confirm(' . $json . ');' ) . '" ' . substr( $link, 3 );

		return $actions;
	}

	/** Whether the subscription keeps renewing and this site can cancel it. */
	private static function warns(): bool {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return false;
		}

		$subscription = SubscriptionState::subscription();

		return null !== $subscription
			&& true === $subscription['is_live']
			&& ! InstallationTokenState::ownership_unproven()
			&& ! SubscriptionStanding::cancel_scheduled()
			&& ! SubscriptionStanding::held_by_another_account();
	}

	/**
	 * The columns of the Plugins table, as core's own update row reads them
	 * (`wp_plugin_update_row()`): three without the auto-updates column, four with
	 * it. `colspanchange` lets core's script follow a column the screen options hide.
	 */
	private static function column_count(): int {
		$list_table = $GLOBALS['wp_list_table'] ?? null;

		return is_object( $list_table ) && method_exists( $list_table, 'get_column_count' )
			? max( 1, (int) $list_table->get_column_count() )
			: 3;
	}
}
