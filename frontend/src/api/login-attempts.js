import { http } from './http';

export const getLoginAttempts = ( params ) =>
	http.get( '/login-attempts', params );
