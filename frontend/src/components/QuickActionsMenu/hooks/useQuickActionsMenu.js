import { useState } from '@wordpress/element';
import { useToast } from 'components/Toast';
import { errorMessage } from 'lib/apiError';
import { __, _n, sprintf } from 'lib/i18n';
import { canManageNetwork, canManageSite } from 'lib/networkScope';
import { QUICK_ACTIONS, QuickActionKinds } from '../quickActions';
import {
	isRefusedRun,
	useDownloadDiagnosticsMutation,
	useQuickActionRolesQuery,
	useRunQuickActionMutation,
} from './useQuickActionsApi';
import { saveJson } from '../saveJson';

const { adminUrls = {} } = window.durabl ?? {};

const count = ( value ) =>
	Array.isArray( value ) ? value.length : value ?? 0;

// What a finished run reports, one whole sentence per action.
const doneText = ( key, report ) => {
	const texts = {
		log_out_everyone: sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'%d account signed out',
				'%d accounts signed out',
				count( report.signed_out )
			),
			count( report.signed_out )
		),
		reset_passwords: sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'%d account must set a new password',
				'%d accounts must set a new password',
				count( report.reset )
			),
			count( report.reset )
		),
		reinstall_plugins: sprintf(
			/* translators: %d: number of plugins. */
			_n(
				'%d plugin reinstalled',
				'%d plugins reinstalled',
				count( report.reinstalled )
			),
			count( report.reinstalled )
		),
		reinstall_core: sprintf(
			/* translators: %s: WordPress version. */
			__( 'WordPress %s reinstalled' ),
			report.version ?? ''
		),
		run_scan: __( 'Security scan started' ),
		purge_edge_cache: __( 'Edge cache purged' ),
	};

	return texts[ key ];
};

// What else a run did, and what it did not finish: emails queued or not, plugins left
// alone or not replaced.
const doneDescription = ( report ) => {
	const lines = [];
	if ( report.passkeys_removed > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of passkeys. */
				_n(
					'%d passkey removed.',
					'%d passkeys removed.',
					report.passkeys_removed
				),
				report.passkeys_removed
			)
		);
	}
	if ( report.app_passwords_removed > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of application passwords. */
				_n(
					'%d application password removed.',
					'%d application passwords removed.',
					report.app_passwords_removed
				),
				report.app_passwords_removed
			)
		);
	}
	if ( report.api_keys_removed > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of WooCommerce REST API keys. */
				_n(
					'%d WooCommerce API key removed.',
					'%d WooCommerce API keys removed.',
					report.api_keys_removed
				),
				report.api_keys_removed
			)
		);
	}
	if ( report.credentials_failed > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'%d account could not be fully reset. Check its passkeys and application passwords.',
					'%d accounts could not be fully reset. Check their passkeys and application passwords.',
					report.credentials_failed
				),
				report.credentials_failed
			)
		);
	}
	if ( report.api_keys_failed ) {
		lines.push(
			__(
				'WooCommerce API keys could not be removed on every site. Remove them under WooCommerce → Settings → Advanced → REST API.'
			)
		);
	}
	if ( report.queued > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of emails. */
				_n(
					'%d email with the link is being sent.',
					'%d emails with the link are being sent.',
					report.queued
				),
				report.queued
			)
		);
	}
	if ( report.queue_failed > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of emails. */
				_n(
					'%d email with the link could not be queued.',
					'%d emails with the link could not be queued.',
					report.queue_failed
				),
				report.queue_failed
			)
		);
	}
	if ( report.skipped?.length ) {
		lines.push(
			sprintf(
				/* translators: %s: comma-separated plugin names. */
				__( 'Skipped: %s' ),
				report.skipped.map( ( p ) => p.name ).join( ', ' )
			)
		);
	}
	if ( report.failed?.length ) {
		lines.push(
			sprintf(
				/* translators: %s: comma-separated plugin names. */
				__( 'Failed: %s' ),
				report.failed.map( ( p ) => p.name ).join( ', ' )
			)
		);
	}

	return lines.length ? lines.join( ' ' ) : undefined;
};

