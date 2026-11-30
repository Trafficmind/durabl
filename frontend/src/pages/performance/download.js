// Reports contain page-derived content and scripts. Save them as files only.
export const savePerformanceFile = ( content, filename, type ) => {
	const url = URL.createObjectURL( new Blob( [ content ], { type } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	try {
		link.click();
	} finally {
		link.remove();
		// Leave the browser time to begin reading the download before releasing it.
		setTimeout( () => URL.revokeObjectURL( url ), 1000 );
	}
};
