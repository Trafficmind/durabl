import { http } from './http';

export const getSiteLatency = ( params = {} ) =>
	http.get( '/site-latency', params );
