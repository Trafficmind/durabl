import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	ISSUE_STATUS,
	ISSUE_TYPE,
	isFileBasedIssueType,
	isMonitoringFinding,
} from '../../../../constants';

/**
 * File-integrity types: a finding of these is either about a file on disk
 * (`can_view`) or about a file missing from disk (`missing`).
 */
const INTEGRITY_ISSUE_TYPES = new Set( [
	ISSUE_TYPE.CORE_FILE,
	ISSUE_TYPE.PLUGIN_FILE,
	ISSUE_TYPE.THEME_FILE,
] );

/**
 * Whether Snooze can be offered: it expires on the file's fingerprint, or for a
 * file missing from disk on the file coming back, so the server refuses it for a
 * scan finding with neither. A background finding carries its fingerprint and
 * is decided by the server.
 * @param {Object} issue
 */
export const canSnooze = ( issue ) => {
	if ( ! isFileBasedIssueType( issue.type ) ) {
		return false;
	}
	if ( isMonitoringFinding( issue ) ) {
		return true;
	}
	const ctx = issue.context || {};
	if ( ! ctx.real_file ) {
		return false;
	}
	return (
		! INTEGRITY_ISSUE_TYPES.has( issue.type ) ||
		!! ctx.can_view ||
		!! ctx.missing
	);
};

/**
 * Actions-menu model for a scan issue: the ignore/unignore items available for
 * the current tab + issue type, plus a `run` wrapper that closes the menu and
 * tracks the in-flight state.
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} [root0.onIgnore]   (id, status) — results tab
 * @param {Function} [root0.onUnignore] (id) — ignored tab
 * @param {Array}    [root0.extraItems] Items listed above the ignore ones.
 */
export const useIgnoreButton = ( {
	issue,
	onIgnore,
	onUnignore,
	extraItems = [],
} ) => {
	const [ loading, setLoading ] = useState( false );

	const run = async ( close, callback ) => {
		close();
		setLoading( true );
		try {
			await callback();
		} finally {
			setLoading( false );
		}
	};

	const ignoreItems = ( () => {
		if ( onUnignore ) {
			return [
				{
					key: 'unignore',
					label: __( 'Stop ignoring' ),
					action: () => onUnignore( issue.id ),
				},
			];
		}
		if ( ! onIgnore ) {
			return [];
		}
		// Snooze hides a finding until its file changes (or, for a missing
		// file, until it is back), so only a finding bound to a file offers it;
		// Ignore hides it for good.
		const ignore = {
			key: 'ignore',
			label: __( "Don't show again" ),
			action: () => onIgnore( issue.id, ISSUE_STATUS.IGNORED ),
		};
		if ( canSnooze( issue ) ) {
			return [
				ignore,
				{
					key: 'snooze',
					label: __( 'Snooze' ),
					action: () =>
						onIgnore( issue.id, ISSUE_STATUS.IGNORED_UNTIL ),
				},
			];
		}
		return [ ignore ];
	} )();

	return { loading, items: [ ...extraItems, ...ignoreItems ], run };
};
