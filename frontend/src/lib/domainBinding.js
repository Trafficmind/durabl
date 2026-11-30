// Mirrors the backend's `Access\DomainState::BINDING_*` constants — the zone's
// lifecycle as `GET /installation/status` reports it in `domain_binding`. Stable
// string values: do not rename without changing both sides.
//
// Orthogonal to `DomainAssignmentStatus` (`lib/domainAssignmentStatus`): that one
// answers "does the edge serve this host" and reads `not_registered` for a fresh,
// an unlinked and a lapsed installation alike. This one is what tells them apart.
export const DomainBinding = {
	// No zone was ever bound.
	NONE: 'none',
	// The zone was unlinked; `domain_unlinked` carries `{ host, at, source }`.
	UNLINKED: 'unlinked',
	// Bound, subscription live.
	ACTIVE: 'active',
	// A zone is still bound with no active subscription — expired, or a seat the
	// operator released (nothing local tells which, so copy must stay neutral).
	// The zone (and the nameservers delegated to it) still answer for the domain;
	// its records are read-only and exportable, and the unlink stays available.
	LAPSED: 'lapsed',
};

// Mirrors `Access\DomainState::UNLINK_SOURCE_*` — who dropped the binding. The
// panel's unlink (zone deleted or unlinked there, or access lost) must not be
// worded as if the zone were still registered.
export const UnlinkSource = {
	OPERATOR: 'operator',
	PANEL: 'panel',
};

const KNOWN = Object.values( DomainBinding );

/**
 * The binding fields of one installation-status payload, normalised. An absent or
 * unrecognised `domain_binding` (an older backend) reads as `NONE`, which is what
 * the screens showed before these fields existed.
 *
 * @param {?Object} status `GET /installation/status` body (or its bootstrap).
 * @return {{binding: string, zoneBound: boolean, lapsed: boolean, unlinked: ?{host: string, at: number, source: string}}} normalised binding.
 */
export const domainBindingFrom = ( status ) => {
	const raw = status?.domain_binding;
	const binding = KNOWN.includes( raw ) ? raw : DomainBinding.NONE;
	const unlinked = status?.domain_unlinked;

	return {
		binding,
		zoneBound:
			DomainBinding.ACTIVE === binding ||
			DomainBinding.LAPSED === binding,
		lapsed: DomainBinding.LAPSED === binding,
		unlinked:
			DomainBinding.UNLINKED === binding && unlinked?.at
				? {
						host: String( unlinked.host ?? '' ),
						at: Number( unlinked.at ),
						// An older backend sends no source: that unlink was the operator's.
						source:
							UnlinkSource.PANEL === unlinked.source
								? UnlinkSource.PANEL
								: UnlinkSource.OPERATOR,
				  }
				: null,
	};
};
