import { http } from './http';

const R = '/waf/enforcement';

// Which side owns the WAF configuration and which side enforces it, how far the
// handover to the bound zone has got, how many cloud rules the local engine
// cannot run, and whether this administrator still has a lapsed subscription to
// be told about. A local read on the backend.
export const getWafEnforcement = () => http.get( R );

// Close the lapse notice for the calling administrator; resolves with the
// settled state, so nothing has to be refetched behind it.
export const dismissWafLapseNotice = () => http.post( `${ R }/dismiss` );