/**
 * The Quick actions menu: which of the given actions this screen offers, the
 * confirmation a `run` action waits on, and the run itself. Every action acts on
 * the whole installation, so only a screen that manages it gets the menu.
 *
 * @param {string[]} keys The page's actions, in menu order.
 */
export const useQuickActionsMenu = ( keys ) => {
	const [ pending, setPending ] = useState( null );
	const run = useRunQuickActionMutation();
	const download = useDownloadDiagnosticsMutation();

	// Reset passwords: the roles it covers (`null` until changed = every one) and the email.
	const [ chosenRoles, setChosenRoles ] = useState( null );
	const [ notify, setNotify ] = useState( true );
	const resetting = 'reset_passwords' === pending;
	const rolesQuery = useQuickActionRolesQuery( resetting );
	const roleChoices = rolesQuery.data ?? [];
	const selectedRoles =
		chosenRoles ?? roleChoices.map( ( { role } ) => role );

	const toggleRole = ( role ) =>
		setChosenRoles(
			selectedRoles.includes( role )
				? selectedRoles.filter( ( r ) => r !== role )
				: [ ...selectedRoles, role ]
		);
	const toast = useToast();

	const visible = canManageNetwork() && canManageSite();
	const actions = keys
		.filter( ( key ) => QUICK_ACTIONS[ key ] )
		.map( ( key ) => ( {
			key,
			...QUICK_ACTIONS[ key ],
			soon: QuickActionKinds.SOON === QUICK_ACTIONS[ key ].kind,
		} ) );

	const handleAction = ( key ) => {
		const action = QUICK_ACTIONS[ key ];
		if ( QuickActionKinds.LINK === action?.kind ) {
			const url = adminUrls[ action.urlKey ];
			if ( url ) {
				window.location.assign( url );
			}
			return;
		}
		if (
			QuickActionKinds.RUN === action?.kind ||
			QuickActionKinds.DOWNLOAD === action?.kind
		) {
			setChosenRoles( null );
			setNotify( true );
			setPending( key );
		}
	};

	const handleCancel = () => {
		if ( ! run.isPending && ! download.isPending ) {
			setPending( null );
		}
	};

	const handleConfirm = () => {
		const key = pending;
		if ( QuickActionKinds.DOWNLOAD === QUICK_ACTIONS[ key ]?.kind ) {
			download.mutate( undefined, {
				onSuccess: ( report ) => {
					saveJson( report, 'durabl-diagnostics' );
					toast.success( __( 'Diagnostics downloaded' ) );
				},
				onSettled: () => setPending( null ),
			} );
			return;
		}
		run.mutate(
			{
				key,
				args: resetting ? { roles: selectedRoles, notify } : {},
			},
			{
				onSuccess: ( entry ) => {
					const report = entry?.report ?? {};
					// A partial run is not a success: something in it needs the admin's eye.
					const show =
						'partial' === entry?.status
							? toast.warning
							: toast.success;
					show( doneText( key, report ), {
						description: doneDescription( report ),
					} );
				},
				// Nothing went wrong: the site said why it will not run this now.
				onError: ( error ) => {
					if ( isRefusedRun( error ) ) {
						toast.warning( errorMessage( error ) );
					}
				},
				onSettled: () => setPending( null ),
			}
		);
	};

	return {
		visible: visible && actions.length > 0,
		actions,
		pendingAction: pending,
		// Only an action that takes something away gets a red confirmation.
		pendingIsDestructive: !! QUICK_ACTIONS[ pending ]?.destructive,
		running: run.isPending || download.isPending,
		// An empty role list would mean every role to the server, so it is not sent.
		confirmDisabled:
			resetting && ( ! rolesQuery.isSuccess || ! selectedRoles.length ),
		resetOptions: resetting
			? {
					choices: roleChoices,
					selected: selectedRoles,
					loading: rolesQuery.isLoading,
					unavailable: rolesQuery.isError,
					notify,
					toggleRole,
					toggleNotify: () => setNotify( ( value ) => ! value ),
			  }
			: null,
		handleAction,
		handleCancel,
		handleConfirm,
	};
};
