import { __, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';

// Every string is translated up front and chosen by value: a ternary between two
// `__()` calls is folded by the minifier into one call the extractor cannot read.

const REFUSED_TITLE = __( 'Static file logging was not switched on' );
const REFUSED_BY_CONFIG =
	/* translators: %s: path of a .htaccess or web.config file, relative to the web server’s document root */
	__(
		'The access check for Durabl’s test file stopped at %s. Check that this file is readable and review its rewrite, redirect and access rules'
	);
const REFUSED_BY_ACCESS = __(
	'Durabl could not verify the web server’s document root, so it cannot check the access rules that apply to its files'
);
const REFUSED_UNSERVED = __(
	'Durabl could not serve its test file through the proxy on this server'
);

// The standing caveat. Its wording and tone follow the server family the backend
// reports (`static_proxy_access_rules_visible`): Apache, LiteSpeed and IIS keep
// access rules in files the proxy reads, other servers keep them where it cannot.
const RULES_APPLIED_TITLE = __(
	'Supported .htaccess and web.config rules are applied'
);
const RULES_APPLIED_TEXT = __(
	'Files protected only by other server, proxy or application rules may be readable through the proxy'
);
const RULES_UNREAD_TITLE = __(
	'This server’s own access rules are not checked'
);
const RULES_UNREAD_TEXT = joinSentences(
	__(
		'Files protected by server, proxy or application rules may be readable through the proxy'
	),
	__( 'Keep static file logging off if you rely on those rules' )
);

const SUFFIX_TITLE = __( 'Static file URLs end with .tmproxy on this server' );
const SUFFIX_TEXT = __(
	'Without the suffix, the server answers these files itself and Durabl cannot record them'
);

const SECURITY_ONLY_TITLE = __(
	'Ordinary static file requests are not recorded'
);
const SECURITY_ONLY_TEXT = __(
	'The logging mode is set to Security-related requests only'
);

/**
 * Why switching static file logging on failed: a local access file that turned
 * the test file away (named when one file is responsible), a document root the
 * plugin could not verify, or a server that never routed the test request.
 *
 * @param {Object} check the `static_proxy_check` of the save that failed
 * @return {string} the note's description
 */
const refusalText = ( check ) => {
	if ( ! check.access_refused ) {
		return REFUSED_UNSERVED;
	}
	return check.access_config
		? sprintf( REFUSED_BY_CONFIG, `/${ check.access_config }` )
		: REFUSED_BY_ACCESS;
};

/**
 * The notes shown under the static file switches of the Live Traffic card, most
 * important first: why a switch-on was refused, which access rules the proxy
 * applies, the URL suffix this server needs, and a logging mode that records no
 * ordinary static request.
 *
 * A refusal is the only note that can stand while both switches are off — it is
 * what turned them back off. Every other note needs a switch on. The caveat is
 * driven by the settings read, not by `check`, so it shows as soon as a switch is
 * turned on in the draft, before the save.
 *
 * @param {Object}      props
 * @param {Object|null} props.check              the last save's `static_proxy_check`
 * @param {boolean}     props.compatSuffix       the stored URL shape uses the suffix
 * @param {boolean}     props.proxyOn            either static file switch is on
 * @param {boolean}     props.securityOnly       the logging mode is Security-related only
 * @param {boolean}     props.accessRulesVisible the server keeps its access rules in
 *                                               files the proxy reads
 * @return {Array<{key: string, tone: string, title: string, description: string, details: boolean}>}
 *         the notes, in display order; `details` marks the note that links to the
 *         list of checks
 */
export const staticProxyNotes = ( {
	check,
	compatSuffix,
	proxyOn,
	securityOnly,
	accessRulesVisible,
} ) => {
	const notes = [];

	if ( check && ! check.ok ) {
		notes.push( {
			key: 'refused',
			tone: 'caution',
			title: REFUSED_TITLE,
			description: refusalText( check ),
			details: false,
		} );
	}

	if ( ! proxyOn ) {
		return notes;
	}

	notes.push(
		accessRulesVisible
			? {
					key: 'access-rules',
					tone: 'info',
					title: RULES_APPLIED_TITLE,
					description: RULES_APPLIED_TEXT,
					details: true,
			  }
			: {
					key: 'access-rules',
					tone: 'caution',
					title: RULES_UNREAD_TITLE,
					description: RULES_UNREAD_TEXT,
					details: true,
			  }
	);

	if ( securityOnly ) {
		notes.push( {
			key: 'security-only',
			tone: 'info',
			title: SECURITY_ONLY_TITLE,
			description: SECURITY_ONLY_TEXT,
			details: false,
		} );
	}

	// After an attempt, the shape the plugin just settled on; otherwise the stored one.
	if ( check ? check.compat_suffix : compatSuffix ) {
		notes.push( {
			key: 'suffix',
			tone: 'neutral',
			title: SUFFIX_TITLE,
			description: SUFFIX_TEXT,
			details: false,
		} );
	}

	return notes;
};
