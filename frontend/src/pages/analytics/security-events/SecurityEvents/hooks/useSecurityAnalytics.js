/**
 * Security Events tab view-model. The blocks fetch their own slices, so this
 * hook only reports readiness for the period-driven child queries.
 */
export const useSecurityAnalytics = () => ( { isInitialized: true } );
