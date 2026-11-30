import { useCallback, useState } from '@wordpress/element';
import {
	usePasskeysQuery,
	useSetPasswordAuthMutation,
} from '../../../../hooks/usePasskeysApi';
import { passkeyAccountFrom } from '../../../passkeyView';

/**
 * "Sign-in preference": whether this account still accepts its password.
 *
 * A click on a card only picks; Continue applies the pick. The pick is local
 * state over the stored answer (`null` while it is the stored one), so a refetch
 * never overwrites it and an applied pick falls back to whatever the server now
 * holds.
 *
 * Turning the password *off* is the one direction worth a confirmation, and it is
 * the losing-the-device case it is about: the guard that keeps this from being a
 * lock with no key only covers a credential that was removed, not one still on file
 * with its authenticator gone. Turning it back on needs none — that is the safe
 * direction, and it is also the recovery. Cancelling the confirmation drops the
 * pick, so the cards show the stored answer again.
 */
export const useSignInMethodCard = () => {
	const { data, isLoading, isError } = usePasskeysQuery();
	const setPasswordAuth = useSetPasswordAuthMutation();
	// The option picked and not applied yet; null while it is the stored one.
	const [ picked, setPicked ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );

	const { passwordAuth } = passkeyAccountFrom( data, { isLoading, isError } );
	const selected = null === picked ? passwordAuth : picked;
	const changed = selected !== passwordAuth;
	const busy = setPasswordAuth.isPending;

	const apply = useCallback(
		async ( enabled ) => {
			try {
				await setPasswordAuth.mutateAsync( enabled );
				setPicked( null );
			} catch {
				// Reported by the shared mutation toast; the pick stays to retry.
			}
		},
		[ setPasswordAuth ]
	);

	const handleContinue = useCallback( () => {
		// Nothing to apply, or already applying.
		if ( ! changed || busy ) {
			return;
		}

		if ( ! selected ) {
			setConfirming( true );
			return;
		}

		apply( true );
	}, [ changed, busy, selected, apply ] );

	const confirmPasskeysOnly = useCallback( async () => {
		await apply( false );
		setConfirming( false );
	}, [ apply ] );

	return {
		selected,
		changed,
		busy,
		// Re-picking the stored answer is not a change: it drops the pick.
		handleSelect: ( enabled ) =>
			setPicked( enabled === passwordAuth ? null : enabled ),
		handleContinue,
		confirming,
		confirmPasskeysOnly,
		cancelPasskeysOnly: () => {
			setConfirming( false );
			setPicked( null );
		},
	};
};
