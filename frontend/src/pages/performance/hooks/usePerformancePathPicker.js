import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { firstFoundPath } from '../pathSearch';
import { usePerformancePaths } from './usePerformancePaths';
export const usePerformancePathPicker = ( allowed = true ) => {
	const [ search, setSearch ] = useState( '' );
	const [ path, setPath ] = useState( '' );
	const { paths, isFetching: isFetchingPaths } = usePerformancePaths(
		search,
		allowed
	);
	const homeLabel = __( 'Home page (/)' );
	const options = useMemo(
		() => [
			{ value: '', label: homeLabel },
			...paths
				.filter( ( item ) => item.path !== '/' )
				.map( ( item ) => ( { value: item.path, label: item.path } ) ),
		],
		[ paths, homeLabel ]
	);
	return {
		path,
		search,
		options,
		selectedOption: options.find( ( option ) => option.value === path ) || {
			value: path,
			label: path,
		},
		isFetchingPaths,
		setSearch,
		handlePathChange: ( option ) => setPath( option?.value ?? '' ),
		// Enter in the search chooses the first path found (`firstFoundPath`),
		// never the form the picker sits in (Run test, Add URL), which would
		// send the path chosen before.
		handleSearchKeyDown: ( event, close ) => {
			if ( 'Enter' !== event.key ) {
				return;
			}
			event.preventDefault();
			const option = firstFoundPath( {
				typed: event.target.value,
				search,
				fetching: isFetchingPaths,
				options,
			} );
			if ( option ) {
				setPath( option.value );
				close();
			}
		},
		resetPath: () => setPath( '' ),
	};
};
