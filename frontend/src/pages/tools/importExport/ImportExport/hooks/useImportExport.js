import { useRef, useState } from '@wordpress/element';
import { useToast } from 'components/Toast';
import { useCopyText } from 'hooks/useCopyText';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { downloadTextFile } from 'lib/downloadFile';
import { __, _n, sprintf } from 'lib/i18n';
import {
	SETTINGS_PARTS,
	decodeSettingsToken,
	encodeSettingsToken,
	isSettingsDocument,
} from 'lib/settingsToken';
import {
	useExportSettingsMutation,
	useImportSettingsMutation,
	usePreviewSettingsImportMutation,
} from '../../hooks/useImportExportApi';
import { groupLabel } from '../../settingsGroups';

// The route refuses anything larger (SettingsTransfer::MAX_BYTES).
const MAX_BYTES = 1048576;

const ALL_PARTS = Object.fromEntries(
	SETTINGS_PARTS.map( ( part ) => [ part, true ] )
);

const chosen = ( parts ) => SETTINGS_PARTS.filter( ( part ) => parts[ part ] );

/**
 * The size of a document in bytes as the route measures it: `wp_json_encode()`,
 * which writes `/` as `\/` and every character outside ASCII as a `\uXXXX` escape,
 * one per UTF-16 code unit, so a character outside the Basic Multilingual Plane
 * takes two. `JSON.stringify()` writes both as they are, so its size alone would
 * let a document the route refuses through.
 *
 * @param {*} document the parsed document
 * @return {number} bytes of its JSON as PHP encodes it
 */
export const encodedSize = ( document ) => {
	const json = JSON.stringify( document );
	let size = 0;
	for ( let i = 0; i < json.length; i++ ) {
		const unit = json.charCodeAt( i );
		if ( unit > 0x7f ) {
			size += 6;
		} else if ( unit === 0x2f ) {
			size += 2;
		} else {
			size += 1;
		}
	}
	return size;
};

// The rules a document would add, over every WAF section.
const rulesToAdd = ( waf ) =>
	Object.values( waf?.sections ?? {} ).reduce(
		( sum, section ) => sum + ( section.add?.length ?? 0 ),
		0
	);

/**
 * A setting's value as the confirmation shows it.
 *
 * @param {*} value the value from the preview
 * @return {string} the value as text
 */
export const formatValue = ( value ) => {
	if ( true === value ) {
		return __( 'On' );
	}
	if ( false === value ) {
		return __( 'Off' );
	}
	if ( null === value || undefined === value || '' === value ) {
		return '—';
	}
	return 'object' === typeof value
		? JSON.stringify( value )
		: String( value );
};

// Why a rule to add deserves a second look (WafTransfer::plan() `warnings`).
const WARNING_TEXT = {
	allow: __(
		'Allow rule: matching requests skip every other firewall layer'
	),
	host: __( 'Names a host, so it may not match on this site' ),
};

/**
 * What the import's preview found: the settings that differ, the rules it adds,
 * the sections this site could not read and the entries it leaves out — as
 * counts, and as one line per change, per section to add to and per warning.
 *
 * @param {?Object} preview the preview route's answer
 * @return {Object} the counts and lines the confirmation shows
 */
