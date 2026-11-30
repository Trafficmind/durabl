export function formatShortCount( n, digits = 1 ) {
	const short = ( value ) => parseFloat( value.toFixed( digits ) );
	if ( n >= 1_000_000_000 ) {
		return short( n / 1_000_000_000 ) + 'B';
	}
	if ( n >= 1_000_000 ) {
		return short( n / 1_000_000 ) + 'M';
	}
	if ( n >= 1_000 ) {
		return short( n / 1_000 ) + 'K';
	}

	return n.toString();
}

// Full integer with locale thousands separators (e.g. 4287 → "4,287"). Unlike
// formatShortCount it never abbreviates — use it where the exact count matters.
export function formatCount( n ) {
	return Number( n || 0 ).toLocaleString();
}

export function formatBytes( bytes ) {
	if ( ! bytes || isNaN( bytes ) ) {
		bytes = 0;
	}

	bytes = parseFloat( bytes );

	const suffixes = [ 'B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB' ];
	const maxSuffixIndex = suffixes.length - 1;

	if ( Math.abs( bytes ) < 1024 ) {
		return `${ bytes } ${ suffixes[ 0 ] }`;
	}

	let suffixIndex = 0;
	let scaledValue = bytes;

	while ( Math.abs( scaledValue ) >= 1024 && suffixIndex < maxSuffixIndex ) {
		suffixIndex++;
		scaledValue /= 1024;
	}

	const formattedValue = scaledValue.toFixed( 2 ).replace( /\.?0+$/, '' );

	return `${ formattedValue } ${ suffixes[ suffixIndex ] }`;
}

export function formatMillisecondsFixed( ms ) {
	if ( ! ms || isNaN( ms ) ) {
		return '0ms';
	}

	const format = ( num, suffix ) =>
		parseFloat( num.toFixed( 2 ) ).toString() + suffix;

	if ( ms >= 3600000 ) {
		return format( ms / 3600000, 'h' );
	}
	if ( ms >= 60000 ) {
		return format( ms / 60000, 'm' );
	}
	if ( ms >= 1000 ) {
		return format( ms / 1000, 's' );
	}

	const formattedMs = parseFloat( ms.toFixed( 2 ) ).toString();
	return `${ formattedMs }ms`;
}

export function formatNumberShort( n ) {
	if ( ! n || isNaN( n ) ) {
		return '0';
	}

	n = parseFloat( n );

	const format = ( num, suffix ) =>
		parseFloat( num.toFixed( 2 ) ).toString() + suffix;

	if ( n >= 1_000_000_000 ) {
		return format( n / 1_000_000_000, 'B' );
	}
	if ( n >= 1_000_000 ) {
		return format( n / 1_000_000, 'M' );
	}
	if ( n >= 1_000 ) {
		return format( n / 1_000, 'K' );
	}
	return parseFloat( n.toFixed( 2 ) ).toString();
}
