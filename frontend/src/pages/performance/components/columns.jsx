import { __ } from 'lib/i18n';
import {
	UrlCell,
	StartedCell,
	RunStartCell,
	TriggerCell,
	ScoreCell,
	StatusCell,
	HistoryCell,
} from './cells';
import styles from '../performance.module.css';

// The trigger, the score and the status, each centred in its column, as both
// tables draw them; the panel sorts by the run's own value.
const runColumns = ( className ) => [
	{
		key: 'source',
		header: __( 'Trigger' ),
		className,
		sortable: true,
		render: ( run ) => <TriggerCell row={ run } />,
	},
	{
		key: 'score',
		header: __( 'Score' ),
		className,
		sortable: true,
		render: ( run ) => <ScoreCell row={ run } />,
	},
	{
		key: 'status',
		header: __( 'Status' ),
		className: `${ className } ${ styles.colStatus }`,
		sortable: true,
		render: ( run ) => <StatusCell row={ run } />,
	},
];

// A column of the URL table reads the group's newest run.
const ofLatest = ( column ) => ( {
	...column,
	render: ( group ) => column.render( group.latest ),
} );

/**
 * The history's columns (Figma 12776:217517): one row per URL, its newest run
 * in the cells, and the History button opening the URL's run history, which
 * sorts by the URL's run count.
 *
 * @param {Object}   history
 * @param {Function} history.runCount    `( group ) => ?number`, the URL's runs
 * @param {Function} history.openHistory `( url ) => void`
 * @return {Array} DataTable columns
 */
export const makeColumns = ( { runCount, openHistory } ) => [
	{
		key: 'url',
		header: __( 'URL' ),
		className: styles.colUrl,
		render: ( group ) => <UrlCell row={ group.latest } />,
	},
	ofLatest( {
		key: 'created_time',
		header: __( 'Last run' ),
		className: styles.colLastRun,
		sortable: true,
		render: ( run ) => <StartedCell row={ run } />,
	} ),
	...runColumns( styles.colRun ).map( ofLatest ),
	{
		key: 'history',
		header: __( 'History' ),
		className: styles.colHistory,
		sortable: true,
		render: ( group ) => (
			<HistoryCell
				url={ group.url }
				count={ runCount( group ) }
				onOpen={ () => openHistory( group.url ) }
			/>
		),
	},
];

/**
 * The run history's columns (Figma 12776:223519): one run a row, its start
 * opening its details. One grid: the drawer is narrower than four equal
 * columns of a full start time, so Started is as wide as its widest value on
 * every row, and the badges share the rest, each at least its widest value
 * (no 120px Status floor: the box scrolls sideways where they do not fit).
 *
 * @param {Function} onSelect opens a run's details, by id
 * @return {Array} DataTable columns
 */
export const makeRunColumns = ( onSelect ) => [
	{
		key: 'created_time',
		header: __( 'Started' ),
		sortable: true,
		track: 'max-content',
		render: ( run ) => <RunStartCell row={ run } onSelect={ onSelect } />,
	},
	...runColumns( styles.colRun ).map( ( column ) => ( {
		...column,
		className: styles.colRun,
		track: 'minmax( max-content, 1fr )',
	} ) ),
];

// The change takes the verdict's colour; unchanged and unavailable stay in
// the text colour.
const TREND_CLASS = {
	better: styles.changeBetter,
	worse: styles.changeWorse,
};

/**
 * The comparison's columns (Figma 12712:149497): one metric a row, the two
 * runs' figures and the change. The figures at the design's widths where the
 * drawer has them, down to their own widest value in a narrower one; the
 * metric's name is never cut, and a drawer too narrow for the names and the
 * figures scrolls the table sideways.
 *
 * @return {Array} DataTable columns
 */
export const makeCompareColumns = () => [
	{
		key: 'label',
		header: __( 'Metric' ),
		track: 'minmax( max-content, 1fr )',
		truncate: true,
		render: ( metric ) => metric.label,
	},
	{
		key: 'before',
		header: __( 'Older run' ),
		track: 'minmax( max-content, 128px )',
		className: styles.compareValue,
		render: ( metric ) => metric.before,
	},
	{
		key: 'after',
		header: __( 'Newer run' ),
		track: 'minmax( max-content, 128px )',
		className: styles.compareValue,
		render: ( metric ) => metric.after,
	},
	{
		key: 'delta',
		header: __( 'Change' ),
		track: 'minmax( max-content, 108px )',
		className: styles.compareValue,
		render: ( metric ) => (
			<span className={ TREND_CLASS[ metric.trend ] }>
				{ metric.delta }
				<span className={ styles.srOnly }>{ metric.verdict }</span>
			</span>
		),
	},
];
