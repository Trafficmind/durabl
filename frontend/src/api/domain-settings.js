import { http } from './http';

const R = '/domain-settings';

export const getDomainSettings = () => http.get( R );

export const updateDomainSettings = ( data ) => http.post( R, data );

export const unlinkDomainSettings = () => http.delete( R );

export const refreshDomainAssignment = () => http.post( `${ R }/assignment` );

export const getCacheState = () => http.get( `${ R }/cache` );

export const setCacheEnabled = ( enabled ) =>
	http.put( `${ R }/cache`, { enabled: !! enabled } );
