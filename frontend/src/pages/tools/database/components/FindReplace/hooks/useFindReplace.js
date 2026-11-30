import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/format';
import { ErrorKind, errorKind, errorMessage } from 'lib/apiError';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { closedConfirm } from '../../../actions';
import { isBatchValid } from '../../../databaseView';
import {
	ALL,
	isEmptySelection,
	isOptionChosen,
	selectValue,
	selectionFromChange,
	tableFieldOptions,
} from '../../../selection';
import {
	useApplyReplaceMutation,
	useDatabaseStorageQuery,
	useDownloadReplacePreviewCsvMutation,
	useReplaceColumnsQuery,
	useReplaceJobQuery,
	useReplacePreviewMatchesQuery,
	useStartReplacePreviewMutation,
} from '../../../hooks/useDatabaseApi';
import { useDatabaseOperation } from '../../../hooks/useDatabaseOperation';

// "Show all matches" pages through the server (plan 3.4).
const MATCHES_PER_PAGE = 50;

// The server's refusals of the scope (`DatabaseReplaceService`), said under
// the field they are about rather than under Find.
const SCOPE_REFUSALS = {
	durabl_replace_no_tables: 'tables',
	durabl_replace_no_columns: 'columns',
};

// An empty scope, refused before the server is asked, in the server's own
// words for the same refusal. With no table chosen there is no column to
// choose: Tables alone says it.
const SCOPE_EMPTY = {
	tables: __( 'Choose at least one table to search' ),
	columns: __( 'Choose at least one text column to search' ),
};

const FIND_EMPTY = __( 'Enter the text to find' );

// A field the client checks (Find, Tables, Columns, Rows per batch) says its
// error once it is left or Preview is pressed, never while it is edited;
// editing it again hides the error until it is left again.
const ALL_LEFT = { find: true, tables: true, columns: true, batch: true };

const INITIAL = {
	find: '',
	replace: '',
	match_case: true,
	whole_words: false,
	regex: false,
	serialized: true,
	batch: '5000',
	backup: true,
};

// Durabl's own tables are left out of "all" (the field's hint).
const isDurabl = ( table ) => 'durabl' === table.source_key;

// What the preview ran with, the way the routes take it — also what decides
// whether the preview on screen still matches the form.
const toParams = ( form, tables, columns ) => ( {
	find: form.find,
	replace: form.replace,
	matchCase: form.match_case,
	wholeWords: form.whole_words,
	regex: form.regex,
	serialized: form.serialized,
	tables,
	columns,
	rowsPerBatch: Number( form.batch ),
} );

const sameParams = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

// A cell fragment from the route (`[ text, marked ]` pairs) as the preview's
// `Diff` draws it: the marked parts are what goes, or what comes in.
const toParts = ( pieces, mark ) =>
	( pieces ?? [] ).map( ( [ text, marked ] ) => ( {
		text,
		mark: marked ? mark : undefined,
	} ) );

const toItems = ( matches ) =>
	matches.map( ( match, index ) => ( {
		key: `${ match.table }.${ match.column }.${ match.row }.${ index }`,
		table: match.table,
		column: match.column,
		row: match.row,
		before: toParts( match.before, 'removed' ),
		after: toParts( match.after, 'added' ),
	} ) );

/**
 * Business hook for Find and replace and its Preview card. The form is held
 * locally; "Preview changes" starts the dry run in the background and the
 * Preview card shows once it ends — and only while the form still matches
 * it, so Replace writes exactly what was previewed. A refused Find (empty, or
 * a broken regex) is shown under the field, and a refused scope (no table, no
 * text column) under Tables or Columns. Replace asks first; "Show all
 * matches" pages through every match on the server.
 */
