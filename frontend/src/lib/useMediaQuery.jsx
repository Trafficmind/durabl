import { useState, useEffect } from '@wordpress/element';

const breakpoints = {
	xs: '(max-width: 575.98px)',
	sm: '(min-width: 576px)',
	md: '(min-width: 768px)',
	lg: '(min-width: 992px)',
	xl: '(min-width: 1200px)',
	xxl: '(min-width: 1400px)',
};

function useMediaQuery( queryKeyOrCustomQuery ) {
	const getMediaQuery = ( queryInput ) => {
		if ( breakpoints[ queryInput ] ) {
			return breakpoints[ queryInput ];
		}
		return queryInput;
	};

	const mediaQuery = getMediaQuery( queryKeyOrCustomQuery );

	const getMatches = ( mq ) => {
		if ( typeof window !== 'undefined' ) {
			return window.matchMedia( mq ).matches;
		}
		return false;
	};

	const [ matches, setMatches ] = useState( getMatches( mediaQuery ) );

	useEffect( () => {
		const mq = getMediaQuery( queryKeyOrCustomQuery );
		const mediaQueryList = window.matchMedia( mq );
		const listener = ( event ) => setMatches( event.matches );

		if ( mediaQueryList.addEventListener ) {
			mediaQueryList.addEventListener( 'change', listener );
		} else {
			mediaQueryList.addListener( listener );
		}

		setMatches( mediaQueryList.matches );

		return () => {
			if ( mediaQueryList.removeEventListener ) {
				mediaQueryList.removeEventListener( 'change', listener );
			} else {
				mediaQueryList.removeListener( listener );
			}
		};
	}, [ queryKeyOrCustomQuery ] );

	return matches;
}

export default useMediaQuery;
