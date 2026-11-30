import { http } from './http';

const R = '/consent';

export const getConsents = () => http.get( R );

export const updateConsent = ( agreement, granted ) =>
	http.put( `${ R }/${ agreement }`, { granted } );
