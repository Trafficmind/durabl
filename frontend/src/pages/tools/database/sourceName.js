import { __ } from 'lib/i18n';

// The two sources no plugin owns; every other one arrives with its name.
const SOURCE_LABEL = {
	core: __( 'WordPress core' ),
	other: __( 'Other plugins' ),
};

/**
 * @param {{key: string, label: ?string}} source a storage-route source
 * @return {string} what the tab calls it
 */
export const sourceName = ( source ) =>
	source.label || SOURCE_LABEL[ source.key ] || source.key;

/**
 * The listed source a table counts under: its own, or "other" when its owner
 * was folded into Other plugins (only the largest sources are listed).
 *
 * @param {{source_key: string}} table   a storage-route table
 * @param {Object[]}             sources the listed sources `{ key }`
 * @return {string} the source key
 */
export const sourceKeyOf = ( table, sources ) =>
	sources.some( ( source ) => source.key === table.source_key )
		? table.source_key
		: 'other';
