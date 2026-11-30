<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test: does this connected site run under the address it was connected from
 * ({@see InstallationTokenState::issued_here()})? When it does not, the uninstall treats
 * the site as a copy and leaves the Trafficmind connection, the seat and the CDN storage
 * in place ({@see \Durabl\Plugin\Lifecycle\Uninstaller}). That is right for a copy, but a
 * site that really moved would keep them after its plugin is removed, so the mismatch is
 * shown here while the administrator can still act on it.
 *
 * The stored address is never refreshed on its own: a copy authenticates with the
 * original's token just as well, so only a new connect or an administrator may record a
 * new address. For the same reason a site connected before the address was recorded is
 * not backfilled (a copy upgraded first would record its own address). Both
 * `recommended` results link to a native confirmation form in Durabl Settings. Only
 * a confirmed POST records the current address, without a revoke: a disconnect on a copy would revoke the
 * original's token, free its seat, unlink its domain and release its CDN storage.
 *
 * A **direct** test: it reads two options and makes no request. No {@see Scope} gate on
 * the registration, for the reason {@see PrivateStorageHealthCheck} has none: Site Health
 * is a site-admin screen with no Network Admin counterpart.
 */
class ConnectionAddressHealthCheck {

	/** Key of the test in core's `site_status_tests` list. */
	public const TEST = 'durabl_connection_address';

	/** Recovery navigation flag and the POST action that records the confirmed address. */
	public const RECORD_ARG = DURABL_PREFIX . 'record_connection_address';

	/** Explicit declaration that this installation owns the shared connection. */
	public const CONFIRM_FIELD = DURABL_PREFIX . 'confirm_connection_address';

