import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { CloudOffIcon } from 'assets/icons';

import styles from './styles.module.css';

// What disconnecting does to scan reports, keyed by `reportsAfterDisconnect()`.
// A lookup rather than a ternary: Terser folds `c ? __( 'A' ) : __( 'B' )` into
// `__( c ? 'A' : 'B' )` and the extractor then drops both strings.
const REPORT_NOTE = {
	recipients: __(
		'Scan reports will be sent to the recipients configured in Settings → Email notifications'
	),
	noRecipients: __(
		'Scan reports will not be sent until you add recipients in Settings → Email notifications'
	),
};

/**
 * Confirmation for "Disconnect account". The disconnect is
 * `TrafficmindService::revoke()`, and everything it undoes is named here:
 * first it frees this site's subscription seat
 * (`LicenseService::deactivate_license()`, while the token still exists), then
 * it forgets the installation credential and, with it, the domain link and
 * everything hung off that link (`forget_credentials()` →
 * `DomainSettingsService::clear_options()`), and the CDN storage the panel
 * releases on a disconnect (`CdnSettingsService::forget_storage()`).
 * The list is therefore unconditional — it does not depend on the plan. None of
 * it comes back on reconnect: the OAuth exchange mints a credential and nothing
 * else, so the seat has to be activated again like the domain has to be linked.
 *
 * The CDN storage is not deleted: it stays in the account with its files, and
 * since its descriptor is forgotten here, deleting the plugin afterwards no
 * longer deletes it (`Uninstaller` releases the storage only while it is known
 * and the token exists). That is the one point where the readme's FAQ answer
 * "What happens when I delete the plugin?" reads differently after a disconnect,
 * so it is said.
 *
 * Keep the list in step with `revoke()` as a whole, not only
 * `forget_credentials()`: a consequence added there that is not named here is
 * exactly the surprise this dialog exists to prevent.
 *
 * @param root0
 * @param root0.open       whether the dialog is shown.
 * @param root0.busy       true while the disconnect request is in flight.
 * @param root0.reportNote what happens to scan reports (`reportDelivery.js`), or null.
 * @param root0.cancelNote whether to say that disconnecting does not cancel the
 *                         subscription (`cancelNoteApplies()`): only while it is
 *                         live, renews, is the account's own and the card can act.
 * @param root0.onConfirm  runs the disconnect.
 * @param root0.onCancel   closes the dialog.
 */
export const DisconnectAccountModal = ( {
	open,
	busy,
	reportNote = null,
	cancelNote = false,
	onConfirm,
	onCancel,
} ) => (
	<ConfirmModal
		open={ open }
		title={ __( 'Disconnect account?' ) }
		confirmLabel={ __( 'Disconnect account' ) }
		cancelLabel={ __( 'Cancel' ) }
		confirmVariant="danger"
		confirmIcon={ <CloudOffIcon /> }
		busy={ busy }
		onConfirm={ onConfirm }
		onCancel={ onCancel }
	>
		<span>
			{ __(
				'This installation is disconnected from Trafficmind cloud. The following are turned off and are not restored when you reconnect the account:'
			) }
		</span>
		{ /* Spans, not paragraphs: wp-admin sets `p` to 13px, which shrank the
		     two sentences below the 16px list between them. */ }
		<ul className={ styles.consequences }>
			<li>
				{ __(
					"This site's subscription seat — activate the subscription again after you reconnect"
				) }
			</li>
			<li>
				{ __(
					'The domain link — link the domain again in Settings → General'
				) }
			</li>
			<li>{ __( 'CDN delivery and link replacement' ) }</li>
			<li>{ __( 'Caching' ) }</li>
		</ul>
		<span>
			{ __(
				'The CDN storage created for this installation stays in your Trafficmind account with the files uploaded to it. Deleting the plugin while connected deletes that storage; after a disconnect it no longer does.'
			) }
		</span>
		{ cancelNote && (
			<span>
				{ __(
					'Disconnecting does not cancel a subscription: it keeps renewing. To stop the charges, cancel it from the Subscription card in Settings → General before you disconnect. Afterwards it can be canceled only from your Trafficmind account. An account created in Durabl has no password: set one first through Forgot password on the Trafficmind sign-in page.'
				) }
			</span>
		) }
		<span>
			{ __( 'The local Durabl firewall keeps protecting this site.' ) }
		</span>
		{ reportNote && <span>{ REPORT_NOTE[ reportNote ] }</span> }
	</ConfirmModal>
);
