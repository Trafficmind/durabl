import { http } from './http';

const R = '/custom-rules';

export const getCustomRules = ( params = {} ) => http.get( R, params );

export const createCustomRule = ( data ) => http.post( R, data );

export const updateCustomRule = ( id, data ) =>
	http.put( `${ R }/${ id }`, data );

export const deleteCustomRule = ( id ) => http.delete( `${ R }/${ id }` );

export const toggleCustomRule = ( id, enabled ) =>
	http.post( `${ R }/${ id }/toggle`, { enabled } );

export const getCustomRulesStats = ( hours = 24 ) =>
	http.get( `${ R }/stats`, { hours } );