	private const SETTINGS_PATH = 'admin.php?page=durabl-settings';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
		add_action( 'admin_init', array( $this, 'maybe_record_address' ) );
		add_action( 'admin_notices', array( $this, 'render_confirmation' ) );
		add_action( 'network_admin_notices', array( $this, 'render_confirmation' ) );
	}

	/**
	 * Record the current address as the one the token was issued to, on an
	 * administrator's word that this is the connected site and not a copy. Persisted on
	 * `admin_init`, before any output, and redirected away so a refresh cannot repeat it.
	 * The address is network-scoped, so it takes the network capability.
	 */
	public function maybe_record_address(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The dedicated action nonce is checked immediately below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Strict comparisons accept only the exact request method and action flag.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || '1' !== ( $_POST[ self::RECORD_ARG ] ?? null ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		$nonce = $_POST['_wpnonce'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated as a string before sanitization below.
		if ( ! is_string( $nonce ) || '' === $nonce || ! (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), self::RECORD_ARG ) ) {
			wp_die( esc_html__( 'Invalid security token. Reload the page and try again.', 'durabl' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only the exact confirmation value is accepted.
		if ( '1' !== ( $_POST[ self::CONFIRM_FIELD ] ?? null ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( AccessGate::connected() ) {
			InstallationTokenState::store_home_url();
		}

		wp_safe_redirect( Scope::admin_url( Scope::NETWORK, self::SETTINGS_PATH ) );
		exit;
	}

	/** Local recovery entry, available even on WordPress releases without Site Health. */
	public static function recovery_url(): string {
		return Scope::admin_url( Scope::NETWORK, self::SETTINGS_PATH . '&' . self::RECORD_ARG . '=1' );
	}

	/** Native confirmation form: no application bundle or Heartbeat is needed. */
	public function render_confirmation(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Strict flag comparisons select a read-only confirmation form.
		if ( 'durabl-settings' !== ( $_GET['page'] ?? null ) || '1' !== ( $_GET[ self::RECORD_ARG ] ?? null ) || ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) || ! AccessGate::connected() ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<h2><?php esc_html_e( 'Confirm the connection address', 'durabl' ); ?></h2>
			<p><?php esc_html_e( 'If this is a copy or staging site, deactivate Durabl on this copy. Do not confirm its address: confirmation would allow this copy to disconnect or change the original site\'s Trafficmind resources.', 'durabl' ); ?></p>
			<p><?php esc_html_e( 'Confirm only if this is the original connected site or the original site has moved to this address. This records the current address locally and makes no changes to your Trafficmind account.', 'durabl' ); ?></p>
			<form method="post" action="<?php echo esc_url( self::recovery_url() ); ?>">
				<?php wp_nonce_field( self::RECORD_ARG, '_wpnonce', false ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::RECORD_ARG ); ?>" value="1">
				<p><label><input type="checkbox" name="<?php echo esc_attr( self::CONFIRM_FIELD ); ?>" value="1" required> <?php esc_html_e( 'This is the original connected site or the original site has moved here.', 'durabl' ); ?></label></p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Record this connection address', 'durabl' ); ?></button> <a href="<?php echo esc_url( Scope::admin_url( Scope::NETWORK, self::SETTINGS_PATH ) ); ?>"><?php esc_html_e( 'Cancel', 'durabl' ); ?></a></p>
			</form>
		</div>
		<?php
	}

	/**
	 * List the test with core's direct tests.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Durabl connection address', 'durabl' ),
			'test'  => array( $this, 'run' ),
		);

		return $tests;
	}

	/**
	 * The result: `recommended` while the site is connected and either no address is on
	 * record or it runs under another address than the one it was connected from, `good`
	 * otherwise.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function run(): array {
		$badge = array(
			'label' => __( 'Security', 'durabl' ),
			'color' => 'blue',
		);

		if ( ! AccessGate::connected() ) {
			return array(
				'label'       => __( 'Durabl is not connected to Trafficmind', 'durabl' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'This site is not connected to Trafficmind, so removing the plugin here releases no Trafficmind resources', 'durabl' )
				),
				'actions'     => '',
				'test'        => self::TEST,
			);
		}

		if ( ! InstallationTokenState::address_recorded() ) {
			return array(
				'label'       => __( 'The original Trafficmind connection address is not recorded', 'durabl' ),
				'status'      => 'recommended',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%1$s</p><p>%2$s</p><p>%3$s</p>',
					esc_html__( 'Durabl was connected to Trafficmind before it recorded the address of the connected site. Without that address, a copy of this site, for example a staging site, cannot be told apart from this site: removing the plugin from the copy would release the Trafficmind connection, the seat and the CDN storage of this site.', 'durabl' ),
					esc_html__( 'If this is the connected site, record its address. Removing the plugin from a copy made after that leaves the resources of this site in place. If Trafficmind flagged a domain conflict, disconnect the account in Durabl, Settings, once the address is recorded.', 'durabl' ),
					esc_html__( 'If this is a copy, do not record its address, do not disconnect it and do not remove the plugin from it: each of these would take the Trafficmind connection, the seat and the CDN storage away from the original site. Deactivate the plugin on the copy instead. Disconnecting is not needed to tell the two apart: it frees the seat, unlinks the domain and releases the CDN storage.', 'durabl' )
				),
				'actions'     => $this->record_link(),
				'test'        => self::TEST,
			);
		}

		if ( InstallationTokenState::issued_here() ) {
			return array(
				'label'       => __( 'Durabl is connected using this site’s current address', 'durabl' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'This site runs under the same address it was connected to Trafficmind from', 'durabl' )
				),
				'actions'     => '',
				'test'        => self::TEST,
			);
		}

		return array(
			'label'       => __( 'This site address differs from its original Trafficmind connection address', 'durabl' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => sprintf(
				'<p>%1$s</p><p>%2$s</p><p>%3$s</p>',
				esc_html__( 'Durabl was connected to Trafficmind while this site had another address. If this site is a copy of the original, for example a staging site, remove the plugin here when you no longer need it: that leaves the connection, the seat and the CDN storage of the original in place. Do not disconnect the copy and do not record its address: a disconnect would take those resources away from the original, and a recorded address would make removing the plugin here release them.', 'durabl' ),
				esc_html__( 'If the site really moved to this address, record the new address. Until then, removing the plugin will not release its Trafficmind resources, and they stay in your account. If Trafficmind flagged a domain conflict, disconnect the account in Durabl, Settings, once the address is recorded.', 'durabl' ),
				esc_html__( 'Disconnecting is not needed to tell the two apart: it frees the seat, unlinks the domain and releases the CDN storage', 'durabl' )
			),
			'actions'     => $this->record_link(),
			'test'        => self::TEST,
		);
	}

	/**
	 * The link to the confirmation form, shown only to those who may record the address.
	 */
	private function record_link(): string {
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			return '';
		}

		return sprintf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( self::recovery_url() ),
			esc_html__( 'Review the connection address in Durabl Settings', 'durabl' )
		);
	}
}