export const useFindReplace = () => {
	// A refused Preview focuses the field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const [ form, setForm ] = useState( INITIAL );
	const [ tables, setTables ] = useState( 'all' );
	const [ columns, setColumns ] = useState( 'all' );
	// The refusal on screen and the field it is about: the client's check and
	// most of the server's are about Find; the server names the two scope
	// fields by code (`SCOPE_REFUSALS`).
	const [ refusal, setRefusal ] = useState( null );
	const [ showAll, setShowAll ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ confirming, setConfirming ] = useState( false );

	const storage = useDatabaseStorageQuery();
	const columnsQuery = useReplaceColumnsQuery( tables );
	const job = useReplaceJobQuery();
	const start = useStartReplacePreviewMutation();
	const apply = useApplyReplaceMutation();
	const csv = useDownloadReplacePreviewCsvMutation();
	const { busy, runs } = useDatabaseOperation();

	const params = toParams( form, tables, columns );
	const preview = job.data?.preview ?? null;
	const fresh = Boolean( preview ) && sameParams( preview.params, params );
	const matchesQuery = useReplacePreviewMatchesQuery(
		page,
		showAll && fresh
	);

	// A new preview starts collapsed, on its first page.
	const previewId = preview?.id;
	useEffect( () => {
		setShowAll( false );
		setPage( 1 );
	}, [ previewId ] );

	// The fields left since their last edit (`ALL_LEFT`'s keys).
	const [ left, setLeft ] = useState( {} );
	const leave = ( field ) => () =>
		setLeft( ( prev ) =>
			prev[ field ] ? prev : { ...prev, [ field ]: true }
		);
	const unleave = ( field ) =>
		setLeft( ( prev ) =>
			prev[ field ] ? { ...prev, [ field ]: false } : prev
		);

	const edit = ( field ) => ( value ) => {
		setRefusal( null );
		unleave( field );
		setForm( ( current ) => ( { ...current, [ field ]: value } ) );
	};
	const toggle = ( field ) => () => edit( field )( ! form[ field ] );

	// Tables: every table, "all" meaning every one but Durabl's own.
	const allTables = storage.data?.storage.tables ?? [];
	const sources = storage.data?.storage.sources ?? [];
	const { allOption, sourceOptions, tableOptions, options } =
		tableFieldOptions(
			allTables,
			sources,
			sprintf(
				/* translators: %d: number of database tables. */
				__( 'All tables (%d)' ),
				allTables.filter( ( table ) => ! isDurabl( table ) ).length
			)
		);

	// Columns: the text columns of the chosen tables, as `table.column`.
	const columnChoices = ( columnsQuery.data?.columns ?? [] ).map(
		( { table, column } ) => ( {
			value: `${ table }.${ column }`,
			label: `${ table }.${ column }`,
		} )
	);
	const allColumns = { value: ALL, label: __( 'All text columns' ) };

	const onTablesChange = ( values, meta ) => {
		const next = selectionFromChange( tables, meta );
		setRefusal( null );
		unleave( 'tables' );
		setTables( next );
		// A column of a table no longer chosen goes with it.
		if ( 'all' !== next && 'all' !== columns ) {
			setColumns(
				columns.filter( ( name ) =>
					next.some( ( table ) => name.startsWith( `${ table }.` ) )
				)
			);
		}
	};

	const batchInvalid = ! isBatchValid( form.batch );
	const findEmpty = '' === form.find;
	const tablesEmpty = isEmptySelection( tables );
	const columnsEmpty = ! tablesEmpty && isEmptySelection( columns );
	const previewing = runs( 'preview' ) || start.isPending;
	const total = fresh ? preview.total : 0;
	const tableCount = fresh ? preview.tables.length : 0;
	const pageData = matchesQuery.data;
	const pageCount = Math.max( 1, Math.ceil( total / MATCHES_PER_PAGE ) );
	const offset = ( page - 1 ) * MATCHES_PER_PAGE;
	const close = () => setConfirming( false );

	const confirm = confirming
		? {
				open: true,
				title: sprintf(
					/* translators: 1: number of matches, 2: "N tables" */
					_n(
						'Replace %1$s match in %2$s?',
						'Replace %1$s matches in %2$s?',
						total
					),
					formatCount( total ),
					sprintf(
						/* translators: %d: number of database tables */
						_n( '%d table', '%d tables', tableCount ),
						tableCount
					)
				),
				body: [
					[
						__(
							'The changes are written straight to the database'
						),
						__(
							'No backup will be taken; you can still undo the replacement from Change history'
						),
					],
					[
						sprintf(
							/* translators: %d: number of tables the replacement changes */
							_n(
								'Durabl first saves a safety backup of the %d affected table, then writes the changes to the database',
								'Durabl first saves a safety backup of the %d affected tables, then writes the changes to the database',
								tableCount
							),
							tableCount
						),
						__(
							'You can undo the replacement from Change history'
						),
					],
				][ form.backup ? 1 : 0 ],
				confirmLabel: __( 'Replace' ),
				confirmVariant: 'danger',
				busy: apply.isPending,
				onConfirm: () =>
					apply.mutate(
						{ previewId: preview.id, backup: form.backup },
						{ onSettled: close }
					),
				onCancel: close,
		  }
		: closedConfirm( close );

	return {
		formRef,
		form,
		setFind: edit( 'find' ),
		setReplace: edit( 'replace' ),
		toggleMatchCase: toggle( 'match_case' ),
		toggleWholeWords: toggle( 'whole_words' ),
		toggleRegex: toggle( 'regex' ),
		toggleSerialized: toggle( 'serialized' ),
		setBatch: edit( 'batch' ),
		onFindBlur: leave( 'find' ),
		onTablesBlur: leave( 'tables' ),
		onColumnsBlur: leave( 'columns' ),
		onBatchBlur: leave( 'batch' ),
		toggleBackup: toggle( 'backup' ),
		errors: {
			find:
				( 'find' === refusal?.field && refusal.message ) ||
				( left.find && findEmpty ? FIND_EMPTY : null ),
			tables:
				( 'tables' === refusal?.field && refusal.message ) ||
				( left.tables && tablesEmpty ? SCOPE_EMPTY.tables : null ),
			columns:
				( 'columns' === refusal?.field && refusal.message ) ||
				( left.columns && columnsEmpty ? SCOPE_EMPTY.columns : null ),
			batch: Boolean( left.batch ) && batchInvalid,
		},

		tableOptions: options,
		tablesValue: selectValue(
			tables,
			allOption,
			tableOptions,
			sourceOptions
		),
		onTablesChange,
		isTableChosen: ( option ) => isOptionChosen( option, tables ),
		tablesLoading: storage.isLoading,
		columnOptions: [ allColumns, ...columnChoices ],
		columnsValue: selectValue( columns, allColumns, columnChoices ),
		onColumnsChange: ( values, meta ) => {
			setRefusal( null );
			unleave( 'columns' );
			setColumns( selectionFromChange( columns, meta ) );
		},
		columnsLoading: columnsQuery.isFetching,

		previewing,
		canPreview: ! busy || previewing,
		// The form's submit: Preview changes, or Enter in a field.
		handlePreview: ( event ) => {
			event?.preventDefault();
			// Every field the client refuses is said at once; the first, in
			// the form's order, takes the focus.
			if ( findEmpty || tablesEmpty || columnsEmpty || batchInvalid ) {
				setRefusal( null );
				setLeft( ALL_LEFT );
				focusInvalid();
				return;
			}
			setRefusal( null );
			start.mutate( params, {
				onError: ( error ) => {
					if ( ErrorKind.VALIDATION === errorKind( error ) ) {
						setRefusal( {
							field: SCOPE_REFUSALS[ error?.code ] ?? 'find',
							message: errorMessage( error ),
						} );
						focusInvalid();
					}
				},
			} );
		},

		result: fresh && {
			total,
			tables: preview.tables.map( ( table ) => ( {
				name: table.name,
				count: formatCount( table.matches ),
			} ) ),
			items:
				showAll && pageData
					? toItems( pageData.matches )
					: toItems( preview.matches ),
			shown: preview.matches.length,
		},
		showingAll: showAll,
		canShowAll: fresh && total > preview.matches.length,
		// Both labels translated up front and one picked (frontend/CLAUDE.md → i18n).
		showAllLabel: [ __( 'Show all matches' ), __( 'Show first matches' ) ][
			showAll ? 1 : 0
		],
		matchesLoading: showAll && matchesQuery.isFetching,
		handleShowAll: () => {
			setShowAll( ( current ) => ! current );
			setPage( 1 );
		},
		pagination:
			showAll && total > MATCHES_PER_PAGE
				? {
						rangeStart: Math.min( total, offset + 1 ),
						rangeEnd: Math.min( total, offset + MATCHES_PER_PAGE ),
						total,
						canGoPrev: page > 1,
						canGoNext: page < pageCount,
						onPrev: () => setPage( page - 1 ),
						onNext: () => setPage( page + 1 ),
				  }
				: null,

		exporting: csv.isPending,
		handleExport: () => csv.mutate(),

		canReplace: fresh && total > 0 && ! busy,
		replacing: runs( 'apply' ) || apply.isPending,
		askReplace: () => setConfirming( true ),
		confirm,
	};
};
