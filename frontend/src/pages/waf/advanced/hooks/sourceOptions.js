import { __ } from 'lib/i18n';
import {
	LOCAL_RULE_SOURCES,
	LOCAL_RULE_SOURCE_LABELS,
	REMOTE_RULE_SOURCES,
	REMOTE_RULE_SOURCE_LABELS,
	WafSource,
} from '../../constants';

/**
 * Source filter options for the access rules on screen: the plugin's own rules
 * and the panel's carry different sources. The vocabulary follows who owns the
 * configuration: the local one only for `configured: local`, the panel's
 * otherwise — including while the enforcement read has not answered.
 *
 * Each set offers its explicit list of sources (`LOCAL_RULE_SOURCES`,
 * `REMOTE_RULE_SOURCES`), in that order; the set's label map only names them,
 * so a source the map names for a rule's badge is not offered for that reason.
 *
 * @param {string|undefined} source `GET /waf/enforcement`'s `configured`.
 * @return {Array<{value: string, label: string}>} Options, "All sources" first.
 */
export const sourceOptions = ( source ) => {
	const isLocal = source === WafSource.LOCAL;
	const sources = isLocal ? LOCAL_RULE_SOURCES : REMOTE_RULE_SOURCES;
	const labels = isLocal
		? LOCAL_RULE_SOURCE_LABELS
		: REMOTE_RULE_SOURCE_LABELS;

	return [
		{ value: '', label: __( 'All sources' ) },
		...sources.map( ( value ) => ( { value, label: labels[ value ] } ) ),
	];
};
