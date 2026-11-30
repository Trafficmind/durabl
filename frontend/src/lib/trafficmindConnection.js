import { __ } from 'lib/i18n';

// Set by the backend (`Api\MapsApiException`, `MapsRemoteResult`,
// `ResolvesRemoteOrLocal::remote_write_or_local`) on a WP_Error's `data` payload
// whenever a request could not reach — or get a usable answer from —
// Trafficmind, as opposed to a real business error the panel crafted (e.g. a
// duplicate DNS record, `domain_not_registered`). This is the one
// machine-readable signal to branch a "not connected" notice on; never infer it
// from message text.
export const isTrafficmindUnavailable = ( error ) =>
	Boolean( error?.data?.trafficmind_unavailable );

// One fixed sentence so every page reports the same failure the same way,
// rather than each screen phrasing (or leaking) its own version of "the
// request to Trafficmind failed".
export const trafficmindConnectionMessage = () =>
	__(
		'Could not connect to Trafficmind. Check your connection and try again.'
	);
