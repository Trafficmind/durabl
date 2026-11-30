/**
 * Shared identities for premium-preview fixtures (`lib/premiumPreview`), so
 * "the fake site" reads as one consistent installation across pages instead
 * of each fixture inventing its own overlapping-but-different file tree,
 * country set or host list.
 */

// Canonical fake wp-content file tree — referenced by both the CDN Control
// tracked-files table and the CDN Events audit log, so a file shown as synced
// in one is the same file whose upload/update/delete events appear in the
// other, rather than two unrelated invented trees.
export const PREVIEW_WP_CONTENT_FILES = [
	'wp-content/uploads/2026/07/hero-banner.webp',
	'wp-content/uploads/2026/07/product-grid.webp',
	'wp-content/themes/storefront/style.css',
	'wp-content/themes/storefront/assets/app.js',
	'wp-content/plugins/durabl/assets/js/altcha.js',
	'wp-includes/js/jquery/jquery.min.js',
	'wp-content/uploads/2026/06/whitepaper.pdf',
	'wp-content/themes/storefront/fonts/inter.woff2',
	'wp-content/uploads/2026/06/team-photo.jpg',
	'wp-content/plugins/woocommerce/assets/css/woocommerce.css',
];

// Canonical country-code set for country-breakdown fixtures (map/list cards).
export const PREVIEW_COUNTRIES = [
	'US',
	'DE',
	'GB',
	'FR',
	'NL',
	'CA',
	'BR',
	'IN',
	'SG',
	'AU',
];

// Canonical fake-site hostnames — the bound domain plus a handful of
// subdomains, shared by the DNS Queries domain breakdown and the Robots.txt
// availability table so both name the same installation.
export const PREVIEW_HOSTS = [
	'www.example.com',
	'example.com',
	'api.example.com',
	'cdn.example.com',
	'mail.example.com',
	'blog.example.com',
	'shop.example.com',
	'legacy.example.com',
];

// Canonical AI-crawler identities — real names so the crawler table and
// Referral Traffic's operator breakdown resolve real logos instead of an
// unbranded fallback.
export const PREVIEW_CRAWLERS = [
	{ name: 'GPTBot', company: 'OpenAI', category: 'AI Assistant' },
	{ name: 'ClaudeBot', company: 'Anthropic', category: 'AI Assistant' },
	{ name: 'PerplexityBot', company: 'Perplexity', category: 'AI Search' },
	{ name: 'Google-Extended', company: 'Google', category: 'AI Training' },
	{ name: 'meta-externalagent', company: 'Meta', category: 'AI Training' },
	{ name: 'Bytespider', company: 'ByteDance', category: 'AI Training' },
	{ name: 'CCBot', company: 'Common Crawl', category: 'Web Archive' },
	{ name: 'Applebot-Extended', company: 'Apple', category: 'AI Training' },
	// Appended rather than interleaved: Metrics takes the first five, so its
	// sample stays as it was. Twelve in all, because the Dashboard's Crawl
	// Control card lists up to eleven and eight left its lower third empty —
	// all real identities from the backend catalogue
	// (`Tools\UserAgent\UserAgentParser::AI_CRAWLER_SIGNATURES`).
	{ name: 'Amazonbot', company: 'Amazon', category: 'AI Training' },
	{ name: 'OAI-SearchBot', company: 'OpenAI', category: 'AI Search' },
	{ name: 'ChatGPT-User', company: 'OpenAI', category: 'AI Assistant' },
	{ name: 'Bingbot', company: 'Microsoft', category: 'Search Crawler' },
];

// Canonical crawled-path set (all under `PREVIEW_HOSTS[0]`) — shared by Crawl
// Control's Most Crawled Paths table and Metrics' Referral Traffic
// destinations breakdown.
export const PREVIEW_PATHS = [
	'/blog/getting-started',
	'/docs/api',
	'/pricing',
	'/blog/changelog',
	'/about',
	'/docs/webhooks',
	'/blog/release-notes',
	'/contact',
	'/docs/auth',
	'/careers',
];
