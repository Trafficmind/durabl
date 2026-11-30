// Where the WAF configuration lives or runs: this install's own tables and
// pipeline, or the panel and its edge. Mirrors `WafEnforcementService::SOURCE_*` —
// one vocabulary for `GET /waf/enforcement`'s `configured`/`enforced` pair and
// `GET /firewall/status`'s `source`/`configured`, so nothing has to translate.
// Shared because surfaces outside the WAF page read the same pair
// (`lib/pendingEdge`, the Dashboard firewall card).
export const WafSource = {
	LOCAL: 'local',
	REMOTE: 'remote',
};

// `GET /waf/enforcement`'s `handover.state`: how far the one-time move of the
// local WAF configuration to the bound zone has got. `none` — no zone bound or
// nothing ran, or the installation runs several networks and keeps no local copy;
// `pending` — scheduled or running; `complete` — moved, and the local tables
// mirror the cloud; `partial` — some items failed, and the local tables still
// hold the set they held before the move until a retry completes.
export const WafHandoverState = {
	NONE: 'none',
	PENDING: 'pending',
	COMPLETE: 'complete',
	PARTIAL: 'partial',
};
