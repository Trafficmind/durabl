import { useEffect, useRef } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __ } from 'lib/i18n';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { queryKeys } from 'lib/queryKeys';

/**
 * The line `AnalyticsSourceNote` renders for the current report source, or
 * `null` when the source is not one the note describes. The local source has
 * a line only where the caller asks for it (`withLocal`); `'partial'` keeps
 * only its warning that the log skips ordinary requests.
 *
 * The edge source has no line: the page header says nothing about it. Each
 * sentence is its own `__()`, picked from a table rather than by a ternary, so
 * the extractor keeps every one of them.
 *
 * Also refetches the report caches when the source flips: their keys carry no
 * source, so a switch would leave the old source's series under the new label.
 * Only on a change — every screen mounts the note, so invalidating on first
 * render would refetch every report twice per page load.
 *
 * @param {boolean|string} withLocal whether the local source gets its line,
 *                                   or `'partial'` for its warning alone
 * @return {?string} the note's text
 */
export const useAnalyticsSourceNote = ( withLocal = false ) => {
	const { data } = useInstallationStatusQuery();
	const source = data?.analytics_source;
	const queryClient = useQueryClient();
	const previous = useRef( source );

	useEffect( () => {
		if ( previous.current === source ) {
			return;
		}
		previous.current = source;
		const [ statusKey ] = queryKeys.installationStatus();
		queryClient.invalidateQueries( {
			predicate: ( query ) => query.queryKey[ 0 ] !== statusKey,
		} );
	}, [ source, queryClient ] );

	const text = {
		localPartial: __(
			'Measured using security events only. Total traffic shares and visitor counts are unavailable. Set Live Traffic to log all traffic to view them.'
		),
		local: __(
			'Measured on this site — traffic served by the edge is not counted.'
		),
	};

	if ( 'local' === source ) {
		if ( ! withLocal ) {
			return null;
		}
		if ( data?.totals_partial ) {
			return text.localPartial;
		}
		return 'partial' === withLocal ? null : text.local;
	}

	return null;
};
