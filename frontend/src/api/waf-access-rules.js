import { http } from './http';

const R = '/waf-access-rules';

export const getWAFAccessRules = ( params = {} ) => http.get( R, params );

export const createWAFAccessRule = ( data ) => http.post( R, data );

export const deleteWAFAccessRule = ( id ) => http.delete( `${ R }/${ id }` );

export const getLastRuleActions = ( ruleId, params = {} ) =>
	http.get( `${ R }/${ ruleId }/actions`, params );

export const manualBlockIP = ( data ) => {
	return http.post( `${ R }/manual-block-ip`, data );
};
