import { http } from './http';

const R = '/waf/export';

// Run the handover of the WAF configuration to the bound zone now, instead of
// waiting for the scheduled run; resolves with the `handover` object
// `GET /waf/enforcement` carries (`{ state, at, failed }`). Re-runnable — the
// backend keys each create on the local rule id, so a repeat cannot duplicate.
// A run is time-limited: it can answer `pending` and carry on in the background.
export const runWafHandover = () => http.post( R );

// Finish a `partial` handover without the items that could not be moved: the
// local copy takes over: an item not saved in the zone is discarded from this
// server, one whose deletion the zone refused is restored. Resolves with the same `handover` object; a 409 unless the move is `partial` and every
// failure is a single row (`handover.finishable`).
export const finishWafHandover = () => http.post( `${ R }/finish` );

// Answer the zone settings the local copy keeps back because they are weaker than
// this server's (`GET /waf/enforcement`'s `settings_review`): `use: 'zone'` takes
// the Trafficmind account's settings here, `use: 'local'` sends this server's to the
// account. Resolves with `{ settings_review: null }`; a 409 when nothing differs.
export const resolveWafSettings = ( use ) =>
	http.post( `${ R }/settings`, { use } );
