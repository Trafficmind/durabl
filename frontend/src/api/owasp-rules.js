import { http } from './http';

const R = '/owasp-rules';

export const getOwaspRuleGroups = () => http.get( `${ R }/groups` );

export const getOwaspRules = ( params = {} ) => http.get( R, params );

export const setOwaspRuleEnabled = ( id, enabled ) =>
	http.post( `${ R }/${ id }/toggle`, { enabled } );

export const setOwaspRulesEnabled = ( ruleIds, enabled ) =>
	http.post( `${ R }/toggle`, { rule_ids: ruleIds, enabled } );
