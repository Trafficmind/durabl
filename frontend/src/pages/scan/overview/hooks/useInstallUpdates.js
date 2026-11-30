import { _n, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';
import {
	useScanUpdateMutation,
	useScanUpdatesPending,
} from '../../hooks/useScanApi';

/**
 * Installing updates from the Scan page — one plugin or theme, a whole area, or
 * WordPress itself. Hands the request to the server's upgraders, follows its
 * redirect when the server needs filesystem credentials first (core's Updates
 * screen asks for them), and reports how many items were updated.
 *
 * `pendingKey` names what is updating — `${ type }:${ item }` for one item, or
 * `${ type }:*` for an area — so each button can show its own busy state. It is
 * read from every install on the page, not only this hook's, so the area button
 * and the row buttons never start a second upgrader beside a running one.
 */
export const useInstallUpdates = () => {
	const mutation = useScanUpdateMutation();
	const toast = useToast();

	const install = ( type, items = [], key = '*' ) =>
		mutation.mutate(
			{ type, items, key },
			{
				onSuccess: ( result ) => {
					if ( result?.needs_credentials && result?.redirect ) {
						window.location.href = result.redirect;
						return;
					}
					const results = result?.results ?? [];
					const updated = results.filter( ( r ) => r.updated ).length;
					const failed = results.length - updated;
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
				},
			}
		);

	const pending = useScanUpdatesPending();
	const pendingKey = pending.length
		? `${ pending[ 0 ]?.type }:${ pending[ 0 ]?.key }`
		: null;

	return { install, pendingKey };
};
