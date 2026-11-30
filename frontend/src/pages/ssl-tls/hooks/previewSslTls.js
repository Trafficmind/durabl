// The locked page's sample, as the design draws it (Figma 10686:233205). Shown
// under the upsell only, never as this site's state. The SSL Labs cards have
// none: they are free, stay outside the lock and always show this site's own
// report, or empty values before its first check.

// The header's "Always use HTTPS" sits outside the upsell, so it stays off.
export const PREVIEW_SSL_SETTINGS = {
	encryption_mode: 'full',
	force_https: false,
	minimum_tls_version: 'TLSv1.0',
	use_tls_v1_3: true,
	automatic_https_rewrites: true,
	is_ssl_certificate_pending: false,
	sync_ns: true,
};
