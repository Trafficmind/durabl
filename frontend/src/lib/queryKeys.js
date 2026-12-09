/**
 * Centralized query key factories.
 *
 * Each key is a tuple so invalidation can target any level:
 *   queryClient.invalidateQueries({ queryKey: ['customRules'] })
 *   → invalidates ALL customRules queries regardless of filters/page.
 */
export const queryKeys = {
	// ── Traffic analytics ─────────────────────────────────────────────────
	traffic: ( params ) => [ 'traffic', params ],
	volumeOverTime: ( params ) => [ 'volumeOverTime', params ],
	volumeBySource: ( params ) => [ 'volumeBySource', params ],
	volumeByCountry: ( params ) => [ 'volumeByCountry', params ],
	siteLatency: ( params ) => [ 'siteLatency', params ],
	requestsOverTime: ( params ) => [ 'requestsOverTime', params ],
	uniqueUsersOverTime: ( params ) => [ 'uniqueUsersOverTime', params ],
	uniqueUsersTotal: ( params ) => [ 'uniqueUsersTotal', params ],
	responseSizeOverTime: ( params ) => [ 'responseSizeOverTime', params ],
	trafficOnline: ( params ) => [ 'trafficOnline', params ],

	// ── Security / threats ────────────────────────────────────────────────
	securityTraffic: ( params ) => [ 'securityTraffic', params ],
	attackAnalytics: ( params ) => [ 'attackAnalytics', params ],
	threatTypes: ( params ) => [ 'threatTypes', params ],
	threatsByCountry: ( params ) => [ 'threatsByCountry', params ],
	threatsByBrowser: ( params ) => [ 'threatsByBrowser', params ],
	threatsTop: ( params ) => [ 'threatsTop', params ],
	eventsStatistics: ( params ) => [ 'eventsStatistics', params ],

	// ── Visitor analytics ─────────────────────────────────────────────────
	metricStatus: () => [ 'metricStatus' ],
	totalPageStats: ( params ) => [ 'totalPageStats', params ],
	webStatReferer: ( params ) => [ 'webStatReferer', params ],
	webStatHost: ( params ) => [ 'webStatHost', params ],
	webStatCountry: ( params ) => [ 'webStatCountry', params ],
	webStatPath: ( params ) => [ 'webStatPath', params ],
	webStatBrowser: ( params ) => [ 'webStatBrowser', params ],
	webStatOS: ( params ) => [ 'webStatOS', params ],
	webStatDeviceType: ( params ) => [ 'webStatDeviceType', params ],
	webStatistics: ( params ) => [ 'webStatistics', params ],
	webStatisticsWithPageLoad: ( params ) => [
		'webStatisticsWithPageLoad',
		params,
	],
	webStatMapCountry: ( params ) => [ 'webStatMapCountry', params ],
	loadTimeByCountry: ( params ) => [ 'loadTimeByCountry', params ],
	uniqueCountriesIPs: ( params ) => [ 'uniqueCountriesIPs', params ],
	inpValues: ( params ) => [ 'inpValues', params ],
	clsValues: ( params ) => [ 'clsValues', params ],
	lcpPercentiles: ( params ) => [ 'lcpPercentiles', params ],
	lcpElements: ( params ) => [ 'lcpElements', params ],

	// ── OWASP ─────────────────────────────────────────────────────────────
	owaspSettings: () => [ 'owaspSettings' ],
	owaspGroups: () => [ 'owaspGroups' ],
	owaspRules: ( params ) => [ 'owaspRules', params ],
	owaspRulesAll: () => [ 'owaspRules' ],

	// ── Custom rules ──────────────────────────────────────────────────────
	customRules: ( params ) => [ 'customRules', params ],
	customRulesAll: () => [ 'customRules' ],
	customRuleStats: () => [ 'customRuleStats' ],

	// ── Rate limits ───────────────────────────────────────────────────────
	rateLimits: ( params ) => [ 'rateLimits', params ],
	rateLimitsAll: () => [ 'rateLimits' ],
	rateLimitStats: () => [ 'rateLimitStats' ],
	loginAttempts: ( params ) => [ 'loginAttempts', params ],
	loginSessionsAll: () => [ 'loginSessions' ],
	loginSessions: ( params ) => [ 'loginSessions', params ],

	// ── WAF access rules ──────────────────────────────────────────────────
	wafAccessRules: ( params ) => [ 'wafAccessRules', params ],
	wafAccessRulesAll: () => [ 'wafAccessRules' ],
	lastRuleActions: ( ruleId ) => [ 'lastRuleActions', ruleId ],
	lastRuleActionsAll: () => [ 'lastRuleActions' ],
	firewallStatus: () => [ 'firewallStatus' ],
	onboarding: () => [ 'onboarding' ],
	securityTasks: () => [ 'securityTasks' ],
	vpnPromoCodes: () => [ 'vpnPromoCodes' ],
	quickActionRoles: () => [ 'quickActionRoles' ],
	wafEnforcement: () => [ 'wafEnforcement' ],

	// ── Challenge / live traffic settings ─────────────────────────────────
	challengeSettings: () => [ 'challengeSettings' ],
	liveTrafficSettings: () => [ 'liveTrafficSettings' ],
	liveTrafficUsage: () => [ 'liveTrafficUsage' ],
	ignoreRules: ( params ) => [ 'ignoreRules', params ],
	toolsLockout: () => [ 'toolsLockout' ],
	auditSettings: () => [ 'auditSettings' ],
	siteInfo: () => [ 'siteInfo' ],
	siteInfoMasked: () => [ 'siteInfo', 'masked' ],
	siteTimeCheck: () => [ 'siteTimeCheck' ],
	siteConnectivityCheck: () => [ 'siteConnectivityCheck' ],
	auditEvents: ( params ) => [ 'auditEvents', params ],

	// ── License ───────────────────────────────────────────────────────────
	license: () => [ 'license' ],
	addonCatalog: () => [ 'addon-catalog' ],
	subscriptions: () => [ 'subscriptions' ],
	planCatalog: ( ...scope ) => [ 'planCatalog', ...scope ],
	checkoutPreview: ( params ) => [ 'checkoutPreview', params ],
	checkoutStatus: ( uuid ) => [ 'checkoutStatus', uuid ],
	checkoutReceipt: ( uuid ) => [ 'checkoutReceipt', uuid ],
	changePreview: ( params ) => [ 'changePreview', params ],
	changePreviewAll: () => [ 'changePreview' ],
	changeStatus: ( uuid ) => [ 'changeStatus', uuid ],
	installationStatus: () => [ 'installationStatus' ],
	customerAgreements: () => [ 'customerAgreements' ],
	twoFactorStatus: () => [ 'twoFactorStatus' ],
	loginSecuritySummary: () => [ 'loginSecuritySummary' ],
	loginSecurityPasskeys: () => [ 'loginSecurityPasskeys' ],
	loginSecurityTwoFactor: () => [ 'loginSecurityTwoFactor' ],
	loginSecurityGeneral: () => [ 'loginSecurityGeneral' ],
	loginSecurityIntegrations: () => [ 'loginSecurityIntegrations' ],
	customLogin: () => [ 'customLogin' ],
	loginLimit: () => [ 'loginLimit' ],
	loginLockouts: () => [ 'loginLockouts' ],
	recaptchaSettings: () => [ 'recaptchaSettings' ],
	recaptchaStats: () => [ 'recaptchaStats' ],

	// ── Login Security ────────────────────────────────────────────────────
	passkeys: () => [ 'passkeys' ],
	loginSecuritySettings: () => [ 'login-security-settings' ],
	loginSecurityUsersAll: () => [ 'loginSecurityUsers' ],
	loginSecurityUsers: ( params ) => [ 'loginSecurityUsers', params ],
	loginSecurityTodo: () => [ 'loginSecurityTodo' ],

	// ── Settings ──────────────────────────────────────────────────────────
	settingsHardening: () => [ 'settingsHardening' ],
	settingsSecurityHeaders: () => [ 'settingsSecurityHeaders' ],
	settingsSecurityHeaderDefaults: () => [ 'settingsSecurityHeaderDefaults' ],
	settingsCspLearning: () => [ 'settingsCspLearning' ],
	settingsCspLearningSources: () => [ 'settingsCspLearningSources' ],
	settingsCspLearningSource: ( id ) => [ 'settingsCspLearningSource', id ],
	settingsCspLearningSourceAll: () => [ 'settingsCspLearningSource' ],
	settingsSetupExtras: () => [ 'settingsSetupExtras' ],

	// ── Caching ───────────────────────────────────────────────────────────
	cachePerformance: ( params ) => [ 'cachePerformance', params ],
	responseSizeStats: ( params ) => [ 'responseSizeStats', params ],
	cacheContentType: ( params ) => [ 'cacheContentType', params ],
	cacheDynamic: ( params ) => [ 'cacheDynamic', params ],
	cacheDevMode: () => [ 'cacheDevMode' ],
	cacheSortQuery: () => [ 'cacheSortQuery' ],
	cachingLevel: () => [ 'cachingLevel' ],
	browserCacheTtl: () => [ 'browserCacheTtl' ],
	cacheRulesList: ( params ) => [ 'cacheRulesList', params ],
	cacheRulesAll: () => [ 'cacheRulesList' ],
	cacheRule: ( ruleId ) => [ 'cacheRule', ruleId ],
	cacheHeaders: () => [ 'cacheHeaders' ],

	// ── Bot detection ──────────────────────────────────────────────────────
	botDetectionAnalytics: ( params ) => [ 'botDetectionAnalytics', params ],
	botDetectionDomain: () => [ 'botDetectionDomain' ],
	botDetectionSettings: () => [ 'botDetectionSettings' ],
	botBlacklistCategories: ( params ) => [ 'botBlacklistCategories', params ],
	botDetectionActions: ( params ) => [ 'botDetectionActions', params ],

	// ── CDN ────────────────────────────────────────────────────────────────
	cdnStatistics: ( params ) => [ 'cdnStatistics', params ],
	cdnEvents: ( params ) => [ 'cdnEvents', params ],
	cdnStorage: () => [ 'cdnStorage' ],
	cdnSettings: () => [ 'cdnSettings' ],
	cdnConfig: () => [ 'cdnConfig' ],
	cdnFiles: ( params ) => [ 'cdnFiles', params ],
	cdnSyncStatus: () => [ 'cdnSyncStatus' ],
	cdnScanStatus: () => [ 'cdnScanStatus' ],
	cdnRefreshStatus: () => [ 'cdnRefreshStatus' ],

	// ── DNS ───────────────────────────────────────────────────────────────
	dnsQueryStatistics: ( params ) => [ 'dnsQueryStatistics', params ],
	dnsQueriesStatistics: ( params ) => [ 'dnsQueriesStatistics', params ],
	dnsQueryBreakdown: ( params ) => [ 'dnsQueryBreakdown', params ],
	dnsRecords: ( params ) => [ 'dnsRecords', params ],
	dnsRecordsAll: () => [ 'dnsRecords' ],
	dnsRecord: ( id ) => [ 'dnsRecord', id ],
	// ── SSL / TLS ─────────────────────────────────────────────────────────
	sslSettings: () => [ 'sslSettings' ],
	sslTlsStats: ( period ) => [ 'sslTlsStats', period ],
	sslServedOverSsl: ( period ) => [ 'sslServedOverSsl', period ],
	sslLabs: () => [ 'sslLabs' ],

	// ── Domain settings ──────────────────────────────────────────────────
	domainSettings: () => [ 'domainSettings' ],
	cacheState: () => [ 'cacheState' ],
	networkSites: ( params ) => [ 'networkSites', params ],
	networkSitesSettings: () => [ 'networkSitesSettings' ],

	// ── Performance ────────────────────────────────────────────────────────
	performanceListAll: () => [ 'performanceList' ],
	performanceList: ( params ) => [ 'performanceList', params ],
	// A URL's whole run history; under the list's prefix, so whatever
	// invalidates the list (a new run) re-reads it too.
	performanceUrlHistory: ( url ) => [ 'performanceList', 'url', url ],
	// The per-URL list, under the same prefix for the same reason.
	performanceGrouped: ( params ) => [ 'performanceList', 'grouped', params ],
	performanceUsage: () => [ 'performanceUsage' ],
	performanceReport: ( id ) => [ 'performanceReport', id ],
	performanceDelivery: ( id ) => [ 'performanceDelivery', id ],
	performanceTracked: () => [ 'performanceTracked' ],
	performanceRaw: ( id ) => [ 'performanceRaw', id ],
	performancePaths: ( search = '' ) => [ 'performancePaths', search ],
	// ── Crawl control ─────────────────────────────────────────────────────
	crawlDomain: () => [ 'crawlDomain' ],
	crawlReportSource: () => [ 'crawlReportSource' ],
	crawlReportSelection: () => [ 'crawlReportSelection' ],
	aiCrawlers: ( params ) => [ 'aiCrawlers', params ],
	aiCrawlersAll: () => [ 'aiCrawlers' ],
	aiCrawlTotalStats: ( params ) => [ 'aiCrawlTotalStats', params ],
	crawlersSummary: ( params ) => [ 'crawlersSummary', params ],
	mostCrawledPaths: ( params ) => [ 'mostCrawledPaths', params ],
	mostCrawledPatterns: ( params ) => [ 'mostCrawledPatterns', params ],
	robotsStatus: () => [ 'robotsStatus' ],
	robotsAvailability: ( params ) => [ 'robotsAvailability', params ],
	robotsAvailabilityAll: () => [ 'robotsAvailability' ],
	aiReferralTraffic: ( params ) => [ 'aiReferralTraffic', params ],
	aiAllowedTraffic: ( params ) => [ 'aiAllowedTraffic', params ],
	aiStatusCodesTraffic: ( params ) => [ 'aiStatusCodesTraffic', params ],
	aiCrawlSettings: () => [ 'aiCrawlSettings' ],

	// ── Security events ───────────────────────────────────────────────────
	securityEventsSampled: ( params ) => [ 'securityEventsSampled', params ],
	securityEventsSummaryByAction: ( params ) => [
		'securityEventsSummaryByAction',
		params,
	],
	securityEventsSummaryBySource: ( params ) => [
		'securityEventsSummaryBySource',
		params,
	],
	securityEventsByService: ( params ) => [
		'securityEventsByService',
		params,
	],
	securityEventsBySource: ( params ) => [ 'securityEventsBySource', params ],
	securityEventsTotals: ( params ) => [ 'securityEventsTotals', params ],

	// ── Tools ────────────────────────────────────────────────────────────
	requestLogs: ( params ) => [ 'requestLogs', params ],
	detectProxySettings: () => [ 'detectProxySettings' ],
	originProtection: () => [ 'originProtection' ],
	originLock: () => [ 'originLock' ],
	notificationSettings: () => [ 'notificationSettings' ],

	// ── Scanner ───────────────────────────────────────────────────────────
	scanStatus: () => [ 'scanStatus' ],
	scanReputation: () => [ 'scanReputation' ],
	scanHistory: () => [ 'scanHistory' ],
	scanRun: ( id ) => [ 'scanRun', id ],
	scanRunAll: () => [ 'scanRun' ],
	scanInventory: ( runId ) => [ 'scanInventory', runId ],
	scanInventoryAll: () => [ 'scanInventory' ],
	// Mutation key, not a query: every update button reads one install state from it.
	scanUpdates: () => [ 'scanUpdates' ],
	scanRuns: ( params ) => [ 'scanRuns', params ],
	scanIssues: ( params ) => [ 'scanIssues', params ],
	scanIssuesAll: () => [ 'scanIssues' ],
	// Without params the prefix every page and the counter share, which is what a delete or a restore invalidates.
	scanDeletedFiles: ( params ) =>
		params ? [ 'scanDeletedFiles', params ] : [ 'scanDeletedFiles' ],
	scanSettings: () => [ 'scanSettings' ],
	uploadValidation: () => [ 'uploadValidation' ],

	// Visitor analytics supplemental
	pageLoadSummary: ( params ) => [ 'pageLoadSummary', params ],
	allWebVitals: ( params ) => [ 'allWebVitals', params ],
	visitorSessions: ( params ) => [ 'visitorSessions', params ],

	// ── Tools → Database (one root, so a finished operation re-reads them all)
	database: () => [ 'database' ],
	databaseStorage: () => [ 'database', 'storage' ],
	databaseBackups: () => [ 'database', 'backups' ],
	databaseBackupLog: ( id ) => [ 'database', 'backups', 'log', id ],
	databaseReplaceColumns: ( tables ) => [
		'database',
		'replace',
		'columns',
		tables,
	],
	databaseReplaceJob: () => [ 'database', 'replace', 'job' ],
	databaseReplaceMatches: ( page ) => [
		'database',
		'replace',
		'matches',
		page,
	],
	databaseReplaceHistory: () => [ 'database', 'replace', 'history' ],
	databaseReplaceLog: ( id ) => [ 'database', 'replace', 'log', id ],
};
