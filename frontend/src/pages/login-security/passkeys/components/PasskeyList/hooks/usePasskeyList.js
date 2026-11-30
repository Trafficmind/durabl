import { useState } from '@wordpress/element';
import { passkeyRegistrationOffered } from 'lib/accountSurface';
import { unavailableReason } from 'lib/webauthn';
import { useManageSettings } from '../../../../hooks/useManageSettings';
import { usePasskeysQuery } from '../../../../hooks/usePasskeysApi';
import {
	addPasskeyAvailability,
	passkeyAccountFrom,
	passkeyDeviceKind,
	passkeyHostNotice,
	passkeyListEmptyKey,
	passkeyUsageLine,
	showsAddPasskey,
	showsManageSettings,
} from '../../../passkeyView';

/**
 * "Your passkeys": the rows to draw, whether Add is offered and open to use — or what
 * stands in its place — and which dialog is showing.
 *
 * One dialog at a time, so one piece of state. Each dialog is mounted only while it
 * is the open one, which is what gives every opening a fresh draft — Rename starts
 * from the current name, Add from an empty field. The browser half of the Add verdict
 * is read on render rather than stored: it depends on the document, which a hook
 * cannot be notified about.
 */
export const usePasskeyList = () => {
	const { data, isLoading, isError } = usePasskeysQuery();
	// { type: 'add' } | { type: 'rename' | 'remove', passkey } | null
	const [ dialog, setDialog ] = useState( null );

	const onManageSettings = useManageSettings();

	const account = passkeyAccountFrom( data, { isLoading, isError } );
	const { blocked } = addPasskeyAvailability( account, unavailableReason() );
	// Read on render, like the browser half: it depends on the page, not on the listing.
	const hostNotice = passkeyHostNotice(
		passkeyRegistrationOffered(),
		window.location.hostname,
		null !== onManageSettings
	);
	const offersAdd = showsAddPasskey( account );

	return {
		rows: account.passkeys.map( ( passkey ) => ( {
			passkey,
			deviceKind: passkeyDeviceKind( passkey.transports ),
			usage: passkeyUsageLine( passkey ),
		} ) ),
		isLoading,
		isError,
		emptyKey: passkeyListEmptyKey( account, isLoading ),
		// The role's own choice, never the read: a withdrawn role keeps the list.
		subtitleKey: account.roleWithdrawn ? 'withdrawn' : 'offered',
		showAdd: offersAdd && '' === hostNotice,
		// What stands in place of "Add passkey" on a host that cannot run a ceremony.
		addNotice: offersAdd ? hostNotice : '',
		addDisabled: blocked,
		onManageSettings: showsManageSettings(
			account,
			null !== onManageSettings
		)
			? onManageSettings
			: null,
		adding: 'add' === dialog?.type,
		renaming: 'rename' === dialog?.type ? dialog.passkey : null,
		removing: 'remove' === dialog?.type ? dialog.passkey : null,
		openAdd: () => setDialog( { type: 'add' } ),
		openRename: ( passkey ) => setDialog( { type: 'rename', passkey } ),
		openRemove: ( passkey ) => setDialog( { type: 'remove', passkey } ),
		closeDialog: () => setDialog( null ),
	};
};
