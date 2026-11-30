import { useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';
import {
	useScanUpdateMutation,
	useScanUpdatesPending,
} from '../../../../hooks/useScanApi';
import { updatesPlan } from '../installUpdates';

/**
 * An update task's one-click fix: every update of the task's type, through the
 * scanner's own install route. A server that needs filesystem credentials first
 * sends the browser to core's Updates screen, as the Scan page does; a failed
 * request is the mutation's toast. The install is keyed `${ type }:*`, so the
 * Scan page's area buttons show it as busy.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue   the action item, `{ updates: [{ type, items }] }`
 * @param {Function} root0.onClose
 */
export const useInstallUpdatesDialog = ( { issue, onClose } ) => {
	const mutation = useScanUpdateMutation();
	const pending = useScanUpdatesPending();
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const { type, groups, count } = updatesPlan( issue );

	const handleConfirm = async () => {
		setBusy( true );
		let updated = 0;
		let failed = 0;
		try {
			for ( const group of groups ) {
				const result = await mutation.mutateAsync( {
					type: group.type,
					items: group.items,
					key: '*',
				} );
				if ( result?.needs_credentials && result?.redirect ) {
					window.location.href = result.redirect;
					return;
				}
				for ( const item of result?.results ?? [] ) {
					if ( item.updated ) {
						updated += 1;
					} else {
						failed += 1;
					}
				}
			}
		} catch ( e ) {
			// Reported by the mutation's own toast; the counts below say what landed.
		} finally {
			setBusy( false );
		}
		if ( updated > 0 ) {
			toast.success(
				sprintf(
					/* translators: %d: number of items updated */
					_n(
						'%d update installed',
						'%d updates installed',
						updated
					),
					updated
				)
			);
		}
		if ( failed > 0 ) {
			toast.error(
				sprintf(
					/* translators: %d: number of items that could not be updated */
					_n(
						'%d update could not be installed',
						'%d updates could not be installed',
						failed
					),
					failed
				)
			);
		}
		onClose();
	};

	const titles = {
		core: __( 'Update WordPress' ),
		plugin: __( 'Update plugins' ),
		theme: __( 'Update themes' ),
	};
	const bodies = {
		core: __(
			'Install the WordPress update now? The site is in maintenance mode while the files are replaced'
		),
		plugin: sprintf(
			/* translators: %d: number of plugin updates to install */
			_n(
				'Install %d plugin update now? The site is in maintenance mode while the files are replaced',
				'Install %d plugin updates now? The site is in maintenance mode while the files are replaced',
				count
			),
			count
		),
		theme: sprintf(
			/* translators: %d: number of theme updates to install */
			_n(
				'Install %d theme update now? The site is in maintenance mode while the files are replaced',
				'Install %d theme updates now? The site is in maintenance mode while the files are replaced',
				count
			),
			count
		),
	};
	const anyBody = sprintf(
		/* translators: %d: number of updates to install */
		_n(
			'Install %d update now? The site is in maintenance mode while the files are replaced',
			'Install %d updates now? The site is in maintenance mode while the files are replaced',
			count
		),
		count
	);

	return {
		title: titles[ type ] ?? __( 'Install updates' ),
		body: count > 0 ? bodies[ type ] ?? anyBody : null,
		confirmLabel: __( 'Install' ),
		// Another install on the page holds the upgrader until it finishes.
		canConfirm: count > 0 && ( busy || 0 === pending.length ),
		busy,
		handleConfirm,
		handleClose: onClose,
	};
};