export const previewSummary = ( preview ) => {
	const changeList = preview?.changes ?? [];
	const skipped = preview?.skipped ?? [];
	const unreadable = [
		...new Set(
			skipped
				.filter( ( entry ) => 'unreadable' === entry.reason )
				.map( ( entry ) => entry.group )
		),
	];
	return {
		changes: changeList.length,
		changeLines: changeList.map( ( change, index ) => ( {
			key: `${ change.group }.${ change.field }.${ index }`,
			text: sprintf(
				/* translators: 1: settings section, 2: setting name, 3: current value, 4: imported value. */
				__( '%1$s · %2$s: %3$s → %4$s' ),
				groupLabel( change.group ),
				change.field,
				formatValue( change.current ),
				formatValue( change.incoming )
			),
		} ) ),
		rules: rulesToAdd( preview?.waf ),
		additionLines: Object.entries( preview?.waf?.sections ?? {} )
			.filter( ( [ , section ] ) => section.add?.length > 0 )
			.map( ( [ group, section ] ) => ( {
				key: group,
				text: sprintf(
					/* translators: 1: settings section, 2: comma-separated names of the rules to add. */
					__( '%1$s: %2$s' ),
					groupLabel( group ),
					section.add.join( ', ' )
				),
			} ) ),
		unreadable,
		skipped:
			skipped.length -
			skipped.filter( ( entry ) => 'unreadable' === entry.reason ).length,
		allowRules: ( preview?.waf?.warnings ?? [] ).filter(
			( warning ) => 'allow' === warning.reason
		).length,
		warningLines: ( preview?.waf?.warnings ?? [] ).map(
			( warning, index ) => ( {
				key: `${ warning.group }.${ warning.reason }.${ index }`,
				text: sprintf(
					/* translators: 1: settings section, 2: rule name, 3: why the rule deserves a second look. */
					__( '%1$s · %2$s: %3$s' ),
					groupLabel( warning.group ),
					warning.field,
					WARNING_TEXT[ warning.reason ] ?? warning.reason
				),
			} )
		),
	};
};

// The toast's headline, by whether anything was written (frontend CLAUDE.md → i18n).
const OUTCOME_TITLE = {
	imported: __( 'Settings imported' ),
	none: __( 'Settings not imported' ),
};

/**
 * The import's result as a toast: its headline, and what was refused or left
 * for another import.
 *
 * @param {Object}   result         the import route's answer
 * @param {string[]} result.applied the sections written
 * @param {Object[]} result.failed  what was refused, and why
 * @param {Object}   result.rules   the rules added and still to add
 * @return {{text: string, description: ?string}} the toast's lines
 */
export const importOutcome = ( { applied = [], failed = [], rules = {} } ) => {
	const added = Object.values( rules.added ?? {} ).reduce(
		( sum, count ) => sum + count,
		0
	);
	const wrote = applied.length > 0 || added > 0;
	const lines = [];
	if ( failed.length ) {
		lines.push(
			sprintf(
				/* translators: %s: each section that failed and why, one after another. */
				__( 'Not imported: %s' ),
				failed
					.map( ( f ) =>
						sprintf(
							/* translators: 1: settings section, 2: why it was refused. */
							__( '%1$s: %2$s' ),
							f.item
								? `${ groupLabel( f.group ) } (${ f.item })`
								: groupLabel( f.group ),
							f.message
						)
					)
					.join( ' ' )
			)
		);
	}
	if ( rules.remaining > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of WAF rules. */
				_n(
					'%d rule was not added in time. Import the same settings again to add it.',
					'%d rules were not added in time. Import the same settings again to add them.',
					rules.remaining
				),
				rules.remaining
			)
		);
	}
	return {
		text: OUTCOME_TITLE[ wrote || ! failed.length ? 'imported' : 'none' ],
		description: lines.length ? lines.join( ' ' ) : null,
	};
};

/**
 * Business hook for the Import/Export tab: what each side includes, the token
 * an export produced, the token or file to import, and the preview an import
 * is confirmed on. Server refusals are shown by the shared mutation toast.
 */
