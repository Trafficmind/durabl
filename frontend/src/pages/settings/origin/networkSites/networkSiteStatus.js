/**
 * The panel's per-host verdict, verbatim from the registry
 * (`WPPluginNetworkSiteDNSStatus`). `NOT_REPORTED` is local: the panel has no
 * row for that blog yet — a site created since the last sync — which is a
 * different thing from `UNKNOWN`, where the panel looked and could not tell.
 * Origin protection reads it to tell which of the network's hosts the edge
 * serves; `test/contractVocabulary.test.js` pins it to the panel's list.
 */
export const NetworkSiteDnsStatus = {
	PROXIED: 'proxied',
	UNPROXIED: 'unproxied',
	NO_RECORD: 'no_record',
	OUT_OF_ZONE: 'out_of_zone',
	UNKNOWN: 'unknown',
	NOT_REPORTED: 'not_reported',
};
