import { __ } from 'lib/i18n';
import { TruncatedLabel } from 'components/TruncatedLabel';
import s from './styles.module.css';

// A previewed value, its changed parts marked.
const Diff = ( { parts } ) => (
	<span className={ s.diff }>
		{ parts.map( ( part, i ) =>
			part.mark ? (
				<mark key={ i } className={ s[ part.mark ] }>
					{ part.text }
				</mark>
			) : (
				<span key={ i }>{ part.text }</span>
			)
		) }
	</span>
);

/**
 * The Preview table's columns (Figma 10479:122679), as DataTable takes them:
 * where each match is, and its value before and after the replacement.
 *
 * @type {Array}
 */
export const PREVIEW_COLUMNS = [
	{
		key: 'table',
		header: __( 'Table' ),
		render: ( item ) => (
			<TruncatedLabel bare className={ s.text } text={ item.table } />
		),
	},
	{
		key: 'column',
		header: __( 'Column' ),
		render: ( item ) => (
			<TruncatedLabel bare className={ s.text } text={ item.column } />
		),
	},
	{
		key: 'row',
		header: __( 'Row' ),
		className: s.colRow,
		track: '100px',
		render: ( item ) => `#${ item.row }`,
	},
	{
		key: 'before',
		header: __( 'Before' ),
		track: 'minmax( 0, 2fr )',
		render: ( item ) => <Diff parts={ item.before } />,
	},
	{
		key: 'after',
		header: __( 'After' ),
		track: 'minmax( 0, 2fr )',
		render: ( item ) => <Diff parts={ item.after } />,
	},
];