export const useImportExport = () => {
	// The import's token field: Import settings on a token that does not read
	// focuses it.
	const { ref: importFieldRef, focusInvalid } = useFocusFirstInvalid();
	const [ exportParts, setExportParts ] = useState( ALL_PARTS );
	const [ importParts, setImportParts ] = useState( ALL_PARTS );
	const [ importToken, setImportToken ] = useState( '' );
	// Why a chosen file was refused: null, 'not_export' or 'too_large'.
	const [ fileRefused, setFileRefused ] = useState( null );
	const [ tokenRefused, setTokenRefused ] = useState( false );
	const [ pendingImport, setPendingImport ] = useState( null );
	const fileInputRef = useRef( null );
	const toast = useToast();

	const exporter = useExportSettingsMutation();
	const preview = usePreviewSettingsImportMutation();
	const importer = useImportSettingsMutation();
	const exportToken = exporter.data
		? encodeSettingsToken( exporter.data )
		: '';
	const { copied, handleCopy } = useCopyText( exportToken );

	const toggle = ( setter ) => ( part ) =>
		setter( ( parts ) => ( { ...parts, [ part ]: ! parts[ part ] } ) );

	const exportChosen = chosen( exportParts );
	const importChosen = chosen( importParts );

	const handleDownload = () =>
		exporter.mutate( exportChosen, {
			onSuccess: ( document ) =>
				downloadTextFile(
					`durabl-settings-${ String(
						document.exported_at ?? ''
					).slice( 0, 10 ) }.json`,
					JSON.stringify( document, null, 2 ),
					'application/json'
				),
		} );

	// An uploaded export becomes the token it stands for, so Import settings
	// reads one thing whichever way it arrived.
	const handleFileChange = ( event ) => {
		const file = event.target.files?.[ 0 ];
		// Cleared so choosing the same file again still fires a change.
		event.target.value = '';
		if ( ! file ) {
			return;
		}
		// The field says one refusal, the newest: a file's replaces the token's,
		// whose frame would otherwise stay on a token nothing refused now.
		const refuseFile = ( reason ) => {
			setFileRefused( reason );
			setTokenRefused( false );
		};
		file.text().then( ( text ) => {
			try {
				const document = JSON.parse( text );
				if ( ! isSettingsDocument( document ) ) {
					throw new Error( 'Not an export' );
				}
				// Measured compact, as the route measures it: a downloaded export is
				// pretty-printed, so its file is larger than the document it holds.
				if ( encodedSize( document ) > MAX_BYTES ) {
					refuseFile( 'too_large' );
					return;
				}
				setImportToken( encodeSettingsToken( document ) );
				setFileRefused( null );
				setTokenRefused( false );
			} catch {
				refuseFile( 'not_export' );
			}
		} );
	};

	// The import is confirmed on what it would change, so the preview runs first.
	const askImport = () => {
		const document = decodeSettingsToken( importToken );
		if ( ! document ) {
			// The field says one refusal, the newest: this one replaces an
			// earlier file's.
			setFileRefused( null );
			setTokenRefused( true );
			focusInvalid();
			return;
		}
		const request = { document, parts: importChosen };
		preview.mutate( request, {
			onSuccess: () => setPendingImport( request ),
		} );
	};

	const cancelImport = () => {
		if ( ! importer.isPending ) {
			setPendingImport( null );
		}
	};

	const confirmImport = () =>
		importer.mutate( pendingImport, {
			onSuccess: ( result ) => {
				const { text, description } = importOutcome( result );
				if ( description ) {
					toast.warning( text, { description } );
				} else {
					toast.success( text );
				}
				setImportToken( '' );
			},
			onSettled: () => setPendingImport( null ),
		} );

	const summary = previewSummary( preview.data );

	return {
		importFieldRef,
		exportParts,
		// A token holds the parts it was made with: changing them drops it, so
		// a stale token with parts just unticked cannot be copied.
		toggleExportPart: ( part ) => {
			toggle( setExportParts )( part );
			exporter.reset();
		},
		canExport: exportChosen.length > 0 && ! exporter.isPending,
		exporting: exporter.isPending,
		handleExport: () => exporter.mutate( exportChosen ),
		handleDownload,
		exportToken,
		copied,
		handleCopy,

		importParts,
		toggleImportPart: toggle( setImportParts ),
		importToken,
		setImportToken: ( value ) => {
			setImportToken( value );
			setFileRefused( null );
			setTokenRefused( false );
		},
		fileRefused,
		tokenRefused,
		fileInputRef,
		openFilePicker: () => fileInputRef.current?.click(),
		handleFileChange,
		canImport:
			importToken.trim() !== '' &&
			importChosen.length > 0 &&
			! preview.isPending,
		checking: preview.isPending,
		importing: importer.isPending,
		confirming: null !== pendingImport,
		summary,
		// Nothing differs and no rule is missing: there is nothing to import.
		upToDate: 0 === summary.changes + summary.rules,
		askImport,
		cancelImport,
		confirmImport,
	};
};
