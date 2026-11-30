import { http } from './http';

const R = '/analytics';

export const getSecurityTraffic = ( params = {} ) =>
	http.get( `${ R }/security/traffic`, params );

export const getAttackAnalytics = ( params = {} ) =>
	http.get( `${ R }/security/attack-analytics`, params );

export const getVolumeByCountry = ( params = {} ) =>
	http.get( `${ R }/traffic/volume-by-country`, params );

export const getRequestsOverTime = ( params = {} ) =>
	http.get( `${ R }/traffic/request`, params );

export const getUniqueUsersOverTime = ( params = {} ) =>
	http.get( `${ R }/traffic/unique-user`, params );

export const getUniqueUsersTotal = ( params = {} ) =>
	http.get( `${ R }/traffic/unique-users-total`, params );

export const getResponseSizeOverTime = ( params = {} ) =>
	http.get( `${ R }/traffic/responses-size`, params );

export const getResponseSizeStatistics = ( params = {} ) =>
	http.get( `${ R }/cache/responses-size`, params );

export const getEventsStatisticsByAction = ( params = {} ) =>
	http.get( `${ R }/security/events/events-statistics-by-action`, params );

export const getThreatsByCountryStatistics = ( params = {} ) =>
	http.get( `${ R }/security/threats-by-country`, params );

export const getThreatsByBrowserStatistics = ( params = {} ) =>
	http.get( `${ R }/security/threats-by-browser`, params );

export const getThreatsTopStatistics = ( params = {} ) =>
	http.get( `${ R }/security/threats-top`, params );

export const getThreatsTypesStatistics = ( params = {} ) =>
	http.get( `${ R }/security/threats-types`, params );

export const getTrafficOverTime = ( params = {} ) =>
	http.get( `${ R }/traffic/over-time`, params );

export const getVolumeBySource = ( params = {} ) =>
	http.get( `${ R }/traffic/volume-by-source`, params );

export const getTrafficOnline = ( params = {} ) =>
	http.get( `${ R }/traffic/online`, params );
