import { formatDateTimeStamp } from 'lib/dates';
import { useLastRuleActionsQuery } from './useIPAccessRulesApi';

// Parse the JSON `action_details` blob (period seconds + release timestamp).
const parseDetails = ( details ) => {
	if ( ! details ) {
		return null;
	}
	try {
		return JSON.parse( details );
	} catch {
		return null;
	}
};

const formatPeriod = ( details ) => {
	const seconds = parseDetails( details )?.period || 0;
	if ( ! seconds ) {
		return '—';
	}
	const minutes = Math.round( seconds / 60 );
	const hours = Math.floor( minutes / 60 );
	const rem = minutes % 60;
	if ( hours > 0 && rem > 0 ) {
		return `${ hours }h ${ rem }m`;
	}
	if ( hours > 0 ) {
		return `${ hours }h`;
	}
	return `${ minutes }m`;
};

// The shared full timestamp, like the event date beside it ("Jul 8, 2026,
// 15:32:21"). In local mode `released_time` is a zone-less UTC string, which
// `formatDateTimeStamp` reads as UTC: read as local time, the release would
// show before the block that started it.
const formatReleased = ( details ) =>
	formatDateTimeStamp( parseDetails( details )?.released_time );

/**
 * Change-history view-model for one access rule: consumes the rule's action-log
 * data hook (lazy — fetched only while its row is expanded) and shapes each
 * event into a display row for RuleHistoryTable.
 * @param {string} ruleId
 */
export const useRuleHistory = ( ruleId ) => {
	const {
		data: actions = [],
		isLoading,
		isError,
	} = useLastRuleActionsQuery( ruleId, true );

	const rows = actions.map( ( action, i ) => ( {
		key: action.id ?? i,
		date: formatDateTimeStamp( action.action_time ),
		ip: action.source_value,
		action: action.rule_action,
		isUnlock: action.event_action === 'delete',
		period: formatPeriod( action.action_details ),
		released: formatReleased( action.action_details ),
	} ) );

	return { rows, isLoading, unavailable: isError };
};
