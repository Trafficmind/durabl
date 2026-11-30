import { useState } from '@wordpress/element';
import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { ISSUE_TYPE } from '../../../../constants';

// Actions whose dialog the row opens itself: they belong to one finding and need
// nothing from the list around it, so every list rendering a row gets them.
const ROW_DIALOGS = new Set( [ 'block_access', 'rename_user' ] );

/**
 * @param {Object}   issue
 * @param {Function} onAction The list's handler for every other action.
 */
export const useIssueRow = ( issue, onAction ) => {
	const [ expanded, setExpanded ] = useState( false );
	const [ dialog, setDialog ] = useState( null );
	const { unlocked: fileInspection } = useFeatureGate(
		FeatureKeys.FILE_INSPECTION
	);

	const ctx = issue.context ?? {};
	// `site_name` is present only on a finding that came from one site of a network —
	// posts, comments, options, a site's admin email. It leads the meta line because
	// on a network it is the first thing that tells the reader where to go; on
	// single-site (and for findings about the installation itself) it is absent and
	// the line is exactly what it was.
	const meta = [
		ctx.site_name,
		ctx.c_name &&
			`${ ctx.c_type }: ${ ctx.c_name }${
				ctx.c_version ? ` ${ ctx.c_version }` : ''
			}`,
		ctx.file,
	]
		.filter( Boolean )
		.join( ' · ' );

	const toggle = () => setExpanded( ( v ) => ! v );

	const handleAction = ( actionId, target ) => {
		if ( ROW_DIALOGS.has( actionId ) ) {
			setDialog( actionId );
			return;
		}
		onAction?.( actionId, target );
	};

	return {
		expanded,
		meta,
		// The preview summary names no file: beside Ignore, the row offers the
		// add-on that shows the files (Deep File Inspection) — not to a site that
		// has it, whose summary is waiting to be replaced by them. Any other
		// add-on leaves the analysis a preview.
		showUpgrade:
			ISSUE_TYPE.REMOTE_ANALYSIS_PREVIEW === issue.type &&
			! fileInspection,
		// The label marks a per-file AI verdict; the preview summary is a count
		// and is shown without it.
		aiGenerated:
			true === ctx.ai_generated &&
			ISSUE_TYPE.REMOTE_ANALYSIS_PREVIEW !== issue.type,
		toggle,
		dialog,
		handleAction,
		closeDialog: () => setDialog( null ),
	};
};
