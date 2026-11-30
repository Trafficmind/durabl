import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { useCspLearningSourceQuery } from '../../../hooks/useSecurityHeadersApi';
import { PAGES_LIMIT, STATUS_ACTIONS, SourceActions } from '../../../learning';

// What the line under the title says: a source at the page limit may have
// been seen on more pages than it keeps.
const REQUESTED = {
	limit: ( directive ) =>
		sprintf(
			/* translators: %s: a CSP directive, e.g. script-src */
			__( 'Requested by %s on 100 or more pages' ),
			directive
		),
	count: ( directive, count ) =>
		sprintf(
			/* translators: 1: a CSP directive, e.g. script-src, 2: how many pages. */
			_n(
				'Requested by %1$s on %2$d page',
				'Requested by %1$s on %2$d pages',
				count
			),
			directive,
			count
		),
};

const loadingText = () => __( 'Loading…' );

const ACTION_LABEL = {
	[ SourceActions.ALLOW ]: () => __( 'Allow' ),
	[ SourceActions.DISMISS ]: () => __( 'Dismiss' ),
};

const ACTION_VARIANT = {
	[ SourceActions.ALLOW ]: 'primary',
	[ SourceActions.DISMISS ]: 'secondary',
};

/**
 * One detected source's screen in the "Detected sources" panel: every page it
 * was reported on, and its actions pinned under them. The back link takes the
 * focus as the screen opens. A source no longer listed (another administrator
 * acted on it, the review was closed) sends the panel back to its list, read
 * again; both actions wait while the CSP form holds an edit.
 *
 * @param {Object}   props
 * @param {number}   props.id        the source's id
 * @param {boolean}  props.dirty     whether the CSP form holds an edit
 * @param {boolean}  props.busy      whether an action is in flight
 * @param {Function} props.onAction  `( action, source )`
 * @param {Function} props.onMissing returns to the list, read again
 */
export const useSourcePagesScreen = ( {
	id,
	dirty,
	busy,
	onAction,
	onMissing,
} ) => {
	const query = useCspLearningSourceQuery( id );
	const backRef = useRef( null );
	const source = query.isError ? undefined : query.data;
	const missing = 404 === query.error?.data?.status;

	useEffect( () => {
		backRef.current?.focus();
	}, [] );

	useEffect( () => {
		if ( missing ) {
			onMissing();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per 404.
	}, [ missing ] );

	const count = source?.page_count ?? 0;

	return {
		backRef,
		source,
		// The box the pages fill; `NoData`'s own text once nothing is left.
		emptyText: query.isLoading ? loadingText() : undefined,
		error: query.isError && ! missing ? query.error : null,
		onRetry: () => query.refetch(),
		requested: source
			? REQUESTED[ count >= PAGES_LIMIT ? 'limit' : 'count' ](
					source.directive,
					count
			  )
			: null,
		actions: source
			? ( STATUS_ACTIONS[ source.status ] ?? [] ).map( ( action ) => ( {
					action,
					label: ACTION_LABEL[ action ](),
					variant: ACTION_VARIANT[ action ],
					disabled: busy || dirty,
					onClick: () => onAction( action, source ),
			  } ) )
			: [],
	};
};
