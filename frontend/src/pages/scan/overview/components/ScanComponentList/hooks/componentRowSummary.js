import { __, _n, sprintf } from 'lib/i18n';
import { ISSUE_TYPE, SEVERITY_ORDER } from '../../../../constants';

const FILE_TYPES = new Set( [ ISSUE_TYPE.PLUGIN_FILE, ISSUE_TYPE.THEME_FILE ] );

// One whole string per severity, never a count glued to a label.
const COUNT_LABELS = {
	critical: ( n ) =>
		sprintf(
			/* translators: %d: number of critical findings */
			_n( '%d Critical', '%d Critical', n ),
			n
		),
	high: ( n ) =>
		sprintf(
			/* translators: %d: number of high-severity findings */
			_n( '%d High', '%d High', n ),
			n
		),
	medium: ( n ) =>
		sprintf(
			/* translators: %d: number of medium-severity findings */
			_n( '%d Medium', '%d Medium', n ),
			n
		),
	low: ( n ) =>
		sprintf(
			/* translators: %d: number of low-severity findings */
			_n( '%d Low', '%d Low', n ),
			n
		),
};

// One builder per status, looked up by key: never a choice between `__()` calls.
const STATUS_TEXT = {
	update: ( version ) =>
		sprintf(
			/* translators: %s: version the available update installs */
			__( 'Update available: %s' ),
			version
		),
	fix: ( version ) =>
		sprintf(
			/* translators: %s: first version that fixes every known vulnerability */
			__( 'Update to %s or later' ),
			version
		),
	modified: ( file ) =>
		sprintf(
			/* translators: %s: file name, e.g. "classic-widgets.php" */
			__( 'Modified file: %s does not match the official release' ),
			file
		),
	modifiedMany: ( count ) =>
		sprintf(
			/* translators: %d: number of modified files (always more than one) */
			_n(
				'%d modified file does not match the official release',
				'%d modified files do not match the official release',
				count
			),
			count
		),
};

// "v2.0.1-beta1" → { release: [ 2, 0, 1 ], pre: 'beta1' }; a missing part is 0.
const parseVersion = ( version ) => {
	const [ release, ...pre ] = String( version )
		.trim()
		.replace( /^v/i, '' )
		.split( '-' );
	return {
		release: release
			.split( '.' )
			.map( ( part ) => parseInt( part, 10 ) || 0 ),
		pre: pre.join( '-' ),
	};
};

/**
 * Compares two version strings: the dotted release numerically ("5.10" >
 * "5.9"), then a pre-release below its release ("2.0-beta1" < "2.0"), and two
 * pre-releases of one release by their labels, numbers numerically.
 *
 * @param {string} a
 * @param {string} b
 * @return {number} Negative, zero or positive.
 */
export const compareVersions = ( a, b ) => {
	const va = parseVersion( a );
	const vb = parseVersion( b );
	const length = Math.max( va.release.length, vb.release.length );
	for ( let i = 0; i < length; i++ ) {
		const diff = ( va.release[ i ] ?? 0 ) - ( vb.release[ i ] ?? 0 );
		if ( 0 !== diff ) {
			return diff;
		}
	}
	if ( va.pre === vb.pre ) {
		return 0;
	}
	if ( ! va.pre || ! vb.pre ) {
		return va.pre ? -1 : 1;
	}
	return va.pre.localeCompare( vb.pre, 'en', { numeric: true } );
};

// The severities a component row counts: each CVE of a known-vulnerabilities
// finding on its own (the design's badges match the row's CVE cards), every
// other finding once.
const countedSeverities = ( issues ) =>
	issues.flatMap( ( issue ) => {
		const vulns =
			issue.type === ISSUE_TYPE.VULNERABILITY
				? issue.context?.vulnerabilities ?? []
				: [];
		return vulns.length > 0
			? vulns.map( ( vuln ) => vuln.severity )
			: [ issue.severity ];
	} );

/**
 * The counts a collapsed component row shows beside its name, worst first,
 * one entry per severity present.
 *
 * @param {Array<Object>} issues The component's open findings.
 * @return {Array<{severity: string, label: string}>} Badges to draw.
 */
