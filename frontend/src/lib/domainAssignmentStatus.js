// Mirrors the backend's Durabl\Plugin\Service\DomainAssignmentService
// STATUS_* constants — stable string values, do not rename without
// coordinating both sides. Every value names its exact combination of the two
// underlying signals (nameservers synced, DNS proxy record present), so a
// single field loses nothing: NAMESERVERS_PENDING always means "proxy record
// present, nameservers not synced"; PROXY_RECORD_PENDING always means the
// reverse.
export const DomainAssignmentStatus = {
	NOT_REGISTERED: 'not_registered',
	CHECKING: 'checking',
	UNASSIGNED: 'unassigned',
	NAMESERVERS_PENDING: 'nameservers_pending',
	PROXY_RECORD_PENDING: 'proxy_record_pending',
	ASSIGNED: 'assigned',
};
