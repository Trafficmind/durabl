import { EM_DASH, formatTimeOfDay } from 'lib/dates';
import { systemTypeLabel } from '../../../../lib/securityEventLabels';
import { actionKeyOf } from '../../../../lib/securityEventAction';

// Rows the card lists (Dashboard design: Firewall Events).
const FIREWALL_EVENTS_LIMIT = 5;

// Rows read to fill it: the endpoint filters on one action at a time and also
// returns passive matches (`log`), which the card leaves out.
export const FIREWALL_EVENTS_READ = 25;

const corazaRuleOf = ( log ) => {
	if ( typeof log.coraza_details !== 'string' || '' === log.coraza_details ) {
		return null;
	}
	try {
		const details = JSON.parse( log.coraza_details );
		const first = Array.isArray( details )
			? details.find( ( detail ) => detail?.rule_id )
			: null;
		return first
			? {
					id: String( first.rule_id ),
					text: first.rule_description || '',
			  }
			: null;
	} catch {
		return null;
	}
};

/**
 * What stopped the request: the first OWASP rule it matched (id + description),
 * else the custom rule or rate limit by name, else the layer that decided it.
 * @param {Object} log a row of `GET /analytics/security/events/events-statistics`
 * @return {{id: string, text: string}} the rule id ('' when none) and its text
 */
export const ruleOf = ( log ) => {
	const coraza = corazaRuleOf( log );
	if ( coraza ) {
		return coraza;
	}
	const systemType = log.system_type || '';
	const firstId = log.coraza_matched_rule_ids?.[ 0 ];
	return {
		id: firstId ? String( firstId ) : '',
		text: log.rule_name || systemTypeLabel( systemType ),
	};
};

/**
 * When the request was stopped: the clock time alone, with seconds, on a
 * 24-hour clock (the design's `13:42:07`).
 * @param {string} value the row's ISO `time`
 * @return {string} the cell's text ('' for an unreadable time)
 */
export const eventTime = ( value ) => {
	const time = formatTimeOfDay( value, { seconds: true } );
	return EM_DASH === time ? '' : time;
};

/**
 * The latest requests the WAF stopped, newest first as the endpoint returns
 * them: blocks and challenges only, at most `limit` of them.
 * @param {Array}  logs    rows of `GET /analytics/security/events/events-statistics`
 * @param {number} [limit] rows to keep
 * @return {Array<{key: string, time: string, action: string, ruleId: string, ruleText: string, ip: string, country: string}>} the rows
 */
export const firewallEventRows = ( logs, limit = FIREWALL_EVENTS_LIMIT ) =>
	( Array.isArray( logs ) ? logs : [] )
		.map( ( log, index ) => ( { log, index, action: actionKeyOf( log ) } ) )
		.filter( ( { action } ) => 'log' !== action )
		.slice( 0, limit )
		.map( ( { log, index, action } ) => {
			const rule = ruleOf( log );
			return {
				key: log.request_id || String( index ),
				time: eventTime( log.time ),
				action,
				ruleId: rule.id,
				ruleText: rule.text,
				ip: log.remote_addr || '',
				country: ( log.country || '' ).toUpperCase(),
			};
		} );
