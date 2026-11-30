import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { useTlsStats } from '../../../../hooks/useTlsStats';

const extractVersion = ( name ) => {
	const match = String( name ).match( /(\d+(\.\d+)?)/ );
	return match ? parseFloat( match[ 0 ] ) : null;
};

// Requests that carried no TLS version reached the site over plain HTTP.
const OFF_LABEL = __( 'Off (not secure)' );

const sortByVersion = ( a, b ) => {
	const av = extractVersion( a.name );
	const bv = extractVersion( b.name );
	if ( av === null && bv === null ) {
		return 0;
	}
	if ( av === null ) {
		return -1;
	}
	if ( bv === null ) {
		return 1;
	}
	return av - bv;
};

export const useTlsTrafficAnalytics = () => {
	const { stats, loading, unavailable } = useTlsStats();

	const sortedData = useMemo(
		() =>
			( Array.isArray( stats ) ? [ ...stats ] : [] )
				.sort( sortByVersion )
				.map( ( item ) => ( {
					...item,
					name:
						null === extractVersion( item.name )
							? OFF_LABEL
							: item.name,
					share: Math.max( 0, Number( item.value ) || 0 ),
				} ) ),
		[ stats ]
	);

	const barLabel = sortedData
		.map(
			( item ) =>
				`${ item.name } ${ formatNumberShort( item.total_requests ) }`
		)
		.join( ', ' );

	return {
		unavailable,
		loading,
		hasData: ! loading && sortedData.length > 0,
		sortedData,
		barLabel,
	};
};
