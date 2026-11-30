import { __, sprintf } from 'lib/i18n';
import { sourceKeyOf, sourceName } from './sourceName';

/**
 * The "all, or these" table fields of the Database tab (Tables to include,
 * Find and replace → Tables): a `MultiSelect` offering every table, a group
 * per source that picks all of that source's tables at once, and the tables
 * one by one. Picking "all" replaces the individual choices; picking anything
 * else replaces "all". A source is not stored as a choice of its own — it
 * stands for its tables — but a selection holding every table of a source
 * shows that source as one value, and the menu ticks the source and each of
 * its tables.
 *
 * A selection is `'all'` or a list of table names — the shape the routes take.
 */

export const ALL = '__all';

const SOURCE_PREFIX = 'source:';

/**
 * The options of a table field.
 *
 * @param {Object[]} tables   storage tables `{ name, source_key }`
 * @param {Object[]} sources  storage sources `{ key, label, tables }`
 * @param {string}   allLabel the "all tables" option's label
 * @return {{allOption: Object, sourceOptions: Object[], tableOptions: Object[], options: Object[]}}
 *         the "all" option, the per-source options (each carrying its
 *         `tables`), the per-table options and the grouped list
 */
export const tableFieldOptions = ( tables, sources, allLabel ) => {
	const allOption = { value: ALL, label: allLabel };
	const tableOptions = tables.map( ( table ) => ( {
		value: table.name,
		label: table.name,
	} ) );
	const sourceOptions = sources
		.map( ( source ) => ( {
			source,
			count: tables.filter(
				( table ) => sourceKeyOf( table, sources ) === source.key
			).length,
		} ) )
		.filter( ( { count } ) => count > 0 )
		.map( ( { source, count } ) => ( {
			value: SOURCE_PREFIX + source.key,
			tables: tables
				.filter(
					( table ) => sourceKeyOf( table, sources ) === source.key
				)
				.map( ( table ) => table.name ),
			label: sprintf(
				/* translators: 1: a plugin, or WordPress core, 2: its table count. */
				__( '%1$s tables (%2$d)' ),
				sourceName( source ),
				count
			),
		} ) );

	return {
		allOption,
		sourceOptions,
		tableOptions,
		options: [
			allOption,
			{ label: __( 'By source' ), options: sourceOptions },
			{ label: __( 'Tables' ), options: tableOptions },
		],
	};
};

// Whether every table of a source option is in a list of table names.
const covers = ( option, names ) =>
	option.tables.length > 0 &&
	option.tables.every( ( name ) => names.includes( name ) );

/**
 * The `MultiSelect` value for a selection: a source whose tables are all
 * chosen reads as that source, the rest as the tables themselves.
 *
 * @param {string|string[]} selection       `'all'` or the chosen names
 * @param {Object}          allOption       `{ value: ALL, label }`
 * @param {Object[]}        valueOptions    the per-table (or per-column) options
 * @param {Object[]}        [sourceOptions] the per-source options
 * @return {Object[]} the chosen options
 */
export const selectValue = (
	selection,
	allOption,
	valueOptions,
	sourceOptions = []
) => {
	if ( 'all' === selection ) {
		return [ allOption ];
	}

	const whole = sourceOptions.filter( ( option ) =>
		covers( option, selection )
	);
	const shown = new Set( whole.flatMap( ( option ) => option.tables ) );

	return [
		...whole,
		...valueOptions.filter(
			( option ) =>
				selection.includes( option.value ) &&
				! shown.has( option.value )
		),
	];
};

/**
 * Whether the menu ticks an option for a selection: "all" while everything is
 * chosen, a source while all of its tables are, a table while it is.
 *
 * @param {Object}          option    a field option
 * @param {string|string[]} selection `'all'` or the chosen names
 * @return {boolean} ticked
 */
export const isOptionChosen = ( option, selection ) => {
	if ( ALL === option.value ) {
		return 'all' === selection;
	}
	if ( 'all' === selection ) {
		return false;
	}
	if ( option.tables ) {
		return covers( option, selection );
	}

	return selection.includes( option.value );
};

/**
 * The selection a `MultiSelect` change leaves. The change is read from
 * react-select's action meta rather than from the values it reports, since a
 * table can be ticked through a source without being a value of its own.
 *
 * @param {string|string[]} selection the selection before the change
 * @param {Object}          meta      react-select's action meta
 * @return {string|string[]} `'all'` or the chosen names
 */
export const selectionFromChange = ( selection, meta ) => {
	const option = meta?.option ?? meta?.removedValue;
	if ( 'clear' === meta?.action || ! option ) {
		return [];
	}
	if ( ALL === option.value ) {
		return 'select-option' === meta.action ? 'all' : [];
	}

	const names = option.tables ?? [ option.value ];
	const current = 'all' === selection ? [] : selection;

	return 'select-option' === meta.action
		? [ ...new Set( [ ...current, ...names ] ) ]
		: current.filter( ( name ) => ! names.includes( name ) );
};

/**
 * Whether a selection names nothing at all.
 *
 * @param {string|string[]} selection
 * @return {boolean} nothing chosen
 */
export const isEmptySelection = ( selection ) =>
	'all' !== selection && 0 === selection.length;

/**
 * A selection without the tables the database no longer has — a saved
 * schedule can name a table since dropped, which the field cannot show and a
 * backup cannot take. A selection that loses every table falls back to all of
 * them; one the database fully answers for is returned as it is, so a list the
 * user emptied on purpose stays empty. A list cut short (the storage read
 * names only its largest tables) proves nothing missing and changes nothing.
 *
 * @param {string|string[]} selection `'all'` or the chosen tables
 * @param {Object[]}        tables    storage tables `{ name }`
 * @param {number}          total     the tables the database holds
 * @return {string|string[]} the selection to keep
 */
export const withoutMissingTables = ( selection, tables, total ) => {
	if ( 'all' === selection || tables.length < total ) {
		return selection;
	}

	const names = new Set( tables.map( ( table ) => table.name ) );
	const kept = selection.filter( ( name ) => names.has( name ) );
	if ( kept.length === selection.length ) {
		return selection;
	}

	return kept.length ? kept : 'all';
};

/**
 * `withoutMissingTables` against the storage read, and only once that read
 * holds a measurement. Before the first one, or on a database that would not
 * report its sizes, the read lists no table at all — which proves nothing
 * missing, so the selection is kept as it is.
 *
 * @param {string|string[]}  selection `'all'` or the chosen tables
 * @param {Object|undefined} storage   the storage read
 * @return {string|string[]} the selection to keep
 */
export const withoutUnmeasuredTables = ( selection, storage ) => {
	if (
		! storage?.computed_at ||
		false === storage.available ||
		! storage.tables
	) {
		return selection;
	}

	return withoutMissingTables(
		selection,
		storage.tables,
		storage.summary?.tables ?? 0
	);
};
