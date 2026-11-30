import { http } from './http';

const R = '/detect-proxy';

export const getDetectProxySettings = () => http.get( `${ R }/settings` );

export const updateDetectProxySettings = ( data ) =>
	http.put( `${ R }/settings`, data );

export const runDetectProxy = () => http.post( R, {} );

// What the Origin Protection manual on Settings → Origin protection renders into its
// nginx/Apache commands: `{ ipv4, ipv6, wordpress_path }`.
export const getOriginProtection = () => http.get( `${ R }/origin-protection` );

// The origin lock switch: `{ enabled, active, inactive_reason, refused,
// plain_http, hosts }`. Switching on is refused, with the reason, unless this very
// request came through the edge.
export const getOriginLock = () => http.get( `${ R }/origin-lock` );

export const updateOriginLock = ( enabled ) =>
	http.put( `${ R }/origin-lock`, { enabled } );
