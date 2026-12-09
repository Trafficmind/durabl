// Mirrors the backend's Durabl\Plugin\Access\FeaturesState — the capabilities
// the panel expands an installation's add-ons into. Stable string values shared
// with the panel (contract/plugin-entitlements/entitlements.json, pinned by
// featureKeys.test.js); do not rename without coordinating both sides. An add-on
// key (what was sold) is never a capability and never belongs here: which add-on
// grants a capability comes from the panel's catalog (hooks/useAddonCatalog).
export const FeatureKeys = {
	AI_BOT_DETECTION: 'ai_bot_detection',
	// The audit log copy the platform keeps (ActionLogsShipper); no screen gates on it.
	AUDIT_LOG_HISTORY: 'audit_log_history',
	CACHING: 'caching',
	CDN: 'cdn',
	DOMAIN_BLOCKLIST: 'domain_blocklist',
	DOMAIN_REPUTATION: 'domain_reputation',
	EDGE: 'edge',
	FILE_INSPECTION: 'file_inspection',
	// Tracked performance URLs only; the performance benchmark itself is free.
	PERFORMANCE: 'performance',
	SSL_TLS: 'ssl_tls',
	THREAT_INTEL_DAILY: 'threat_intel_daily',
};
