import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { UnsavedChangesBarView } from 'components/UnsavedChanges';

import { useSettingsDraft } from '../../SettingsDraft';

// The Login Security dialogs' width (Passkeys, 2FA).
const DIALOG_MAX_WIDTH = 422;

// Why requiring a method of your own role needs a second look, per method.
const OWN_ROLE_WARNING = {
	passkeys: __(
		'You are requiring passkeys for your own role. You may lose access if your passkey is unavailable — test signing in from another browser first.'
	),
	twoFactor: __(
		'You are requiring 2FA for your own role. Set up 2FA for your account first, or you may be locked out once the grace period ends.'
	),
};

// Why a changed passkey domain or a removed hostname needs a second look.
const MOVE_WARNING = __(
	'Passkeys already registered stop working on a changed passkey domain or a removed hostname. Changing the domain also turns password sign-in back on for every user who signs in with passkeys only.'
);

// The question's title, by what it asks about. Each string is translated on its
// own and the value chosen afterwards, so the extractor sees every literal.
const CONFIRM_TITLE = {
	ownRole: __( 'Require it for your own role?' ),
	move: __( 'Change where passkeys work?' ),
	both: __( 'Save these changes?' ),
};

const confirmTitleKey = ( { ownRoleMethods, movesPasskeys } ) => {
	if ( ownRoleMethods.length && movesPasskeys ) {
		return 'both';
	}
	return movesPasskeys ? 'move' : 'ownRole';
};

/**
 * The Settings tab's unsaved-changes bar — the shared one, drawn over this
 * tab's own draft: the tab's last element, held at the bottom of the screen
 * while the draft differs from what is stored. A failed save keeps the draft,
 * so the bar stays for a retry. Also the question Save changes asks first when
 * the draft newly requires a sign-in method of a role the signed-in user holds,
 * or changes the passkey domain or removes a hostname while passkeys are on
 * file.
 */
export const SettingsActions = () => {
	const {
		isDirty,
		isValid,
		isSaving,
		handleCancel,
		handleSave,
		saveConfirm,
	} = useSettingsDraft();

	return (
		<>
			{ isDirty && (
				<UnsavedChangesBarView
					saving={ isSaving }
					saveDisabled={ ! isValid }
					onSave={ handleSave }
					onDiscard={ handleCancel }
				/>
			) }
			{ /* Outside the bar, so an open question never unmounts with it. */ }
			<ConfirmModal
				open={ saveConfirm.open }
				size="lg"
				maxWidth={ DIALOG_MAX_WIDTH }
				title={ CONFIRM_TITLE[ confirmTitleKey( saveConfirm ) ] }
				confirmLabel={ __( 'Save changes' ) }
				onConfirm={ saveConfirm.confirm }
				onCancel={ saveConfirm.cancel }
			>
				{ saveConfirm.ownRoleMethods.map( ( method ) => (
					<p key={ method }>{ OWN_ROLE_WARNING[ method ] }</p>
				) ) }
				{ saveConfirm.movesPasskeys && <p>{ MOVE_WARNING }</p> }
			</ConfirmModal>
		</>
	);
};
