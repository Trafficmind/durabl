import { http } from './http';

const R = '/ssl';

// Edge/overview configuration snapshot proxied from the platform domain
// (encryption mode, force-https, TLS versions, sync_ns, pending-cert flag…).
export const getSslSettings = () => http.get( `${ R }/settings` );

// TLS-version distribution over the last 24h. When the domain is connected this
// reflects edge traffic; otherwise local request_logs.
// Returns [{ name, value (percent), total_requests }].
export const getSslTlsStats = () => http.get( `${ R }/tls-stats` );

// ── SSL Health (Qualys SSL Labs, run from this site's server) ───────────────

// The scanned host, the SSL Labs messages, the running assessment and the last
// report. Advances a running assessment server-side, so polling this is what
// moves it forward.
export const getSslLabs = () => http.get( `${ R }/labs` );

// Start a fresh assessment of this site's own host.
export const startSslLabsScan = () => http.post( `${ R }/labs/scan` );

// ── Setting writes (premium-only server-side) ────────────────────────────────
// Each maps 1:1 to a platform /ssl-tls endpoint.

export const updateSslEncryptionMode = ( mode ) =>
	http.put( `${ R }/encryption-mode`, { mode } );

export const updateSslForceHttps = ( enabled ) =>
	http.put( `${ R }/force-https`, { enabled } );

export const updateSslMinimumTlsVersion = ( version ) =>
	http.put( `${ R }/minimum-tls-version`, { version } );

export const updateSslTls13 = ( enabled ) =>
	http.put( `${ R }/tls-1-3`, { enabled } );

export const updateSslAutomaticHttpsRewrites = ( enabled ) =>
	http.put( `${ R }/automatic-https-rewrites`, { enabled } );
