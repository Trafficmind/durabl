// Shared contract of the "online now" widget, drawn by both the Dashboard KPI
// card and the Real-time HTTP "Visitors Online Right Now" card off one query
// key (`traffic:online`). The two must agree, so the numbers live here.

// Sparkline width in bars. Mirrors TrafficAnalyticsService::ONLINE_POINTS —
// the backend already windows the local read (and trims the panel's 30-minute
// chart) to exactly this many minute buckets, so the slice/left-pad in the
// consumers is defence against a shorter payload, not the real trimming.
export const ONLINE_CHART_POINTS = 8;

// Poll interval. The buckets are a minute wide and the newest one is still
// filling, so anything faster only redraws the same bars.
export const ONLINE_REFRESH_MS = 30000;