export const severityCounts = ( issues ) => {
	const severities = countedSeverities( issues );
	return SEVERITY_ORDER.map( ( severity ) => ( {
		severity,
		count: severities.filter( ( item ) => item === severity ).length,
	} ) )
		.filter( ( { count } ) => count > 0 )
		.map( ( { severity, count } ) => ( {
			severity,
			label: COUNT_LABELS[ severity ]( count ),
		} ) );
};

const hasCves = ( issue ) =>
	issue.type === ISSUE_TYPE.VULNERABILITY &&
	( issue.context?.vulnerabilities ?? [] ).length > 0;

const cveRank = ( vuln ) => {
	const index = SEVERITY_ORDER.indexOf( vuln.severity );
	return -1 === index ? SEVERITY_ORDER.length : index;
};

/**
 * What an expanded component row shows (Pages Edits 4, p. 8): the CVEs of its
 * known-vulnerabilities findings straight away, worst first, with no finding
 * row between them and the component; every other finding stays a nested row
 * after them, since its actions live on that row.
 *
 * @param {Array<Object>} issues The component's open findings.
 * @return {{cves: Array<Object>, rest: Array<Object>}} CVEs and other findings.
 */
export const splitCves = ( issues ) => ( {
	cves: issues
		.filter( hasCves )
		.flatMap( ( issue ) => issue.context.vulnerabilities )
		.sort( ( a, b ) => cveRank( a ) - cveRank( b ) ),
	rest: issues.filter( ( issue ) => ! hasCves( issue ) ),
} );

// The version that fixes every known vulnerability of the component: the
// highest "fixed in". `null` when any of them names none — unfixed upstream, or
// patched in a version the feed does not name (an `le` range) — since updating
// would then leave the component vulnerable.
const highestFix = ( issues ) => {
	const vulns = issues
		.filter( ( issue ) => issue.type === ISSUE_TYPE.VULNERABILITY )
		.flatMap( ( issue ) => issue.context?.vulnerabilities ?? [] );
	if ( vulns.some( ( vuln ) => ! vuln.fixed_in || vuln.unfixed ) ) {
		return null;
	}
	return vulns
		.map( ( vuln ) => String( vuln.fixed_in ) )
		.reduce(
			( best, version ) =>
				null === best || compareVersions( version, best ) > 0
					? version
					: best,
			null
		);
};

// The files that differ from the official release: file findings that carry
// `can_diff` — a modified file, diffable or not (a premium or unrestorable one
// carries `false`); a missing, oversized or unverified file carries none.
const modifiedFiles = ( issues ) =>
	issues
		.filter(
			( item ) =>
				FILE_TYPES.has( item.type ) &&
				'string' === typeof item.context?.real_file &&
				'' !== item.context.real_file &&
				undefined !== item.context?.can_diff
		)
		.map( ( item ) => item.context.real_file.split( '/' ).pop() );

/**
 * Which status a collapsed component row shows, and its argument: the update
 * WordPress offers; else, for known vulnerabilities with no update offered
 * yet, the version that fixes them all (none when one has no known fix); else
 * the file, or the number of files, that differ from the official release.
 *
 * @param {Object}        item   The inventory item.
 * @param {Array<Object>} issues Its open findings.
 * @return {?{key: string, arg: (string|number)}} The status, or null.
 */
export const statusOf = ( item, issues ) => {
	if ( item.update_version ) {
		return { key: 'update', arg: item.update_version };
	}
	const fix = highestFix( issues );
	if (
		fix &&
		( ! item.version || compareVersions( fix, item.version ) > 0 )
	) {
		return { key: 'fix', arg: fix };
	}
	const files = modifiedFiles( issues );
	if ( files.length > 1 ) {
		return { key: 'modifiedMany', arg: files.length };
	}
	return files.length ? { key: 'modified', arg: files[ 0 ] } : null;
};

/**
 * The status on a collapsed component row's second line (Pages Edits 4,
 * p. 8): "Update available: 8.0.1", "Update to 5.9.2 or later",
 * "Modified file: … does not match the official release" or "N modified
 * files do not match the official release". `null` when none applies.
 *
 * @param {Object}        item   The inventory item.
 * @param {Array<Object>} issues Its open findings.
 * @return {?string} The status line.
 */
export const componentStatus = ( item, issues ) => {
	const status = statusOf( item, issues );
	return status ? STATUS_TEXT[ status.key ]( status.arg ) : null;
};
