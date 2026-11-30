import { http } from './http';

const R = '/rate-limits';

export const getRateLimitRules = ( params = {} ) => http.get( R, params );

export const createRateLimitRule = ( data ) => http.post( R, data );

export const updateRateLimitRule = ( id, data ) =>
	http.put( `${ R }/${ id }`, data );

export const deleteRateLimitRule = ( id ) => http.delete( `${ R }/${ id }` );

export const toggleRateLimitRule = ( id, enabled ) =>
	http.post( `${ R }/${ id }/toggle`, { enabled } );

export const getRateLimitRulesStats = () => http.get( `${ R }/stats` );
