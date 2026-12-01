import {
	useMutation,
	useMutationState,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import { getHardening, updateHardening } from '@api';
import { queryKeys } from 'lib/queryKeys';

// Every hardening write: the switches on Settings → Site hardening.
const MUTATION_KEY = [ 'settings', 'hardening', 'update' ];

/**
 * The site hardening switches, `{ [key]: boolean }`, read by Site hardening
 * and the setup drawer.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled=true] whether to read it
 */
export const useHardeningQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.settingsHardening(),
		queryFn: getHardening,
		enabled,
	} );

/**
 * Flip switches — variables `{ [key]: boolean }`, the ones that changed. Quiet
 * on success like every switch; the switch moves at once and a refusal puts it
 * back (and is reported by the shared error toast).
 *
 * The writes run one at a time (`scope`): each is a partial update the server
 * merges into what it has stored, so two in flight could land in either order.
 * A refusal restores only the switches it named, and an answer keeps the
 * switches a write still queued has already moved, so one write never undoes
 * another. No hardening switch is a Getting started flag of `GET /settings/setup`,
 * hence `meta.setupStatus`.
 */
export const useUpdateHardeningMutation = () => {
	const qc = useQueryClient();
	const key = queryKeys.settingsHardening();

	// The changes the other writes still pending have already shown.
	const pendingElsewhere = ( changes ) =>
		qc
			.getMutationCache()
			.findAll( { mutationKey: MUTATION_KEY, status: 'pending' } )
			.filter( ( item ) => item.state.variables !== changes )
			.reduce(
				( merged, item ) => ( { ...merged, ...item.state.variables } ),
				{}
			);

	return useMutation( {
		mutationKey: MUTATION_KEY,
		scope: { id: MUTATION_KEY.join( '/' ) },
		mutationFn: updateHardening,
		meta: { setupStatus: true },
		onMutate: async ( changes ) => {
			await qc.cancelQueries( { queryKey: key } );
			const previous = qc.getQueryData( key );
			qc.setQueryData( key, ( prev ) => ( { ...prev, ...changes } ) );
			return { previous };
		},
		onError: ( _error, changes, context ) => {
			const previous = context?.previous;
			if ( ! previous ) {
				qc.invalidateQueries( { queryKey: key } );
				return;
			}
			qc.setQueryData( key, ( current ) => ( {
				...current,
				...Object.fromEntries(
					Object.keys( changes ).map( ( name ) => [
						name,
						previous[ name ],
					] )
				),
			} ) );
		},
		onSuccess: ( data, changes ) =>
			qc.setQueryData( key, { ...data, ...pendingElsewhere( changes ) } ),
	} );
};

/**
 * The switches a hardening write is still saving, from any screen.
 *
 * @return {Set<string>} switch keys
 */
export const usePendingHardeningSwitches = () => {
	const pending = useMutationState( {
		filters: { mutationKey: MUTATION_KEY, status: 'pending' },
		select: ( mutation ) => mutation.state.variables,
	} );

	return new Set(
		pending.flatMap( ( changes ) => Object.keys( changes ?? {} ) )
	);
};
