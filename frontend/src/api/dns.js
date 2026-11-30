import { http } from './http';

const R = '/dns';

export const getDnsRecords = ( params = {} ) => {
	const {
		_start = 0,
		_end = 10,
		search = '',
		type = '',
		proxy_status: proxyStatus,
	} = params;

	return http.get( `${ R }/records`, {
		_start,
		_end,
		search,
		type,
		proxy_status: normalizeProxyStatusParam( proxyStatus ),
	} );
};

export const addDnsRecord = ( payload ) =>
	http
		.post( `${ R }/records`, payload )
		.then( ( data ) => ( { data, status: 201 } ) );

export const editDnsRecord = ( payload ) => {
	const { id, ...rest } = payload;
	return http
		.put( `${ R }/records/${ encodeURIComponent( id ) }`, rest )
		.then( ( data ) => ( { data, status: 200 } ) );
};

export const deleteDnsRecord = ( { id } = {} ) =>
	http
		.delete( `${ R }/records/${ encodeURIComponent( id ) }` )
		.then( ( data ) => ( { data, status: 200 } ) );

export const bulkDeleteDnsRecords = ( { ids } = {} ) =>
	http
		.post( `${ R }/records/bulk-delete`, {
			ids: Array.isArray( ids ) ? ids : [],
		} )
		.then( ( data ) => ( { data, status: 200 } ) );

export const importDnsRecords = async ( { file, proxyEnabled } = {} ) => {
	if ( ! ( file instanceof Blob ) ) {
		throw new Error( 'importDnsRecords requires a File' );
	}
	const fileBase64 = await fileToBase64( file );
	return http
		.post( `${ R }/records/import`, {
			file_base64: fileBase64,
			file_name: file.name || 'records.txt',
			proxy_enabled: !! proxyEnabled,
		} )
		.then( ( data ) => ( { data, status: 200 } ) );
};

export const exportDnsRecords = () =>
	getDnsRecords( { _start: 0, _end: 10000 } ).then( ( res ) => {
		const records = Array.isArray( res?.data ) ? res.data : [];
		const content = records
			.map(
				( r ) => `${ r.name } ${ r.ttl } IN ${ r.type } ${ r.content }`
			)
			.join( '\n' );
		return { status: 200, data: content, filename: 'dns-records.txt' };
	} );

// `proxy_status` is tri-state in the filter UI (Form.Select with the
// `'true' | 'false' | ''` value vocabulary). Coercion via `!!` is unsafe
// here: the literal string `'false'` is truthy in JS, so `!! 'false' →
// true → 'true'`, which inverts the filter on the wire. Match the value
// explicitly instead so each option (`true` / `false` / unset) maps to the
// right query string.
const normalizeProxyStatusParam = ( value ) => {
	if ( value === true || value === 'true' ) {
		return 'true';
	}
	if ( value === false || value === 'false' ) {
		return 'false';
	}
	return '';
};

// FileReader -> "data:<mime>;base64,<payload>" — strip the data URL prefix
// so the server gets pure base64. Rejects on read failure so the mutation
// surfaces the error to the user.
const fileToBase64 = ( file ) =>
	new Promise( ( resolve, reject ) => {
		const reader = new FileReader();
		reader.onload = () => {
			const result = String( reader.result || '' );
			const comma = result.indexOf( ',' );
			resolve( comma >= 0 ? result.slice( comma + 1 ) : result );
		};
		reader.onerror = () => reject( reader.error );
		reader.readAsDataURL( file );
	} );
