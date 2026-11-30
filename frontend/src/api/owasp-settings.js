import { http } from './http';

const R = '/owasp-settings';

export const getSettings = () => http.get( R );

export const updateSettings = ( data ) => http.post( R, data );
