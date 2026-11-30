import { Note } from 'components/Note';

/**
 * The local-measurement disclosure of a robots.txt report, drawn as an info
 * `Note` above the rows instead of replacing the card subtitle: what the local
 * view can observe on the first line, its counts and retention as a quieter
 * second line. Renders nothing for an edge-sourced report.
 *
 * @param {Object} props
 * @param {Object} props.coverage `robotsCoverageView()` result.
 */
const RobotsCoverageNote = ( { coverage } ) => {
	if ( ! coverage?.isLocal || ! coverage.note ) {
		return null;
	}

	return (
		<Note fill description={ coverage.details || undefined }>
			{ coverage.note }
		</Note>
	);
};

export default RobotsCoverageNote;
