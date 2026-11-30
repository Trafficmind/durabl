import { useCallback } from '@wordpress/element';

const defaultFormatCell = ( value ) =>
	typeof value === 'string' ? `"${ value.replace( /"/g, '""' ) }"` : value;

export const useCsvDownload = ( {
	headers,
	data,
	accessors,
	fileName = 'report.csv',
	formatCell = defaultFormatCell,
} ) =>
	useCallback( () => {
		if ( ! data?.length || ! headers?.length || ! accessors ) {
			return;
		}

		const csvRows = [
			headers.join( ',' ),
			...data.map( ( item ) =>
				headers
					.map( ( key ) => {
						const accessor = accessors[ key ];
						const value =
							typeof accessor === 'function'
								? accessor( item )
								: '';
						return formatCell( value );
					} )
					.join( ',' )
			),
		].join( '\n' );

		const blob = new Blob( [ csvRows ], {
			type: 'text/csv;charset=utf-8;',
		} );
		const url = URL.createObjectURL( blob );
		const link = document.createElement( 'a' );
		link.href = url;
		link.download = fileName;
		link.click();
		URL.revokeObjectURL( url );
	}, [ headers, data, accessors, fileName, formatCell ] );
